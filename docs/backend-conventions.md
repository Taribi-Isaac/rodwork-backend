# Rodwork backend conventions

Short rules for the modular Laravel API monolith. Keep this file under 60 lines.

## Runtime

- Pinned: **Laravel 13.43.0** (`laravel/framework` ^13.17). **PHP 8.3+** required in all environments (composer `php: ^8.3`; do not run on 8.2).

## Auth

- Token auth is **Laravel Sanctum** (`HasApiTokens`, `auth:sanctum` / `api` guard).
- Do not ship login/OTP endpoints without FormRequest + rate limits.

## Requests & authorisation

- Every mutating/validated API route uses a dedicated **FormRequest**.
- Every privileged action has an explicit **policy or Gate** check (never UI-only).
- **No self-escalation**: principals must not grant themselves Super Admin or elevate their own access (enforce in app code when RBAC is built).

## Responses

- Errors use one JSON envelope: `{ "status", "code", "message" }`.
- Never return stack traces or internal filesystem paths to clients (especially production).

## Lists & writes

- Prefer **cursor-based pagination** for list endpoints.
- Wrap multi-state changes in **DB transactions**.

## Rate limits

- Apply throttles on auth, OTP, and call-authorisation endpoints (and health: 30/min).

## Secrets

- `.env` is the only secret source. Commit `.env.example` with non-secret defaults only.
