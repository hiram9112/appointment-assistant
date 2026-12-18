# S16 — Google Calendar synchronization

**Status:** Done\
**Depends on:** S05, S07, S08, S09, S13  
**Covers:** FR-09; BR-10; BR-12

## Goal

Reflect authoritative Appointment state in the Business operational Google Calendar through durable, asynchronous and recoverable synchronization.

Support individual Professional calendars and a combined Business schedule without duplicating Appointment representations.

## Implementation constraints

- PostgreSQL remains authoritative for Appointment state.
- Synchronization is unidirectional from Laravel to Google Calendar.
- Laravel owns synchronization decisions, state, retries and recovery. n8n handles provider-specific transport.
- Synchronize the latest authoritative Appointment state instead of replaying historical operations.
- Reuse the implementation patterns established in S12–S15 where appropriate, without coupling Calendar synchronization to WhatsApp delivery infrastructure.
- Calendar failures must not interrupt Conversations, WhatsApp deliveries or committed Appointment operations.
- The integration must remain disabled by default until the Developer completes provider configuration.
- No Google-to-Laravel synchronization, attendance interface, administrative panel, historical backfill, generic integration framework or public demo implementation is required.
- Future isolated demo operations must not trigger real provider effects.

Consult FR-09, BR-10, BR-12, the applicable architecture sections and ADR-0001, ADR-0002, ADR-0005 and ADR-0006.

Follow `AGENTS.md` and applicable nested repository instructions.

## Existing implementation

The planning inspection identified:

- `CreateAppointment`, `RescheduleAppointment`, `CancelAppointment` and `RecordAppointmentAttendance` persist Appointment changes and audits within PostgreSQL transactions.
- `AppendAppointmentAudit` returns the persisted audit.
- `Appointment` stores start/end times and buffer snapshots.
- `RecordProfessionalNotifications` and `RecordCustomerReminders` establish the existing Appointment side-effect integration pattern.
- `WhatsAppDeliveryReady`, `ReconcileWhatsAppDeliveries`, `WhatsAppDeliveryLifecycle` and `N8nWhatsAppTransport` provide relevant implementation references.
- `AiTurnCoordinator` may execute Appointment capabilities within an outer transaction.
- The existing n8n workflow test suite and CI job support automated integration contract validation.

Verify these findings against the current implementation before making changes.

---

# Task 1 — Calendar configuration and persistence

## Goal

Establish Professional calendar routing and durable synchronization state.

## Implementation

### Professional calendar configuration

Add nullable `professionals.google_calendar_id`.

Each configured Professional has one independent secondary Google Calendar owned by the Business account.

- Calendar IDs must be unique when configured.
- Treat IDs as opaque provider identifiers. Do not accept the `primary` alias.
- Exclude routing information from customer-facing serialization and AI capability results.
- Missing calendar configuration must not invalidate Appointment operations.

The Business can display all Professional calendars together through Google Calendar. Do not create a separate combined calendar.

### Synchronization persistence

Introduce `AppointmentCalendarSync` and `appointment_calendar_syncs`.

Maintain at most one synchronization record per Appointment.

Conceptual persistence fields:

| Field                  | Purpose                                 |
| ---------------------- | --------------------------------------- |
| `id`                   | Internal identifier                     |
| `appointment_id`       | Unique Appointment reference            |
| `desired_audit_id`     | Latest authoritative revision           |
| `last_synced_audit_id` | Last successfully synchronized revision |
| `calendar_id`          | Current or allocated external calendar  |
| `event_id`             | Current or allocated external event     |
| `etag`                 | Last known provider resource version    |
| `representation_state` | `absent`, `allocated` or `present`      |
| `state`                | Synchronization processing state        |
| `claim_token`          | Current execution ownership             |
| `claimed_until`        | Claim lease expiration                  |
| `claimed_audit_id`     | Revision being processed                |
| `attempt_count`        | Durable retry accounting                |
| `next_attempt_at`      | Retry eligibility                       |
| `in_flight_operation`  | Unresolved external mutation metadata   |
| `last_synced_at`       | Last successful synchronization         |
| `last_error`           | Sanitized failure diagnostics           |

Include standard persistence timestamps and any minimal additional metadata required by the approved recovery behavior.

Synchronization states:

| State     | Meaning                                                                  |
| --------- | ------------------------------------------------------------------------ |
| `pending` | Synchronization is required.                                             |
| `syncing` | An execution owns the synchronization claim.                             |
| `synced`  | The desired representation has been established.                         |
| `failed`  | Automatic recovery is exhausted or operational intervention is required. |

The external representation state is independent of the processing state. A cancelled Appointment may be successfully synchronized without an external event.

The unresolved operation descriptor must preserve operation identity, operation type, target calendar/event, audit reference, expected ETag when applicable and execution timing.

Do not store complete event payloads, duplicate Appointment snapshots or credentials in the synchronization record.

Enforce appropriate foreign keys, uniqueness, state consistency and reconciliation indexes. Audit references must belong to the associated Appointment.

### Integration configuration

Introduce `config/calendar_sync.php` and corresponding `.env.example` entries.

Initial defaults:

```dotenv
GOOGLE_CALENDAR_SYNC_ENABLED=false
N8N_GOOGLE_CALENDAR_SYNC_URL=
LARAVEL_TO_N8N_CALENDAR_TOKEN=
CALENDAR_SYNC_MAX_ATTEMPTS=3
CALENDAR_SYNC_RETRY_DELAYS_SECONDS=30,120
CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE=100
CALENDAR_SYNC_CLAIM_SECONDS=300
```

Validate configuration following existing project conventions.

Do not include real calendar IDs or credentials in committed configuration or fixtures.

## Acceptance criteria and tests

Cover:

- Optional Professional routing and non-null uniqueness.
- Invalid routing and exclusion from customer-facing results.
- One synchronization record per Appointment.
- Valid audit relationships and synchronization state constraints.
- Persistence of external identities, claims and unresolved operation metadata.
- Migration compatibility with existing Appointments.
- Disabled integration defaults and invalid configuration.

Do not integrate Appointment operations or contact external providers in this task.

---

# Task 2 — Appointment lifecycle integration

## Goal

Register synchronization obligations atomically with authoritative Appointment changes.

## Implementation

Introduce a small application component, conceptually `RecordAppointmentCalendarSync`, receiving the persisted Appointment audit.

Integrate it into the existing authoritative capabilities after audit persistence.

| Capability                        | Behavior                          |
| --------------------------------- | --------------------------------- |
| `CreateAppointment`               | Register initial synchronization. |
| Effective `RescheduleAppointment` | Advance desired revision.         |
| `CancelAppointment`               | Advance desired revision.         |
| `RecordAppointmentAttendance`     | Advance desired revision.         |

Use the persisted audit ID as the revision reference.

Do not introduce a separate Appointment version counter.

Registration must:

- Create or update the single synchronization record.
- Preserve the existing external identity and unresolved operation metadata.
- Preserve an active claim when a newer revision is registered.
- Make previously synchronized or failed records eligible for the new revision.
- Avoid resetting processing metadata when the same revision is registered again.

No-op rescheduling and unsuccessful Appointment operations must not register additional work.

Persist the synchronization obligation within the Appointment and audit transaction, including any S12 outer transaction.

Unexpected synchronization persistence failures roll back the authoritative mutation. Missing provider configuration does not.

Introduce an after-commit readiness mechanism following `WhatsAppDeliveryReady`. Dispatch failures must not invalidate committed operations.

Record obligations while the integration is disabled. Actual asynchronous execution is introduced in Task 4.

## Acceptance criteria and tests

Cover:

- Creation and all effective lifecycle transitions, including buffer-only rescheduling and Professional reassignment.
- Both attendance outcomes.
- Multiple changes updating the same record.
- Idempotent registration and no-op operations.
- New revisions during active synchronization.
- Preservation of unresolved external operations.
- Atomic rollback of Appointment, audit and required side effects.
- S12 outer commit, outer rollback and replay.
- After-commit dispatch failure with preserved synchronization obligations.
- Disabled integration and missing calendar configuration.
- Existing Professional notification and Customer reminder regressions.

Do not implement external synchronization in this task.

---

# Task 3 — Calendar synchronization engine

## Goal

Converge the external Calendar representation to the latest authoritative Appointment state.

Implement the synchronization engine against a fakeable transport contract. The actual n8n transport is introduced in Task 5.

## Implementation

### Event representation

Build event content in Laravel using the current Appointment and related display information.

| Field                       | Value                                                                                                    |
| --------------------------- | -------------------------------------------------------------------------------------------------------- |
| Summary                     | `Service name — Customer full name`                                                                      |
| Start                       | `starts_at - buffer_before_minutes`                                                                      |
| End                         | `ends_at + buffer_after_minutes`                                                                         |
| Description                 | Customer, Service, Professional, actual Appointment start/end, domain status and internal Appointment ID |
| Private extended properties | Application ownership marker, Appointment ID, external identity and desired audit ID                     |

Use persisted Appointment times and buffers, not current Service scheduling configuration.

Use the Business timezone for display information and timezone-aware timestamps for the event.

Do not include phone numbers, channel identities or Conversation content.

Do not add attendees, Google reminders or guest notifications.

Lifecycle representation:

| Appointment state | Calendar behavior           |
| ----------------- | --------------------------- |
| `confirmed`       | Present, blue, opaque       |
| `completed`       | Present, green, transparent |
| `no_show`         | Present, red, transparent   |
| `cancelled`       | No active event             |

Use supported Google event color IDs.

Completed and no-show events retain their historical schedule representation. Do not infer attendance outcomes from elapsed time.

Changes to related display information alone do not trigger automatic synchronization.

### External identity and ownership

Allocate a provider-compatible event ID before requesting event creation and persist it with the target calendar.

Use a collision-resistant identifier, such as lowercase UUID hexadecimal without hyphens.

Reuse the same identity when recovering or retrying its creation. Allocate a new identity when recreating a definitively removed representation.

Identify managed events through their persisted calendar/event IDs and private ownership properties.

Do not locate events by Customer name, date or title.

Never modify or delete an event whose ownership cannot be established.

### Synchronization behavior

Process the latest desired revision rather than a historical operation payload.

Before creating another representation, resolve any previous unresolved external mutation.

| Situation                                            | Behavior                                                                    |
| ---------------------------------------------------- | --------------------------------------------------------------------------- |
| Desired event does not exist                         | Create with the previously allocated identity.                              |
| Desired event exists in the correct calendar         | Compare managed fields and update when necessary.                           |
| Professional or configured calendar changes          | Remove the previous representation before creating the new one.             |
| Appointment cancelled                                | Remove its existing representation, if any.                                 |
| Appointment cancelled before any external allocation | Complete synchronization without creating an event.                         |
| Managed event manually modified                      | Restore authoritative fields on synchronization or explicit reconciliation. |
| Managed event definitively deleted                   | Recreate if still required.                                                 |

For reassignment, retain the previous calendar/event identity until removal is established. Re-read the desired revision before creating the replacement.

Do not use `events.move`.

Temporary absence during reassignment is preferable to duplicate active representations.

If the desired calendar is not configured, retain pending work and existing external evidence without consuming provider attempts. Cancellation cleanup of a known representation must remain possible without current Professional routing.

### Concurrency and checkpoints

Use short PostgreSQL transactions and row-level locking for claim ownership and synchronization checkpoints.

When both records are locked, acquire the Appointment lock before the synchronization record lock.

Do not hold database transactions during network requests.

Before authorizing an external mutation:

1. Verify current claim ownership.
2. Verify the desired revision and relevant routing.
3. Persist the target identity and unresolved operation descriptor.
4. Execute the provider request outside the transaction.

Persist the proven result before authorizing another mutation.

A newer Appointment revision must not release an active claim or discard external operation evidence.

If an older revision succeeds while a newer one is pending, retain its proven external representation but leave the latest revision eligible for synchronization.

Mark `synced` only when the current desired revision and external representation match, with no unresolved mutation.

Use conditional updates and deletions with the retrieved ETag through `If-Match`.

A stale worker must not authorize further mutations or persist results after losing ownership.

### Ambiguous provider outcomes

A timeout, malformed response or interrupted execution does not establish that the external mutation failed.

Resolve uncertain outcomes using the persisted identity and provider read-back.

- **Insert:** Retrieve the allocated event. Adopt it only if ownership matches. Retry a settled, unsuccessful creation using the same allocated identity.
- **Update:** Retrieve the event and compare the managed fields, revision and ETag. Resolve conflicts using the current resource version.
- **Delete:** Verify removal of the known representation before clearing its identity.
- **Identity conflict:** Do not adopt or mutate a foreign event.
- **Missing event:** Distinguish event absence from calendar access failure.

Use a bounded calendar accessibility probe where necessary. A generic `404` does not independently establish absence.

Do not treat an unchanged resource or an absent event as proof that an earlier uncertain mutation cannot still arrive.

For uncertain conditional mutations, establish the outcome or invalidate the old conditional version before declaring convergence.

If an obsolete insert remains unresolved, do not allocate another representation or mark cancellation as synchronized merely because a read returns no event.

Retain unresolved evidence and use bounded recovery attempts. If the outcome cannot be established safely, transition to a diagnosable `failed` state for explicit Developer recovery.

Claim tokens protect local ownership. ETags, stable identities and bounded external execution reduce provider-side races but do not provide an absolute exactly-once guarantee.

### External edits

Operational users receive read-only calendar access.

Repair known managed-event discrepancies during ordinary synchronization or explicit reconciliation.

Do not scan all synchronized events periodically or import external edits into Laravel.

Unknown event copies, unexpected external moves and unresolved ownership conflicts require operational investigation. Do not delete unrelated events.

## Acceptance criteria and tests

Use a stateful fake transport capable of simulating applied mutations with lost responses.

Cover:

- Event content, timezone, DST boundaries and persisted buffers.
- Confirmed, completed, no-show and cancelled representations.
- Creation, same-calendar updates and cancellation.
- Multiple pending revisions and already-synchronized no-op execution.
- Cancellation before external creation.
- Reassignment, including A→B→A and changes during cleanup.
- Interrupted execution between deletion and replacement creation.
- Lost creation response and recovery using the allocated ID.
- Matching and foreign event identity conflicts.
- Lost update/delete responses and conditional conflicts.
- Manual event modification and deletion.
- Missing events versus inaccessible calendars.
- Unresolved creation followed by cancellation or reassignment.
- Stale claims and newer revisions during external execution.
- Preservation of external evidence when safe convergence cannot be established.
- No changes to authoritative Appointment state or unrelated integrations.

Do not contact Google Calendar in automated tests.

---

# Task 4 — Asynchronous processing and recovery

## Goal

Process and recover synchronization obligations independently of Conversation and WhatsApp workloads.

## Implementation

### Queue and worker

Introduce a thin Job, conceptually `SyncAppointmentCalendar`, containing only the internal synchronization or Appointment identifier.

Register the readiness handoff and Job dispatch using existing project conventions.

Use the independent `calendar-sync` Redis queue and introduce:

```bash
composer dev:calendar-worker
```

Do not use historical event payloads as Job data.

Duplicate Jobs must not produce concurrent authorized synchronization attempts for the same Appointment.

Use a safe disabled transport until Task 5 is complete.

### Claims and retries

Use the claim and checkpoint behavior established in Task 3.

Initial operational defaults:

| Setting                   | Value                          |
| ------------------------- | ------------------------------ |
| Automatic attempts        | 3, including the first attempt |
| Retry delays              | 30 s, 120 s                    |
| Job timeout               | 240 s                          |
| Queue attempts            | 1                              |
| Redis reservation         | Existing 270 s default         |
| Claim lease               | 300 s                          |
| Reconciliation interval   | 1 minute                       |
| Reconciliation batch size | 100                            |

Maintain compatible timeout and lease boundaries. Bound provider calls within each execution and leave sufficient time to persist results.

Laravel owns durable retries. Do not depend on automatic queue or n8n mutation retries.

Retry transient failures and rate limits, respecting applicable provider retry delays.

Configuration, authorization and ownership conflicts requiring intervention may fail without exhausting automatic retries.

Missing local configuration and disabled integration must not consume attempts.

A newer desired revision receives its own retry budget without discarding unresolved external evidence or charging old attempts against the new revision.

### Reconciliation

Register a dedicated reconciliation task in the existing scheduler.

Recover:

- Pending obligations.
- Due retries.
- Expired claims.
- Lost after-commit dispatches.
- Interrupted external operations.

Use bounded, fair batch processing so unavailable calendars or persistent pending records cannot starve later work.

Do not periodically redispatch all synchronized records.

### Explicit operational recovery

Provide narrowly scoped Artisan commands for:

- Initializing eligible future confirmed Appointments created before S16.
- Retrying or explicitly reconciling a selected Appointment.

Initialization must use existing persisted audits, be bounded and idempotent, and support reporting before changes. Report missing valid audits rather than fabricating them.

Do not import historical Appointments automatically.

Explicit reconciliation must also support already-synchronized records and corrected calendar configuration.

Do not bypass active claims, ownership checks or unresolved operation recovery.

Document operational investigation and recovery when an external mutation cannot be settled automatically.

Use structured diagnostics containing internal identifiers, revision, attempt information and sanitized failure reasons.

## Acceptance criteria and tests

Cover:

- After-commit dispatch to the dedicated queue.
- Duplicate Jobs and concurrent claim attempts.
- Claim expiration and interrupted-worker recovery.
- Lost dispatch and scheduler recovery.
- Durable retry delays and exhaustion.
- Retry accounting when desired revisions change.
- Disabled integration and missing configuration.
- Fair reconciliation across multiple batches.
- Idempotent initialization and missing-audit handling.
- Explicit reconciliation of failed and already-synchronized records.
- Recovery using PostgreSQL and Redis with a fake provider.
- Independence from existing queues, Conversations and WhatsApp deliveries.

---

# Task 5 — n8n integration and contract tests

## Goal

Connect the synchronization engine to Google Calendar through a single authenticated n8n workflow.

## Implementation

### Laravel transport

Implement the transport contract introduced in Task 3, following the conventions of `N8nWhatsAppTransport`.

Use a fixed HTTPS webhook URL and dedicated machine Bearer credential.

The logical request contains:

- Operation correlation ID.
- Internal synchronization and audit references.
- Operation type.
- Calendar ID and event ID where applicable.
- Expected ETag for conditional mutations.
- Execution deadline.
- Managed event payload where required.

Supported operations:

| Operation        | Purpose                             |
| ---------------- | ----------------------------------- |
| `get_event`      | Retrieve an exact event.            |
| `insert_event`   | Create using the supplied event ID. |
| `update_event`   | Conditionally update an event.      |
| `delete_event`   | Conditionally remove an event.      |
| `probe_calendar` | Establish calendar accessibility.   |

Use explicit HTTP timeouts: initially 10 seconds for connection and 30 seconds total for Laravel-to-n8n requests.

Do not follow redirects or automatically retry mutation requests.

Validate response correlation, provider outcome and required resource evidence before accepting success.

### n8n workflow

Create:

`integrations/n8n/workflows/google-calendar-sync.json`

Use one authenticated webhook and a single Google OAuth credential.

Validate operation-specific request fields and execution deadlines before provider I/O.

Use fixed Google Calendar API endpoints with encoded resource identifiers.

Use the HTTP Request node when necessary to control event identities and conditional headers.

Forward `If-Match` for conditional operations.

Each authorized request performs at most one Calendar API operation. Do not implement synchronization decisions or mutation retries in n8n.

Use an initial Google HTTP timeout of 20 seconds and bound workflow execution within the Laravel request and claim budgets.

Return normalized responses containing operation correlation, provider status, safe failure reason and required resource evidence.

Handle provider authentication/permission errors, resource absence, identity conflicts, conditional conflicts, rate limits, transient failures and ambiguous responses.

Do not classify every `403` as permanent or every `404`/`410` as successful removal.

Export the workflow inactive, without credentials or pinned execution data.

### Credentials and documentation

Use OAuth2 offline access and automatic token refresh managed by n8n.

Prefer the minimum functional Calendar scope, including `calendar.events.owned` when supported.

Development may use an OAuth application in Testing mode. Production must not require manual credential renewal every seven days.

Document the production OAuth configuration, applicable verification requirements and credential recovery. Use separate development and production credentials and calendars.

Extend the existing n8n runbook and relevant backend documentation with configuration, worker execution, initialization, reconciliation and recovery procedures.

Do not duplicate operational instructions in this slice plan.

Provider references:

- [Events resource](https://developers.google.com/workspace/calendar/api/v3/reference/events)
- [Conditional resource modification](https://developers.google.com/workspace/calendar/api/guides/version-resources)
- [API error handling](https://developers.google.com/workspace/calendar/api/guides/errors)
- [Calendar API scopes](https://developers.google.com/workspace/calendar/api/auth)
- [OAuth2 authorization and refresh tokens](https://developers.google.com/identity/protocols/oauth2)

## Acceptance criteria and tests

Backend transport tests must cover:

- Authentication, configuration and request mapping.
- Stable event identities and conditional headers.
- Response correlation and provider evidence.
- Failure classification, malformed responses and timeouts.
- Disabled integration behavior.

Extend `integrations/n8n/workflows.test.cjs` to cover:

- Inactive export, connected workflow and absence of embedded credentials.
- Authenticated entry and request validation.
- Operation-specific routing and fixed provider endpoints.
- Expired request rejection.
- Event identity and ETag propagation.
- Single provider operation without automatic mutation retries.
- Normalized success, failure and ambiguous outcomes.
- Minimal calendar probe responses.

Reuse the existing n8n CI job.

Do not enable live synchronization before Task 6.

---

# Task 6 — Live verification and Milestone 4 checkpoint

## Goal

Verify the complete integration using controlled accounts and close Milestone 4.

## Automated validation

Run the complete backend and n8n validation:

```bash
cd backend
composer test
composer lint
```

From the repository root, using Node.js 24:

```bash
node --test integrations/n8n/workflows.test.cjs
```

Complete the existing applicable Milestone 4 validation and regression checks.

### Final automated verification record

| Check | Result |
| --- | --- |
| Full backend suite (`COMPOSER_PROCESS_TIMEOUT=0 composer test`) | 1,282 tests passed, 12,097 assertions against PostgreSQL and Redis |
| Focused Calendar synchronization suite | 45 tests passed, 750 assertions |
| `composer lint` | Passed |
| `composer validate` | Passed |
| `node --test integrations/n8n/workflows.test.cjs` (Node.js 24.15.0) | 18 tests passed, covering Calendar and existing WhatsApp workflow contracts |
| `php artisan schedule:list --no-interaction --env=testing` | Calendar and Conversation reconciliation every minute; WhatsApp delivery reconciliation every 30 seconds |
| `composer dev:calendar-worker -- --stop-when-empty` and `composer dev:whatsapp-worker -- --stop-when-empty` | Both started and stopped cleanly on separate empty Redis queues with isolated test prefixes |
| `pnpm lint` and `pnpm build` in `public-web` | Passed |
| `git diff --check` | Passed |

The full backend suite includes Calendar and WhatsApp runtime recovery with
provider fakes and the S13–S15 regressions for Conversations, Professional
notifications and Customer reminders. The previously completed worker, scheduler
and public-web checks remain valid.

### Dependency maintenance

The separate `composer audit --locked --no-interaction` check failed with 26
advisories across seven packages. These remain a maintenance concern separate
from S16 acceptance. Dependencies were unchanged.

## [Developer] — Provider configuration

Following the integration runbook:

1. Configure a Google Cloud project, enable Calendar API and establish OAuth2 credentials.
2. Create two secondary calendars under the Business test Gmail account.
3. Share only one calendar with the second Gmail account using read-only permissions.
4. Configure the two corresponding Professional calendar mappings.
5. Import the n8n workflow, bind credentials and publish it.
6. Apply migrations, configure Laravel and start the Calendar worker and scheduler.
7. Enable synchronization after verifying the configuration.

Use dedicated test calendars and fictional Customer information.

Do not use personal primary calendars or publicly shared calendars.

## [Developer] — Live smoke test

| Scenario                                     | Expected result                                                                        |
| -------------------------------------------- | -------------------------------------------------------------------------------------- |
| Create an Appointment                        | One event in the assigned Professional calendar, with correct information and buffers. |
| Reschedule                                   | Existing event updated without duplication.                                            |
| Reassign Professional                        | Previous event removed and replacement created in the correct calendar.                |
| Cancel                                       | No active managed event remains.                                                       |
| Record completed/no-show                     | Existing schedule representation displays the corresponding status.                    |
| Edit or delete a managed event as owner      | Explicit reconciliation restores the authoritative representation.                     |
| View as Professional                         | Assigned calendar visible; modifications prohibited.                                   |
| View as Business                             | Both Professional calendars visible together.                                          |
| Interrupt worker or n8n                      | Appointment remains valid and synchronization remains recoverable.                     |
| Perform multiple changes during interruption | Recovery applies the latest authoritative state.                                       |
| OAuth configuration                          | Automatic refresh supported; development and production limitations documented.        |

Record verification results and any residual external limitations.

### Live verification on 2026-12-17

The Developer verified the following in the deployed workflow using dedicated
test calendars:

- Appointment creation, rescheduling, Professional reassignment and cancellation.
- Both attendance outcomes: completed and no-show.
- Correct event descriptions, Business-local date and time formatting, and status colors.
- Individual read-only Professional calendar access and combined Business calendar visibility.
- Explicit reconciliation restored manually modified events and recreated manually deleted events.
- Synchronization recovered automatically after a Calendar worker interruption.
- After multiple Appointment changes during the interruption, synchronization
  converged to the latest authoritative Appointment revision.
- Synchronization recovered automatically after a Google Calendar HTTP `401`
  response without manual credential reconnection.
- No duplicate managed events were observed in the tested scenarios.

### Accepted residual external verification limitations

The automated n8n contract tests exercise workflow code and routing with
synthetic data. They do not execute the deployed HTTP Request node or observe
Google OAuth behavior. The remaining limits of the live evidence are:

- The exact number of outgoing Calendar HTTP requests during n8n's internal
  OAuth refresh process was not independently measured.
- Successful GET and conditional DELETE operations were observed, but their
  zero-byte request bodies were not independently inspected at the network level.
- Automated contract tests cover deadline rejection, including expiration
  between initial validation and provider dispatch. These cases were not
  deliberately reproduced in the deployed workflow.

The Developer accepted these limitations on December 18, 2026, without
requiring further implementation or runtime instrumentation.

### Deferred S15 live reminder verification

The [S15 verification record](S15-customer-reminders.md#accepted-residual-external-verification-limitation)
last recorded Meta template approval as pending. Scheduled delivery and actual
Customer receipt were not verified live. The Developer previously accepted this
limitation, and the [deferred smoke test](S15-customer-reminders.md#deferred-verification-checklist)
remains a separate Developer verification obligation and does not block S16 or
the Milestone 4 checkpoint.

---

# Slice acceptance

S16 is complete when:

- Authoritative Appointment lifecycle changes are reflected in the correct Professional calendar.
- Event information and lifecycle representation satisfy FR-09.
- Individual Professional schedules and a combined Business view are available with appropriate permissions.
- Synchronization obligations are durable and recoverable.
- Retries, reassignment and interrupted operations avoid duplicate managed representations under verified conditions.
- Unresolved external outcomes remain diagnosable rather than being reported as successful.
- External failures do not invalidate authoritative Appointment state.
- Required automated validation passes.
- Live verification results and any residual limitations are reviewed and accepted by the Developer.
- Configuration and operational recovery procedures are documented.

The Developer accepted S16 and the Milestone 4 checkpoint on December 18,
2026. S16 is **Done** with the
[accepted residual external verification limitations](#accepted-residual-external-verification-limitations).
