<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class EventBookingService
{
    public function __construct(private WalletLedgerService $wallet)
    {
    }

    public function time(Event $event, string $boundary): Carbon
    {
        $timezone = trim((string) $event->timezone, "'\" ");
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = config('app.timezone', 'Africa/Lagos');
        }
        $date = Carbon::parse($event->{$boundary . '_date'})->format('Y-m-d');
        $time = $event->{$boundary . '_time'} ?: ($boundary === 'end' ? '23:59:59' : '00:00:00');
        return Carbon::parse($date . ' ' . $time, $timezone);
    }

    public function ticketTypes(Event $event): array
    {
        $sold = Ticket::where('event_id', $event->id)->select('ticket_id')
            ->selectRaw('COUNT(*) as sold')->groupBy('ticket_id')->pluck('sold', 'ticket_id');
        $types = [];
        foreach (($event->tickets ?? []) as $type) {
            if (!isset($type->trx) || !is_numeric($type->price ?? null) || (float) $type->price < 0) {
                continue;
            }
            $types[] = [
                'id' => (string) $type->trx, 'name' => (string) ($type->name ?? ''),
                'description' => (string) ($type->description ?? ''), 'benefits' => $type->benefits ?? null,
                'price' => round((float) $type->price, 2),
                'remaining' => max(0, (int) ($type->available ?? 0) - (int) ($sold[$type->trx] ?? 0)),
                'limit_per_purchase' => max(0, (int) ($type->limit ?? 0)),
            ];
        }
        return $types;
    }

    public function quote(Event $event, array $items): array
    {
        if ((int) $event->status !== 1 || $this->time($event, 'end')->isPast()) {
            throw ValidationException::withMessages(['event' => ['This event is unavailable or has ended.']]);
        }
        $types = collect($this->ticketTypes($event))->keyBy('id');
        $lines = [];
        $totalCents = 0;
        foreach ($items as $item) {
            $type = $types->get($item['ticket_id']);
            $quantity = (int) $item['quantity'];
            if (!$type || $quantity < 1 || $quantity > min($type['remaining'], $type['limit_per_purchase'])) {
                throw ValidationException::withMessages(['items' => ['The selected ticket is unavailable, sold out, or exceeds its purchase limit.']]);
            }
            $subtotalCents = (int) round($type['price'] * 100) * $quantity;
            $totalCents += $subtotalCents;
            $lines[] = ['ticket_id' => $type['id'], 'name' => $type['name'], 'quantity' => $quantity,
                'unit_price' => $type['price'], 'subtotal' => $subtotalCents / 100];
        }
        return ['event_id' => $event->id, 'items' => $lines, 'quantity' => array_sum(array_column($lines, 'quantity')),
            'subtotal' => $totalCents / 100, 'fee' => 0, 'total' => $totalCents / 100,
            'currency' => (string) (gs()->cur_text ?: 'NGN')];
    }

    public function buy(User $user, int $eventId, string $requestId, array $items, float $expectedTotal): EventBooking
    {
        $existing = EventBooking::where('user_id', $user->id)->where('request_id', $requestId)->first();
        if ($existing) {
            return $this->replay($existing, $eventId, $items, $expectedTotal);
        }
        $event = Event::findOrFail($eventId);
        $quote = $this->quote($event, $items);
        $this->checkTotal($quote['total'], $expectedTotal);
        $booking = null;
        $writer = function ($lockedUser, $before, $after) use (&$booking, $eventId, $requestId, $items, $expectedTotal) {
            if (EventBooking::where('user_id', $lockedUser->id)->where('request_id', $requestId)->exists()) {
                // Roll back this tentative debit before returning the other request's booking.
                throw new \RuntimeException('Booking already processed.');
            }
            $event = Event::whereKey($eventId)->lockForUpdate()->firstOrFail();
            $quote = $this->quote($event, $items);
            $this->checkTotal($quote['total'], $expectedTotal);
            $reference = 'EVT' . bin2hex(random_bytes(16));
            $booking = EventBooking::create([
                'user_id' => $lockedUser->id, 'event_id' => $eventId, 'request_id' => $requestId,
                'reference' => $reference, 'items' => $quote['items'], 'quantity' => $quote['quantity'],
                'total' => $quote['total'], 'currency' => $quote['currency'],
            ]);
            foreach ($quote['items'] as $line) {
                for ($i = 0; $i < $line['quantity']; $i++) {
                    $ticket = new Ticket();
                    foreach (['name' => $lockedUser->fullname, 'email' => $lockedUser->email,
                        'phone' => $lockedUser->mobile, 'trx_id' => $reference, 'event_id' => $eventId,
                        'ticket_id' => $line['ticket_id'], 'code' => bin2hex(random_bytes(16)), 'status' => 1] as $key => $value) {
                        $ticket->{$key} = $value;
                    }
                    $ticket->save();
                }
            }
            $order = new Order();
            foreach (['user_id' => $lockedUser->id, 'type' => 'event', 'status' => 'success',
                'product_id' => $eventId, 'product_name' => $event->title, 'quantity' => $quote['quantity'],
                'price' => $quote['total'], 'payment' => $quote['total'], 'trx' => $reference, 'source' => 'main',
                'balance_before' => $before, 'balance_after' => $after, 'transaction_id' => $reference] as $key => $value) {
                $order->{$key} = $value;
            }
            $order->save();
            $transaction = new Transaction();
            foreach (['user_id' => $lockedUser->id, 'amount' => $quote['total'], 'charge' => 0,
                'balance_before' => $before, 'balance_after' => $after, 'post_balance' => $after,
                'trx_type' => '-', 'trx' => $reference, 'remark' => 'event',
                'details' => 'Purchased event tickets: ' . $event->title] as $key => $value) {
                $transaction->{$key} = $value;
            }
            $transaction->save();
        };
        try {
            if ($quote['total'] > 0) {
                $this->wallet->debit($user->id, 'main', $quote['total'], $writer);
            } else {
                DB::transaction(function () use ($user, $writer) {
                    $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                    $writer($locked, (float) $locked->balance, (float) $locked->balance);
                });
            }
        } catch (Throwable $exception) {
            $existing = EventBooking::where('user_id', $user->id)->where('request_id', $requestId)->first();
            if ($existing) {
                return $this->replay($existing, $eventId, $items, $expectedTotal);
            }
            throw $exception;
        }
        return $booking;
    }

    private function checkTotal(float $total, float $expected): void
    {
        if ((int) round($total * 100) !== (int) round($expected * 100)) {
            throw ValidationException::withMessages(['expected_total' => ['Ticket prices changed. Refresh the quote and confirm the new total.']]);
        }
    }

    private function replay(EventBooking $booking, int $eventId, array $items, float $total): EventBooking
    {
        $sort = function (array $lines) {
            $result = [];
            foreach ($lines as $line) {
                $result[(string) $line['ticket_id']] = (int) $line['quantity'];
            }
            ksort($result);
            return $result;
        };
        abort_if((int) $booking->event_id !== $eventId, 409, 'Request ID already used.');
        abort_if($sort($booking->items) !== $sort($items)
            || (int) round($booking->total * 100) !== (int) round($total * 100), 409, 'Request ID already used for another purchase.');
        return $booking;
    }
}
