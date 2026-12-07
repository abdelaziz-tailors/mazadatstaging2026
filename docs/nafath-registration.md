# Nafath registration and callback integration

The accepted registration flow is preserved: it creates the exact pending User, returns the existing hashed continuation capability, sends no Mazadat registration OTP and issues no Passport token. Registration and password-reset controllers were not changed by this implementation.

## Provider lifecycle

- NSI001: GET `/api/v1/mfa/jwk`, canonical APP-ID/APP-KEY headers, TLS verification, no redirects and bounded HTTP timeouts. RSA signing keys are validated (minimum 2048 bits), cached with TTL and refreshed once for an unknown kid, with a shared-cache refresh cooldown.
- NSI002: POST `/api/v1/mfa/request`, `local` and generated UUID `requestId` query parameters, nationalId/service body. Existing encrypted identity, challenge, transaction and capability storage are reused. A nullable unique active_identity_hash reserves one active identity across independent account types. Historical verification of a sibling account does not reserve that identity forever. Unknown initiation outcomes retain the reservation until expiry and are never automatically retried.
- NSI003: POST `/api/v1/mfa/request/status` uses only persisted identity/transId/random. Polling remains at least five seconds apart. Provider COMPLETED returns INDETERMINATE until verified callback completion. REJECTED/EXPIRED release reservations. Conditional writes prevent polling from overwriting callback completion.
- NSI004: POST `/api/nafath/callback` accepts token, transId and requestId. RS256 and a trusted kid are required. Firebase PHP-JWT verifies the signature; mandatory integer exp/nbf/iat, exact issuer/audience, signed transId and terminal status are checked with bounded clock skew. No unsigned payload can activate a user.

Callback processing is synchronous and bounded: JWK network retrieval occurs before row locks, and success is acknowledged only after durable transaction commit. There is no background job to lose. Provider retries after a 503 can recover transient failures. Raw JWTs are not retained; a unique SHA-256 digest and verification timestamp provide minimal evidence and duplicate protection. An identical valid callback is idempotent. A changed callback cannot regress a terminal transaction.

The unsigned requestId only locates the transaction. Both outer transId and signed transId must equal its stored provider ID. Under row locks the callback checks registration purpose, unexpired transaction, pending User, captured account type and exact identity equality. It activates only that User, marks completion and consumption, clears the registration capability and releases the active identity reservation atomically. No callback issues a Passport token.

## Flutter and authentication

Existing initiation and status fields are unchanged. Authorized polling now returns `status: COMPLETED, identity_verified: true` after callback consumption. Flutter must use the existing password login endpoint with the selected user_type to receive its normal Passport response. The callback cannot deliver tokens to Flutter; no new token delivery protocol was added. End-to-end navigation/login compatibility requires client verification because no Flutter source was supplied. All pending-account token guards remain intact. Independent sibling accounts and tokens remain separate.

Identity claim mapping supports the documented NIN `nin` for IDs beginning 1 and Iqama `iqamaNumber` for IDs beginning 2. Values must be strings and compare exactly, preserving zeros; the existing configured national-ID pattern remains required. Visa/border formats and leading-zero types are deliberately rejected until official mappings and supported format rules are supplied. No new Flutter fields are required.

## Configuration and external release gates

The attachment contains the requested API contract, but the actual official Elm guide and registered issuer/audience/service approval were not supplied. Do not infer these values from examples. Keep NAFATH_REGISTRATION_ENABLED=false until approved configuration and migrations are reviewed.

Required configuration:

- NAFATH_APP_ID / NAFATH_APP_KEY: existing credentials; never log them.
- NAFATH_SERVER_URL: sandbox default `https://rabet-nafath.api.elm.sa/nafath-sandbox`; preproduction `https://rabet-nafath.api.elm.sa/stg/`; production `https://rabet-nafath.api.elm.sa/`.
- NAFATH_REGISTRATION_SERVICE: explicitly approved Mazadat service, no banking default.
- NAFATH_EXPECTED_ISSUER / NAFATH_EXPECTED_AUDIENCE: exact provider/registered values; callback fails closed if absent.
- NAFATH_TRANSACTION_SECONDS: explicitly confirmed service lifetime, capped at 200 seconds; 60 for Login/WithoutBio. This is independent of the 30-minute registration capability lifetime.
- NAFATH_SERVER_PUBLIC_IP: explicit outbound server IP. Requests fail safely when missing; no fabricated IP or external IP-discovery request.
- NAFATH_NATIONAL_ID_PATTERN: approved supported identity format.
- NAFATH_JWK_CACHE_SECONDS (3600), NAFATH_CLOCK_SKEW_SECONDS (30, capped at 60), NAFATH_HTTP_TIMEOUT (10).

NAFATH_CREDENTIAL_HEADERS is retained for compatibility with the foundation configuration but outbound transport uses only the documented canonical APP-ID and APP-KEY names. X-Forwarded-For is `request()->ip(),configured-server-ip`. TrustProxies currently trusts no proxies. Operators must explicitly configure trusted proxy addresses if behind a load balancer; caller-supplied forwarding is not blindly trusted. Use a shared cache in multiple-node deployments for coherent JWK refresh limits.

The callback must be publicly reachable over HTTPS and hosted in Saudi Arabia. Hosting region, callback registration, TLS and firewall settings are unverified. Allow provider sources 195.170.180.7 and 195.170.180.6 at the ingress firewall after provider confirmation; this supplements JWT verification. Configure ingress request limits (callback token maximum 32768 bytes), timeouts above the bounded application processing time, retry handling, and redaction of bodies in access/APM logs. Existing Telescope excludes Nafath requests and all associated entry types. If the current host is outside Saudi Arabia, use a Saudi-hosted application/callback service with secure access to the authoritative transaction store; obtain infrastructure approval before deployment. No infrastructure was changed.

The callback has a separate configurable NAFATH_CALLBACK_PER_MINUTE limit (default 600); user initiation/polling retains 10/minute. Confirm provider retry volume and capacity, and enforce source allow-listing at ingress before production.

## Database impact

New additive migration `2026_11_25_000003_add_nafath_callback_evidence.php` adds account_type, identity_claim, unique nullable callback_digest and callback_verified_at. It does not infer evidence for historical rows. Older in-flight attempts without captured ownership/identity metadata cannot complete; restart after expiration. Existing request_id/provider_trans_id/active_identity_hash unique indexes and user foreign key are reused. Runtime requires MySQL InnoDB for users and verification records; only guarded SQLite :memory: tests bypass that engine check.

No historical migrations were edited or persistent migrations executed. No persistent data was modified. MySQL migration/locking validation is still required in an isolated InnoDB environment: Docker CLI is installed, but its daemon was unavailable in this session. SQLite tests do not establish MySQL concurrency behavior.

## Readiness

Status: Blocked by External Prerequisites. Backend implementation can be exercised with mocked provider data. Sandbox/production acceptance requires the original guide, exact registration values, approved service/format/timeouts, authorized migration rollout, isolated MySQL concurrency validation and Saudi ingress confirmation. No real provider request, deployment, commit or push was performed.


## Executed validation and implementation inventory

Actual installed versions verified from vendor/composer/installed.json: Laravel 8.83.29, Passport 10.4.2, Firebase PHP-JWT 6.11.1, Guzzle 7.10.0; CLI PHP 8.2.12.

- `php vendor/phpunit/phpunit/phpunit -c phpunit.nafath.xml`: PASS, 64 tests, 287 assertions. Provider HTTP is mocked; signed tokens use generated 2048-bit RSA. Covers registration preservation, pending token guards, existing login, provider request/status fields, JWK failures/rotation/cache, signature/algorithm/claims, correlation, identity mismatch/NIN/Iqama, duplicate/replay/terminal states, sibling reservation/isolation, atomic rollback and successful retry.
- `php vendor/phpunit/phpunit/phpunit -c phpunit.otp.xml --filter 'PasswordRecoveryTest|OtpServiceTest|AuthenticationErrorResponseTest'`: PASS, 52 tests, 395 assertions.
- Changed application PHP and additive migration syntax checks: PASS. `git diff --check`: PASS.
- Real MySQL concurrent initiation/callback and DDL compatibility were not executed. SQLite sequential reservation and rollback tests are not proof of cross-process locking. A newly activated user's complete Flutter-to-Passport login was not exercised; existing login regression tests use the established fake token issuer. Provider callback retries and real environment acceptance remain unverified.

Files introduced by this task:

- app/Services/NafathJwtVerifier.php: trusted JWK retrieval/cache/rotation and signed-claim validation.
- app/Services/NafathCallback.php: correlated, idempotent, transactional account activation.
- database/migrations/2026_11_25_000003_add_nafath_callback_evidence.php: additive account/identity snapshot and callback evidence.
- tests/Feature/NafathCallbackTest.php: cryptographic and activation security tests.

Existing files extended by this task (their pre-existing uncommitted changes were preserved):

- app/Services/NafathService.php: documented JWK endpoint, canonical headers, trusted IP composition and sandbox transport.
- app/Services/NafathRegistration.php: identity/account snapshots, service lifetime, active reservations, callback-authoritative status and race-safe terminal writes.
- app/Http/Controllers/NafathController.php and routes/api.php: validated callback endpoint and separate callback throttle.
- app/Models/NafathVerificationRequest.php: callback timestamp cast.
- app/Exceptions/Handler.php: callback token/identity exclusion from flashed input.
- config/services.php and .env.example: explicit provider, timing, cache and callback-capacity settings.
- tests/Feature/NafathControllerTest.php, tests/Feature/PendingNafathRegistrationTest.php and phpunit.nafath.xml: additive migration/configuration coverage and suite inclusion.
- docs/nafath-registration.md: current architecture, evidence, configuration and release gates.

Registration/OTP/authentication controllers, User model and earlier migrations were not edited by this task. Their existing uncommitted changes remain in the working tree. No Flutter files were modified.

