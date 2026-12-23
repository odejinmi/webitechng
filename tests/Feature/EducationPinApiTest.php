<?php

namespace Tests\Feature;

use App\Models\EducationPinPurchase;
use App\Models\User;
use App\Services\EducationPinProviderService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MobileApiTestCase;

class EducationPinApiTest extends MobileApiTestCase
{

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(); // Controller/provider integration; transport stays covered by existing middleware.
        config(['education.username' => 'test', 'education.password' => 'test',
            'education.base_url' => 'https://sandbox.vtpass.com/api', 'education.fee' => 50,
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        Schema::create('general_settings', function (Blueprint $table) {
            $table->id();
            $table->string('education_provider');
        });
        DB::table('general_settings')->insert(['education_provider' => 'VTPASS']);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->decimal('balance', 28, 8)->default(50000);
            $table->decimal('ref_balance', 28, 8)->default(50000);
            $table->integer('status')->default(1);
            $table->string('trx_password');
            $table->timestamps();
        });
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            foreach (['amount', 'charge', 'balance_before', 'balance_after', 'post_balance'] as $column) {
                $table->decimal($column, 28, 8)->nullable();
            }
            foreach (['trx_type', 'trx', 'remark', 'details'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        (require __DIR__ . '/../../database/migrations/2026_12_23_000001_create_education_pin_purchases_table.php')->up();
        $user = new User();
        $user->trx_password = Hash::make('1234');
        $user->created_at = now()->subDays(100);
        $user->save();
        $this->actingAs($user->fresh());
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(['request_id' => 'mobile-unique-1', 'service_id' => 'waec',
            'variation_code' => 'waecdirect', 'phone' => '08011111111', 'pin' => '1234'], $overrides);
    }

    private function fakeProvider($payment): void
    {
        Http::fake(function ($request) use ($payment) {
            if (str_contains($request->url(), 'service-variations')) {
                return Http::response(['content' => ['variations' => [[
                    'variation_code' => 'waecdirect', 'name' => 'WASSCE', 'variation_amount' => '1000.00',
                ]]]]);
            }
            if ($payment instanceof \Closure) {
                return $payment($request);
            }
            return Http::response($payment);
        });
    }

    public function test_purchase_uses_provider_price_encrypts_pins_and_retries_once(): void
    {
        $this->fakeProvider(['code' => '000', 'content' => ['transactions' => ['status' => 'delivered']],
            'cards' => [['Serial' => 'WRN123', 'Pin' => '987654321012']], 'purchased_code' => 'Pin: 987654321012']);
        $response = $this->postJson('/api/user/exam-pins/buy', $this->payload(['plan' => 'waecdirect|1', 'amount' => 1]));
        $response->assertOk()->assertJsonPath('data.purchase.total', 1050)
            ->assertJsonPath('data.credentials.cards.0.pin', '987654321012');
        $this->assertSame(48950.0, (float) User::first()->balance);
        $this->assertStringNotContainsString('987654321012', DB::table('education_pin_purchases')->value('credentials'));
        $this->postJson('/api/user/exam-pins/buy', $this->payload())->assertOk();
        $this->assertSame(1, DB::table('transactions')->count());
        Http::assertSentCount(2); // One price lookup and one payment only.
        $this->getJson('/api/user/exam-pins/history')->assertOk()->assertJsonMissing(['pin' => '987654321012']);
        $this->postJson('/api/user/exam-pins/buy', $this->payload(['phone' => '08022222222']))->assertStatus(409);
    }

    public function test_timeout_stays_pending_then_failed_requery_refunds_only_once(): void
    {
        $this->fakeProvider(function ($request) {
            if (str_contains($request->url(), '/pay')) {
                throw new ConnectionException('timeout');
            }
            return Http::response(['code' => '016']);
        });
        $this->postJson('/api/user/exam-pins/buy', $this->payload())->assertStatus(202);
        $this->assertSame(48950.0, (float) User::first()->balance);
        $reference = EducationPinPurchase::first()->reference;
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/requery')->assertStatus(422);
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/requery')->assertStatus(422);
        $this->assertSame(50000.0, (float) User::first()->balance);
        $this->assertSame(1, DB::table('transactions')->where('remark', 'education_refund')->count());
    }

    public function test_wrong_pin_and_insufficient_balance_never_call_pay(): void
    {
        $this->fakeProvider(['code' => '000']);
        $this->postJson('/api/user/exam-pins/buy', $this->payload(['pin' => '9999']))->assertStatus(422);
        Http::assertNothingSent();
        User::query()->update(['balance' => 1]);
        $this->postJson('/api/user/exam-pins/buy', $this->payload())->assertStatus(422);
        Http::assertSentCount(1);
        $this->assertSame(0, EducationPinPurchase::count());
    }

    public function test_another_user_cannot_read_pins_or_requery(): void
    {
        $this->fakeProvider(['code' => '000', 'content' => ['transactions' => ['status' => 'delivered']], 'Pin' => 'secret']);
        $this->postJson('/api/user/education/buy/education', $this->payload())->assertOk();
        $reference = EducationPinPurchase::first()->reference;
        $other = new User();
        $other->trx_password = Hash::make('1234');
        $other->save();
        $this->actingAs($other);
        $this->getJson('/api/user/exam-pins/purchases/' . $reference)->assertNotFound();
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/pins', ['pin' => '1234'])->assertNotFound();
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/requery')->assertNotFound();
    }

    public function test_ambiguous_provider_replies_are_never_refunded(): void
    {
        $service = app(EducationPinProviderService::class);
        foreach ([[], ['code' => '014'], ['code' => '015'], ['code' => '099'],
            ['code' => '000', 'content' => ['transactions' => ['status' => 'pending']]]] as $reply) {
            $this->assertSame('pending', $service->outcome($reply));
        }
    }

    public function test_pending_purchase_is_delivered_by_requery_and_pins_require_pin(): void
    {
        $this->fakeProvider(function ($request) {
            return str_contains($request->url(), '/requery')
                ? Http::response(['code' => '001', 'content' => ['transactions' => ['status' => 'delivered']], 'Pin' => '123456789012'])
                : Http::response(['code' => '099']);
        });
        $this->postJson('/api/user/exam-pins/buy', $this->payload())->assertStatus(202);
        $reference = EducationPinPurchase::first()->reference;
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/requery')
            ->assertOk()->assertJsonPath('data.purchase.status', 'delivered')->assertJsonPath('data.credentials', null);
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/pins', ['pin' => '9999'])->assertStatus(422);
        $this->postJson('/api/user/exam-pins/purchases/' . $reference . '/pins', ['pin' => '1234'])
            ->assertOk()->assertJsonPath('data.credentials.purchased_code', '123456789012');
        $this->assertSame(1, DB::table('transactions')->count());
    }

    public function test_jamb_verifies_profile_uses_ref_wallet_and_no_added_fee(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/service-variations')) {
                return Http::response(['content' => ['variations' => [[
                    'variation_code' => 'utme', 'name' => 'UTME', 'variation_amount' => '6000',
                ]]]]);
            }
            if (str_contains($request->url(), '/merchant-verify')) {
                return Http::response(['content' => ['Customer_Name' => 'Test Candidate']]);
            }
            return Http::response(['code' => '000', 'content' => ['transactions' => ['status' => 'delivered']], 'Pin' => 'JAMB123']);
        });
        $this->postJson('/api/user/exam-pins/buy', $this->payload([
            'service_id' => 'jamb', 'variation_code' => 'utme', 'profile_code' => '0123456789', 'wallet' => 'ref',
        ]))->assertOk()->assertJsonPath('data.purchase.total', 6000)->assertJsonPath('data.purchase.fee', 0);
        $this->assertSame(50000.0, (float) User::first()->balance);
        $this->assertSame(44000.0, (float) User::first()->ref_balance);
        Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.vtpass.com/api/pay'
            && $request['billersCode'] === '0123456789'
            && preg_match('/^[0-9]{12}[a-f0-9]{20}$/', $request['request_id']) === 1);
    }

    public function test_legacy_number_and_plan_aliases_use_safe_mobile_flow(): void
    {
        $this->fakeProvider(['code' => '000', 'content' => ['transactions' => ['status' => 'delivered']], 'Pin' => 'WAEC123']);
        $this->postJson('/api/user/education/buy/education', [
            'request_id' => 'legacy-test', 'decoder' => 'waec', 'plan' => 'waecdirect|1',
            'number' => '08011111111', 'pin' => '1234',
        ])->assertOk()->assertJsonPath('data.purchase.total', 1050);
        $this->assertSame(48950.0, (float) User::first()->balance);
    }
}
