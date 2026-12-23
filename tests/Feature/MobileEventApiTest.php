<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MobileApiTestCase;

class MobileEventApiTest extends MobileApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config(['app.timezone' => 'Africa/Lagos']);
        Schema::create('general_settings', function (Blueprint $table) {
            $table->id(); $table->string('cur_text')->default('NGN'); $table->boolean('event')->default(true);
        });
        DB::table('general_settings')->insert(['cur_text' => 'NGN']);
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->decimal('balance', 28, 8)->default(1000); $table->decimal('ref_balance', 28, 8)->default(0);
            $table->integer('status')->default(1); $table->string('trx_password');
            $table->string('firstname')->default('Ada'); $table->string('lastname')->default('Example');
            $table->string('email')->default('ada@example.com'); $table->string('mobile')->default('08011111111');
            $table->timestamps();
        });
        foreach (['cities', 'locations', 'event_types'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id(); $table->string('name'); $table->integer('status')->default(1);
            });
        }
        DB::table('cities')->insert(['id' => 1, 'name' => 'Lagos']);
        DB::table('locations')->insert(['id' => 1, 'name' => 'Eko Convention Centre']);
        DB::table('event_types')->insert([['id' => 1, 'name' => 'Music'], ['id' => 2, 'name' => 'Tech']]);
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            foreach (['title', 'description', 'image', 'start_date', 'end_date', 'start_time', 'end_time', 'timezone', 'video_link'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('status')->default(1); $table->integer('featured')->default(0);
            $table->unsignedBigInteger('event_type')->default(1); $table->unsignedBigInteger('city_id')->default(1);
            $table->unsignedBigInteger('location_id')->default(1); $table->text('tickets')->nullable(); $table->timestamps();
        });
        Schema::create('tickets', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('event_id');
            foreach (['name', 'email', 'phone', 'trx_id', 'ticket_id', 'code'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('status')->default(1); $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('product_id'); $table->integer('quantity');
            foreach (['type', 'status', 'product_name', 'trx', 'source', 'transaction_id'] as $column) {
                $table->string($column);
            }
            foreach (['price', 'payment', 'balance_before', 'balance_after'] as $column) {
                $table->decimal($column, 28, 8);
            }
            $table->timestamps();
        });
        Schema::create('transactions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id');
            foreach (['amount', 'charge', 'balance_before', 'balance_after', 'post_balance'] as $column) {
                $table->decimal($column, 28, 8)->nullable();
            }
            foreach (['trx_type', 'trx', 'remark', 'details'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        (require __DIR__ . '/../../database/migrations/2026_12_23_000002_add_mobile_event_bookings.php')->up();
        $user = new User(); $user->trx_password = Hash::make('1234'); $user->created_at = now()->subDays(100); $user->save();
        $this->actingAs($user->fresh());
        $this->event();
    }

    private function event(array $attributes = []): Event
    {
        $event = new Event();
        foreach (array_merge(['title' => 'Afrobeat Nights Live', 'description' => 'Live music in Lagos',
            'start_date' => now()->addDays(3)->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'start_time' => '19:00', 'end_time' => '23:00', 'timezone' => "'Africa/Lagos'",
            'image' => 'concert.jpg', 'status' => 1, 'event_type' => 1, 'city_id' => 1, 'location_id' => 1,
            'tickets' => ['regular' => ['trx' => 'REG', 'name' => 'Regular', 'price' => '60.00', 'available' => 5, 'limit' => 3]],
            'lineup' => [['name' => 'Test Artist', 'image_url' => 'https://example.com/artist.jpg']]], $attributes) as $key => $value) {
            $event->{$key} = $value;
        }
        $event->save();
        return $event->fresh();
    }

    private function payload(array $override = []): array
    {
        return array_merge(['pin' => '1234', 'request_id' => 'event-request-1', 'expected_total' => 120,
            'items' => [['ticket_id' => 'REG', 'quantity' => 2]]], $override);
    }

    public function test_discovery_filters_and_details_match_mobile_contract(): void
    {
        $this->event(['title' => 'Unpublished', 'status' => 0]);
        $this->event(['title' => 'Past concert', 'end_date' => now()->subDays(3)->toDateString()]);
        $this->event(['title' => 'Tech Conference', 'event_type' => 2]);
        $this->getJson('/api/user/events?category_id=1&search=Eko')->assertOk()
            ->assertJsonCount(1, 'data.events.data')->assertJsonPath('data.events.data.0.price_from', 60);
        $this->getJson('/api/user/events/1')->assertOk()
            ->assertJsonPath('data.event.lineup.0.name', 'Test Artist')
            ->assertJsonPath('data.event.ticket_types.0.remaining', 5)
            ->assertJsonPath('data.event.timezone', 'Africa/Lagos');
        $this->getJson('/api/user/events/2')->assertNotFound();
        $this->getJson('/api/user/events/categories')->assertOk()->assertJsonCount(2, 'data.categories');
    }

    public function test_saved_events_are_idempotent_and_user_scoped(): void
    {
        $this->postJson('/api/user/events/1/save')->assertOk();
        $this->postJson('/api/user/events/1/save')->assertOk();
        $this->assertSame(1, DB::table('event_saves')->count());
        $this->getJson('/api/user/events/saved')->assertJsonCount(1, 'data.events.data');
        $this->getJson('/api/user/events/1')->assertJsonPath('data.event.is_saved', true);
        DB::table('event_saves')->update(['user_id' => 999]);
        $this->getJson('/api/user/events/saved')->assertJsonCount(0, 'data.events.data');
        $this->deleteJson('/api/user/events/1/save')->assertOk();
        $this->assertSame(1, DB::table('event_saves')->count());
    }

    public function test_purchase_issues_tickets_and_retry_never_charges_twice(): void
    {
        $this->postJson('/api/user/events/1/quote', $this->payload())->assertOk()->assertJsonPath('data.quote.total', 120);
        $response = $this->postJson('/api/user/events/1/book', $this->payload());
        $response->assertOk()->assertJsonCount(2, 'data.booking.tickets')->assertJsonPath('data.wallet_balance', 880);
        $reference = $response->json('data.booking.reference');
        $this->postJson('/api/user/events/1/book', $this->payload())->assertOk();
        $this->assertSame(1, EventBooking::count()); $this->assertSame(2, Ticket::count());
        $this->assertSame(1, DB::table('orders')->count()); $this->assertSame(1, DB::table('transactions')->count());
        $this->assertSame(880.0, (float) User::first()->balance);
        $this->assertSame(2, Ticket::distinct()->count('code'));
        $this->getJson('/api/user/events/1')->assertJsonPath('data.event.ticket_types.0.remaining', 3);
        $this->getJson('/api/user/events/bookings/' . $reference . '/tickets')->assertOk()->assertJsonCount(2, 'data.booking.tickets');
        $this->postJson('/api/user/events/1/book', $this->payload([
            'items' => [['ticket_id' => 'REG', 'quantity' => 1]], 'expected_total' => 60,
        ]))->assertStatus(409);
    }

    public function test_wrong_pin_stale_price_and_duplicate_ticket_types_are_rejected(): void
    {
        $this->postJson('/api/user/events/1/book', $this->payload(['pin' => '9999']))->assertStatus(422);
        $this->postJson('/api/user/events/1/book', $this->payload(['expected_total' => 1]))->assertStatus(422);
        $this->postJson('/api/user/events/1/book', $this->payload(['items' => [
            ['ticket_id' => 'REG', 'quantity' => 1], ['ticket_id' => 'REG', 'quantity' => 1],
        ]]))->assertStatus(422);
        $this->assertSame(1000.0, (float) User::first()->balance); $this->assertSame(0, Ticket::count());
    }

    public function test_expired_sold_out_over_limit_and_insufficient_balance_cannot_charge(): void
    {
        $this->postJson('/api/user/events/1/book', $this->payload(['items' => [['ticket_id' => 'REG', 'quantity' => 4]]]))->assertStatus(422);
        DB::table('tickets')->insert(['event_id' => 1, 'ticket_id' => 'REG', 'trx_id' => 'old', 'code' => 'old']);
        $event = Event::find(1);
        $event->tickets = ['regular' => ['trx' => 'REG', 'name' => 'Regular', 'price' => 60, 'available' => 1, 'limit' => 3]];
        $event->save();
        $this->postJson('/api/user/events/1/book', $this->payload())->assertStatus(422);
        $event->tickets = ['regular' => ['trx' => 'REG', 'name' => 'Regular', 'price' => 60, 'available' => 5, 'limit' => 3]];
        $event->end_date = now()->subDay()->toDateString(); $event->save();
        $this->postJson('/api/user/events/1/book', $this->payload())->assertStatus(422);
        $event->end_date = now()->addDay()->toDateString(); $event->save();
        User::query()->update(['balance' => 1]);
        $this->postJson('/api/user/events/1/book', $this->payload())->assertStatus(422);
        $this->assertSame(0, EventBooking::count()); $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_ticket_failure_rolls_back_balance_booking_order_and_issuance(): void
    {
        Ticket::creating(function () { throw new \RuntimeException('Ticket persistence failed'); });
        try {
            $this->postJson('/api/user/events/1/book', $this->payload())->assertStatus(422);
            $this->assertSame(1000.0, (float) User::first()->balance);
            $this->assertSame(0, EventBooking::count()); $this->assertSame(0, Ticket::count());
            $this->assertSame(0, DB::table('orders')->count()); $this->assertSame(0, DB::table('transactions')->count());
        } finally {
            Ticket::flushEventListeners();
        }
    }

    public function test_booking_ownership_uses_user_id_and_free_tickets_are_supported(): void
    {
        $event = Event::find(1);
        $event->tickets = ['free' => ['trx' => 'FREE', 'name' => 'Free Admission', 'price' => 0, 'available' => 5, 'limit' => 3]];
        $event->save();
        $this->postJson('/api/user/events/1/book', $this->payload([
            'items' => [['ticket_id' => 'FREE', 'quantity' => 1]], 'expected_total' => 0,
        ]))->assertOk()->assertJsonPath('data.wallet_balance', 1000);
        $reference = EventBooking::first()->reference;
        User::query()->update(['email' => 'changed@example.com']);
        $this->getJson('/api/user/events/bookings/' . $reference . '/tickets')->assertOk();
        $other = new User(); $other->trx_password = Hash::make('1234'); $other->save(); $this->actingAs($other);
        $this->getJson('/api/user/events/bookings/' . $reference . '/tickets')->assertNotFound();
        $this->getJson('/api/user/events/bookings')->assertOk()->assertJsonCount(0, 'data.bookings.data');
    }

    public function test_admin_lineup_fields_render_and_checkout_keeps_required_middleware(): void
    {
        $html = view('admin.event.mobile_metadata', ['event' => Event::find(1)])->render();
        $this->assertStringContainsString('Test Artist', $html);
        $this->assertStringContainsString('lineup[0][image_url]', $html);
        $this->assertStringContainsString('name="subtitle"', $html);
        $routes = app('router')->getRoutes();
        $route = $routes->getByName('api.user.events.buy');
        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
        $this->assertContains('latest.api.token', $route->gatherMiddleware());
        $this->assertContains('checkStatusApi', $route->gatherMiddleware());
        $this->assertContains('mobile.feature:event', $route->gatherMiddleware());
        $this->assertContains('kyc.status', $route->gatherMiddleware());
    }
}
