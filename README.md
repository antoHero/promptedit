# Pixelforge image generator

A Laravel + Vue + Inertia app where signed-in users generate images with the
[Pixelforge](https://pixelforge.promptedit.dev/docs) API, see what each one will cost before submitting,
and are charged exactly what it cost plus a 25% markup. Built for the PromptEdit take-home assessment.

- **Live app:** <https://YOUR-DOMAIN>
- **Provider docs:** <https://pixelforge.promptedit.dev/docs>

## Review accounts

Sign-up is disabled and no mail service is connected (mail is written to the log), so these two accounts
are the only way in.

| Role | Email | Password | Can do |
|------|-------|----------|--------|
| Admin | `admin@example.com` | `<ADMIN PASSWORD>` | Everything a user can, plus the spend report at `/admin/report` |
| User | `user@example.com` | `<USER PASSWORD>` | Generate images, see own history |

The passwords are throwaway and used nowhere else. They are set from environment variables by
`php artisan db:seed --class=ReviewAccountsSeeder`.

## What it does

- **Generate** (`/generations/create`): prompt, size, quality and up to 4 reference image URLs. A
  **Get estimate** button shows the price range. **Generate stays disabled until the estimate matches the
  current inputs**, so nobody submits without seeing the cost.
- **History** (`/generations`): live status (submitting, queued, generating, done, failed), estimated and
  actual cost, the image, and a readable reason when something fails. The page polls only while something
  is still running.
- **Billing:** the user pays Pixelforge's cost plus 25%. The actual cost is recorded once, when the
  generation finishes. Failed generations are free.
- **Admin report** (`/admin/report`): credit spend, provider cost and profit by UTC day and by user, with
  date and user filters.
- **Webhooks** (`POST /webhooks/pixelforge`): signed, deduplicated, safe against out-of-order delivery.
- **Reconciler:** a scheduled job that recovers generations whose webhooks never arrived.

## How a generation flows

```mermaid
sequenceDiagram
    participant U as User
    participant A as App (Laravel)
    participant Q as Queue worker
    participant P as Pixelforge

    U->>A: POST /generations
    A->>A: save generation (pending) with its estimate
    A->>Q: dispatch SubmitGeneration
    Q->>P: POST /v1/generations (Idempotency-Key = our generation id)
    P-->>Q: 202 queued
    P-->>A: webhook: processing, then succeeded or failed
    A->>A: verify signature, dedupe, apply forward-only
    Note over A: succeeded: cost = usage x this generation's rates; charge = cost x 1.25
    U->>A: history page polls while anything is active
```

## Design decisions

### Money is integers, never floats

| Quantity | Unit | Why |
|----------|------|-----|
| Provider cost | nanodollars (1e-9 USD) | Pixelforge's own precision (`cost_usd` has 9 decimals) |
| Amount charged to users | picodollars (1e-12 USD) | Makes the 25% markup exact |

A rate of `$12.50` per 1M tokens is 12,500 nanodollars per token, so `tokens x rate` is exact integer
arithmetic. The charge is `cost_nano x 10 x (100 + markup)`, which for 25% is `cost_nano x 1250` picodollars:
always a whole number, so no rounding is ever stored. Rounding happens only for display
(6 decimals, half-up), with the exact value in a tooltip.

Rates with more than 3 decimals, or float rates, are rejected instead of rounded. The docs' worked example
(`0.373875000`) is a unit test.

### The estimate is a range

Some token counts are only known after completion. The estimate covers them with bounds taken from the docs:
text tokens are `ceil(characters / 4)` plus or minus 15% (counted in Unicode characters, not bytes), reasoning tokens
are a min-max range by quality, and output and reference-image tokens are exact. The page shows the
expected value with the minimum and maximum. The saved estimate is recomputed on the server at submit time,
so it can't be tampered with from the browser.

The final cost always uses the `rates` stored on the generation, never current pricing, because Pixelforge
fixes rates at creation.

### Submitting and retries

Submission is a queued job (`SubmitGeneration`), so the request returns immediately and the row exists
before Pixelforge can send any webhook for it. The local UUID is the `Idempotency-Key` and is also sent as
`metadata.generation_id`.

| Situation | Behaviour |
|-----------|-----------|
| 429 rate limit or concurrency limit | Wait for `Retry-After`, retry until a 15-minute deadline. A busy queue is normal, not an error |
| 503, other 5xx, network error | Back off 2s, 4s, 8s... up to 60s, reusing the same idempotency key |
| 400 content policy | Failed immediately, free, with a readable message |
| 429 daily limit | Failed immediately, free |
| 401, 409, 422 | Failed as "submission rejected" and logged (our bug or configuration) |
| Deadline passed | Failed as `submission_timeout` (see the reconciler) |

### Webhooks: duplicates and out-of-order delivery

- **Signature:** HMAC-SHA256 over `timestamp.rawBody`, compared in constant time, 300-second tolerance. An
  empty configured secret rejects everything (fails closed).
- **Deduplication:** a unique index on `webhook_events.event_id`. Recording the event and applying it
  share one transaction, so if applying fails, the event is not remembered and Pixelforge's retry is processed.
- **Forward-only state:** statuses have a rank (pending < queued < processing < succeeded = failed). A
  generation only moves to a higher rank, under a row lock. Duplicates and stale events are no-ops, and
  `succeeded` and `failed` can never overwrite each other.
- **One writer:** `GenerationUpdater::apply()` is the only place status or money changes. Webhooks, the
  submit response and the reconciler all go through it, and money is written in the same step that makes a
  generation final. That is why nothing can be charged twice.
- A webhook that arrives before the create response still matches, via `metadata.generation_id`.

### Reconciler (`pixelforge:reconcile`, every minute)

Webhook delivery isn't guaranteed. The reconciler polls `GET /v1/generations/{id}` for generations stuck
in queued or processing for more than 2 minutes, within a budget of 20 requests per run (Pixelforge allows
60 per minute across the account). It stops at the first 429, 5xx or connection error.

It also handles one special case. If the last submit attempt times out, Pixelforge may have created the
generation anyway. Only a `submission_timeout` failure with no Pixelforge id is treated as a *guess*: if
Pixelforge later reports that generation, via webhook or by scanning the list for our `generation_id`, the row
is reopened and billed. Every other failure is final.

### Admin report

Days are **UTC and use the completion date**, the same rule as `GET /v1/usage`. Only completed generations
count. Provider cost is shown exactly (9 decimals); credit spend and profit are rounded for display. The
report refuses to run if the app timezone isn't UTC.

## Tech stack

Laravel 13 (PHP 8.3+), Vue 3 + Inertia, Pest, PostgreSQL in production (SQLite in tests), database queue,
supervisor in production.

## Project structure

```
app/
  Actions/EstimateGeneration.php        price a request (used by the endpoint and by store)
  Console/Commands/                     pixelforge:reconcile | usage-check | audit
  Http/Controllers/                     GenerationController, PixelforgeWebhookController, AdminReportController
  Http/Requests/StoreGenerationRequest  validation mirroring Pixelforge's limits
  Jobs/SubmitGeneration.php             submit with retries and backpressure
  Models/Generation.php
  Pixelforge/
    Money, Rates, Billing               exact money maths
    PricingSchedule, Estimator          the estimate
    GenerationStatus, GenerationUpdater the only place state and money change
    GenerationReconciler                polling safety net
    UsageReconciliation, UsageAudit     compare our records with GET /v1/usage
    Webhooks/                           SignatureVerifier, WebhookEventHandler
  Reports/SpendReport.php               admin report queries
resources/js/pages/                     Generations/Create, Generations/Index, Admin/Report
tests/Unit/                             framework-free: money, estimate, signatures, status
tests/Feature/                          webhooks, submit job, reconciler, controllers, report, audit
```

## Configuration

| Variable | Purpose |
|----------|---------|
| `APP_KEY`, `APP_URL`, `APP_ENV`, `APP_DEBUG` | Standard Laravel. `APP_URL` must be the public https URL |
| `DB_*` | Database connection (PostgreSQL in production) |
| `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`, `CACHE_STORE=database` | Everything uses the database |
| `MAIL_MAILER=log` | No mail service is connected: mail goes to the log |
| `PIXELFORGE_API_KEY` | One key per environment (local, deployed) |
| `PIXELFORGE_WEBHOOK_SECRET` | The `whsec_...` of **that** key |
| `PIXELFORGE_BASE_URL` | Default `https://pixelforge.promptedit.dev/v1` |
| `PIXELFORGE_MARKUP_PERCENT` | Default `25` |
| `SEED_ADMIN_EMAIL/PASSWORD`, `SEED_USER_EMAIL/PASSWORD` | Review accounts (passwords at least 12 characters) |

## Local development

Requirements: PHP 8.3+, Composer, Node 20+, a tunnel for webhooks (Expose, ngrok or Cloudflare Tunnel).

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# set PIXELFORGE_API_KEY, PIXELFORGE_WEBHOOK_SECRET (a LOCAL key) and the SEED_* passwords in .env
php artisan migrate
php artisan db:seed --class=ReviewAccountsSeeder
```

Run these side by side (check `composer.json`: your starter kit's `composer run dev` may already start
the server, queue and Vite):

```bash
php artisan serve                 # the app
npm run dev                       # Vite
php artisan queue:work            # submits generations. Without it nothing is ever sent
php artisan schedule:work         # runs the reconciler every minute
expose share http://localhost:8000
```

Then set your local key's webhook URL in the Pixelforge dashboard to
`https://<tunnel-host>/webhooks/pixelforge` and press **Send test event**. A free tunnel URL changes
every restart, so update the dashboard each time.

**Try the failure modes** by adding a keyword to a prompt:

| Keyword | Result |
|---------|--------|
| `[succeed]` | Never fails at random |
| `[fail]` | Accepted, then fails while processing: free |
| `[blocked]` | Rejected at submission: free, readable message |
| `[overloaded]` | Rejected with 503 at submission: retried with backoff |
| `[slow]` | Takes 60 to 90 seconds (submit 4 at once to see the concurrency limit) |
| `[duplicate]` | Every webhook is delivered twice: still one charge |

## Testing

```bash
php artisan config:clear
php artisan test                    # everything
php artisan test --testsuite=Unit   # fast, no framework
```

- Tests run on an **in-memory SQLite database**, forced in `phpunit.xml`, and `TestCase` throws before any
  test runs if the connection is anything else. They can never touch a real database.
- `Http::preventStrayRequests()` is on: any HTTP call that isn't explicitly faked fails the test, so tests
  can't reach the real Pixelforge API.
- Unit tests reproduce numbers from the Pixelforge docs: the worked example (`0.373875000`), the succeeded
  generation (`0.305510000`) and the `/v1/usage` example day (`0.169080000`).
- Webhook tests cover bad signatures, duplicates, new-id repeats, late events, failures, early events,
  rollback on error and the rate snapshot.
- Laravel skips CSRF checks in tests, so the webhook CSRF exclusion is verified by hand:
  `curl -i -X POST https://<app>/webhooks/pixelforge` must answer **400** (bad signature), not **419**.

## Verifying our numbers against Pixelforge

```bash
php artisan pixelforge:usage-check --days=7    # compare our daily provider cost with GET /v1/usage
php artisan pixelforge:audit 2026-11-23        # if a day differs: which generation is the cause?
php artisan pixelforge:reconcile               # recover anything stuck, then check again
```

`usage-check` compares cost and all four token counts per UTC day and exits 0 only if everything matches.
`audit` lists each generation Pixelforge billed that we have no correct record of: `missing_locally`
(created outside this app, or the database was wiped), `not_recorded` (run the reconciler) or
`cost_differs` (a bug).

> **Never truncate or reset the `generations` table.** Pixelforge keeps billing a key's history. Deleting
> local rows makes that key's usage report differ permanently, and those rows can't be rebuilt.
> The deployed app uses its own API key that nothing else touches.

## Deployment

Hetzner server, Coolify, Nixpacks, PostgreSQL and supervisor running nginx, php-fpm, two queue workers and the
scheduler in one container.

## Troubleshooting

| Symptom | Likely cause |
|---------|--------------|
| Generations stay "Submitting" | The queue worker isn't running, or `PIXELFORGE_API_KEY` is wrong (check `storage/logs/laravel.log`) |
| Generations stuck in "Queued" or "Generating" | Webhooks aren't arriving (wrong URL or secret). The reconciler recovers them within a few minutes if the scheduler runs |
| Webhook returns 419 | The route isn't excluded from request-forgery protection in `bootstrap/app.php` |
| Webhook returns 400 | Wrong `PIXELFORGE_WEBHOOK_SECRET` (each key has its own), or a clock more than 5 minutes off |
| Assets or redirects use `http://` in production | `trustProxies` is missing in `bootstrap/app.php` |
| `usage-check` shows a mismatch | See "Verifying our numbers" above. Most often rows created outside the app, or a wiped table |
| Cannot register | By design: sign-up is disabled. Use the review accounts |

## Limitations and trade-offs

- **Balances and "Buy credits" are not implemented.** Credit spend is tracked per generation and reported, but
  there is no balance or spending limit.
- Images are hot-linked from Pixelforge and stop loading after 24 hours, as the assessment allows.
- Webhooks are processed inline (a few database writes, well inside Pixelforge's 10-second limit) rather than
  queued.
- A failed submission that actually reached Pixelforge is shown as failed first, then reopened and billed when
  Pixelforge reports it (see the reconciler). This keeps the money correct but can look odd to a user.
- No email service: password reset can't deliver mail, and accounts are seeded instead of created through
  sign-up.
