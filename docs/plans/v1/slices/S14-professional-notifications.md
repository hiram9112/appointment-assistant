# S14 — Professional notifications

**Status:** Done\
**Depends on:** S05, S07, S08, S13  
**Covers:** FR-10; BR-10

## Goal

Notify affected Professionals when Appointments are created, rescheduled or cancelled through proactive WhatsApp template messages.

Reuse the existing S13 delivery infrastructure to provide durable, asynchronous and recoverable notifications without affecting the validity of committed Appointment operations.

Notifications are strictly unidirectional. No AI processing, Professional conversational interface or generic notification platform is required.

---

## 1. Existing implementation

The S14 investigation identified the following relevant implementation:

- `CreateAppointment`, `RescheduleAppointment` and `CancelAppointment` persist Appointment changes and append their corresponding audits within PostgreSQL transactions.
- `AppendAppointmentAudit` returns the persisted audit, which provides the authoritative change reference and before/after snapshots.
- S12 invokes Appointment capabilities within an outer transaction through `AiTurnCoordinator::withOwnership()`.
- `whatsapp_message_deliveries` currently requires an inbound event for every delivery.
- S13 already provides delivery persistence, attempt tracking, after-commit dispatch, a dedicated queue and worker, reconciliation, provider callback processing and failure diagnostics.
- The current n8n outbound workflow supports reactive text messages.
- S13 delivery failures may interrupt Conversations or suspend a WhatsApp sender. These behaviors must not be triggered by Professional notification failures.

Verify these findings against the current implementation before making changes.

Consult FR-10, BR-10, the applicable sections of `docs/architecture.md`, ADR-0001, ADR-0002, ADR-0005 and ADR-0006.

Follow `AGENTS.md` and applicable nested repository instructions.

---

## 2. Design decisions

### 2.1. Professional recipient configuration

Add a nullable `notification_phone` field to the existing `professionals` table.

Requirements:

- Store telephone numbers in international E.164 format.
- Validate configured numbers using existing application conventions.
- Convert the number to the digits-only Meta destination format when constructing the outbound request.
- Do not impose a uniqueness constraint.
- Do not use the phone number as an identity or authentication mechanism.
- Do not associate Professionals with Customer identities or Conversations for notification purposes.

The phone number is persistent Business configuration, not per-Professional environment configuration.

Reference Professionals must have no notification phone configured by default. Reference reseeding must preserve explicitly configured phone numbers.

The Business is responsible for configuring authorized notification recipients. Do not introduce consent-management or employee-management functionality.

A missing or invalid recipient phone must not prevent a valid Appointment operation.

Persist the corresponding notification obligation with a terminal configuration-failure disposition, such as `missing_recipient`, without dispatching a Job or consuming a delivery attempt.

Configuring a phone later must not automatically send historical notifications that already reached a terminal disposition.

### 2.2. Notification selection

Generate notifications only for the following successful Appointment changes:

| Appointment change                | Recipient                   | Template                               |
| --------------------------------- | --------------------------- | -------------------------------------- |
| Creation                          | Assigned Professional       | `professional_appointment_created`     |
| Rescheduling without reassignment | Assigned Professional       | `professional_appointment_rescheduled` |
| Rescheduling with reassignment    | Previous Professional       | `professional_appointment_unassigned`  |
| Rescheduling with reassignment    | Newly assigned Professional | `professional_appointment_created`     |
| Cancellation                      | Assigned Professional       | `professional_appointment_cancelled`   |

Reassignment produces two independent notification obligations:

- The previous Professional receives the original Appointment details.
- The newly assigned Professional receives the resulting Appointment details.

The newly assigned Professional must not receive a rescheduling notification describing a previous slot that belonged to another Professional.

Reassignment requires both notifications even when the Appointment start and end times remain unchanged.

Do not generate notifications for:

- failed or rejected Appointment operations;
- unchanged rescheduling operations;
- attendance transitions;
- same-Professional rescheduling that changes only scheduling buffers without changing the customer-facing Appointment start or end.

Use the persisted audit's before/after snapshots to identify the change and affected Professionals.

### 2.3. WhatsApp templates

Use proactive WhatsApp template messages rather than reactive free-form text.

Live Meta Graph API verification confirmed all four templates are approved
with language code `es_ES`.

| Template                               | Header              | Ordered body parameters                                                                   |
| -------------------------------------- | ------------------- | ----------------------------------------------------------------------------------------- |
| `professional_appointment_created`     | Nueva cita asignada | Customer name, Service name, date, time range                                             |
| `professional_appointment_rescheduled` | Cita reprogramada   | Customer name, Service name, previous date, previous time range, new date, new time range |
| `professional_appointment_cancelled`   | Cita cancelada      | Customer name, Service name, date, time range                                             |
| `professional_appointment_unassigned`  | Cita reasignada     | Customer name, Service name, previous date, previous time range                           |

The templates use static Spanish text and numbered body parameters. All four use the fixed language code `es_ES` in the notification component, with no environment setting or language fallback. No buttons, media or dynamic headers are required.

Use:

- authoritative Customer first name and stored last name, combined as the first body parameter;
- authoritative Service name;
- customer-facing Appointment start and end times;
- Business-local dates and times;
- `DD/MM/YYYY` date formatting;
- `HH:mm–HH:mm` time ranges.

Do not expose scheduling buffers, Customer phone numbers or any Customer personal information beyond the name above.

Generate template parameters deterministically from the authoritative Appointment change. Use the persisted audit to look up the related Customer and Service without expanding the audit schema.

Persist the resolved template name, language code and parameters when creating the delivery obligation.

Do not reconstruct historical notification content from mutable Appointment, Customer or Service data during delivery or retry.

Keep the template mapping small and explicit.

Before live delivery, the Developer must confirm sender availability and the
parameter contracts for the approved templates.

### 2.4. Shared delivery persistence

Extend the existing `whatsapp_message_deliveries` ledger to support two distinct delivery sources:

- reactive WhatsApp responses established in S13;
- proactive Professional notifications introduced in S14.

Do not introduce a separate Professional notification ledger.

Professional delivery records must preserve:

- originating `AppointmentAudit`;
- affected `Professional`;
- sender `phone_number_id` snapshot;
- recipient phone snapshot;
- template name;
- template language;
- ordered template parameters;
- existing delivery lifecycle, attempts, provider correlation, failure information and timestamps.

The Appointment is identifiable through the audit relationship. Do not duplicate its identifier unless required by the actual implementation.

The selected template identifies the notification type.

Enforce database-level uniqueness for:

`(appointment_audit_id, professional_id)`

Each Appointment change produces at most one logical notification per affected Professional, regardless of Job duplication or delivery retries.

Extend the existing schema and constraints so that the two delivery sources remain mutually exclusive:

- Reactive deliveries retain their existing inbound-event, text and optional assistant-message/AI-turn requirements, including unsupported-message responses.
- Professional deliveries require their audit, Professional and template data.
- Professional deliveries must not require or reference inbound events, assistant messages, AI turns or Conversations.
- Send-eligible Professional deliveries require valid sender and recipient routing information.
- Missing routing configuration is permitted only for non-sendable terminal records.

Preserve existing delivery uniqueness, relational integrity and attempt correlation.

Protect Professional routing and template snapshots from modification using the existing immutable-payload conventions.

Existing S13 delivery records must remain valid after migration.

Do not modify `AppointmentAudit` to track notification delivery status.

### 2.5. WhatsApp sender configuration

Reuse the existing S13 association between Meta `phone_number_id` and Business.

When exactly one sender is configured for the Business, use it for Professional notifications.

When multiple senders are configured, require an explicit notification sender selection through the existing integration configuration conventions.

Validate that the selected sender belongs to the applicable Business.

Do not select an arbitrary sender or hardcode the reference Business identity.

Missing, invalid or ambiguous sender configuration must:

- not prevent a valid Appointment operation;
- produce a terminal diagnostic delivery record;
- not consume a delivery attempt;
- not trigger Customer sender suspension.

Correcting configuration affects subsequent notification obligations. Do not automatically replay historical terminal records.

### 2.6. Transaction and dispatch boundaries

Integrate notification creation into:

- `CreateAppointment`;
- `RescheduleAppointment`;
- `CancelAppointment`.

Do not generate notifications from AI tools, generic audit hooks, provider workflows or Conversation completion.

Within the existing Appointment transaction:

1. Perform the authoritative Appointment operation.
2. Append its corresponding audit.
3. Persist all required Professional notification obligations using the persisted audit.
4. Register the existing after-commit delivery handoff for eligible obligations.
5. Commit.

The Appointment change, audit and required notification records must persist atomically.

An unexpected database failure while persisting a notification obligation must roll back the Appointment operation and its audit.

Expected missing recipient or sender configuration must produce the terminal diagnostic records described above rather than aborting an otherwise valid Appointment operation.

Reuse the existing `DB::afterCommit` and `WhatsAppDeliveryReady` mechanism.

When invoked through S12, dispatch must occur only after the outermost transaction commits. An outer rollback must discard the Appointment change, audit, operation result, notification obligations and pending dispatch callbacks.

Actual delivery must always execute asynchronously after commit.

A failed Redis dispatch must leave the persisted delivery recoverable through reconciliation.

External failures involving Redis, n8n or Meta must never revert a committed Appointment.

Preserve the existing separation between:

- authoritative Appointment execution and its durable S12 operation result;
- assistant-response persistence and reactive Customer delivery creation.

Professional notification persistence must not depend on successful AI response generation.

### 2.7. Delivery infrastructure and ordering

Reuse the existing S13:

- delivery Job;
- `whatsapp-delivery` queue;
- delivery worker;
- attempt tracking and claim ownership;
- retry policy;
- reconciliation;
- provider status processing.

Professional deliveries do not participate in Customer participant FIFO or AI-turn coordination.

However, Professional notifications concerning the same Appointment and Professional must be processed in the order of their authoritative Appointment changes.

The ordering scope is:

`(appointment_id, professional_id)`

Use the originating audit order. Verify that the existing serialized Appointment mutation path establishes a reliable order for changes to the same Appointment.

Before authorizing a send attempt, check PostgreSQL for earlier unresolved Professional deliveries in the same scope.

A later delivery must not bypass an earlier delivery that is:

- pending;
- sending;
- awaiting an eligible retry;
- uncertain and awaiting resolution.

A later delivery may proceed when the preceding delivery:

- has been accepted by Meta;
- has confirmed delivery evidence;
- has reached an explicit terminal disposition.

Do not wait for final provider delivery confirmation before releasing the next notification.

Enforce this rule at the authoritative claim boundary, not through Redis Job ordering alone.

Blocked deliveries must not consume attempts.

Use the existing dispatch and reconciliation mechanisms to recover eligible successors. No separate ordering scheduler or additional worker is required.

Different Appointment/Professional pairs must remain independently eligible.

Preserve every logical notification. Do not consolidate successive changes, discard outdated notifications or regenerate their content from current Appointment state.

This guarantees ordered send authorization within the application, not the final order of message arrival on the recipient's device.

### 2.8. Recovery and failure isolation

Reuse the existing S13 delivery states and retry configuration:

- `pending`;
- `sending`;
- `accepted`;
- `delivered`;
- `failed`;
- `uncertain`.

Preserve the existing attempt budget, backoff, claim leases, uncertainty deadline, stale-attempt protection and reconciliation behavior.

Only a proven temporary failure before provider acceptance may authorize a retry.

An expired sending claim becomes uncertain according to the existing S13 policy.

Do not automatically resend uncertain deliveries or deliveries that previously received provider acceptance.

When uncertainty expires without resolution, establish the corresponding terminal disposition and allow later eligible Professional notifications to proceed.

Late provider evidence may improve the recorded delivery outcome but must not reopen terminal work or authorize another send.

Professional notification failures must never:

- interrupt Customer Conversations;
- invalidate Appointment proposals;
- modify AI-turn ownership or confirmation evidence;
- trigger Customer terminal-handling sweeps;
- create WhatsApp sender suspension.

Professional delivery may respect an existing sender suspension without consuming attempts while suspended.

Preserve all existing reactive delivery and sender-suspension behavior.

Resolve provider sender identity from the appropriate delivery source.

Preserve existing attempt correlation and shared `(phone_number_id, provider_message_id)` collision protection across both sources.

Use the existing handling for duplicate, delayed, conflicting and out-of-order callbacks, including callbacks arriving before the synchronous send response.

Do not hold database transactions or locks open during external HTTP calls.

### 2.9. Delivery traceability

The existing delivery ledger must provide sufficient information to determine:

- which Appointment change generated the notification;
- which Professional was notified;
- the destination and template content parameters;
- whether Meta accepted the message;
- whether confirmed delivery evidence exists;
- whether delivery failed or remains uncertain;
- relevant delivery timestamps.

Provider acceptance must not be treated as confirmed receipt.

Preserve S13's existing interpretation of `read` callbacks as delivery evidence where applicable. Do not introduce a separate read state, read tracking or read timestamps.

No dashboard, administrator alert or additional notification audit is required.

### 2.10. n8n transport

Extend the existing outbound workflow to support both:

- `text` — existing reactive delivery;
- `template` — proactive Professional delivery.

For `text`, preserve the existing validation, phone/BSUID addressing and provider payload contract.

For `template`:

- require a valid phone-based recipient;
- do not require a BSUID;
- require a sender, template name, language and valid parameters;
- use Meta's `to` field;
- construct the approved template payload;
- reject invalid requests before calling Meta.

Preserve the existing authenticated Laravel–n8n communication.

Continue using:

- one provider call per authorized attempt;
- the existing accepted/rejected/uncertain response contract;
- `biz_opaque_callback_data = attempt_id`;
- Laravel-controlled delivery retries.

Do not introduce automatic n8n retries, alternative addressing or free-form text fallback.

Reuse the existing inbound status workflow and callback contract unless a concrete incompatibility is discovered.

Do not introduce Professional-specific inbound processing.

If a Professional independently sends a message to the Business WhatsApp number, the existing Customer-facing interaction rules continue to apply. Receiving a notification does not grant operational permissions.

---

## 3. Scope boundaries

S14 does not implement:

- AI-generated notifications;
- Professional Conversations or AI tools;
- Professional authentication or authorization;
- attendance confirmation;
- automatic `completed` or `no_show` transitions;
- read tracking;
- email or alternative notification channels;
- Customer reminders;
- Google Calendar synchronization;
- Business Admin functionality;
- generalized notification infrastructure;
- additional queues, workers or reconcilers.

The attendance-confirmation question recorded in the V1 roadmap has been considered. Attendance workflows remain outside S14.

---

# Task 1 — Professional notification persistence and Appointment integration

## Goal

Persist Professional notification obligations atomically with authoritative Appointment changes.

## Implementation

1. Inspect the relevant Appointment capabilities, audit snapshots, delivery persistence and S12 transaction boundaries.
2. Add nullable `professionals.notification_phone` with appropriate model and validation support.
3. Extend the existing delivery ledger with the Professional source, routing/template snapshots, relationships, integrity constraints and logical idempotency constraint.
4. Implement a small deterministic component for constructing and persisting Professional notification obligations.
5. Invoke this component after the successful audit append in `CreateAppointment`, `RescheduleAppointment` and `CancelAppointment`.
6. Use the existing after-commit delivery handoff.
7. Prevent proactive rows from entering the reactive send path until Task 2 supports them.

Do not configure real Professional notification phones or enable live proactive sending during partial implementation.

Use fake dispatch and provider integrations for automated validation.

Document new configuration in `.env.example` where applicable. Do not commit credentials or real recipient numbers.

## Acceptance criteria

- Existing reactive delivery records and constraints remain valid.
- Professional notifications have the correct source, recipient, audit reference and immutable template data.
- Creation, rescheduling, cancellation and both sides of reassignment produce the expected notification obligations.
- Missing or invalid routing configuration produces a terminal record without blocking the Appointment operation.
- Failed, unchanged and out-of-scope Appointment operations produce no notifications.
- Logical duplicate notifications are prevented by PostgreSQL.
- Notification persistence participates in the authoritative Appointment transaction.
- Dispatch occurs only after the outermost transaction commits.
- No changes to AppointmentAudit semantics or AI execution behavior are introduced.

## Tests

Cover at least:

- Professional phone persistence and reference reseeding.
- Valid and invalid delivery source shapes, foreign keys, uniqueness and immutable payload constraints.
- Creation, same-Professional rescheduling and cancellation.
- Reassignment with correct previous and new recipients, including unchanged start/end times.
- Failed operations, unchanged rescheduling, buffer-only changes and attendance transitions.
- Missing or invalid recipient configuration, including either side of reassignment.
- Missing or ambiguous sender configuration and valid explicit sender selection.
- Correct template mapping, fixed Spanish language snapshot, Customer name as the first parameter, and Business-local date/time conversion, including daylight-saving behavior.
- A later change to the Customer's name leaves existing delivery snapshots unchanged.
- Atomic rollback when notification persistence fails, including failure to persist the second reassignment obligation.
- S12 outer commit, outer rollback and replay without duplicate Appointment, audit or notification records.
- After-commit dispatch and preservation of committed obligations when dispatch fails.
- Existing Appointment, audit, concurrency and proposal recovery regressions.

Run the complete backend test suite and mandatory lint checks.

Do not implement Task 2 as part of this task.

---

# Task 2 — Proactive delivery and recovery

## Goal

Process Professional notifications using the existing recoverable WhatsApp delivery infrastructure without weakening Customer Conversation safety.

## Implementation

Inspect and minimally adapt the relevant existing components, including:

- `N8nWhatsAppTransport`;
- `SendWhatsAppDelivery`;
- `WhatsAppDeliveryLifecycle`;
- `WhatsAppWorkEligibility`;
- `ReconcileWhatsAppDeliveries`;
- `RecordWhatsAppDeliveryStatus`.

Implement:

1. Proactive payload construction from immutable delivery snapshots.
2. Professional delivery eligibility, claim ownership and attempt handling.
3. Authoritative ordering by Appointment and Professional.
4. Recovery of pending work, eligible retries and expired processing or uncertainty states.
5. Provider status correlation across both delivery sources.
6. Isolation of Professional failures from Customer Conversation interruption and sender-suspension creation.

Reuse the existing Job, queue, worker, readiness event, scheduler and authenticated callback interface.

Remove any temporary source-eligibility restriction introduced in Task 1 once proactive processing is safe.

Keep live proactive delivery disabled operationally until Task 3 and the required Developer configuration are complete.

Document how to inspect Professional notification outcomes using the existing delivery records.

## Acceptance criteria

- Both delivery sources use the existing asynchronous infrastructure.
- Proactive sends use their persisted routing and template snapshots.
- Later notifications cannot bypass unresolved earlier notifications for the same Appointment and Professional.
- Accepted or terminal predecessors release subsequent notifications.
- Blocked successors do not consume attempts.
- Lost dispatch and recoverable failures are handled through existing reconciliation.
- Uncertain or previously accepted deliveries are not automatically resent.
- Provider acceptance and confirmed delivery remain distinguishable.
- Professional failures cannot interrupt Customer Conversations or create sender suspension.
- Committed Appointment operations remain unaffected by external delivery failures.
- Existing S13 reactive behavior remains valid.

## Tests

Cover at least:

- Exact proactive payload construction and immutable snapshots after subsequent configuration or Appointment changes.
- Lost dispatch, duplicate Jobs, concurrent claims and stale processing results.
- Ordered creation, rescheduling and cancellation notifications for the same Appointment and Professional.
- Ordering across retry delays and unresolved uncertainty.
- Release of successors after acceptance or terminal disposition.
- Independent processing of unrelated Appointment/Professional pairs.
- Reassignment ordering, including reassignment back to a previously assigned Professional.
- Proven temporary failure, retry exhaustion, expired claims and uncertainty expiration.
- No automatic resend after ambiguous results or provider acceptance.
- Callback-before-response, duplicate callbacks, delayed callbacks and stale or conflicting correlation.
- Provider-message identifier collisions across both delivery sources.
- Accepted delivery without confirmed receipt.
- Synchronous and callback failures that must not interrupt Customer Conversations or create sender suspension.
- Existing sender suspension without consuming Professional delivery attempts.
- Preservation of committed Appointment, audit and S12 operation-result records when external delivery or subsequent assistant generation fails.
- Existing S12 and S13 delivery, recovery, status, inbound, Conversation safety and concurrency regressions.

Use the existing PostgreSQL concurrency testing infrastructure and provider fakes.

Run the complete backend test suite and mandatory lint checks.

Do not implement Task 3 as part of this task.

---

# Task 3 — n8n template transport

## Goal

Extend the existing WhatsApp outbound workflow to deliver proactive template messages while preserving reactive text delivery.

## Implementation

1. Update the existing sanitized `integrations/n8n/workflows/whatsapp-outbound.json` export.
2. Extend its request validation and provider payload construction to support `template` alongside `text`.
3. Map proactive template requests to Meta's phone-addressed template payload, preserving attempt correlation and the existing normalized response contract.
4. Verify that the existing inbound status workflow supports proactive delivery callbacks without modification.
5. Update the relevant workflow tests and `integrations/n8n/README.md` with the template contract and deployment requirements.

Do not modify the deployed n8n workflows. Deployment remains a Developer action.

## Acceptance criteria

- The outbound workflow supports reactive text and proactive template messages.
- Template messages use phone-based addressing without requiring a BSUID.
- The approved template name, language and ordered parameters are passed correctly to Meta.
- Invalid requests are rejected before making a provider call.
- Each authorized attempt makes at most one provider call.
- Existing response normalization and attempt correlation remain intact.
- No automatic provider retries, fallback messages or Professional inbound processing are introduced.
- Existing reactive text transport remains unchanged.

## Tests

Cover at least:

- Valid synthetic requests for all four templates.
- Correct phone addressing, language and parameter order.
- Missing or invalid recipient, template name, language or parameters.
- Rejection of unsupported message types.
- Accepted, rejected and uncertain provider outcomes.
- Attempt correlation.
- Existing reactive text and workflow regression cases.

Run the complete workflow test suite and mandatory backend validation.

Do not deploy the workflow or perform live provider tests as part of this task.

---

# Task 4 — Final verification and acceptance

## Goal

Verify the complete Professional notification flow with approved WhatsApp templates and ensure existing Customer interaction remains operational.

## Automated validation

Run:

- complete backend test suite;
- mandatory backend lint checks;
- complete n8n workflow test suite;
- applicable existing runtime validation.

Review the implementation against FR-10, BR-10 and the agreed S14 design.

Use provider fakes for normal automated tests.

## Verification results — 2026-12-10

- **Backend:** `COMPOSER_PROCESS_TIMEOUT=0 composer test` passed all 1,007
  tests (10,019 assertions) against PostgreSQL and Redis. The successful run
  followed a runner timeout and a retry that encountered schema collisions
  on the shared test database. `composer lint` and `composer validate`
  passed.
- **n8n:** `node --test integrations/n8n/workflows.test.cjs` passed all nine
  workflow tests, covering the four template payloads, phone-only callback
  correlation and reactive text regression cases.
- **Local runtime:** `vendor/bin/phpunit tests/Feature/WhatsAppRuntimeTest.php`
  passed (50 assertions). It exercised both Redis queues, the scheduler, and
  Customer confirmation and recovery with provider fakes. `php artisan
  schedule:list --no-interaction --env=testing` showed 30-second WhatsApp
  delivery and 60-second Conversation reconciliation. The worker also
  started and exited successfully on an isolated empty Redis queue.
- **FR-10:** Reviewed the four template mappings and the Laravel–n8n
  contract. Both reassignment recipients are selected from the audit, with
  the old slot sent to the previous Professional and the new slot sent to the
  new Professional. The persisted payload carries the Service and the
  Business-local date and time for each change.
- **BR-10 and S14 delivery design:** Reviewed the Appointment transaction,
  after-commit handoff, claim and reconciliation paths, and callback handling.
  PostgreSQL stores the Appointment change, audit and notification obligations
  atomically. The shared worker orders Professional sends by audit within
  each Appointment/Professional pair. Delivery failures leave committed
  Appointments intact, and Professional failures cannot interrupt Customer
  Conversations or suspend the sender. Provider acceptance and confirmed
  delivery are recorded separately.

## Dependency maintenance — 2026-12-10

`composer audit --locked --no-interaction` returned two medium-severity
advisories for the existing locked `nesbot/carbon` 3.15.1 dependency
(CVE-2026-141398 and CVE-2026-140253). See the
[latest dependency audit summary](S15-customer-reminders.md#dependency-maintenance)
for the outstanding maintenance concern.

## Developer verification — 2026-12-10

- The Developer created the Spanish variant of
  `professional_appointment_rescheduled` with all six ordered body parameters,
  including the Customer name. At the time, Meta approval was pending and the
  other three templates could not be edited while under review.
- The Developer updated the existing deployed n8n outbound workflow in place
  by replacing only the JavaScript in **Validate send request**. Credentials,
  connections, workflow identity and webhook configuration were preserved.
  The updated workflow was published and the local database migrations were
  applied.
- The Developer successfully verified the existing reactive WhatsApp Customer
  flow. PostgreSQL delivery ID `28` recorded `source = reactive`,
  `state = delivered`, one delivery attempt, a persisted provider message ID,
  valid acceptance and delivery timestamps, and no terminal failure. Delivery
  was confirmed two seconds after provider acceptance.

### Accepted residual limitation

On December 10, 2026, the Developer accepted the outstanding verification of
live Professional message receipt and PostgreSQL callback correlation so V1
development could continue. The Developer closed this limitation with the
[December 15 live verification](#live-verification-on-2026-12-15).

## Live verification on 2026-12-15

The Developer completed live end-to-end verification of all four Professional
notification templates. Meta Graph API confirmed that all four were approved
with the exact language code `es_ES`. Before enabling Professional
notifications, the Developer inspected the local delivery ledger and found no
legacy `es` deliveries requiring remediation. The
[legacy delivery procedure](../../../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
still applies before enabling sends in an environment; stored recipient and
template snapshots remain immutable.

The Developer performed these operations through a real WhatsApp Customer
Conversation:

| Operation | Delivery ID | Audit ID | Professional ID | Template |
| --- | ---: | ---: | ---: | --- |
| Appointment creation | 32 | 4 | 1 | `professional_appointment_created` |
| Rescheduling without reassignment | 35 | 5 | 1 | `professional_appointment_rescheduled` |
| Professional unassignment | 38 | 6 | 1 | `professional_appointment_unassigned` |
| Professional assignment | 39 | 6 | 2 | `professional_appointment_created` |
| Appointment cancellation | 42 | 7 | 2 | `professional_appointment_cancelled` |

All five messages were received on WhatsApp and reached `delivered` in
PostgreSQL. Each used `es_ES`, contained the expected ordered parameters and
Business-local Appointment details, and required exactly one submission attempt.
PostgreSQL recorded distinct attempt identifiers and provider message identifiers
for all five deliveries. No provider errors or retries were reported.

Reassignment produced two independent delivery obligations under Appointment
audit `6`. Both Professionals temporarily used the same authorized
Developer-owned phone. Automated tests cover routing to distinct recipients;
the live check used one phone.

The existing Customer Conversation flow remained functional, including Customer
identity recognition, Appointment proposals, explicit confirmation, creation,
rescheduling and cancellation.

The previously accepted external verification limitation is **closed**. The
Developer intends to remove the temporary notification phone numbers from both
Professionals and restore `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false`.
That cleanup has not been confirmed.

### [Developer] Rollout procedure

Keep `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false` until steps 1–3
are complete for the environment being verified.

1. Confirm the approved Spanish content, parameter order and availability
   of all four `es_ES` templates to the configured sender.
2. Inspect existing pending Professional deliveries and their stored
   recipient and template snapshots. Follow the
   [legacy delivery procedure](../../../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
   for any rows still using `es`.
3. Configure authorized Professional test recipients. The existing Meta test
   sender and the Developer's own authorized phone may be used. Automated
   tests cover distinct recipients and both sides of reassignment.
4. Enable Professional notifications.
5. Complete the live smoke test below and verify actual receipt and callback
   correlation.

### [Developer] Live smoke test

The December 15 results are recorded [above](#live-verification-on-2026-12-15).

Perform a bounded live verification covering:

1. Appointment creation.
2. Rescheduling without Professional reassignment.
3. Rescheduling with Professional reassignment, verifying both notifications.
4. Appointment cancellation.

Verify:

- correct template and parameters;
- correct recipient;
- correct Business-local Appointment details;
- provider acceptance;
- actual message receipt;
- corresponding provider delivery evidence and attempt correlation in PostgreSQL.

Recheck the existing Customer conversational flow through the same WhatsApp
sender after enabling Professional notifications.

Restore temporary test phone configuration when appropriate.

Do not intentionally induce unnecessary live provider failures. Failure handling, ordering and recovery are verified through automated tests.

Record actual verification results and any unresolved limitations.

S13's previous phone-based template verification does not establish that the four S14 templates work.

If template approval or live delivery cannot be verified, report the limitation explicitly for Developer disposition. Do not claim successful delivery based solely on provider acceptance.

The accepted residual limitations of S13 remain outside S14 unless a concrete incompatibility prevents implementation.

---

# Slice acceptance

S14 is complete when:

- FR-10 and BR-10 are satisfied within the agreed scope.
- Professionals receive notifications for Appointment creation, rescheduling and cancellation.
- Professional reassignment generates notifications for both affected Professionals.
- Notification content identifies the Service, Appointment date/time and type of change.
- Notification obligations are persisted atomically with their corresponding Appointment changes and audits.
- Missing recipient or sender configuration does not prevent valid Appointment operations.
- External delivery failures never revert committed Appointment operations.
- Existing WhatsApp delivery persistence, queue, worker, retry, reconciliation and callback infrastructure are reused.
- Delivery ordering is enforced per Appointment and Professional.
- Professional notification failures cannot interrupt Customer Conversations or create sender suspension.
- Provider acceptance and confirmed delivery are tracked without introducing read tracking.
- Existing reactive WhatsApp behavior remains valid.
- Required automated validation passes.
- Live template delivery is verified, or unresolved external verification limitations are explicitly documented and accepted by the Developer.
- No unrelated or future-slice functionality has been introduced.

S14 remains **Done** for V1 development as of December 10, 2026. The Developer
closed the previously accepted external verification limitation on
December 15, 2026, with [live receipt and callback verification](#live-verification-on-2026-12-15).

Do not create a Git commit or change Git state. The Developer controls repository history.
