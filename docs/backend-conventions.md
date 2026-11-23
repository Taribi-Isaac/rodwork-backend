# Rodwork backend conventions

Short rules for the modular Laravel API monolith.

## Runtime

- Pinned: **Laravel 13.43.0** (`laravel/framework` ^13.17). **PHP 8.3+** required in all environments (composer `php: ^8.3`; do not run on 8.2).

## Local dev environment

- Local MAMP MySQL **8.0.40** listens on port **8889** with `root`/`root`. Never share `.env`.
- `.env.example` keeps production-oriented defaults: port **3306**, empty `DB_PASSWORD`.

## Auth

- Token auth is **Laravel Sanctum** (`HasApiTokens`, `auth:sanctum` / `api` guard).
- Do not ship login/OTP endpoints without FormRequest + rate limits.

## OTP + onboarding

- OTP purpose string is `phone_auth`.
- Verify-on-retry revokes prior mobile tokens and issues fresh ones (Sanctum cannot re-emit plaintext).
- Reinstate target = `details_submitted` with `is_discoverable=false`; the provider must re-verify recovery email and explicitly re-mark discoverable.
- Rates: **5/min per phone**, **20/min per IP** on request; verify is also throttled.
- Codes: 6 digits, **10 minute** expiry, **max 5** attempts, stored as `Hash::make` only.
- One active (unconsumed, unexpired) challenge per `(phone, purpose)`; a new request invalidates priors and writes an audit event.
- Next-step labels come from `config/onboarding_labels.php` — the app must never invent labels.

## Requests & authorisation

- Every mutating/validated API route uses a dedicated **FormRequest**.
- Every privileged action has an explicit **policy or Gate** check (never UI-only).
- **No self-escalation**: principals must not grant themselves Super Admin or elevate their own access (enforce in app code when RBAC is built).

## State machine ownership

- Provider `onboarding_state` changes go **only** through `ProviderOnboardingStateMachine` — never direct DB updates.
- Each transition runs in a DB transaction and writes an `audit_event`.

## Tests required for any state transition

- Add/extend feature tests for every new legal transition and every illegal transition guard.
- Cover ownership 403s, audit_event writes, and eligibility_states inserts where applicable.

## Taxonomy

- Manage categories/synonyms only via `TaxonomyService` (audit on every create/update/delete).
- Taxonomy slug is immutable once referenced by a coverage FK or child category. Synonym-only references do not lock the slug.
- Renaming `name` is allowed and preserves history (PRD-S01).

## Declared coverage vs. live GPS

- R32-D01: Declared coverage is AUTHORITATIVE. GPS never expands coverage.
- Declared coverage is the source of truth for where a provider serves.
- named_area strings are resolved to coordinates at query time (maps/geocoding vendor TBD, ARCH-D07). Do not geocode at write time.

## GPS

- `provider_location_observations` is an **append-only** log (ARCH §6.3); never UPDATE/DELETE via product paths.
- Server timestamp is authoritative; client `captured_at` skew > 60s is rejected.
- Coordinates are **NEVER** written to `audit_events` (coarse bucket only).
- Freshness window: **≤ 900 seconds** (inclusive). Stale GPS blocks `live_nearby` only (CLAR-02).

## Call authorisation

- Fresh eligibility read inside a DB transaction (availability locked); do not reuse discovery snapshots.
- Opaque `authorisation_token` only; TTL 30s; raw phone **never** returned (masked last-4 for display).
- Idempotency via `client_idempotency_key` (unique); replay returns the same stored response.
- Deny responses use **HTTP 200** with `decision: "deny"` (not 4xx) so clients can show labels.
- Customer location is authoritative for `/authorize`; never substitute provider centroid. `customer_lat` + `customer_lng` are required (`location_required` if absent).
- Deny labels come from `config/deny_labels.php` (Decision 1B): `paused`/`offline` get specific "not taking calls" copy; account/coverage/review denials stay generic "Provider unavailable". Underlying attempt `reason_code` is stored unchanged; account_* are genericised in the response body only.

## Handoff contract

- `/api/calls/authorize` returns an opaque `authorisation_token` (and `phone_masked` only) — never a full phone.
- `POST /api/calls/{authToken}/handoff` is the **ONLY** phone-reveal. It releases `tel:<e164>` exactly once per auth token, sets `dialler_handoff_state=attempted`, and returns a short-lived single-use `handoff_token` (60s).
- `POST /api/calls/handoff-outcome` is best-effort EO-05 evidence (`user_confirmed_call` | `user_cancelled` | `os_unavailable` | `unknown`). The app is not required to call it; absence of an outcome is expected and treated as `unknown`.
- Never log full `tel_uri`; log `handoff_token` reference only.

## EO-05

- Server cannot atomically guarantee the OS dialler opened. Outcome reporting is evidence, not a closed EO-05 gate (native mobile evidence with real users still required).
- Handoff must account for the app never actually dialling (crash, kill, background).

## Phone exposure / no-leak invariant

- `/api/calls/authorize` response body never contains the provider's full phone — only `phone_masked` (last 4).
- `audit_event.metadata` never contains coordinates (`latitude`/`longitude`) or raw phone / `tel:` URIs.
- Raw phone is released only from `/api/calls/{authToken}/handoff`, once per token.

## Prune policy

- Observations and attempts are hard-deleted at age >24h and >180d respectively. Contact references are soft-tombstoned via `pruned_at` (audit retention per PRD-T01 review eligibility).
- Audit events on call denial store `{provider_id, unavailable_reason?}`. `unavailable_reason` is null when the deny is not availability-related (e.g. outside_declared_coverage). This preserves forensics after the attempt row is pruned.
- `php artisan rodwork:prune` (scheduled daily **03:00 Africa/Lagos**):
  - `provider_location_observations` older than **24 hours** (hard delete — observations are ephemeral).
  - `call_authorisation_attempts` older than **180 days** (hard delete).
  - `contact_references` past `ordinary_reference_expires_at` → soft-tombstone via `pruned_at` (do not hard-delete; audit trails remain queryable).
- `--dry-run` reports counts without mutating. Do not auto-run prune inside tests.
## Availability

- Labels come from `config/availability_labels.php`.
- Backend supplies copy; the app never invents availability wording.
- Availability default (no row) = offline with the offline label.

## Eligibility flags

- R31-D01: PUBLIC_ELIGIBLE, DISCOVERABLE, LIVE_NEARBY, CONTACT_ELIGIBLE, and CALL_AUTHORIZED are five distinct policy outcomes — never collapse them.
- `call_authorized` requires `contact_eligible` **and** a fresh, unexpired, unconsumed authorisation attempt; the evaluator only reads that flag.
- `evaluateAvailability()` is a component of the full evaluator, not a standalone gate.

## Discovery distance

- Approximate only: Haversine, rounded to **0.1 km**.
- Raw coordinates are **NEVER** exposed to clients (PRD-L04).
- Bounding-box first, spatial types later (Decision 4B): SQL bbox pre-filter on coverage centroids; upgrade path is POINT + SPATIAL INDEX when benchmarks justify it.
- Free-text `q` (optional): case-insensitive exact match on `service_categories.name` or `service_synonyms.term` (trimmed, whitespace collapsed). Multiple category hits are OR’d. Whitespace-only `q` → 422 `query_empty`. No category hits → empty `data` (200). When both `q` and `service_category_id` are sent, the q-derived category set is **AND**-narrowed by the explicit id.

## Responses

- Errors use one JSON envelope: `{ "status", "code", "message" }`.
- Never return stack traces or internal filesystem paths to clients (especially production).

## Lists & writes

- Prefer **cursor-based pagination** for list endpoints.
- Wrap multi-state changes in **DB transactions**.

## Rate limits

- Apply throttles on auth, OTP, and call-authorisation endpoints (and health: 30/min).
- Public taxonomy and discovery: 60/min per IP.

## Logging

- OTP codes and recovery-email tokens are written to `storage/logs/laravel.log` in **dev only** via log/stub senders.
- No production SMS or email vendor is integrated yet (ARCH-D08 / email vendor explicitly deferred).

## Idempotency

- `call_authorisation_attempts.client_idempotency_key` uses a plain MySQL **UNIQUE** index on a nullable column (not a generated column or partial index).
- Multiple NULL keys are allowed (MySQL UNIQUE semantics); identical non-null keys collide.

## Secrets

- `.env` is the only secret source. Commit `.env.example` with non-secret defaults only.
