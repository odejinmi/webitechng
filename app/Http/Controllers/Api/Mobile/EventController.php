<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\EventType;
use App\Models\Ticket;
use App\Services\EventBookingService;
use App\Services\TransactionPinService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    public function __construct(private EventBookingService $booking)
    {
    }

    public function categories()
    {
        return $this->ok(['categories' => EventType::where('status', 1)->orderBy('name')->get(['id', 'name'])]);
    }

    public function index(Request $request)
    {
        return $this->listing($request, false);
    }

    public function saved(Request $request)
    {
        return $this->listing($request, true);
    }

    private function listing(Request $request, bool $saved)
    {
        $input = $request->validate([
            'search' => 'nullable|string|max:100', 'category_id' => 'nullable|integer|min:1',
            'city_id' => 'nullable|integer|min:1', 'featured' => 'nullable|boolean',
            'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        $query = $this->eventQuery($request)->where('end_date', '>=', now()->toDateString());
        if ($saved) {
            $query->whereHas('savedBy', fn ($q) => $q->where('users.id', $request->user()->id));
        }
        if (!empty($input['search'])) {
            $search = '%' . trim($input['search']) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', $search)->orWhere('description', 'like', $search)
                    ->orWhere('lineup', 'like', $search)
                    ->orWhereHas('location', fn ($location) => $location->where('name', 'like', $search));
            });
        }
        foreach (['category_id' => 'event_type', 'city_id' => 'city_id', 'featured' => 'featured'] as $inputKey => $column) {
            if (isset($input[$inputKey])) {
                $query->where($column, $input[$inputKey]);
            }
        }
        if (!empty($input['date_from'])) {
            $query->whereDate('start_date', '>=', $input['date_from']);
        }
        if (!empty($input['date_to'])) {
            $query->whereDate('start_date', '<=', $input['date_to']);
        }
        $events = $query->orderBy('start_date')->orderBy('start_time')->orderBy('id')
            ->paginate($input['per_page'] ?? 20)->withQueryString();
        $events->getCollection()->transform(fn ($event) => $this->eventResource($event));
        return $this->ok(['events' => $events]);
    }

    public function show(Request $request, int $event)
    {
        $model = $this->eventQuery($request)->findOrFail($event);
        return $this->ok(['event' => $this->eventResource($model, true)]);
    }

    public function save(Request $request, int $event)
    {
        Event::where('status', 1)->findOrFail($event);
        DB::table('event_saves')->insertOrIgnore(['user_id' => $request->user()->id, 'event_id' => $event,
            'created_at' => now(), 'updated_at' => now()]);
        return $this->ok(['is_saved' => true]);
    }

    public function unsave(Request $request, int $event)
    {
        DB::table('event_saves')->where('user_id', $request->user()->id)->where('event_id', $event)->delete();
        return $this->ok(['is_saved' => false]);
    }

    public function quote(Request $request, int $event)
    {
        $items = $this->items($request);
        return $this->ok(['quote' => $this->booking->quote(Event::findOrFail($event), $items)]);
    }

    public function buy(Request $request, int $event)
    {
        $input = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'request_id' => 'required|string|max:80|regex:/^[A-Za-z0-9_-]+$/',
            'expected_total' => 'required|numeric|min:0',
        ]);
        if (!app(TransactionPinService::class)->matches($request->user(), $input['pin'])) {
            throw ValidationException::withMessages(['pin' => ['The transaction PIN does not match.']]);
        }
        $items = $this->items($request);
        try {
            $booking = $this->booking->buy($request->user(), $event, $input['request_id'], $items, (float) $input['expected_total']);
        } catch (\RuntimeException $exception) {
            if (get_class($exception) !== \RuntimeException::class) {
                throw $exception;
            }
            throw ValidationException::withMessages(['wallet' => [$exception->getMessage()]]);
        }
        return $this->ok(['booking' => $this->bookingResource($booking, true),
            'wallet_balance' => (float) $request->user()->fresh()->balance]);
    }

    public function bookings(Request $request)
    {
        $input = $request->validate(['per_page' => 'nullable|integer|min:1|max:50']);
        $bookings = EventBooking::where('user_id', $request->user()->id)->with('event')
            ->latest('id')->paginate($input['per_page'] ?? 20)->withQueryString();
        $bookings->getCollection()->transform(fn ($booking) => $this->bookingResource($booking));
        return $this->ok(['bookings' => $bookings]);
    }

    public function tickets(Request $request, string $reference)
    {
        $booking = EventBooking::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        return $this->ok(['booking' => $this->bookingResource($booking, true)]);
    }

    private function items(Request $request): array
    {
        $input = $request->validate([
            'items' => 'required|array|min:1|max:20',
            'items.*.ticket_id' => 'required|string|max:100|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:50',
        ]);
        if (array_sum(array_column($input['items'], 'quantity')) > 100) {
            throw ValidationException::withMessages(['items' => ['A purchase may contain at most 100 tickets.']]);
        }
        return $input['items'];
    }

    private function eventQuery(Request $request)
    {
        return Event::where('status', 1)->with(['type', 'city', 'location'])
            ->withExists(['savedBy as is_saved' => fn ($query) => $query->where('users.id', $request->user()->id)]);
    }

    private function eventResource(Event $event, bool $details = false): array
    {
        $types = $this->booking->ticketTypes($event);
        $end = $this->booking->time($event, 'end');
        $resource = [
            'id' => $event->id, 'title' => $event->title, 'subtitle' => $event->subtitle,
            'image_url' => $event->image ? asset('assets/images/event/' . $event->image) : null,
            'category' => $event->type ? ['id' => $event->type->id, 'name' => $event->type->name] : null,
            'venue' => $event->location ? ['id' => $event->location->id, 'name' => $event->location->name] : null,
            'city' => $event->city ? ['id' => $event->city->id, 'name' => $event->city->name] : null,
            'starts_at' => $this->booking->time($event, 'start')->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'timezone' => $end->timezoneName, 'has_ended' => $end->isPast(),
            'price_from' => count($types) ? min(array_column($types, 'price')) : null,
            'currency' => (string) (gs()->cur_text ?: 'NGN'),
            'is_saved' => (bool) $event->is_saved, 'is_featured' => (bool) $event->featured,
            'can_buy' => !$end->isPast() && collect($types)->contains(fn ($type) => $type['remaining'] > 0 && $type['limit_per_purchase'] > 0),
        ];
        if ($details) {
            $resource['description'] = $event->description;
            $resource['lineup'] = $event->lineup ?? [];
            $resource['ticket_types'] = $types;
            $resource['video_url'] = $event->video_link;
        }
        return $resource;
    }

    private function bookingResource(EventBooking $booking, bool $includeTickets = false): array
    {
        $result = ['reference' => $booking->reference, 'request_id' => $booking->request_id,
            'event_id' => (int) $booking->event_id, 'event_title' => $booking->event?->title,
            'items' => $booking->items, 'quantity' => $booking->quantity,
            'total' => (float) $booking->total, 'currency' => $booking->currency,
            'status' => 'confirmed', 'created_at' => $booking->created_at->toIso8601String()];
        if ($includeTickets) {
            $result['tickets'] = Ticket::where('trx_id', $booking->reference)->where('event_id', $booking->event_id)
                ->get(['id', 'ticket_id', 'code', 'status', 'name'])->toArray();
        }
        return $result;
    }

    private function ok(array $data)
    {
        return response()->json(['code' => 200, 'status' => 'ok', 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }
}
