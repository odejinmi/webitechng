# Mobile events API

Base URL: `https://YOUR-DOMAIN/api/user`. All routes require a Sanctum bearer token, the latest active token, a verified active account, and the `event` feature enabled. POST/DELETE requests use the existing encrypted API transport. Bodies below are the decrypted business payloads.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/events` | Discover events |
| GET | `/events/categories` | Active category IDs and names (Music, Tech, Sports, etc. as configured by admin) |
| GET | `/events/saved` | Current user's saved events |
| GET | `/events/{id}` | Details, lineup, ticket types, prices and availability |
| POST | `/events/{id}/save` | Save event; body `{}` |
| DELETE | `/events/{id}/save` | Remove saved event; body `{}` |
| POST | `/events/{id}/quote` | Calculate price for selected ticket types and quantities |
| POST | `/events/{id}/book` | Confirm ticket purchase from the main wallet |
| GET | `/events/bookings` | Current user's mobile bookings |
| GET | `/events/bookings/{reference}/tickets` | Booking receipt and issued ticket codes |

Event IDs are numeric database IDs, not the encrypted IDs used by the website. Saved/bookings/category routes are defined before the numeric event route.

## Discover screen

`GET /events?search=afrobeat&category_id=1&city_id=1&featured=1&per_page=20&page=1`

All filters are optional. `search` matches event titles/descriptions, lineup and venue names. Additional date filters `date_from=2027-01-01&date_to=2027-01-31` apply to the event start date. `per_page` accepts 1–50. Default ordering is ascending start date/time. Discovery and saved results include active events whose end date is today or later; `has_ended` is the precise timezone-aware flag for events ending today. Only active events are publicly returned. Categories are managed in the existing admin event-type screen.

```json
{
  "code": 200,
  "status": "ok",
  "data": {
    "events": {
      "current_page": 1,
      "data": [
        {
          "id": 12,
          "title": "Afrobeat Nights Live",
          "subtitle": "An unforgettable night of music, culture and vibes.",
          "image_url": "https://YOUR-DOMAIN/assets/images/event/concert.jpg",
          "category": {"id": 1, "name": "Music"},
          "venue": {"id": 4, "name": "Eko Convention Centre"},
          "city": {"id": 1, "name": "Lagos"},
          "starts_at": "2027-01-30T19:00:00+01:00",
          "ends_at": "2027-01-30T23:00:00+01:00",
          "timezone": "Africa/Lagos",
          "has_ended": false,
          "price_from": 60,
          "currency": "NGN",
          "is_saved": false,
          "is_featured": true,
          "can_buy": true
        }
      ]
    }
  }
}
```

Currency comes from the configured site/wallet currency. The dollar symbol in the supplied mockup is illustrative; the API does not convert event prices to USD. `price_from` is the lowest configured ticket price; use `can_buy` and ticket availability when rendering checkout controls. Expired active events remain accessible by ID with `has_ended: true`, but cannot be purchased.

## Details screen

`GET /events/12` returns `data.event` with the same fields as a discovery item, plus:

```json
{
  "description": "The complete event description.",
  "lineup": [
    {"name": "Artist Name", "image_url": "https://example.com/artist.jpg"}
  ],
  "video_url": "https://example.com/video",
  "ticket_types": [
    {
      "id": "webREG123",
      "name": "Regular",
      "description": "Standard admission",
      "benefits": "General access",
      "price": 60,
      "remaining": 100,
      "limit_per_purchase": 3
    }
  ]
}
```

Lineup can be an empty array. Artist names and optional image links, plus subtitle, can be edited in Admin → Events → Create/Edit. Venue and city use existing records. Hide absent optional fields rather than inserting sample artists or venues.

## Quote and checkout

`POST /events/12/quote`:

```json
{"items":[{"ticket_id":"webREG123","quantity":2}]}
```

Returns `data.quote`:

```json
{
  "event_id": 12,
  "items": [{"ticket_id":"webREG123","name":"Regular","quantity":2,"unit_price":60,"subtotal":120}],
  "quantity": 2,
  "subtotal": 120,
  "fee": 0,
  "total": 120,
  "currency": "NGN"
}
```

Use `quote.total` for the bottom Buy Tickets button. Display per-unit prices from `quote.items`. Up to 20 distinct ticket types, 50 units per type and 100 tickets total may be requested, further restricted by each type's configured purchase limit and remaining stock.

`POST /events/12/book`:

```json
{
  "request_id": "mobile-booking-unique-001",
  "pin": "1234",
  "expected_total": 120,
  "items": [{"ticket_id":"webREG123","quantity":2}]
}
```

`request_id` is required and generated once per intended checkout. Keep the same ID and payload when retrying. The API returns the existing booking without charging again. Reusing an ID for a different event, selection or total returns 409. `expected_total` must match the server's current ticket prices; if prices change, refresh the quote and ask the user to confirm again.

Checkout requires completed KYC, previous wallet funding under the existing KYC middleware, and the correct 4–6 digit transaction PIN. Existing wallet account-age rules still apply. Only the main wallet is supported. Free ticket types are supported.

Successful checkout returns `data.booking` and `data.wallet_balance`:

```json
{
  "reference": "EVT0123456789abcdef0123456789abcdef",
  "request_id": "mobile-booking-unique-001",
  "event_id": 12,
  "event_title": "Afrobeat Nights Live",
  "items": [{"ticket_id":"webREG123","name":"Regular","quantity":2,"unit_price":60,"subtotal":120}],
  "quantity": 2,
  "total": 120,
  "currency": "NGN",
  "status": "confirmed",
  "created_at": "2027-01-20T12:00:00+00:00",
  "tickets": [
    {"id":101,"ticket_id":"webREG123","code":"unique-admission-code-1","status":1,"name":"Ada Example"},
    {"id":102,"ticket_id":"webREG123","code":"unique-admission-code-2","status":1,"name":"Ada Example"}
  ]
}
```

One unique ticket code is issued per admission. The mobile app can render these codes as QR/barcodes; this API does not add a venue scanning/check-in endpoint. Ticket codes are private admission credentials and should not enter logs or analytics.

The wallet debit, booking, legacy order, transaction ledger and ticket issuance share one database transaction. Event-row locking serializes mobile purchases when checking stock. Existing tickets, including tickets sold by the browser, count against stock. The legacy browser checkout does not use this new lock; simultaneous browser/mobile checkout requires migrating that browser path to this service before claiming a shared inventory guarantee.

## Saved events and tickets

Save/unsave return `data.is_saved`. Repeating either operation is safe. `GET /events/saved` accepts the same filters as discovery and only returns the current user's saved events.

`GET /events/bookings?per_page=20&page=1` returns paginated `data.bookings`. Booking-list items do not contain ticket codes. Fetch `/events/bookings/{reference}/tickets` to retrieve the receipt and tickets. Ownership is verified through the immutable user ID rather than email. History currently includes purchases from this mobile booking flow; old browser orders remain in the website's existing history.

## Status codes and deployment

- 200: successful request or repeated checkout returning the saved booking.
- 401/403: authentication, verification, feature disabled or KYC restriction.
- 404: missing/inactive event or a booking not owned by the caller.
- 409: request ID reused with different purchase fields.
- 422: invalid PIN/selection, event ended, sold out, purchase limit exceeded, insufficient balance or changed price.

Run `php artisan migrate`, then rebuild configuration/routes as appropriate for the deployment. Ensure `general_settings.event = 1`, active event categories and active future events exist with valid ticket prices, quantities and purchase limits. No third-party provider credentials are needed for these locally managed events.

Automated verification uses an isolated SQLite database and does not modify live events or buy live tickets.
