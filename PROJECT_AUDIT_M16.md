# Rodwork Project Audit (Milestone 16)
Date: 26 November 2026

Note (2026-12-01): historical seeded email was admin@rodwork.com; current seeder uses admin@rodworkapp.com.


Gap analysis mapping the implemented codebase (`backend/`, `app/`, `admin/`) against:

- Business Source of Truth (Review Draft v1 / consolidated baseline)
- Product Requirements Document Revised Draft v1.1
- Technical Architecture Draft v1.2 / ARCH-APP-01 principles
- UI Specification (voice-first + RBAC UX decisions)

---

## 1. Achieved (MVP Initial Release Scope)

Features that are both required by the approved docs and present in code with automated tests and/or working local flows:

- **Architecture baseline (ARCH-D01/D02/D04/D13, ARCH-APP-01):** Bare React Native mobile app, Laravel modular monolith API, MySQL, React admin, three separate Git repositories.
- **Guest discovery (PRD-C01 / UX-D03):** Public discovery without login; text query, category browse, GPS or manual area selection.
- **Voice-first search (DOC-C01, UX-VOICE-01/02):** Prominent mic, permission prompt, editable transcript, text/category fallback when mic denied; Pidgin/English intent parsing via backend `voice-search`.
- **Rules-first taxonomy & synonyms (PRD-S01, ARCH-D06 rules path):** Canonical category matching; public taxonomy API; admin taxonomy mutation APIs (backend).
- **Eligibility & ranking authority on backend (PRD-L01/L04, ARCH flows):** Coverage, availability, account/onboarding state, approximate distance; no live provider coordinates exposed to customers.
- **OTP customer login (PRD-C02):** Phone OTP request/verify, Sanctum tokens, return-to-provider call context without auto-dial.
- **Direct calling (PRD-C03):** Contact initiate → fresh `/calls/authorize` → dialler handoff; deny labels without leaking internal status tokens.
- **Provider onboarding state machine (PRD-P01/P02 partial):** Start/state/step, recovery-email challenge path, discoverable transition owned by state machine.
- **Provider availability & coverage (PRD-L01/L02):** Availability API; coverage CRUD; fixed vs mobile profile flags.
- **Provider GPS freshness (PRD-L01, RS-02):** Foreground location observations; ≤15-minute freshness for live-nearby; no background location mode enabled.
- **Customer navigation (UX-D01/D09):** Discover, Recent Contacts, Account — no Saved Providers in MVP.
- **Reviews (PRD-T01/T02):** Contact-reference-gated create/upsert; public provider review list; provider responses; masked customer identity.
- **Reporting & blocking (PRD-T03):** Customer reports; provider block-customer; discovery/call exclusion without leaking “blocked”.
- **Admin moderation & provider ops (PRD-T04/D03 partial):** Admin email/password login; provider list/detail; suspend/reinstate; pending reports resolve (suspend|dismiss); audit events; `moderation.review` permission.
- **Security hardening (M15):** Mass-assignment lockdown on sensitive fields; rate limits (OTP, call-authorize, reports); discovery N+1 reduction; indexes; mobile a11y/Jest stability; admin aria/labels.
- **Release prep (M16):** Android signed `.aab` path configured; iOS bundle ID aligned to `com.rodworkapp`; `.env.production.example`; `DEPLOYMENT.md`; UAT checklist scaffold (G1–G6).

---

## 2. Remaining (Pre-Launch Blockers)

Required for Initial Release / launch readiness by SOT/PRD/Architecture/UX, but **not** complete or **not** evidenced:

- **G1–G6 evidence gates + EO-05 (SOT/PRD/ARCH):** Still open. `UAT_CHECKLIST.md` is unchecked; no recorded staging/device evidence for onboarding→live, search→call→review, admin suspend disappear, EN/Pidgin voice quality, coverage/GPS freshness, or privacy non-leak.
- **RS-13 legal / operational readiness (SOT):** Final terms, Nigerian data-protection/consumer/advertising review, accountable support/moderation/incident roles, and explicit launch authorisation are not closed.
- **Public informational website (PO-PRD-03 / UX-D07 / ARCH-D03):** Not built. Required indexable About, Contact/Support, FAQ, safety/legal/privacy/provider policies, announcements, and app store links.
- **Production deployment execution:** AAB + docs exist, but live hosting (API, admin, DB, Redis, TLS, backups, monitoring), production `.env`, store Internal Testing / TestFlight upload, and production API base URL in the mobile app are not completed.
- **Real OTP / recovery-email delivery:** Current non-test senders log codes; production SMS/email providers, fraud controls, and delivery SLAs are not integrated.
- **Provider discoverability completeness (PRD-P01/P02):** State machine can reach discoverable without enforcing full public profile baseline (services, coverage, availability, imagery, premises/business details as required).
- **Customer-facing provider detail (PRD-P01–P04 / UX C-03):** Detail screen still largely placeholder (“coming soon”); missing rich services, coverage/premises, ratings summary, imagery.
- **Account / privacy / closure journeys (PRD-D01/D02, UX C-09 / P-10):** No account-closure API/UI, limited privacy controls, weak support routing.
- **Authoritative Recent Contacts (PRD-T05):** Mobile list is device-local “recently viewed”; not a server-backed 30-day provider-facing contact reference UX with full policy semantics.
- **Admin Staff & Access / Settings / live RBAC UX (UX-RBAC-01–05):** Staff, Settings, and Taxonomy admin pages are placeholders; Super Admin role/permission management, step-up, last-admin protection, and effective-access UI are missing (backend permissions exist; admin nav still uses mock role map).
- **Moderation case depth (PRD-T04):** Only suspend/dismiss on reports; evidence review, protective measures, notice, appeals, and richer case workflow incomplete.
- **Nationwide production taxonomy seed (PRD-S01, RD-29 Option A):** No production-grade nationwide category/synonym seed; test seed is limited and gated.
- **Voice launch evidence (ARCH-D05/D12, PRD-S03):** Device-native STT (`en-NG`); Nigerian-accent / Pidgin quality, latency, privacy, and affordable-device benchmarks not closed.
- **Note on Paystack / commercial (RD-28, RD-19, PRD-M01–M05, RS-12):** **Not** an Initial Release code blocker while commercial products remain inactive pending separate activation. Do **not** treat Paystack integration as required to ship core marketplace MVP unless PO later reclassifies commercial as launch-mandatory.

---

## 3. Deferred (Post-Launch / Future Releases)

Explicitly deferred or inactive until separate PO authorisation:

- **PRD-L03 / DOC-C01:** Customer temporary live-location sharing (timed recipient-specific sessions).
- **UX-D09:** Saved Providers (MVP uses Recent Contacts instead).
- **PRD-M01–M05 / RD-19 / RD-28:** Premium, Featured Promotions, Contextual Ads; Paystack for Rodwork-owned products only after validation/activation.
- **ARCH-D06 (optional path):** Selective AI interpretation for ambiguous search — rules-first path is mandatory; AI remains optional/candidate.
- Chat, in-app VoIP, managed booking, job status tracking, escrow, customer↔provider service payments.
- Background continuous provider GPS (OS-constrained; current product uses foreground pings only).
- Text-to-speech conversational agent; advanced Business Tools; deep analytics products.
- Guaranteed indigenous-language / Pidgin “supported” marketing claims until evidence gates pass.

---

## 4. Technical Debt / Known Issues

- Device-native STT via `@dev-amirzubair/react-native-voice`; vendor strategy, cost, privacy redaction, and accuracy UAT still open.
- Admin UI mock RBAC vs real backend `PermissionService` — risk of menu/action mismatch until live permission API is wired.
- Admin Providers table lacks client pagination controls for large directories; reports list capped (~100 pending).
- Discovery uses bounding-box + Haversine application filtering rather than fully validated MySQL spatial strategy/benchmarks (ARCH-D04 evidence still open).
- Logging SMS/email senders unsuitable for production; seeded `admin@rodwork.com` / `password` must be rotated immediately on any shared environment.
- Production API URL not yet baked into mobile release config; three repos lack documented remotes/CI contract publication.
- Provider detail / account / staff admin surfaces remain thin relative to UI Specification screen inventory.
- EO-05 dialler handoff semantics: server cannot atomically prove OS dialler outcome; client outcome reporting exists but gate remains open.

---

## Login fix note (M16 admin)

- Migration `2026_11_25_160000_add_email_password_to_users_table.php` already existed; it was applied to the local MAMP DB on 26 Nov 2026.
- `PermissionSeeder` + `AdminUserSeeder` re-run successfully.
- Verified `POST /api/admin/login` with `admin@rodwork.com` / `password` returns a Sanctum token and Super Administrator user payload.
