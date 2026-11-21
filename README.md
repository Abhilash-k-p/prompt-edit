# PromptEdit — Pixelforge image generation

A Laravel + Vue + Inertia app where signed-in users generate images via **Pixelforge** (an async,
per-token image API) and are charged Pixelforge's cost **plus a 25% markup**. Built for the Senior
Product Engineer take-home.

The design brief is blunt about what matters: **every generation is recorded at exactly the right
cost, never twice, and failed generations are free**, and the app stays correct under Pixelforge's
rate limits, overloads, and duplicate / out-of-order webhooks. Those constraints drove every
decision below.

## Stack

Laravel 13 · Vue 3 + Inertia 2 · Tailwind · PostgreSQL · Typesense (history search) · database queue.

## How it works

### The money path (the part that has to be exact)

- **Everything is bcmath.** No floats ever touch a cost. Money is stored in `NUMERIC(20,9)` columns
  and computed through `App\Support\Money`, which works in exact decimal strings at 9 places —
  matching Pixelforge's `GET /v1/usage` precision.
- **Provider cost = `sum(tokens × rate) / 1_000_000`, with no rounding before the divide.** This is
  why our figures reconcile with Pixelforge: summing per-generation costs over a day equals the
  usage endpoint's "sum the day's tokens, then multiply". Proven by fixtures from the docs
  (`0.169080000` and the `0.373875` maximum) in `tests/Feature/PricingTest.php`.
- **Estimate vs. actual.** Output tokens and reference-image tokens are known up front; reasoning
  tokens (a quality-based range) and text-token variance are not. The Generate page shows a
  **cost range**; the server recomputes it authoritatively on submit. The actual cost is recorded
  only once the generation settles, from the settling payload's own usage + rates.
- **Rates are snapshotted** per generation (Pixelforge returns a `rates` object fixed at creation),
  and the settle routine always computes money from the triggering payload — never from state a
  previous step might not have stored yet.

### Robustness

- **Submitting** happens in a queued `SubmitGenerationJob`, so Pixelforge's rate/concurrency/daily
  limits and overloads never block the web request. The job sends an **Idempotency-Key** (the
  generation's own id), retries transient errors with backoff that respects `Retry-After`, and on a
  permanent rejection (content policy, validation) fails the generation and refunds the hold.
- **Webhooks** (`POST /webhooks/pixelforge`) verify the HMAC signature on the **raw body** before
  parsing (and the route is CSRF-exempt), de-duplicate by `event_id`, then hand off to a single
  idempotent action.
- **`SettleGeneration`** is the one place state transitions and money settle. Under a row lock it
  refuses to move a generation backward, treats `succeeded`/`failed` as terminal, and records the
  charge exactly once (`settled_at`). So a duplicated event, an out-of-order event, and the polling
  fallback all converge on the same correct state without ever double-charging.
- **Polling fallback** (`PollPendingGenerations`, scheduled every 30s) reconciles any generation
  whose webhook never arrived, and writes off generations Pixelforge never confirmed.

### Credits

An append-only `credit_transactions` ledger is the source of truth for each balance (the
`users.credit_balance` column is a transactional cache). Submitting places a **hold** equal to the
estimated max (so a user can never overspend); on success the hold is released and the exact charge
applied, on failure the hold is released and nothing is charged. New accounts get a small free grant
so they can try immediately, and generating is blocked when the balance can't cover the estimate.

### Pages

- **Generate** — prompt, size, quality, up to 4 reference URLs, with a live cost range and
  affordability gating.
- **History** — live status (polls while anything is in flight), estimated vs. actual cost, the
  image (fine if the URL has expired), and **Typesense** prompt search with a Postgres fallback.
- **Balances** — balance, "Buy credits" (simulated), and the full ledger.
- **Admin report** (admins only) — spend / provider cost / profit per UTC day and user, with each
  day reconciled against Pixelforge's `GET /v1/usage`.

## Running locally

Requirements: PHP 8.3+, Composer, Node 20+, Docker.

```bash
# 1. Infrastructure (Postgres + Typesense)
docker compose up -d

# 2. Install + configure
composer install
npm install
cp .env.example .env          # if you don't already have one
php artisan key:generate

# 3. Pixelforge: create an account + a "local" API key at
#    https://pixelforge.promptedit.dev, then set in .env:
#      PIXELFORGE_API_KEY=...        (your local key)
#      PIXELFORGE_WEBHOOK_SECRET=... (that key's signing secret)

# 4. Database + assets
php artisan migrate
npm run build                 # or: npm run dev

# 5. Serve + workers (separate terminals)
php artisan serve
php artisan queue:work        # runs SubmitGenerationJob + Scout indexing
php artisan schedule:work     # runs the polling fallback
```

### Webhooks in development

Pixelforge needs a public URL. Expose one with a tunnel and point the key's webhook URL at it:

```bash
ngrok http 8000      # then set the webhook URL to https://<id>.ngrok.app/webhooks/pixelforge
```

Make someone an admin:

```bash
php artisan promptedit:make-admin you@example.com --credits=25
```

### Testing the edge cases on purpose

Pixelforge honours prompt keywords: `[fail]`, `[slow]`, `[duplicate]`, `[blocked]`, `[overloaded]`,
`[succeed]`. Use them to drive failures, duplicate webhooks, and the polling fallback.

## Tests

```bash
php artisan test
```

The suite focuses on the graded core: pricing fixtures, duplicate / out-of-order webhooks, failed =
free, the affordability gate, the submit job's retry/rejection handling, and the polling fallback.

## Deployment (Laravel Cloud)

- Postgres database + a **queue worker** process (`queue:work`) + the **scheduler** (for polling).
- Create a **separate** Pixelforge key for the deployed environment and set its webhook URL to
  `https://<your-app>/webhooks/pixelforge`; set `PIXELFORGE_API_KEY` / `PIXELFORGE_WEBHOOK_SECRET`.
- Point Scout at a Typesense Cloud node (`TYPESENSE_*`). Search degrades to Postgres if it's down.

## Notable decisions

- **Images aren't persisted.** The brief says it's fine if they stop loading after the 24h signed
  URL expires, so time went into correctness instead of an S3 pipeline.
- **Hold the max estimate, settle the actual.** Conservative holds mean a user can never overspend
  between submit and settle; the ledger makes every movement auditable.
- **Typesense is kept off the money path.** It only backs history search and fails soft.
- **Email verification is disabled** so reviewers can sign up and use the app immediately (mail only
  goes to the log here).
