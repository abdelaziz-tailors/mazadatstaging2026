# Auction cloud recording and 48-hour replay

## Lifecycle

The every-minute `recordings:reconcile` command discovers active live auctions with
an Agora channel and dispatches recording jobs in batches of 100. Notifications,
auction status, payments and RTC broadcasting use their existing paths.
Recording errors are retried independently of the auction.

Each auction has a unique recording row. An Agora broadcaster must be present
before discovery and again before Start. Acquire and Start are separate passes.
Acquire resources are refreshed after four minutes, leaving margin before Agora's
five-minute Start deadline. The worker checks the persisted auction and channel
while claiming Start and immediately before sending it. The claim is committed
before the network call. An auction can still end after the final check while
Start is in flight. A returned SID is saved and the next reconciliation stops it.

| State | Reconciliation |
| --- | --- |
| `pending`, `acquired` | Acquire a resource or claim Start while eligible. Ended auctions skip Start. |
| `starting` | In-flight Start. An abandoned claim is flagged after three minutes. |
| `start_unknown` | Preserve the resource, channel and UID for operator investigation. |
| `recording` | Query while active. Persist completion and prioritize the first Stop after auction end. |
| `stopping` | Retry Stop against the same SID and resource, with a durable in-flight lease and exponential backoff capped at one hour. |
| `processing` | Check the provider-confirmed upload manifest against private storage. |
| `ready` | List available MP4s for the organizer before expiry. |
| `deleted` | Retain the audit row and verify the prefix periodically for late arrivals. |

A missing Query worker can indicate failover. Query backoff has no effect on the
first Stop. An ambiguous or incomplete Stop keeps replay unavailable. When
Agora confirms upload, all listed playable MP4 segments must be present and
non-empty before replay is ready. This verifies the expected object set.
Composite Stop can report `backuped` when some TS files are in Agora fallback
storage. Its final MP4 manifest still has to match private storage in full.
Controlled acceptance must also check actual playback. Historical ready rows
without a manifest can use matching SID/channel media in their own prefix.
HLS artifacts stay private and are included in cleanup.

Agora documents the [Start deadline](https://docs.agora.io/en/api-reference/api-ref/cloud-recording/start),
[Stop status and upload manifest](https://docs.agora.io/en/api-reference/api-ref/cloud-recording/stop),
[response codes](https://docs.agora.io/en/api-reference/api-ref/cloud-recording/status-codes),
and [failover notifications](https://docs.agora.io/en/realtime-media/cloud-recording/build/handle-events/receive-notifications).

The recording REST client verifies TLS, refuses redirects, and uses a
three-second connection timeout. The total deadline is 10 seconds for readiness,
Acquire, Start and Query and 25 seconds for synchronous Stop. Reconciliation
backs off retryable operations between jobs. A Start with an ambiguous outcome
keeps its original claim for operator recovery.

## Configuration and operations

Use `.env.example` and supply values through deployment secrets. The recording
flags default to off and the configured driver defaults to mock.

| Variable | Purpose |
| --- | --- |
| `AGORA_RECORDING_ENABLED=false` | Master switch for reconciliation, recording provider calls and replay. |
| `AGORA_RECORDING_DRIVER=mock` | Mock uses private local storage and never calls Agora or creates synthetic playable media. Use `agora` for provider recording. |
| `AGORA_RECORDING_LIVE_ENABLED=false` | Enables live provider operations and access to configured live recording storage. Keep enabled during a live drain. |
| `AGORA_RECORDING_DRAIN_ONLY=false` | Set true to pause discovery, Acquire and Start, including previously queued jobs. Query, Stop, upload checks, replay and expiration continue. |
| `AGORA_RECORDING_QUEUE=recordings` | Queue listened to by the recording worker. |
| `AGORA_RECORDING_UID=4294967294` | Numeric RTC UID reserved for recording. Confirm it does not collide with any existing participant. |
| `AGORA_RECORDING_STORAGE_REGION` | Agora's numeric AWS region code for the recording bucket. |
| `AGORA_RECORDING_S3_LIFECYCLE_CLEANUP=false` | Enable only after provisioning bucket lifecycle coverage. It limits repeat sweeps of successfully verified S3 tombstones to 72 hours past playback expiry. |

Supply `AGORA_APP_ID` and `AGORA_APP_CERTIFICATE` from the RTC project and
`AGORA_CUSTOMER_ID` and `AGORA_CUSTOMER_SECRET` from Agora REST credentials.
Enable Cloud Recording and confirm billing for that project. Confirm the channel
uses live broadcast profile and numeric UIDs. The existing RTC token lifetime is
24 hours. Supply `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`,
`AWS_DEFAULT_REGION` and `AWS_BUCKET` for the real recording bucket. Leave
custom S3 endpoints unset for Agora recordings. Set `APP_URL` to the external
HTTPS origin for signed URLs and keep the deployment's `APP_KEY` stable.

Use the standard AWS S3 endpoint with a private bucket and Block Public Access.
Install from the lock file in the release build. Laravel 8.83.29 uses Flysystem
1.1.10 and the Flysystem S3 adapter 1.0.30. The locked AWS SDK is 3.384.8.
The AWS credentials configured here serve both the application and the Agora
uploader. Scope `s3:ListBucket` to `recordings/agora/` and grant `s3:GetObject`,
`s3:DeleteObject` and `s3:PutObject` on objects under that prefix. Confirm any
required encryption and multipart permissions with the bucket's policies. Use an
unversioned recording bucket or explicitly expire noncurrent versions and delete
markers. Include lifecycle handling for incomplete multipart uploads and late
uploads. Application cleanup verifies that current objects are gone.

Run the existing scheduler every minute and supervise a worker on the recording
queue. The job timeout is 60 seconds. Queue visibility / `retry_after` must exceed
that timeout (the Laravel queue config uses 90 seconds). Use a shared atomic cache
such as Redis for scheduler overlap and worker locks. The worker lock lasts 180
seconds and database claims protect Start and Stop if that lock is lost.

For drain or resume, update deployment settings, rebuild Laravel's configuration
cache and restart all long-running workers and scheduler processes. Old workers
retain their loaded configuration. Allow in-flight requests to conclude and verify
the deployment has converged before relying on drain. On resume, expired Acquire
resources are replaced for still-eligible auctions. Ended auctions cannot Start.

The master switch is an emergency local shutdown. It also stops recovery,
expiry sweeps and replay. If it is disabled while Agora has active sessions,
use Agora operations to confirm and terminate them and arrange storage cleanup
before removing configuration. For a normal rollback, drain first, verify sessions
and cleanup obligations, and keep the recording tables and worker available until
obligations are resolved. Apply schema changes before starting the new worker.
The nullable playback manifest migration preserves existing recording rows.

## Recovery and monitoring

Monitor queue lag, failed jobs, `start_unknown`, repeated `stopping`,
`recording_playback_manifest_unusable`, processing delays and deletion failures.
Use internal auction IDs and sanitized diagnostic codes. Telescope excludes
recording client requests and replay traffic. Redact replay query strings and
redirect locations in proxy or APM logs, and keep provider payloads out of logs.

For `start_unknown`, use Agora operations/support to locate the original task
with its stored project, resource ID, channel and UID. Confirm the identity
before restoring a genuine SID through an approved database change or stopping
the remote task through provider operations. Keep ambiguous rows fenced from
Start. An arbitrary SID or an automatic state reset could create a second
billable session. Agora documents [recovery after an application crash](https://docs.agora.io/en/api-reference/faq/integration/abnormal_exit).

For repeated Stop failures, identify the exact provider session and verify its
remote status. Leave retries enabled while Stop is required. An absent worker or
visible object alone cannot certify a completed upload. If the Stop response was
lost and later Stop calls cannot return a manifest, obtain authoritative upload
completion and the matching final manifest from Agora operations/support. A
trusted operator can place that evidence in `upload-completion.json` directly
under the session's private recording prefix. Use a JSON object with the
recording's `sid` and a `serverResponse` containing `uploadingStatus: "uploaded"`
and the complete Agora `fileList` array. Keep write access to the recovery
object restricted to trusted principals. The next due reconciliation can use
the evidence after an inconclusive Stop. Replay becomes available once every
listed MP4 exists and has positive size. Reconciliation keeps cleanup
independent of Stop retry state.

Query and Stop use the original Agora project and session identifiers even if
S3 upload credentials are being repaired. Storage checks continue to require
the original bucket and recording prefix.

## Replay and retention

`GET /api/live/replay/{id}` returns the existing `urls` and `expires_at` payload for
the authenticated organizer of a completed auction. Unavailable or expired media
returns 410. Storage communication failures return 503. MP4 URLs use provider
timestamps where available and deterministic segment order otherwise. Replay
responses and redirects use private, no-store caching.

Flutter must send the existing `Authorization: Bearer` and `x-api-key` headers
on each application playback URL, preserve the signed query verbatim, then follow the HTTPS 302 to
S3 for a live recording. The S3 request uses the presigned query for authorization.
Keep the application's bearer token on the application origin. Preserve Range
requests for seeking and renew URLs through the organizer API as needed while
replay remains available. A redeemed URL cannot extend the original five-minute
application deadline or the 48-hour replay deadline.

Retention starts at the persisted auction completion time and is fixed for 48
hours. For deleted auctions without a recorded completion timestamp, cleanup
uses the first reconciliation that observes deletion. Playback expires
immediately. The worker removes media under the validated recording prefix
and verifies deletion. Failed sweeps back off independently of provider
operations. Successful tombstone sweeps repeat hourly to catch late objects.

## Isolated verification and controlled live acceptance

For local verification, point `APP_CONFIG_CACHE` at a nonexistent isolated path
and verify the bootstrapped connection is SQLite `:memory:` with no persistent
database URL. Use array cache/session, a synchronous queue, fake disks and fake
HTTP. Run `php vendor/bin/phpunit --do-not-cache-result tests/Feature/Services/AuctionRecordingTest.php`
and the relevant lifecycle regression suites. A mock auction needs an explicit
test MP4 fixture to exercise replay.

1. Verify the locked dependencies and run `composer audit --locked` in the staging
   runtime before enabling Agora. Review existing security advisories with the
   deployment owner. Back up the staging
   database, apply additive schema changes, and verify mock end-to-end behavior.
2. Confirm the dedicated private bucket, permissions, Agora project/billing,
   UID, numeric region code and supervised queue. Limit the test to one owned
   auction and a short broadcast with non-sensitive test content.
3. Set the staging live flags after approval, rebuild configuration and restart
   workers. Start the auction and verify one resource/SID and one active
   recorder. Confirm billing records and the expected private recording prefix.
   Then enable drain, restart processes and verify the session still reconciles.
4. End the auction. Verify Stop, completion time, the final MP4 manifest, and
   private uploads. Exercise Flutter playback, seek/Range behavior, denied
   cross-organizer access, signed TTL and unauthenticated requests.
5. If the recorder persists unexpectedly, use the verified session IDs in
   Agora operations to Stop it and confirm billing ends. Capture sanitized
   diagnostics and keep drain enabled during investigation.
6. Confirm replay expires at the original 48-hour deadline and verify the
   staging prefix is empty after the application sweep. Keep the bucket
   lifecycle rules in effect for delayed objects and versions.
