# Mobile virtual-card API

All endpoints use the existing `/api/user` prefix, Sanctum authentication, latest-token check, and JSON responses. Non-GET request and response payloads use the existing API encryption layer. Card IDs in URLs are Webitech's local numeric IDs, not provider IDs.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/user/virtual-cards/configuration` | Feature/provider availability, fees, exchange rate, requirements, and capabilities |
| GET | `/api/user/virtual-cards` | Balance summary and paginated cards; accepts `search`, `status`, and `per_page` |
| POST | `/api/user/virtual-cards` | Create a card |
| GET | `/api/user/virtual-cards/funding-quote?amount=20&currency=USD` | Calculate card amount, fees, exchange rate, and wallet debit |
| GET | `/api/user/virtual-cards/activity` | Paginated local wallet activity related to virtual cards |
| GET | `/api/user/virtual-cards/{id}` | Safe card details with masked PAN |
| POST | `/api/user/virtual-cards/{id}/secure-details` | PIN-protected PAN, CVV, PIN, and current provider balance |
| POST | `/api/user/virtual-cards/{id}/fund` | Fund from the main wallet |
| PATCH | `/api/user/virtual-cards/{id}/freeze` | Freeze or unfreeze a card |
| DELETE | `/api/user/virtual-cards/{id}` | Permanently terminate a BlochQ card |

## Request bodies

Create:

```json
{
  "brand": "visa",
  "currency": "USD",
  "name_on_card": "Ada Example",
  "bvn": "12345678901",
  "pin": "1234"
}
```

Secure details:

```json
{"pin": "1234"}
```

Fund:

```json
{"amount": 20, "pin": "1234"}
```

Freeze/unfreeze:

```json
{"frozen": true, "pin": "1234"}
```

Terminate:

```json
{"reason": "lost", "pin": "1234"}
```

BlochQ termination currently uses its existing permanent block operation and accepts `lost` as the reason.

## Security and UI behavior

- Normal list/detail responses only expose a masked PAN and last four digits.
- Secure card data is fetched live, requires the transaction PIN, and returns `Cache-Control: no-store`.
- Creation and funding debit the wallet atomically. Provider failure triggers a matching wallet refund ledger entry.
- Creation and funding perform a provider configuration/DNS preflight before debiting the wallet. Provider outages return HTTP `503` with `error_code: CARD_PROVIDER_UNAVAILABLE`.
- The configuration response tells the app which controls to render. Spending limits, online-payment toggles, and contactless toggles are currently `false` because neither integrated provider exposes those controls in this codebase.
- Card activity is the local wallet ledger for creation, funding, refunds, and withdrawals. Provider-side merchant purchase history is marked unsupported until a documented provider endpoint is available.
- The cardholder name must match the user's verified first and last name.
- Only USD card creation is currently supported. The user's wallet is charged in the configured site currency using `virtualcard_usd_rate`.
