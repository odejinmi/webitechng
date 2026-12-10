<?php

namespace App\Services;

use App\Models\User;
use App\Models\VirtualCard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class VirtualCardProviderService
{
    public function __construct(private PayVesselService $payVessel)
    {
    }

    public function provider(): string
    {
        return strtoupper((string) (gs()->virtualcard_provider ?? 'BLOCHQ'));
    }

    public function capabilities(?string $provider = null): array
    {
        $provider = strtoupper($provider ?: $this->provider());

        return [
            'fund' => true,
            'freeze' => true,
            'terminate' => $provider === 'BLOCHQ',
            'change_card_pin' => $provider === 'BLOCHQ',
            'spending_limits' => false,
            'online_payments' => false,
            'contactless_payments' => false,
            'provider_transactions' => false,
        ];
    }

    public function assertReady(?string $provider = null): void
    {
        $provider = strtoupper($provider ?: $this->provider());

        if ($provider === 'PAYVESSEL') {
            if (!config('payvessel.api_key') || !config('payvessel.api_secret')) {
                throw new RuntimeException('PayVessel credentials are not configured.');
            }
            $baseUrl = (string) config('payvessel.base_url');
        } else {
            if (!config('virtualcard.blochq.secret')) {
                throw new RuntimeException('BlochQ credentials are not configured.');
            }
            $baseUrl = (string) config('virtualcard.blochq.base_url');
        }

        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (!$host || gethostbyname($host) === $host) {
            throw new RuntimeException($provider . ' API hostname could not be resolved.');
        }
    }

    public function assertCardReady(VirtualCard $card): void
    {
        $this->assertReady($this->cardProvider($card));
    }

    public function create(User $user, array $input): array
    {
        return $this->provider() === 'PAYVESSEL'
            ? $this->createPayVesselCard($user, $input)
            : $this->createBlochqCard($user, $input);
    }

    public function secureDetails(VirtualCard $card): array
    {
        if ($this->cardProvider($card) === 'PAYVESSEL') {
            $reply = $this->payVessel->card($card->card_id);
        } else {
            $reply = $this->blochqRequest('GET', '/cards/secure-data/' . rawurlencode($card->card_id));
        }

        return $this->normalizeCard($this->cardData($reply), $card);
    }

    public function fund(VirtualCard $card, float $amount): array
    {
        if ($this->cardProvider($card) === 'PAYVESSEL') {
            return $this->payVessel->fundCard($card->card_id, $amount);
        }

        return $this->blochqRequest('POST', '/cards/fund/' . rawurlencode($card->card_id), [
            'amount' => (int) round($amount * 100),
            'from_account_id' => config('virtualcard.blochq.account_id'),
            'currency' => strtoupper((string) $card->currency),
        ]);
    }

    public function setFrozen(VirtualCard $card, bool $frozen): array
    {
        if ($this->cardProvider($card) === 'PAYVESSEL') {
            $reply = $frozen
                ? $this->payVessel->freezeCard($card->card_id)
                : $this->payVessel->unfreezeCard($card->card_id);
        } else {
            $action = $frozen ? 'freeze' : 'unfreeze';
            $reply = $this->blochqRequest('PUT', "/cards/{$action}/" . rawurlencode($card->card_id));
        }

        return $this->normalizeCard($this->cardData($reply), $card, [
            'status' => $frozen ? 'frozen' : 'active',
        ]);
    }

    public function terminate(VirtualCard $card, string $reason): array
    {
        if ($this->cardProvider($card) !== 'BLOCHQ') {
            throw new RuntimeException('Permanent card termination is not supported by the active provider.');
        }

        $reply = $this->blochqRequest('PUT', '/cards/block/' . rawurlencode($card->card_id), [
            'account_id' => config('virtualcard.blochq.account_id'),
            'reason' => $reason,
        ]);

        return $this->normalizeCard($this->cardData($reply), $card, ['status' => 'terminated']);
    }

    public function sanitizedProviderData(array $data): array
    {
        $sensitive = ['pan', 'card_number', 'cvv', 'cvc', 'pin', 'bvn', 'nin'];

        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                unset($data[$key]);
                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->sanitizedProviderData($value);
            }
        }

        return $data;
    }

    private function createPayVesselCard(User $user, array $input): array
    {
        $address = $user->address;
        $imagePath = $this->kycImagePath($user);

        if (!$user->nin || !preg_match('/^\d{11}$/', (string) $user->nin) || !$user->dob || !$address || !$imagePath) {
            throw new RuntimeException('Complete your profile, NIN, date of birth, address, and KYC before requesting a card.');
        }

        $reply = $this->payVessel->createCard([
            'first_name' => $user->firstname,
            'last_name' => $user->lastname,
            'email' => $user->email,
            'phone' => $user->mobile,
            'bvn' => $input['bvn'],
            'nin' => $user->nin,
            'dob' => date('Y-m-d', strtotime($user->dob)),
            'image' => 'data:image/png;base64,' . base64_encode(file_get_contents($imagePath)),
            'state' => $address->state ?? '',
            'lga' => $address->city ?? '',
            'street' => $address->address ?? '',
            'postal_code' => $address->zip ?? '',
            'brand' => strtoupper($input['brand']),
            'currency' => strtoupper($input['currency']),
        ]);

        return $this->normalizeCard($this->cardData($reply), null, [
            'provider' => 'PAYVESSEL',
            'brand' => strtoupper($input['brand']),
            'currency' => strtoupper($input['currency']),
        ]);
    }

    private function createBlochqCard(User $user, array $input): array
    {
        $customerId = $this->ensureBlochqCustomer($user, $input['bvn']);
        $reply = $this->blochqRequest('POST', '/cards', [
            'customer_id' => $customerId,
            'brand' => strtolower($input['brand']),
        ]);

        return $this->normalizeCard($this->cardData($reply), null, [
            'provider' => 'BLOCHQ',
            'customer_id' => $customerId,
            'brand' => strtoupper($input['brand']),
            'currency' => strtoupper($input['currency']),
        ]);
    }

    private function ensureBlochqCustomer(User $user, string $bvn): string
    {
        if (!$user->customer_id) {
            $reply = $this->blochqRequest('POST', '/customers', [
                'email' => $user->email,
                'phone_number' => $user->mobile,
                'first_name' => $user->firstname,
                'last_name' => $user->lastname,
                'customer_type' => 'Personal',
                'bvn' => $bvn,
            ]);
            $customerId = data_get($reply, 'data.id');

            if (!$customerId) {
                throw new RuntimeException('The card provider did not return a customer ID.');
            }

            $user->customer_id = $customerId;
            $user->save();
        }

        if (!$user->customer_tier) {
            $this->upgradeBlochqCustomer($user);
        }

        return (string) $user->customer_id;
    }

    private function upgradeBlochqCustomer(User $user): void
    {
        $address = $user->address;
        $imagePath = $this->kycImagePath($user);

        if (!$user->dob || !$user->gender || !$address || !$imagePath) {
            throw new RuntimeException('Complete your date of birth, gender, address, and KYC before requesting a card.');
        }

        $reply = $this->blochqRequest('PUT', '/customers/upgrade/t1/' . rawurlencode($user->customer_id), [
            'address' => [
                'street' => $address->address ?? '',
                'city' => $address->city ?? '',
                'state' => $address->state ?? '',
                'country' => $address->country ?? 'Nigeria',
                'postal_code' => $address->zip ?? '',
            ],
            'place_of_birth' => $address->state ?? 'Nigeria',
            'dob' => date('Y-m-d', strtotime($user->dob)),
            'gender' => ucfirst(strtolower((string) $user->gender)),
            'country' => $address->country ?? 'Nigeria',
            'image' => 'data:image/png;base64,' . base64_encode(file_get_contents($imagePath)),
        ]);

        $tier = data_get($reply, 'data.kyc_tier');
        if (!$tier) {
            throw new RuntimeException('The card provider could not complete the customer upgrade.');
        }

        $user->customer_tier = $tier;
        $user->save();
    }

    private function kycImagePath(User $user): ?string
    {
        $path = public_path('assets/images/kyc/' . $user->username . '/front_kyc_image.png');

        return is_file($path) ? $path : null;
    }

    private function blochqRequest(string $method, string $path, array $payload = []): array
    {
        $secret = config('virtualcard.blochq.secret');
        if (!$secret) {
            throw new RuntimeException('BlochQ credentials are not configured.');
        }

        try {
            $response = Http::baseUrl(rtrim(config('virtualcard.blochq.base_url'), '/'))
                ->acceptJson()
                ->asJson()
                ->withToken($secret)
                ->timeout(30)
                ->send(strtoupper($method), $path, $payload === [] ? [] : ['json' => $payload]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Unable to connect to BlochQ.', 0, $exception);
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('BlochQ returned an invalid response.');
        }

        if (!$response->successful() || (($data['status'] ?? true) === false)) {
            throw new RuntimeException($data['message'] ?? 'BlochQ request failed.');
        }

        return $data;
    }

    private function cardData(array $reply): array
    {
        return data_get($reply, 'data.card', data_get($reply, 'data', [])) ?: [];
    }

    private function cardProvider(VirtualCard $card): string
    {
        return strtoupper((string) ($card->provider ?: ($card->environment === 'PAYVESSEL' ? 'PAYVESSEL' : 'BLOCHQ')));
    }

    private function normalizeCard(array $data, ?VirtualCard $card = null, array $defaults = []): array
    {
        $expiry = explode('/', (string) ($data['expiry'] ?? ''));

        return array_merge($defaults, [
            'card_id' => (string) ($data['id'] ?? $data['card_id'] ?? $card?->card_id ?? ''),
            'customer_id' => (string) ($data['customer_id'] ?? $card?->customer_id ?? ($defaults['customer_id'] ?? '')),
            'brand' => strtoupper((string) ($data['brand'] ?? $card?->brand ?? ($defaults['brand'] ?? ''))),
            'currency' => strtoupper((string) ($data['currency'] ?? $card?->currency ?? ($defaults['currency'] ?? 'USD'))),
            'status' => strtolower((string) ($data['status'] ?? $card?->status ?? ($defaults['status'] ?? 'pending'))),
            'name_on_card' => (string) ($data['name_on_card'] ?? $data['cardholder_name'] ?? $card?->name_on_card ?? ''),
            'pan' => (string) ($data['pan'] ?? $data['card_number'] ?? $data['masked_pan'] ?? $card?->pan ?? ''),
            'cvv' => (string) ($data['cvv'] ?? $data['cvc'] ?? ''),
            'pin' => $data['pin'] ?? null,
            'expiry_month' => (string) ($data['expiry_month'] ?? ($expiry[0] ?? '') ?: $card?->expiry_month),
            'expiry_year' => (string) ($data['expiry_year'] ?? ($expiry[1] ?? '') ?: $card?->expiry_year),
            'balance' => (float) ($data['balance'] ?? $data['available_balance'] ?? $data['card_balance'] ?? $card?->balance ?? 0),
            'raw' => $data,
        ]);
    }
}
