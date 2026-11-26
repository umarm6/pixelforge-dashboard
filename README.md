# Pixelforge Studio

A Laravel 13 + Vue 3 + Inertia + Tailwind + Postgres app where signed-in users generate images through
the (simulated) Pixelforge API and pay **exactly** Pixelforge's cost + 25%.

## Setup

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
createdb pixelforge && createdb pixelforge_test     # Postgres is required (tests use it too)
php artisan migrate
php artisan storage:link
npm run build

# In .env: PIXELFORGE_API_KEY, PIXELFORGE_WEBHOOK_SECRET (whsec_...), ADMIN_EMAILS=you@example.com
php artisan serve
php artisan queue:work          # submits generations, processes webhooks, stores images
php artisan schedule:work       # runs pixelforge:reconcile every minute (polling fallback)
```

Webhooks need a public URL: run a tunnel (`ngrok http 8000`, `expose share`, `cloudflared`) and set
`https://<tunnel>/webhooks/pixelforge` as the webhook URL of your **local** Pixelforge API key.
Use a different API key (with its own webhook URL and secret) for the deployed app.

Tests: `./vendor/bin/pest` (152 tests, they never touch the real API: `Http::preventStrayRequests()`).

Useful commands:

| Command | What it does |
|---|---|
| `php artisan pixelforge:reconcile` | Polls generations we haven't heard about for 60s, re-sends lost submissions, retries image downloads |
| `php artisan pixelforge:verify-usage --start=YYYY-MM-DD --end=YYYY-MM-DD` | Compares our provider cost per UTC day with `GET /v1/usage`; exits 1 on any mismatch |

## Deploying (Laravel Cloud)

1. Push to GitHub, create a Laravel Cloud app from the repo, attach a **Postgres** database and an **object storage bucket**.
2. Environment: `PIXELFORGE_API_KEY`, `PIXELFORGE_WEBHOOK_SECRET` (a *separate* key from local), `ADMIN_EMAILS`,
   `GENERATION_IMAGES_DISK=<the bucket disk name>`, `QUEUE_CONNECTION=database`.
3. Deploy command: `php artisan migrate --force`. Enable a **queue worker** and the **scheduler**.
4. In the Pixelforge dashboard set the key's webhook URL to `https://<app>/webhooks/pixelforge` and click "Send test event" (ping => 204).

## Architecture

```
Generate form ──POST /generations──► CreateGeneration (row "queued" + hold max charge, one DB transaction)
                                          │ dispatch
                                          ▼
                             SubmitGenerationToPixelforge job ──POST /v1/generations (Idempotency-Key = our uuid)
                                          │                                  │
                                          ▼                                  ▼ webhooks (any order, duplicated)
                                 ApplyGenerationUpdate  ◄── ProcessWebhookEvent ◄── /webhooks/pixelforge (verify, dedupe)
                                          ▲
                             pixelforge:reconcile (polls GET /v1/generations/{id} when webhooks go quiet)
```

| Piece | File |
|---|---|
| Money type + the only rounding rule | `app/Support/Money.php` |
| Estimate + exact cost math (pure) | `app/Services/Pixelforge/CostCalculator.php` |
| `/v1/pricing` (cached, last-known-good fallback) | `app/Services/Pixelforge/PricingService.php`, `PricingCatalog.php` |
| HTTP client | `app/Services/Pixelforge/PixelforgeClient.php` |
| **Single state machine** (webhook, poll and submit all use it) | `app/Actions/Generations/ApplyGenerationUpdate.php` |
| Create + hold credits | `app/Actions/Generations/CreateGeneration.php` |
| Submit + retry policy | `app/Jobs/SubmitGenerationToPixelforge.php` |
| Webhook endpoint / signature | `app/Http/Controllers/Webhooks/PixelforgeWebhookController.php`, `app/Services/Pixelforge/WebhookSignature.php` |
| Reports / usage check | `app/Reports/SpendReport.php`, `app/Console/Commands/VerifyUsage.php` |

## Money

- **Unit: integer nanodollars** (`BIGINT`, 1 nano = $0.000000001). No floats anywhere: rate strings like `"12.50"`
  are parsed digit by digit (`Money::parseDecimal`), never through `(float)`.
- Rates are dollars per 1M tokens, so one token costs `rate × 1000` nanodollars, always a whole number. **Provider cost is
  therefore exact and never rounded**, and it is directly comparable with `/v1/usage`'s 9-decimal `cost_usd`.
  A rate with more than 3 decimals would throw instead of being rounded.
- `provider_cost = Σ tokens × rate`, using the **rates stored on the generation** (fixed at creation), never the current price list.
- `charge = provider_cost × 125 / 100`, **rounded half up to the nanodollar, once per generation** (`Money::applyMarkup`).
  Because ×1.25 = ×5/4, the only possible fractions are .25/.5/.75 nano: at most $0.0000000005 per generation.
- Failed generations: `charge = provider_cost = 0`, enforced by a DB check constraint.
- Display: amounts are shown exactly (`$0.3818875`), trailing zeros trimmed, never rounded for display.

**Estimate shown before submitting** (worked example from the docs is a unit test: max provider cost `0.373875000`):

| Token type | Expected | Maximum |
|---|---|---|
| Prompt text | `ceil(chars / 4)` (Unicode characters) | `ceil(estimate × 1.15)` |
| Reference images | 765 each (exact) | same |
| Output | from `/v1/pricing` by quality and size (exact) | same |
| Reasoning | midpoint of min..max for the quality | max |

Users see "~expected" and "at most max", both including markup, labelled as an estimate.

**Credits** (append-only `credit_ledger_entries`, balance = `SUM(amount_nano)`):
`purchase +X` → on submit `hold −max` → on success `release +max` and `settle −actual`; on failure only `release +max`.
Generation is blocked if the balance is below the **maximum** charge, so a balance can't go negative from normal use.
All balance writes lock the user row (`SELECT … FOR UPDATE`) so two tabs can't spend the same credits.

## Webhooks and idempotency (defence in depth)

1. **Signature**: HMAC-SHA256 of `"<t>.<raw body>"` with the key's `whsec_` secret, `hash_equals`, timestamp within
   300s (replays rejected), any `v1=` may match. Route registered outside the `web` group (no CSRF/session).
2. **Dedupe by event id**: `INSERT … ON CONFLICT DO NOTHING` on a unique `event_id`. The insert and the job dispatch happen in
   one transaction (the database queue lives in the same Postgres), so an event is never lost or queued twice.
   Duplicates still get a 2xx so Pixelforge stops retrying.
3. **Monotonic state machine**: under a row lock, status only moves forward `queued → processing → succeeded|failed`.
   Out-of-order (`processing` after `succeeded`) and repeated final events are no-ops. Final is final.
4. **DB constraints**: costs can only exist on final rows; failed ⇒ 0; charge ≥ provider cost ≥ 0;
   ledger `UNIQUE (generation_id, type)` ⇒ a generation can be settled at most once, even if every check above had a bug.
5. **Webhook before the POST response**: the local row is created *before* calling Pixelforge and its uuid is sent as
   `metadata.generation_id`, so the webhook finds it even before we know `gen_…`; the late POST response is then a no-op.
6. **Submission retries** reuse the same `Idempotency-Key` (our uuid) and identical body, so a timeout + retry can never create two
   generations.

## Ambiguities and my decisions

| Question | Decision |
|---|---|
| Fractions of a nanodollar after markup | Round half up, once per generation total (not per token type). |
| What "estimate" means | Show expected (text estimate, reasoning midpoint) **and** the hard maximum; hold the maximum. |
| Text tokens "within 15%" | Max = `ceil(estimate × 1.15)`; matches the docs worked example. |
| Which day a cost belongs to | Pixelforge's `completed_at` (UTC), as `/v1/usage` does; never our receipt time. |
| Rates change between estimate and run | Charge actual cost at the generation's own rates; log a warning if it exceeds the held max. |
| 429 concurrency (max 3 in flight) | Not a failure: job waits `Retry-After` (5s) and retries, without using up an attempt, for up to 30 min. |
| 503 / network errors | Exponential backoff 2,4,8…60s (≥ Retry-After), max 8 attempts, then failed + free. |
| 400 content policy, 429 daily limit, 422/401/409 | Definitive: failed, free, plain-language message; 401/409/422 are also reported as bugs. |
| Webhooks lost | `pixelforge:reconcile` every minute polls anything silent for 60s (≤20 per run, respecting 60 req/min). |
| Image URLs expire after 24h | Copied to our own disk on success; history shows "Image link expired" if that failed. |
| Ping events | Verified and answered 204, not stored. |
| Who is an operator | `ADMIN_EMAILS` env list (no admin UI needed for a take-home). |

## What I'd improve next

- **Give-up vs late acceptance**: if every submit attempt timed out we mark the generation failed after 30 min. If Pixelforge had in
  fact accepted it, its later `succeeded` webhook is ignored (final is final) and that provider cost would be missing from our
  books. `verify-usage` would flag the day; a fix would be a reconciler that lists recent Pixelforge generations and matches by `metadata.generation_id`.
- A Redis-backed local concurrency limiter (3 in flight) instead of letting the API's 429 do the queuing.
- Run `pixelforge:verify-usage` nightly with alerting; show its result on the admin page.
- Real payments (Stripe Checkout + webhook writing the `purchase` entry); per-user rate limiting by spend.
- Browser tests (Dusk/Playwright) for the live estimate and polling UI.
