# Mobile education PIN API

Base URL: `https://YOUR-DOMAIN/api/user`. Requires the existing Sanctum bearer token, latest-token and account-status checks. POST bodies use the existing encrypted API transport; the JSON below is the decrypted business payload.

## Endpoints

| Method | Path | Payload / purpose |
|---|---|---|
| GET | `/exam-pins/providers` | WAEC result checker, WAEC registration, JAMB |
| POST | `/exam-pins/plans` | `{"service_id":"waec"}`; live provider prices, fee and total |
| POST | `/exam-pins/verify` | JAMB: `{"service_id":"jamb","profile_code":"0123456789","variation_code":"utme-no-mock"}` |
| POST | `/exam-pins/buy` | Buy one PIN using the payload below |
| GET | `/exam-pins/history` | Optional `page`, `per_page` (1–50), `status` (`pending`, `delivered`, `failed`) |
| GET | `/exam-pins/purchases/{reference}` | Purchase status and receipt; excludes exam PINs |
| POST | `/exam-pins/purchases/{reference}/pins` | `{"pin":"1234"}`; retrieve purchased exam PINs |
| POST | `/exam-pins/purchases/{reference}/requery` | `{}`; refresh status from provider; does not expose exam PINs |

Buy payload:

```json
{
  "request_id": "mobile-unique-purchase-001",
  "service_id": "waec",
  "variation_code": "waecdirect",
  "phone": "08011111111",
  "wallet": "main",
  "pin": "1234"
}
```

For JAMB, also send `profile_code` (10 digits). Verification runs again on the server before purchase. WAEC does not require candidate verification. Always obtain variation codes and amounts from the plans endpoint. Supported services: `waec`, `waec-registration`, `jamb`. Wallet defaults to `main`; `ref` is also supported. Only quantity 1 is currently supported.

`request_id` is required and is generated once by the mobile app per intended purchase. Keep it on retry. A repeated request with the same user, request ID and purchase fields returns the saved result without another payment. Changing the purchase fields while reusing the ID returns 409. The backend generates its own VTpass reference in Lagos date/time format.

## Response and pending purchases

```json
{
  "code": 200,
  "status": "ok",
  "data": {
    "purchase": {
      "reference": "202612231245a1b2c3d4e5f6a7b8c9d0",
      "request_id": "mobile-unique-purchase-001",
      "service_id": "waec",
      "variation_code": "waecdirect",
      "product_name": "WASSCE",
      "phone": "08011111111",
      "amount": 1000,
      "fee": 0,
      "total": 1000,
      "currency": "NGN",
      "wallet": "main",
      "status": "delivered",
      "created_at": "2026-12-23T11:45:00+00:00"
    },
    "credentials": {
      "cards": [{"serial": "WRN123456789", "pin": "098765432112"}],
      "purchased_code": "Serial No:WRN123456789, pin: 098765432112"
    }
  }
}
```

PIN response formats differ by service: display the `cards` array when present; otherwise display `purchased_code` (including JAMB). Values are illustrative, not current prices.

- 200: delivered. Purchase and PIN-retrieval responses include credentials.
- 202: pending; `credentials` is null. Requery with the returned reference. Never generate a new purchase ID to resolve a timeout.
- 422: validation failure, wrong transaction PIN, insufficient balance, or confirmed failed purchase. Failed purchases are refunded once to the original wallet.
- 409: purchase ID reused with different fields.
- 503: plans/provider configuration unavailable before purchase. No wallet charge.
- 404: missing purchase or a purchase belonging to another user.

The server prices purchases from VTpass. Legacy `plan: "code|price"` is accepted for its code only; supplied prices are ignored. Aliases `decoder`/`provider`/`exam_type`, `number`, `profilecode`/`candidate_id`, and `type` (verification variation) are accepted. Prefer the canonical fields above.

Existing education routes also use this implementation: `GET /education/buy/education`, `POST /education/education_operator_id`, `POST /education/education_verify`, `POST /education/buy/education`, `GET /education/history`. Their JSON now follows this documented contract; `request_id` is required for purchase.

History contains purchases made through this new mobile flow, not old browser orders. Exam credentials are encrypted at rest, excluded from list/receipt responses, and returned with no-store headers. Do not log PINs in Flutter.

## Deployment

Run `php artisan migrate` and `php artisan config:cache`. Keep the existing `APP_KEY` stable; it encrypts stored PINs. Set `general_settings.education_provider` to `VTPASS`. Configure `VTPASSUSERNAME`, `VTPASSPASSWORD` and `MODE` (`TEST` uses sandbox). Optional `EDUCATIONCHARGE` defaults to 0 for WAEC. JAMB uses its approved provider price without an added service fee.

The existing KYC middleware requires completed KYC and a previous funding/deposit transaction for purchases. Keep the existing wallet account-age policy in mind during sandbox testing. No live provider purchase is made by the automated tests.

Provider references: [WAEC API](https://vtpass.com/documentation/waec-result-checker-api/), [JAMB API](https://vtpass.com/documentation/jamb-pin-vending-api/), [response codes](https://vtpass.com/documentation/response-codes/), [request ID format](https://vtpass.com/documentation/how-to-generate-request-id/).
