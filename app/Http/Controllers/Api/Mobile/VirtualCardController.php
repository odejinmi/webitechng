<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\VirtualCard;
use App\Services\TransactionPinService;
use App\Services\VirtualCardProviderService;
use App\Services\WalletLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class VirtualCardController extends Controller
{
    public function __construct(
        private VirtualCardProviderService $provider,
        private WalletLedgerService $walletLedger
    ) {
    }

    public function configuration(Request $request): JsonResponse
    {
        $settings = gs();
        $provider = $this->provider->provider();
        $providerAvailable = true;
        try {
            $this->provider->assertReady($provider);
        } catch (Throwable) {
            $providerAvailable = false;
        }

        return $this->success([
            'enabled' => (bool) $settings->virtualcard && $providerAvailable,
            'provider' => $provider,
            'provider_available' => $providerAvailable,
            'supported_brands' => ['VISA', 'MASTERCARD'],
            'supported_currencies' => ['USD'],
            'creation_fee' => [
                'amount' => (float) ($settings->virtualcard_request_fee ?? 0),
                'currency' => (string) ($settings->cur_text ?? 'NGN'),
            ],
            'funding' => [
                'fee_type' => strtoupper((string) ($settings->virtualcard_fee_type ?? 'FIXED')),
                'flat_fee' => (float) ($settings->virtualcard_fee_flat ?? 0),
                'percent_fee' => $this->fundingPercent($settings),
                'usd_to_wallet_rate' => (float) ($settings->virtualcard_usd_rate ?? 0),
                'wallet_currency' => (string) ($settings->cur_text ?? 'NGN'),
            ],
            'capabilities' => $this->provider->capabilities($provider),
            'requirements' => [
                'kyc_complete' => (bool) $request->user()->kyc_complete,
                'transaction_pin_configured' => !empty($request->user()->trx_password),
                'bvn_required' => true,
                'nin_required' => $provider === 'PAYVESSEL',
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|string|in:active,frozen,pending,terminated,blocked',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $query = VirtualCard::where('user_id', $request->user()->id);
        if (!empty($validated['search'])) {
            $search = '%' . trim($validated['search']) . '%';
            $query->where(function ($query) use ($search) {
                $query->where('pan', 'like', $search)
                    ->orWhere('brand', 'like', $search)
                    ->orWhere('currency', 'like', $search);
            });
        }
        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $cards = $query->orderByDesc('id')->paginate($validated['per_page'] ?? getPaginate());
        $cards->getCollection()->transform(fn (VirtualCard $card) => $this->cardResource($card));

        return $this->success([
            'summary' => $this->cardSummary($request),
            'cards' => $cards,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->verifyTransactionPin($request);
        $validated = $request->validate([
            'brand' => 'required|string|in:visa,mastercard,VISA,MASTERCARD',
            'currency' => 'nullable|string|in:USD,usd',
            'name_on_card' => 'nullable|string|min:3|max:80',
            'bvn' => 'required|string|regex:/^\d{11}$/',
        ]);

        $verifiedName = trim($request->user()->firstname . ' ' . $request->user()->lastname);
        if (!empty($validated['name_on_card']) && strcasecmp(trim($validated['name_on_card']), $verifiedName) !== 0) {
            throw ValidationException::withMessages([
                'name_on_card' => ['The cardholder name must match the verified account name: ' . $verifiedName . '.'],
            ]);
        }

        $settings = gs();
        $fee = (float) ($settings->virtualcard_request_fee ?? 0);
        $debited = false;
        $providerSucceeded = false;

        try {
            $this->provider->assertReady();

            if ($fee > 0) {
                $this->walletLedger->debitWithTransaction($request->user()->id, 'main', $fee, [
                    'amount' => $fee,
                    'charge' => 0,
                    'details' => 'Virtual card creation fee',
                    'trx' => getTrx(),
                    'remark' => 'request card',
                ]);
                $debited = true;
            }

            $cardData = $this->provider->create($request->user()->fresh(), [
                'brand' => strtolower($validated['brand']),
                'currency' => strtoupper($validated['currency'] ?? 'USD'),
                'bvn' => $validated['bvn'],
            ]);
            $providerSucceeded = true;

            if (empty($cardData['card_id'])) {
                throw new RuntimeException('The card provider did not return a card ID.');
            }

            $card = new VirtualCard();
            $card->user_id = $request->user()->id;
            $card->customer_id = $cardData['customer_id'] ?? '';
            $card->card_id = $cardData['card_id'];
            $card->name_on_card = $cardData['name_on_card'] ?: $verifiedName;
            $card->brand = $cardData['brand'];
            $card->currency = $cardData['currency'];
            $card->status = $cardData['status'];
            $card->expiry_month = $cardData['expiry_month'];
            $card->expiry_year = $cardData['expiry_year'];
            $card->pan = $this->maskedPan($cardData['pan']);
            $card->balance = $cardData['balance'];
            $card->environment = $cardData['provider'];
            $card->provider = $cardData['provider'];
            $card->last_synced_at = now();
            $card->api = $this->provider->sanitizedProviderData($cardData['raw']);
            $card->save();

            return $this->success([
                'card' => $this->cardResource($card),
                'wallet_balance' => (float) $request->user()->fresh()->balance,
            ], 'Virtual card created successfully.', 201);
        } catch (Throwable $exception) {
            if ($debited && !$providerSucceeded) {
                $this->refund($request->user()->id, $fee, 'Virtual card creation fee refund', 'request card refund');
            }

            if ($providerSucceeded) {
                Log::critical('Provider created a virtual card but local persistence failed', [
                    'user_id' => $request->user()->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            return $this->providerFailure($exception);
        }
    }

    public function show(Request $request, int $card): JsonResponse
    {
        return $this->success([
            'card' => $this->cardResource($this->ownedCard($request, $card)),
        ]);
    }

    public function secureDetails(Request $request, int $card): JsonResponse
    {
        $this->verifyTransactionPin($request);
        $card = $this->ownedCard($request, $card);

        try {
            $details = $this->provider->secureDetails($card);
            $this->syncLocalCard($card, $details);

            return $this->success([
                'card' => array_merge($this->cardResource($card), [
                    'pan' => $details['pan'],
                    'cvv' => $details['cvv'],
                    'pin' => $details['pin'],
                ]),
            ])->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
        } catch (Throwable $exception) {
            return $this->providerFailure($exception);
        }
    }

    public function fundingQuote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:1',
            'currency' => 'nullable|string|in:USD,usd',
        ]);

        return $this->success(['quote' => $this->fundingQuoteData((float) $validated['amount'], 'USD')]);
    }

    public function fund(Request $request, int $card): JsonResponse
    {
        $this->verifyTransactionPin($request);
        $validated = $request->validate(['amount' => 'required|numeric|min:1']);
        $card = $this->ownedCard($request, $card);
        $quote = $this->fundingQuoteData((float) $validated['amount'], $card->currency);
        $debited = false;
        $providerSucceeded = false;

        try {
            $this->provider->assertCardReady($card);

            $ledger = $this->walletLedger->debitWithTransaction(
                $request->user()->id,
                'main',
                $quote['wallet_total'],
                [
                    'amount' => $quote['wallet_principal'],
                    'charge' => $quote['wallet_fee'],
                    'details' => 'Fund virtual card ending ' . $this->lastFour($card->pan),
                    'trx' => getTrx(),
                    'remark' => 'fund card',
                ]
            );
            $debited = true;

            $reply = $this->provider->fund($card, (float) $validated['amount']);
            $providerSucceeded = true;
            $providerData = data_get($reply, 'data.card', data_get($reply, 'data', []));
            $providerBalance = data_get($providerData, 'balance', data_get($providerData, 'available_balance'));
            if ($providerBalance !== null) {
                $card->balance = (float) $providerBalance;
            } else {
                $card->balance = (float) $card->balance + (float) $validated['amount'];
            }
            $card->last_synced_at = now();
            $card->save();

            return $this->success([
                'card' => $this->cardResource($card),
                'quote' => $quote,
                'wallet_balance' => $ledger['balance_after'],
            ], $reply['message'] ?? 'Card funded successfully.');
        } catch (Throwable $exception) {
            if ($debited && !$providerSucceeded) {
                $this->refund(
                    $request->user()->id,
                    $quote['wallet_total'],
                    'Failed virtual card funding refund',
                    'fund card refund'
                );
            }

            if ($providerSucceeded) {
                Log::critical('Provider funded a virtual card but local persistence failed', [
                    'user_id' => $request->user()->id,
                    'card_id' => $card->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            return $this->providerFailure($exception);
        }
    }

    public function freeze(Request $request, int $card): JsonResponse
    {
        $this->verifyTransactionPin($request);
        $validated = $request->validate(['frozen' => 'required|boolean']);
        $card = $this->ownedCard($request, $card);

        try {
            $details = $this->provider->setFrozen($card, (bool) $validated['frozen']);
            $this->syncLocalCard($card, $details);

            return $this->success([
                'card' => $this->cardResource($card),
            ], $validated['frozen'] ? 'Card frozen successfully.' : 'Card unfrozen successfully.');
        } catch (Throwable $exception) {
            return $this->providerFailure($exception);
        }
    }

    public function destroy(Request $request, int $card): JsonResponse
    {
        $this->verifyTransactionPin($request);
        $validated = $request->validate([
            'reason' => 'nullable|string|in:lost',
        ]);
        $card = $this->ownedCard($request, $card);

        try {
            $details = $this->provider->terminate($card, $validated['reason'] ?? 'lost');
            $this->syncLocalCard($card, $details);

            return $this->success(['card' => $this->cardResource($card)], 'Card terminated successfully.');
        } catch (Throwable $exception) {
            return $this->providerFailure($exception);
        }
    }

    public function activity(Request $request): JsonResponse
    {
        $validated = $request->validate(['per_page' => 'nullable|integer|min:1|max:50']);
        $transactions = Transaction::where('user_id', $request->user()->id)
            ->whereIn('remark', [
                'request card',
                'request card refund',
                'fund card',
                'fund card refund',
                'withdraw card',
                'virtualcard_fee',
                'Virtual card created',
                'Fund card',
                'Withdraw card',
            ])
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? getPaginate());

        return $this->success(['transactions' => $transactions]);
    }

    private function ownedCard(Request $request, int $id): VirtualCard
    {
        return VirtualCard::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }

    private function verifyTransactionPin(Request $request): void
    {
        $validated = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{4,6}$/']]);
        $user = $request->user();

        if (empty($user->trx_password)) {
            throw ValidationException::withMessages([
                'pin' => ['Transaction PIN is not configured. Set it from security settings first.'],
            ]);
        }
        if (!app(TransactionPinService::class)->matches($user, trim($validated['pin']))) {
            throw ValidationException::withMessages(['pin' => ['The transaction PIN does not match.']]);
        }
    }

    private function fundingQuoteData(float $amount, string $currency): array
    {
        $settings = gs();
        $type = strtoupper((string) ($settings->virtualcard_fee_type ?? 'FIXED'));
        $flat = (float) ($settings->virtualcard_fee_flat ?? 0);
        $percent = $this->fundingPercent($settings);
        $fee = match ($type) {
            'PERCENT' => $amount * $percent / 100,
            'BOTH' => $flat + ($amount * $percent / 100),
            default => $flat,
        };
        $rate = strtoupper($currency) === 'USD' ? (float) ($settings->virtualcard_usd_rate ?? 0) : 1;

        if ($rate <= 0) {
            throw ValidationException::withMessages(['amount' => ['The virtual-card exchange rate is not configured.']]);
        }

        return [
            'card_amount' => round($amount, 2),
            'card_fee' => round($fee, 2),
            'card_total' => round($amount + $fee, 2),
            'card_currency' => strtoupper($currency),
            'exchange_rate' => $rate,
            'wallet_principal' => round($amount * $rate, 2),
            'wallet_fee' => round($fee * $rate, 2),
            'wallet_total' => round(($amount + $fee) * $rate, 2),
            'wallet_currency' => (string) ($settings->cur_text ?? 'NGN'),
        ];
    }

    private function fundingPercent($settings): float
    {
        return (float) ($settings->virtualcard_fee_percent ?? $settings->virtualcard_fee_pecent ?? 0);
    }

    private function syncLocalCard(VirtualCard $card, array $details): void
    {
        $card->status = $details['status'] ?: $card->status;
        $card->brand = $details['brand'] ?: $card->brand;
        $card->currency = $details['currency'] ?: $card->currency;
        $card->expiry_month = $details['expiry_month'] ?: $card->expiry_month;
        $card->expiry_year = $details['expiry_year'] ?: $card->expiry_year;
        $card->pan = $this->maskedPan($details['pan'] ?: $card->pan);
        $card->balance = $details['balance'];
        $card->last_synced_at = now();
        $card->api = $this->provider->sanitizedProviderData($details['raw'] ?? []);
        $card->save();
    }

    private function cardResource(VirtualCard $card): array
    {
        $provider = strtoupper((string) ($card->provider ?: ($card->environment === 'PAYVESSEL' ? 'PAYVESSEL' : 'BLOCHQ')));

        return [
            'id' => $card->id,
            'name_on_card' => $card->name_on_card,
            'brand' => strtoupper((string) $card->brand),
            'currency' => strtoupper((string) $card->currency),
            'status' => strtolower((string) $card->status),
            'masked_pan' => $this->maskedPan($card->pan),
            'last_four' => $this->lastFour($card->pan),
            'expiry_month' => $card->expiry_month,
            'expiry_year' => $card->expiry_year,
            'balance' => (float) ($card->balance ?? 0),
            'provider' => $provider,
            'capabilities' => $this->provider->capabilities($provider),
            'last_synced_at' => optional($card->last_synced_at)->toIso8601String(),
            'created_at' => optional($card->created_at)->toIso8601String(),
        ];
    }

    private function cardSummary(Request $request): array
    {
        $cards = VirtualCard::where('user_id', $request->user()->id)
            ->get(['balance', 'currency', 'status']);
        $totals = [];

        foreach ($cards as $card) {
            $currency = strtoupper((string) ($card->currency ?: 'USD'));
            $totals[$currency] = round(($totals[$currency] ?? 0) + (float) $card->balance, 2);
        }

        return [
            'total_cards' => $cards->count(),
            'active_cards' => $cards->filter(fn (VirtualCard $card) => strtolower((string) $card->status) === 'active')->count(),
            'balances' => collect($totals)->map(fn (float $balance, string $currency) => [
                'currency' => $currency,
                'amount' => $balance,
            ])->values()->all(),
        ];
    }

    private function maskedPan(?string $pan): string
    {
        $digits = preg_replace('/\D/', '', (string) $pan);
        if (strlen($digits) <= 4) {
            return $digits ? '**** **** **** ' . $digits : '';
        }

        return '**** **** **** ' . substr($digits, -4);
    }

    private function lastFour(?string $pan): string
    {
        return substr(preg_replace('/\D/', '', (string) $pan), -4);
    }

    private function refund(int $userId, float $amount, string $details, string $remark): void
    {
        try {
            $this->walletLedger->creditWithTransaction($userId, 'main', $amount, [
                'amount' => $amount,
                'charge' => 0,
                'details' => $details,
                'trx' => getTrx(),
                'remark' => $remark,
            ]);
        } catch (Throwable $refundException) {
            Log::critical('Virtual card wallet refund failed', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $refundException->getMessage(),
            ]);
        }
    }

    private function providerFailure(Throwable $exception): JsonResponse
    {
        Log::warning('Virtual card operation failed', ['error' => $exception->getMessage()]);

        $message = strtolower($exception->getMessage());
        $unavailable = str_contains($message, 'unable to connect')
            || str_contains($message, 'credentials are not configured')
            || str_contains($message, 'hostname could not be resolved');
        $code = $unavailable ? 503 : 422;

        return response()->json([
            'code' => $code,
            'status' => 'error',
            'error_code' => $unavailable ? 'CARD_PROVIDER_UNAVAILABLE' : 'CARD_OPERATION_FAILED',
            'message' => $unavailable
                ? 'The virtual card provider is temporarily unavailable. Please try again later.'
                : ($exception->getMessage() ?: 'The virtual card operation failed.'),
            'retryable' => $unavailable,
        ], $code);
    }

    private function success(array $data, ?string $message = null, int $code = 200): JsonResponse
    {
        $response = ['code' => $code, 'status' => 'ok', 'data' => $data];
        if ($message) {
            $response['message'] = $message;
        }

        return response()->json($response, $code);
    }
}
