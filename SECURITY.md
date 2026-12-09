# Security Policy

## Supported Versions

Use this section to tell people about which versions of your project are currently being supported with security updates.

| Version | Supported          |
| ------- | ------------------ |
| `main`  | :white_check_mark: |
| < 1.0   | :x:                |

## Reporting a Vulnerability

We take the security of the Institute Management System seriously. If you discover a security vulnerability within this project, please do not open a public issue. 

Instead, please report it using one of the following methods:
* **GitHub Private Vulnerability Reporting:** Navigate to the **Security** tab of this repository, select **Advisories**, and click **Report a vulnerability**.
* **Direct Contact:** Reach out directly to the maintainer via the contact information listed on the [@SadeepSachintha](https://github.com/SadeepSachintha) GitHub profile.

**What to expect:**
* You will receive an acknowledgment of your report within 48 hours.
* We will triage the issue and determine the severity and impact.
* If the vulnerability is accepted, we will work to patch it and release a security update as quickly as possible.
* You will be kept informed of the progress and credited in the release notes once the issue is resolved and safely disclosed.

## Implemented Security Controls

* **Stripe Payment & Webhook Integrity:** Fail-closed signature verification via `Stripe\Webhook::constructEvent` with `STRIPE_WEBHOOK_SECRET`, transactional idempotency via `stripe_webhook_events` (`event_id` and `payment_intent_id`), server-side remaining fee balance calculation, and production-disabled sandbox payments (`ALLOW_SANDBOX_PAYMENTS=false`).
* **Keycloak OIDC Hardening:** Single-use OAuth2 `state` and OIDC `nonce` enforcement, server-side JWT ID token verification via Keycloak JWKS (`RS*`/`ES*`/`PS256`, `iss`, `aud`/`azp`, `exp`, `nonce`, `sub`), verified-email enforcement (`email_verified`), session regeneration, explicit `redirect_uri` allowlisting, and disabled mock SSO outside local/testing environments.
* **RBAC & Record Ownership Isolation:** Route-level role middleware (`EnsureUserHasRole`) combined with per-record ownership enforcement across grades, report cards, attendance, student profiles, invoices, receipts, documents, and bank slips.
* **Private File Storage & HTTP Hardening:** Student verification documents and bank deposit slips are stored on private `local` storage and served through authenticated endpoints with `X-Content-Type-Options: nosniff`. Global security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`), CSV formula-injection neutralization, query-string-free telemetry logging, and `X-Internal-API-Key` authentication for the FastAPI analytics microservice are enforced.
