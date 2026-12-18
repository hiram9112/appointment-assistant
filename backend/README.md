# Appointment Assistant Backend

Laravel application core for Appointment Assistant.

## Stack

- PHP 8.3+
- Laravel 13
- PostgreSQL
- Redis
- Laravel Queues backed by Redis
- PHPUnit
- Laravel Boost

## Local setup

### 1. Start infrastructure

PostgreSQL and Redis are provided by the repository-level Docker Compose configuration.

From the repository root:

```bash
docker compose up -d
```

Check that both services are healthy:

```bash
docker compose ps
```

### 2. Configure the development environment

From `backend/`:

```bash
cp .env.example .env
```

Configure the PostgreSQL connection in `.env` using the local development values defined by the repository Docker Compose configuration.

The application expects:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
```

Set `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` to match the local PostgreSQL service configuration.

Redis uses the local service exposed by Docker Compose.

### 3. Install and initialize the backend

```bash
composer setup
```

This installs Composer dependencies, generates the application key and runs the development database migrations.

The command assumes the local environment and database connection have already been configured correctly.

## Testing environment

Backend tests use a PostgreSQL database separate from the development database.

Create the testing database once from the repository root:

```bash
docker compose exec postgres \
  psql -U appointment_assistant \
  -d appointment_assistant \
  -c "CREATE DATABASE appointment_assistant_test;"
```

Then, from `backend/`:

```bash
cp .env .env.testing
```

Set:

```env
APP_ENV=testing
DB_DATABASE=appointment_assistant_test
```

`.env.testing` is local-only and is not committed to Git.

Automated tests prepare their required database state through Laravel's testing infrastructure.

## Development

Start the Laravel development server from `backend/`:

```bash
php artisan serve
```

For remote n8n access to the local Laravel server, follow the
[development SSH reverse tunnel procedure](../integrations/n8n/README.md#development-ssh-reverse-tunnel).
Outbound Calendar synchronization and the intended production deployment do
not require the tunnel.

### Redis workers and scheduler

After running the backend migrations, start these processes in separate
terminals from `backend/`:

```bash
composer dev:worker           # Conversation queue (default unless REDIS_QUEUE is set)
composer dev:whatsapp-worker  # whatsapp-delivery queue
composer dev:calendar-worker  # calendar-sync queue
composer dev:scheduler        # Conversation, WhatsApp and Calendar reconciliation
```

For WhatsApp, run the Conversation and WhatsApp workers and follow the
[n8n runbook](../integrations/n8n/README.md#import-and-configure) to configure the workflows.
The [S13 runtime approval](../docs/plans/v1/slices/S13-whatsapp-transport.md#local-runtime-verification)
covers this development setup and the reconciliation, timeout, claim and retry
settings below.

The CLI PHP runtime needs `pdo_pgsql`, `redis`, and `pcntl`. Use the same `.env`
for inbound processing, the workers, and the scheduler. Keep
`QUEUE_CONNECTION=redis` and `CACHE_STORE=redis`, and point `DB_*`, `REDIS_HOST`
and `REDIS_PORT` at the local Compose services. If you set `REDIS_QUEUE`,
use a name distinct from `whatsapp-delivery` and `calendar-sync` and use the same value across the
backend processes. For live generation, set `OPENAI_API_KEY` with
`AI_PROVIDER=openai`; automated tests fake the provider.
After changing `.env` or backend code, clear any cached configuration
(`php artisan config:clear`) and restart the workers and scheduler.

| Conversation runtime boundary | Default |
| --- | --- |
| AI SDK timeout per provider request | 60 seconds |
| Entire conversation Job and local worker timeout | 240 seconds |
| Redis reservation (`REDIS_QUEUE_RETRY_AFTER`) | 270 seconds |
| PostgreSQL processing and finalization claim lease | 300 seconds |
| Normal attempts per turn (`CONVERSATION_MAX_ATTEMPTS`) | 3 |
| Retry delays after reported failures (`CONVERSATION_RETRY_DELAYS_SECONDS`) | 30 seconds, then 120 seconds |
| Retry delay after a recorded finalization failure (`CONVERSATION_FINALIZATION_RETRY_SECONDS`) | 120 seconds |
| Scheduler interval / `CONVERSATION_RECONCILIATION_BATCH_SIZE` | Every minute / 100 eligible Conversations per tick |

Keep the worker timeout below the Redis reservation and PostgreSQL claim lease;
use the default `240 < 270 < 300` seconds locally. A turn can make several
provider requests for tool use, so the worker can interrupt a turn before the SDK
finishes all its steps. Laravel allows one execution per Job delivery payload;
fresh Jobs from reconciliation use the same durable turn budget in PostgreSQL.

Every minute, `conversation:reconcile` checks PostgreSQL and requeues up to
the configured batch size of eligible Conversations. Redis cache holds the
overlap lock and the temporary scan cursor. Each scan cycle covers a fixed
range of inbound IDs; losing the cursor restarts the scan in PostgreSQL.
Normal processing stops at exhaustion. Finalization can accept a deterministic
reply from the turn's verified Appointment result, or a neutral reply if there
is no result. Finalization does not call the model.

### WhatsApp delivery timings

| WhatsApp runtime boundary | Default |
| --- | --- |
| n8n HTTP Request to Meta Graph API | 20 seconds; one request per authorized attempt |
| Laravel HTTP request to n8n | 10 seconds to connect, 30 seconds total; no HTTP retry |
| Delivery Job and dedicated worker timeout | 240 seconds; one execution per Job payload |
| Shared Redis reservation (`REDIS_QUEUE_RETRY_AFTER`) | 270 seconds |
| PostgreSQL delivery claim lease | 300 seconds |
| `WHATSAPP_DELIVERY_MAX_ATTEMPTS` | 3, including the initial attempt |
| `WHATSAPP_DELIVERY_RETRY_DELAYS_SECONDS` | 30 seconds, then 120 seconds after a proven temporary rejection |
| `WHATSAPP_DELIVERY_UNCERTAINTY_SECONDS` | 180 seconds from entry into `uncertain`; no automatic resend |
| `WHATSAPP_DELIVERY_RECONCILIATION_BATCH_SIZE` | Up to 100 records per reconciliation phase, every 30 seconds |

Keep the Graph request and n8n/proxy overhead within Laravel's 30-second HTTP
budget. The local outbound limits are `20 < 30 < 240 < 270 < 300` seconds:
Graph request, Laravel HTTP, Job/worker, Redis reservation, then delivery
claim. Verify the deployed proxy and n8n return path fit that budget and do not
automatically retry the outbound POST. The scheduler requeues eligible work
from PostgreSQL; an expired `sending` claim becomes `uncertain` even if the
worker may have stopped before calling n8n. The next eligible scan applies
the persisted retry or uncertainty deadline; the deadlines do not guarantee
an exact dispatch time.

### Calendar synchronization and recovery

Follow the [n8n Calendar runbook](../integrations/n8n/README.md#google-calendar-synchronization)
to configure the workflow and Google OAuth credential. Map each participating
Professional's `google_calendar_id` to the exact secondary calendar ID shown
in Google Calendar settings. Configure Laravel with the workflow's HTTPS
Production URL and the matching dedicated token:

```dotenv
GOOGLE_CALENDAR_SYNC_ENABLED=false
N8N_GOOGLE_CALENDAR_SYNC_URL=https://n8n.example.invalid/webhook/appointment-assistant/google-calendar/sync
LARAVEL_TO_N8N_CALENDAR_TOKEN=
```

Keep the gate off until provider configuration is complete for the target
environment and the Developer is ready for controlled live verification.
Disabled or invalid configuration leaves obligations in PostgreSQL without
using attempts. See the [Calendar verification record](../integrations/n8n/README.md#calendar-verification-record)
for live results and accepted verification limitations.
Apply the migrations, reload Laravel configuration and restart long-running
processes after changing these values. Use `composer dev:calendar-worker` and
`composer dev:scheduler` in separate terminals; `php artisan schedule:list`
shows the Calendar scan.

The Calendar Job runs once per queue delivery and has a 240-second timeout.
Keep that timeout below the shared Redis reservation (`REDIS_QUEUE_RETRY_AFTER`,
270 seconds), and keep the reservation below the Calendar claim lease
(`CALENDAR_SYNC_CLAIM_SECONDS`, 300 seconds). A Calendar run allows up to 210
seconds of execution with a deadline of at most 30 seconds per provider
operation. The `calendar:sync:scan` scheduler task runs every minute and
requeues up to `CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE` (100) pending, due or
expired-claim records. The default budget is three attempts per revision, with
retry eligibility after 30 seconds and then 120 seconds. Provider retry delays
are stored separately for the affected Appointment synchronization and remain
in force across revisions and after the automatic attempt budget is exhausted.
A scheduler tick and a worker are still needed after the eligibility time.
Appointments without a configured Professional calendar stay pending;
cancellation can still clean up a previously known event.

To initialize future confirmed Appointments without synchronization records,
preview a page first. The command reports missing or inconsistent audits and
uses the latest persisted audit ID when it matches the confirmed lifecycle
state. Rerunning the command leaves existing sync records in place. If it
prints `--after-id`, carry that cursor into the next page; omit the cursor to
revisit earlier records after investigation.

```bash
php artisan calendar:sync:initialize --dry-run --limit=100 --no-interaction
php artisan calendar:sync:initialize --limit=100 --no-interaction
```

For a Calendar incident, inspect `appointment_calendar_syncs` by
`appointment_id`. Correlate `desired_audit_id`, `claimed_audit_id`,
`attempt_count`, `claimed_until`, `next_attempt_at`, `provider_retry_until` and
`last_error` with the structured Calendar warnings. Transport warnings include
the operation ID, provider status when known, and a normalized reason. If
`in_flight_operation` is set, use its operation ID, timing, exact calendar/event
IDs and expected ETag to investigate the provider result and ownership. Check
for access failures or external moves before interpreting a missing event.
An exact cancelled event still needs verified ownership and calendar access.
A correlated `deadline_elapsed` from pre-dispatch validation is retryable.
A timeout after possible dispatch, an absent read or an unchanged ETag alone
cannot settle an uncertain mutation.

Once access or routing is corrected or the provider outcome can be verified,
reconcile the selected Appointment (replace `123` with its ID):

```bash
php artisan calendar:sync:reconcile 123 --no-interaction
```

This also checks already-synchronized records for drift. It respects active
claims, revision backoff, provider retry delays and provider ownership checks.
If it still reports an unresolved mutation or an ownership conflict, keep the
evidence and investigate the exact provider resource. Do not clear the claim or
the operation descriptor, replay a mutation, or create a replacement manually.

### Inspect and troubleshoot recovery

From `backend/`, `php artisan schedule:list` should show `conversation:reconcile`
every minute and `whatsapp:delivery:reconcile` every 30 seconds. When run
manually, `php artisan schedule:run` keeps running through the current minute
to handle the sub-minute repeat. Keep the workers running to consume the
queued work. `php artisan queue:failed` lists failed Laravel Job deliveries;
inspect `ai_turns` or `whatsapp_message_deliveries` for the durable state and
attempt budget.

Inspect a turn in the relevant PostgreSQL database. For the local development
database, run `docker compose exec postgres psql -U appointment_assistant -d appointment_assistant`
from the repository root, then replace `123` with the turn ID:

```sql
SELECT id, inbound_message_id, assistant_message_id, state, attempt_count,
       claimed_until, next_attempt_at, failure_classification, failure_reason,
       fallback_used, terminal_at, terminal_reason, diagnostics
FROM ai_turns
WHERE id = 123;
```

- **Committed inbound, no worker activity:** Check the Laravel log for
  `Conversation processing job could not be queued.`, confirm Redis is
  reachable, and check that the worker and scheduler use the same configuration.
  Once both processes are running, the scheduler can rediscover the pending turn.
- **Interrupted worker or retry backoff:** Restart the worker if it exited.
  The earliest unfinished turn for that participant must be due and any claim
  lease must expire before an eligible scheduler scan can recover it.
- **Exhausted or interrupted finalization:** `failure_resolution_pending` and
  `resolving_failure` still need a reply or a durable disposition. Check the
  lease, next attempt time, and `diagnostics.finalization`; restore PostgreSQL
  if persistence is failing. Check `fallback_used` and `assistant_message_id`
  for accepted replies, or `terminal_reason` for `closed_without_response`.
  `diagnostics.attempts` preserves the original failures even after fallback.
- **Scheduler stopped during a scan:** Its overlap lock expires after five
  minutes. If no scan is running, `php artisan schedule:clear-cache` can clear
  a stale lock before the next tick.

Use scheduled reconciliation for recovery; resetting attempt counts, editing
claims, or replaying Appointment writes can bypass safeguards.

### Inspect WhatsApp incidents and resume a suspended integration

Use the PostgreSQL connection for the affected backend. This query shows the
original incident, whether Conversation interruption has committed, and the
authoritative Appointment outcome when the failed reply belongs to a confirming
turn. To inspect an active delivery or correlate an n8n execution, replace the
`WHERE` clause with a filter on `d.id`, `d.attempt_id` or `d.provider_message_id`.
The query does not expose message text or participant identifiers.

```sql
SELECT d.id AS delivery_id, e.business_id, e.phone_number_id, e.conversation_id,
       d.ai_turn_id, d.attempt_id, d.provider_message_id, d.state, d.attempt_count,
       d.claimed_until, d.next_attempt_at, d.uncertain_until, d.accepted_at,
       d.provider_error_code, d.terminal_reason,
       d.terminal_at, d.terminal_handled_at, d.delivered_at,
       CASE
           WHEN outcome.id IS NOT NULL THEN 'appointment_result'
           WHEN request.id IS NOT NULL THEN 'confirmation_request'
           WHEN d.ai_turn_id IS NULL THEN 'unsupported_message_reply'
           ELSE 'informational_reply'
       END AS reply_kind,
       outcome.result->>'outcome' AS appointment_outcome,
       outcome.result->'appointment'->>'id' AS appointment_id
FROM whatsapp_message_deliveries AS d
JOIN whatsapp_inbound_events AS e ON e.id = d.inbound_event_id
LEFT JOIN appointment_proposals AS outcome ON outcome.confirming_turn_id = d.ai_turn_id
LEFT JOIN appointment_proposals AS request ON request.confirmation_request_message_id = d.assistant_message_id
WHERE d.terminal_at IS NOT NULL AND d.terminal_reason <> 'conversation_interrupted'
ORDER BY d.terminal_at DESC, d.id DESC
LIMIT 100;
```

An empty `terminal_handled_at` means scheduled reconciliation still needs to
finish the interruption. `uncertainty_expired` means the provider outcome was
unknown at the deadline. Later provider evidence can update the delivery state
and timestamps; the original incident and interruption remain recorded.
If an Appointment committed before its reply could be saved, inspect
`appointment_proposals.result` for the affected Conversation. That result is
the recorded outcome of the confirming turn.

For pending work, verify the `whatsapp-delivery` worker and the 30-second
schedule. For a failed inbound forwarding execution, use the [n8n replay
procedure](../integrations/n8n/README.md#replay-a-failed-inbound-execution).
Outage recovery for outbound sends uses the PostgreSQL state and scheduled
reconciliation; never replay an outbound execution from n8n.

Correlated Meta errors `190`, `131031`, and `133010` on Customer replies
suspend work for the corresponding phone-number ID. Inspect the active
suspensions and their triggering deliveries:

```sql
SELECT phone_number_id, delivery_id, provider_error_code, suspended_at
FROM whatsapp_channel_suspensions
ORDER BY suspended_at DESC;
```

Repair and verify the provider credentials, account, or phone-number
configuration before resuming.
See the [Meta credential diagnosis and replacement procedure](../integrations/n8n/README.md#meta-system-user-access-token).
**[Developer]** From `backend/`, using the affected environment, run:

```bash
php artisan whatsapp:resume '<phone_number_id>' --no-interaction
```

The next scheduler ticks recover eligible work for that phone number. Work
already closed by an interruption is not replayed; a new inbound message can
start a fresh Conversation.

### Inspect Professional WhatsApp notifications

Keep `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false` until the Developer
deploys the template-capable n8n workflow, verifies the approved templates,
and configures authorized recipients. While disabled, Laravel still records
notification obligations but does not authorize sends.

Use the Appointment ID to inspect its notification history in PostgreSQL:

```sql
SELECT d.id AS delivery_id, a.id AS audit_id, a.action, d.professional_id,
       d.phone_number_id, d.template_name, d.template_language, d.state,
       d.attempt_count, d.attempt_id, d.provider_message_id, d.claimed_until,
       d.next_attempt_at, d.uncertain_until, d.accepted_at, d.delivered_at,
       d.provider_error_code, d.terminal_reason, d.terminal_at
FROM whatsapp_message_deliveries AS d
JOIN appointment_audits AS a ON a.id = d.appointment_audit_id
WHERE d.source = 'professional' AND a.appointment_id = 123
ORDER BY a.id, d.professional_id;
```

`accepted_at` records provider acceptance; `delivered_at` records confirmed
delivery evidence. Pending rows can be waiting on an earlier unresolved
row for the same Appointment and Professional, or on an existing sender
suspension. The existing reconciler picks up eligible successors and retries.
Terminal records are not replayed by correcting configuration, and later
provider evidence may update the outcome while preserving the terminal reason.
`terminal_handled_at` is for Customer Conversation interruption and does not
apply here. For authorized investigations, the exact outbound destination and
body parameters are stored in `recipient_phone` and `template_parameters`;
those fields contain personal information.

### Review legacy proactive template deliveries before enabling sends

Keep `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false` and
`WHATSAPP_CUSTOMER_REMINDERS_ENABLED=false`. After deploying the updated
backend in each environment, check for deliveries that still have the
previous `es` language snapshot. The send path forwards the stored
language unchanged, including on retries.

```sql
SELECT id, source, appointment_audit_id, professional_id, scheduled_at,
       state, attempt_count, attempt_id, next_attempt_at, claimed_until,
       uncertain_until, provider_message_id, accepted_at, delivered_at,
       terminal_at, terminal_reason
FROM whatsapp_message_deliveries
WHERE source IN ('professional', 'customer_reminder') AND template_language = 'es'
ORDER BY source, appointment_audit_id, id;
```

Keep the original snapshot, attempt history and provider evidence. Leave
accepted, delivered and terminal rows alone. Let in-flight or uncertain
attempts resolve through callbacks or normal reconciliation; never replay
them. Before enabling the relevant gate, obtain Developer approval to
record a terminal disposition for remaining rows that were never attempted
or are retryable after a confirmed rejection. Recheck the state under a
row lock and record the reason in the delivery lifecycle metadata only.
Repeat the inventory before enabling sends. An unresolved Professional row
can block later notifications for the same Appointment and Professional.

There is no supported replacement for the same audit and Professional, or
for the same reminder audit. New Appointment changes generate `es_ES`
snapshots under the normal eligibility rules. Reminders for obsolete
schedules or Appointments that have already started are not sent.

## Tests

Run the backend test suite:

```bash
composer test
```

If Composer stops the suite at its process timeout, run
`COMPOSER_PROCESS_TIMEOUT=0 composer test`.

Tests must use a dedicated testing database rather than the development database.
Concurrent test runs need separate databases because the tests rebuild the schema.

To repeat the Redis/PostgreSQL recovery scenarios with provider fakes:

```bash
vendor/bin/phpunit --filter='test_scheduler_(recovers_|exhausts_failed_generation)'
```

The crash tests start and terminate actual Redis workers on isolated test queues
and advance the test clock to lease expiry without waiting in real time.

Run the S13 runtime test on its own with
`vendor/bin/phpunit tests/Feature/WhatsAppRuntimeTest.php`. It exercises both
Redis queues and the sub-minute scheduler against PostgreSQL with faked AI
and n8n responses, including an ambiguous send and duplicate replay after a
committed Appointment cancellation.

### Conversation retry lifecycle

| State | Meaning |
| --- | --- |
| `failure_resolution_pending` | Normal processing will not retry; finalization is still needed. |
| `resolving_failure` | A finalization claim owns the turn and cannot authorize AI tools. |
| `closed_without_response` | A durable disposition closed the turn without accepting an assistant message. |

The retry lifecycle migration installs these states and adds retry metadata to
existing AI turns. Pre-S12A turns retain their states and associations; processing,
failed, and completed turns start with one recorded attempt because earlier
attempt totals cannot be reconstructed. Rollback drops the retry metadata, maps
unresolved work to `failed` and clears its claims, and maps turns closed without
a response to `superseded` so they are not reopened.

`claimed_until` is a takeover eligibility threshold, not an authorization deadline.
An unchanged owner may still complete, fail, or perform an authorized operation after
lease expiry. A new claim token, released claim, or replacement Conversation fences
the old owner; elapsed time alone does not. The same rule applies to finalization.

Recoverable reported failures retry after the configured delay measured from failure
recording. For interrupted processing, the failure time is unknown: takeover requires
both lease expiry and the configured minimum spacing since the persisted claim time
(`max(claimed_until, claimed_at + retry_delay)`). The default 300-second lease already
exceeds the default 30/120-second delays, so recovery remains eligible at lease expiry.
Shorter leases or longer configured delays still enforce progressive spacing.
Repeated scans do not restart this wait or consume attempts. Exhausted processing
can enter finalization at lease expiry without another model attempt or generation
backoff.

`conversation.processing.retry_delays_seconds` must be a non-empty list of positive
integer seconds. Invalid configuration falls back to `[30, 120]`, preserving durable
failure recording and a bounded retry budget.

The current single-provider processing path treats provider authentication/permission
errors (HTTP 401/403) and SDK insufficient-credit errors as non-recoverable: another
unchanged request cannot repair credentials, access, or funding. These await
finalization rather than more model attempts. Rate limits, overload, connection
failures, and unknown errors retain bounded recovery. `LogicException` is not a
blanket permanent-failure category: existing identity checks deliberately allow
retry after authoritative identity state is repaired, without exposing protected
context while identity remains invalid.

## Code style

Format backend PHP code with Laravel Pint:

```bash
./vendor/bin/pint
```

## Laravel Boost

Laravel Boost is installed as a development dependency and provides Laravel-specific MCP tooling, guidelines and skills for supported coding agents.

Project-specific backend rules are stored under:

```text
.ai/rules/
```

Generated Boost skills under `.agents/` are not committed to Git.

After a relevant Laravel or Boost update, Boost resources can be regenerated with:

```bash
php artisan boost:update
```

Boost resources do not need to be regenerated during normal slice implementation unless the relevant tooling or dependencies change.
