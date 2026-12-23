<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class EducationPinProviderService
{
    public function assertConfigured(): void
    {
        if (strtoupper((string) gs()->education_provider) !== 'VTPASS') {
            throw new RuntimeException('The configured education provider is not supported. Select VTPASS.');
        }
        if (!config('education.username') || !config('education.password')) {
            throw new RuntimeException('The education provider credentials are not configured.');
        }
    }

    public function plans(string $service): array
    {
        $reply = $this->request('GET', '/service-variations', ['serviceID' => $service]);
        $variations = data_get($reply, 'content.variations', data_get($reply, 'content.varations'));
        if (!is_array($variations)) {
            throw new RuntimeException('Education plans are temporarily unavailable.');
        }
        $plans = [];
        foreach ($variations as $variation) {
            $amount = $variation['variation_amount'] ?? null;
            if (!isset($variation['variation_code'], $variation['name']) || !is_numeric($amount) || (float) $amount <= 0) {
                continue;
            }
            // JAMB must be sold at its approved provider price.
            $fee = $service === 'jamb' ? 0 : max(0, (float) config('education.fee', 0));
            $plans[] = [
                'variation_code' => (string) $variation['variation_code'],
                'name' => $variation['name'],
                'amount' => round((float) $amount, 2),
                'fee' => round($fee, 2),
                'total' => round((float) $amount + $fee, 2),
                'currency' => 'NGN',
            ];
        }
        return $plans;
    }

    public function verify(string $profile, string $variation): string
    {
        $reply = $this->request('POST', '/merchant-verify', [
            'serviceID' => 'jamb', 'billersCode' => $profile, 'type' => $variation,
        ]);
        $name = data_get($reply, 'content.Customer_Name');
        if (!is_string($name) || trim($name) === '' || data_get($reply, 'content.error')) {
            throw new RuntimeException('The JAMB profile code could not be verified.');
        }
        return $name;
    }

    public function purchase(array $payload): array
    {
        return $this->request('POST', '/pay', $payload);
    }

    public function requery(string $reference): array
    {
        return $this->request('POST', '/requery', ['request_id' => $reference]);
    }

    public function outcome(array $reply): string
    {
        $code = (string) ($reply['code'] ?? '');
        $status = strtolower((string) data_get($reply, 'content.transactions.status', ''));
        if (in_array($code, ['000', '001'], true) && $status === 'delivered') {
            return 'delivered';
        }
        if (in_array($code, ['010', '011', '012', '013', '016', '017', '018', '019', '020', '021', '022', '023', '024', '027', '028', '030', '031', '032', '034', '035', '040', '085', '087', '091'], true)) {
            return 'failed';
        }
        // Duplicate IDs, unknown replies and timeouts require requery, never a new purchase.
        return 'pending';
    }

    public function credentials(array $reply): array
    {
        $cards = [];
        foreach (($reply['cards'] ?? []) as $card) {
            if (!is_array($card)) {
                continue;
            }
            $cards[] = ['serial' => (string) ($card['Serial'] ?? $card['serial'] ?? ''),
                'pin' => (string) ($card['Pin'] ?? $card['pin'] ?? '')];
        }
        return ['cards' => $cards, 'purchased_code' => (string) ($reply['purchased_code'] ?? $reply['Pin'] ?? '')];
    }

    private function request(string $method, string $path, array $payload): array
    {
        $this->assertConfigured();
        $response = Http::baseUrl(config('education.base_url'))->acceptJson()->asJson()
            ->withBasicAuth(config('education.username'), config('education.password'))
            ->connectTimeout(10)->timeout(40)
            ->send($method, $path, [$method === 'GET' ? 'query' : 'json' => $payload]);
        $reply = $response->json();
        if (!$response->successful() || !is_array($reply)) {
            throw new RuntimeException('The education provider is temporarily unavailable.');
        }
        return $reply;
    }
}
