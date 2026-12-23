<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Models\EducationPinPurchase;
use App\Services\EducationPinProviderService;
use App\Services\TransactionPinService;
use App\Services\WalletLedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class EducationPinController extends Controller
{
    public function __construct(private EducationPinProviderService $provider, private WalletLedgerService $wallet)
    {
    }

    public function providers()
    {
        return $this->ok(['providers' => [
            ['service_id' => 'waec', 'name' => 'WAEC Result Checker', 'requires_verification' => false],
            ['service_id' => 'waec-registration', 'name' => 'WAEC Registration', 'requires_verification' => false],
            ['service_id' => 'jamb', 'name' => 'JAMB', 'requires_verification' => true],
        ], 'provider' => gs()->education_provider]);
    }

    public function plans(Request $request)
    {
        $this->normalize($request);
        $input = $request->validate(['service_id' => 'required|in:waec,waec-registration,jamb']);
        try {
            return $this->ok(['plans' => $this->provider->plans($input['service_id'])]);
        } catch (Throwable $exception) {
            return $this->unavailable();
        }
    }

    public function verify(Request $request)
    {
        $this->normalize($request);
        $input = $request->validate([
            'service_id' => 'required|in:waec,waec-registration,jamb',
            'profile_code' => 'required_if:service_id,jamb|nullable|digits:10',
            'variation_code' => 'required_if:service_id,jamb|nullable|string|max:100',
        ]);
        if ($input['service_id'] !== 'jamb') {
            return $this->ok(['requires_verification' => false]);
        }
        try {
            $name = $this->provider->verify($input['profile_code'], $input['variation_code']);
            return $this->ok(['customer_name' => $name, 'profile_code' => $input['profile_code']]);
        } catch (Throwable $exception) {
            return response()->json(['code' => 422, 'status' => 'error', 'message' => 'Unable to verify this JAMB profile. Check the code and try again.'], 422);
        }
    }

    public function buy(Request $request)
    {
        $this->normalize($request);
        $this->checkPin($request);
        $input = $request->validate([
            'request_id' => 'required|string|max:80|regex:/^[A-Za-z0-9_-]+$/',
            'service_id' => 'required|in:waec,waec-registration,jamb',
            'variation_code' => 'required|string|max:100',
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            'profile_code' => 'required_if:service_id,jamb|nullable|digits:10',
            'wallet' => 'nullable|in:main,ref',
            'quantity' => 'nullable|integer|in:1',
        ]);
        $existing = $this->existing($request->user()->id, $input['request_id']);
        if ($existing) {
            return $this->replay($existing, $input);
        }
        try {
            app('encrypter'); // Fail before charging if encrypted PIN storage is not configured.
            $plan = collect($this->provider->plans($input['service_id']))
                ->firstWhere('variation_code', $input['variation_code']);
        } catch (Throwable $exception) {
            return $this->unavailable();
        }
        if (!$plan) {
            throw ValidationException::withMessages(['variation_code' => ['Refresh plans and select an available product.']]);
        }
        if ($input['service_id'] === 'jamb') {
            try {
                $this->provider->verify($input['profile_code'], $input['variation_code']);
            } catch (Throwable $exception) {
                throw ValidationException::withMessages(['profile_code' => ['The JAMB profile could not be verified.']]);
            }
        }
        $reference = now('Africa/Lagos')->format('YmdHi') . bin2hex(random_bytes(10));
        $wallet = $input['wallet'] ?? 'main';
        $purchase = null;
        try {
            $this->wallet->debit($request->user()->id, $wallet, $plan['total'],
                function ($user, $before, $after) use (&$purchase, $input, $plan, $wallet, $reference) {
                    $purchase = EducationPinPurchase::create([
                        'user_id' => $user->id, 'request_id' => $input['request_id'], 'reference' => $reference,
                        'service_id' => $input['service_id'], 'variation_code' => $input['variation_code'],
                        'product_name' => $plan['name'], 'phone' => $input['phone'],
                        'profile_code' => $input['service_id'] === 'jamb' ? $input['profile_code'] : null,
                        'wallet' => $wallet, 'amount' => $plan['amount'], 'fee' => $plan['fee'], 'total' => $plan['total'],
                        'status' => 'pending',
                    ]);
                    DB::table('transactions')->insert([
                        'user_id' => $user->id, 'amount' => $plan['amount'], 'charge' => $plan['fee'],
                        'balance_before' => $before, 'balance_after' => $after, 'post_balance' => $after,
                        'trx_type' => '-', 'trx' => $reference, 'remark' => 'education',
                        'details' => 'Education PIN purchase: ' . $plan['name'],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                });
        } catch (QueryException $exception) {
            $existing = $this->existing($request->user()->id, $input['request_id']);
            if ($existing) {
                return $this->replay($existing, $input);
            }
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['wallet' => [$exception->getMessage()]]);
        }
        $payload = ['request_id' => $reference, 'serviceID' => $input['service_id'],
            'variation_code' => $input['variation_code'], 'phone' => $input['phone'], 'quantity' => 1];
        if ($input['service_id'] === 'jamb') {
            $payload['billersCode'] = $input['profile_code'];
        }
        try {
            $reply = $this->provider->purchase($payload);
        } catch (Throwable $exception) {
            // The provider may have delivered despite a lost response. Keep the debit and requery.
            return $this->purchaseResponse($purchase);
        }
        $this->settle($purchase, $reply);
        return $this->purchaseResponse($purchase->fresh());
    }

    public function history(Request $request)
    {
        $input = $request->validate(['per_page' => 'nullable|integer|min:1|max:50',
            'status' => 'nullable|in:pending,delivered,failed']);
        $query = EducationPinPurchase::where('user_id', $request->user()->id);
        if (!empty($input['status'])) {
            $query->where('status', $input['status']);
        }
        $purchases = $query->latest('id')->paginate($input['per_page'] ?? 20)->withQueryString();
        $purchases->getCollection()->transform(fn ($purchase) => $this->resource($purchase));
        return $this->ok(['purchases' => $purchases]);
    }

    public function show(Request $request, string $reference)
    {
        $purchase = $this->owned($request, $reference);
        return $this->ok(['purchase' => $this->resource($purchase)]);
    }

    public function pins(Request $request, string $reference)
    {
        $this->checkPin($request);
        $purchase = $this->owned($request, $reference);
        return $this->ok(['purchase' => $this->resource($purchase),
            'credentials' => $purchase->status === 'delivered' ? $purchase->credentials : null]);
    }

    public function requery(Request $request, string $reference)
    {
        $purchase = $this->owned($request, $reference);
        if ($purchase->status === 'pending') {
            try {
                $reply = $this->provider->requery($purchase->reference);
            } catch (Throwable $exception) {
                return $this->purchaseResponse($purchase, false);
            }
            $this->settle($purchase, $reply);
        }
        return $this->purchaseResponse($purchase->fresh(), false);
    }

    private function settle(EducationPinPurchase $purchase, array $reply): void
    {
        DB::transaction(function () use ($purchase, $reply) {
            $locked = EducationPinPurchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                return;
            }
            $outcome = $this->provider->outcome($reply);
            if ($outcome === 'failed') {
                $this->wallet->creditWithTransaction($locked->user_id, $locked->wallet, $locked->total, [
                    'amount' => $locked->total, 'charge' => 0, 'details' => 'Education PIN purchase refund',
                    'trx' => $locked->reference, 'remark' => 'education_refund',
                ]);
            }
            if ($outcome === 'delivered') {
                $locked->credentials = $this->provider->credentials($reply);
            }
            $locked->status = $outcome;
            $locked->save();
        });
    }

    private function existing(int $userId, string $requestId): ?EducationPinPurchase
    {
        return EducationPinPurchase::where('user_id', $userId)->where('request_id', $requestId)->first();
    }

    private function replay(EducationPinPurchase $purchase, array $input)
    {
        foreach (['service_id', 'variation_code', 'phone', 'wallet', 'profile_code'] as $key) {
            $expected = $input[$key] ?? ($key === 'wallet' ? 'main' : null);
            if ($key === 'profile_code' && $input['service_id'] !== 'jamb') {
                $expected = null;
            }
            if ((string) $purchase->{$key} !== (string) $expected) {
                abort(409, 'This request_id was already used for a different purchase.');
            }
        }
        return $this->purchaseResponse($purchase);
    }

    private function owned(Request $request, string $reference): EducationPinPurchase
    {
        return EducationPinPurchase::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
    }

    private function checkPin(Request $request): void
    {
        $input = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{4,6}$/']]);
        if (!app(TransactionPinService::class)->matches($request->user(), $input['pin'])) {
            throw ValidationException::withMessages(['pin' => ['The transaction PIN does not match.']]);
        }
    }

    private function normalize(Request $request): void
    {
        $plan = $request->input('variation_code', $request->input('plan'));
        $service = $request->input('service_id') ?? $request->input('decoder') ?? $request->input('provider') ?? $request->input('exam_type');
        $request->merge([
            'service_id' => $service,
            'variation_code' => is_string($plan) ? explode('|', $plan, 2)[0] : $plan,
            'phone' => $request->input('phone') ?? $request->input('number'),
            'profile_code' => $service === 'jamb'
                ? ($request->input('profile_code') ?? $request->input('profilecode') ?? $request->input('candidate_id') ?? $request->input('number'))
                : null,
        ]);
        if (!$request->input('variation_code') && $request->input('type')) {
            $request->merge(['variation_code' => $request->input('type')]);
        }
    }

    private function resource(EducationPinPurchase $purchase): array
    {
        return ['reference' => $purchase->reference, 'request_id' => $purchase->request_id,
            'service_id' => $purchase->service_id, 'variation_code' => $purchase->variation_code,
            'product_name' => $purchase->product_name, 'phone' => $purchase->phone,
            'amount' => (float) $purchase->amount, 'fee' => (float) $purchase->fee,
            'total' => (float) $purchase->total, 'currency' => 'NGN', 'wallet' => $purchase->wallet,
            'status' => $purchase->status, 'created_at' => $purchase->created_at->toIso8601String()];
    }

    private function purchaseResponse(EducationPinPurchase $purchase, bool $revealPins = true)
    {
        $code = $purchase->status === 'pending' ? 202 : ($purchase->status === 'failed' ? 422 : 200);
        return $this->ok(['purchase' => $this->resource($purchase),
            'credentials' => $revealPins && $purchase->status === 'delivered' ? $purchase->credentials : null], $code);
    }

    private function ok(array $data, int $code = 200)
    {
        return response()->json(['code' => $code, 'status' => $code === 422 ? 'error' : 'ok', 'data' => $data], $code)
            ->header('Cache-Control', 'no-store, private');
    }

    private function unavailable()
    {
        return response()->json(['code' => 503, 'status' => 'error',
            'message' => 'Education PIN services are temporarily unavailable.'], 503);
    }
}
