# S15 — Customer reminders

**Status:** Done
**Depends on:** S05, S07, S08, S09, S12, S13, S14
**Covers:** FR-12; BR-11

## Goal

Schedule and deliver Customer Appointment reminders according to Business configuration.

Reuse the existing S13 WhatsApp delivery infrastructure and the proactive template messaging introduced in S14.

## Implementation constraints

- PostgreSQL remains authoritative for reminder scheduling and delivery state.
- Laravel owns reminder eligibility, scheduling and invalidation.
- n8n remains responsible for provider-specific transport.
- Reuse existing delivery states, retry policies, attempt ownership, reconciliation, queue, worker and callback processing.
- Reminder delivery must not interfere with Customer Conversations, Professional notifications or committed Appointment operations.
- Do not introduce a separate reminder ledger, scheduler, queue, worker, AI agent or generalized notification framework.
- Preserve the accepted residual limitations of S13 and the existing S14 delivery guarantees.

Consult FR-12, BR-11, the applicable architecture sections, ADR-0001, ADR-0002, ADR-0005, ADR-0006 and the relevant S13/S14 implementation contracts.

Follow `AGENTS.md` and applicable nested repository instructions.

---

# Task 1 — Business configuration and Customer contact phone

## Goal

Establish configurable reminder timing and usable optional Customer contact phones.

## Implementation

### Business configuration

Add to `businesses`:

| Field                        | Type                  | Default |
| ---------------------------- | --------------------- | ------- |
| `customer_reminders_enabled` | Boolean, not nullable | `false` |
| `customer_reminder_minutes`  | Integer, nullable     | `null`  |

A configured lead time must be positive. Enabled reminders require a positive lead time.

Add the corresponding persistence constraints, casts and configuration validation.

Seed Lúmina according to `docs/reference-business.md`:

- reminders enabled;
- reminder lead time: 1440 minutes.

Business policy is evaluated when a reminder is generated. Existing reminders retain their scheduled time even if the Business subsequently changes the lead time or disables reminders.

Do not retroactively recalculate, cancel or create reminders following configuration changes.

### Customer phone

Use only `Customer.phone`, voluntarily provided during registration, for reminder addressing.

Phone provision is the accepted V1 functional basis for appointment-related communication. Do not introduce separate authorization fields or consent-management infrastructure.

Never use inbound `sender_phone`, BSUID or other provider metadata as fallback contact information.

Preserve mandatory Customer registration for real Appointment creation and optional phone provision.

### Phone normalization

Extend `RegisterCustomer` to normalize valid phone numbers to E.164 before persistence.

Use the applicable Business's trusted `country_code` to interpret national numbers. Do not hardcode a country or unnecessarily request an international prefix.

For a Spanish Business, all these inputs must produce `+34612345678`:

- `612345678`;
- `612 345 678`;
- `34612345678`;
- `+34612345678`;
- `0034612345678`.

Support common formatting separators and valid explicitly international numbers.

Reject invalid or ambiguous numbers while allowing registration without a phone.

Supply trusted Business country context through the smallest necessary adjustment to `RegisterCustomer` and its callers.

Preserve phone non-uniqueness and existing identity semantics.

Normalize existing stored phones for reminder routing without modifying historical Customer records. Unusable phones make reminders ineligible. Do not perform a bulk migration.

### Conversational registration

Minimally update the existing agent instructions and registration tool description:

- Request the existing registration data naturally, with an optional phone.
- Do not routinely explain the phone's purpose during registration.
- If the Customer declines the phone, explain once that providing it allows appointment-related communication, including reminders, and that without it they will not receive reminders.
- Respect continued refusal and proceed without a phone.
- If registration itself is declined, clarify that registration is required to book, that the phone is optional, and explain its reminder benefit without insisting.

Example clarification:

> El teléfono es opcional. Si nos lo facilitas, podremos enviarte, por ejemplo, recordatorios de tus citas. Si prefieres no darlo, puedes reservar igualmente, pero no recibirás esos recordatorios.

This is conversational guidance, not a mandatory response template.

Do not introduce Customer profile editing, re-registration or additional AI calls.

## Acceptance criteria and tests

Extend the existing Business, registration and Conversation tool tests.

Cover:

- Configuration defaults, valid policies and invalid lead times.
- Lúmina reference configuration.
- All approved phone formats, valid international numbers and invalid inputs.
- Trusted country resolution and missing country configuration.
- Registration without a phone and duplicate contact phone values.
- Preservation of existing registration and identity guarantees.
- Refusal guidance and continued registration without a phone.
- No use of inbound transport metadata as Customer contact data.

Do not implement reminder persistence in this task.

---

# Task 2 — Reminder persistence and Appointment integration

## Goal

Persist and invalidate reminder obligations atomically with authoritative Appointment changes.

## Implementation

### Scheduling

Generate a reminder when an Appointment is created or effectively rescheduled if:

- Business reminders are enabled;
- the configured lead time is valid;
- the Appointment is confirmed and future;
- the Customer has a usable contact phone;
- the configured reminder time has not already passed.

Calculate:

    scheduled_at = starts_at - customer_reminder_minutes

Use authoritative UTC instants and elapsed minutes.

For a 24-hour policy:

| Appointment lead time | Behavior                    |
| --------------------- | --------------------------- |
| More than 24 hours    | Schedule normally.          |
| Exactly 24 hours      | Immediately eligible.       |
| Less than 24 hours    | Do not generate a reminder. |

Do not generate immediate catch-up reminders for late bookings.

Missing or invalid Customer phones produce no reminder obligation.

### Schedule identity

Use the originating `AppointmentAudit` to identify each effective schedule.

Creation establishes the initial revision. Rescheduling establishes a new revision only when `starts_at`, `ends_at` or assigned `professional_id` changes.

No-op and buffer-only updates preserve the existing revision.

An A→B→A reschedule produces distinct revisions. A previously delivered reminder does not prevent an independently eligible reminder for a later revision.

### Delivery ledger

Extend `whatsapp_message_deliveries`:

- Add the `customer_reminder` source, widening the existing source column as necessary.
- Add nullable timezone-aware `scheduled_at`, required for reminders and absent for existing sources.
- Reuse existing audit references, routing snapshots, template fields and delivery lifecycle metadata.
- Enforce a partial unique index on `appointment_audit_id` for reminder rows.
- Extend source, routing and immutable snapshot constraints.
- Add indexes required for bounded due-work selection and invalidation.

Reminder records must not reference reactive inbound events, Conversations, AI turns, assistant messages or Professional notification recipients.

Resolve the Appointment and Customer through existing relationships. Avoid redundant foreign keys.

### Template

Use the following proactive WhatsApp template:

- Name: `customer_appointment_reminder`
- Category: `UTILITY`
- Language: Spanish (Spain), `es_ES`, confirmed through the Meta Graph API.
- Header: `Recordatorio de cita`
- No buttons or media.

Body:

    Hola, {{1}}. Te recordamos que tienes una próxima cita.

    Servicio: {{2}}
    Profesional: {{3}}
    Fecha: {{4}}
    Hora: {{5}}

    Si necesitas modificar o cancelar tu cita, puedes hacerlo a través de este chat.

Ordered body parameters:

1. Customer first name.
2. Service name.
3. Professional customer-facing display name.
4. Business-local Appointment date (`DD/MM/YYYY`).
5. Business-local Appointment time range (`HH:mm–HH:mm`).

Reuse S14 formatting and immutable payload conventions. Preserve the existing Professional display-name fallback.

Generate template parameters deterministically from authoritative data. Do not include scheduling buffers or unrelated personal information.

Reuse proactive Business sender selection and snapshot conventions without depending on the Professional notification feature flag.

Missing or ambiguous sender configuration produces a terminal configuration-failure record, following S14 conventions.

### Appointment integration

Integrate a small reminder component into the existing authoritative capabilities:

| Operation                         | Behavior                                                     |
| --------------------------------- | ------------------------------------------------------------ |
| `CreateAppointment`               | Generate an eligible reminder.                               |
| Effective `RescheduleAppointment` | Invalidate the previous reminder and evaluate a replacement. |
| No-op or buffer-only rescheduling | Preserve the existing reminder.                              |
| `CancelAppointment`               | Invalidate remaining reminder send eligibility.              |
| `RecordAppointmentAttendance`     | Invalidate remaining reminder send eligibility.              |

Always invalidate an obsolete reminder after effective rescheduling, even when the new schedule does not qualify for a replacement.

Perform scheduling and invalidation within the Appointment and audit transaction, including any S12 outer transaction.

Unexpected reminder persistence failures roll back the mutation and audit, following S14 atomicity conventions. Expected ineligibility or routing configuration failures do not abort valid operations.

Preserve historical reminders, attempt correlation and provider evidence. Do not rewrite or reactivate obsolete deliveries.

Use the existing after-commit mechanism if dispatching immediately eligible reminders. Future reminders must be discovered through reconciliation.

Prevent reminder rows from entering existing send paths until Task 3 supports them.

## Acceptance criteria and tests

Cover:

- Valid reminder source shape, routing, template data, uniqueness and immutability.
- Existing reactive and Professional ledger compatibility.
- Enabled and disabled Business policies.
- Missing, invalid and valid Customer phones.
- Lead-time boundaries and UTC arithmetic across daylight-saving changes.
- Correct template parameters and Business-local formatting.
- Missing or ambiguous sender configuration.
- Effective rescheduling, same-time reassignment and A→B→A revisions.
- Rescheduling after previous reminder delivery.
- No-op and buffer-only rescheduling.
- Invalidation without an eligible replacement.
- Cancellation and both attendance outcomes.
- Nonretroactive Business policy changes.
- Appointment transaction rollback, S12 outer rollback and committed-operation replay.
- Preservation of historical delivery evidence.

Do not enable actual reminder delivery.

---

# Task 3 — Scheduled delivery and recovery

## Goal

Extend existing WhatsApp delivery processing to authorize due reminders and prevent obsolete or expired sends.

## Implementation

Extend the relevant existing eligibility, claim, lifecycle and reconciliation components.

Keep `scheduled_at` distinct from `next_attempt_at`.

Reuse the existing 30-second WhatsApp reconciler to discover due reminders. Future reminders must not consume ready-dispatch batch capacity.

### Send eligibility

At claim acquisition and final pre-HTTP authorization, require:

- `scheduled_at <= now`;
- existing retry and attempt eligibility;
- a confirmed Appointment with `starts_at > now`;
- the originating audit is the current effective schedule revision;
- current Appointment Service, Professional and timing match that revision;
- the current normalized Customer phone matches the persisted recipient;
- valid operational sender routing.

Do not re-evaluate the current Business reminder policy for existing obligations.

Do not silently reroute a reminder following a phone or sender change.

Preserve immutable presentation snapshots. Changes to display names or Business timezone are not effective Appointment rescheduling operations in V1.

If a concrete conflict with BR-11 is discovered, report it before changing the approved snapshot lifecycle.

### Expiry and failure isolation

Extend existing reconciliation expiry processing so reminders become permanently ineligible at Appointment start, even when transport is disabled, suspended or unavailable.

Reuse the existing retry, attempt ownership, uncertainty and callback mechanisms without changing their policies.

Reminder deliveries do not participate in reactive FIFO or Professional notification ordering.

Reminder failures must not interrupt Conversations, invalidate proposals, create sender suspension or block other delivery sources.

Respect existing sender suspension.

### Concurrency

Acquire the Appointment lock before the reminder delivery row whenever both are required.

Verify compatibility with the existing sender-suspension and participant lock ordering. In particular, account for the sender lock already held by conversational Appointment mutations.

Do not introduce Appointment locking into evidence-only callbacks.

Keep HTTP calls outside PostgreSQL transactions.

A mutation winning before final send authorization must prevent the obsolete request.

Accept the existing residual race between final authorization and actual HTTP submission. A request already in flight cannot be guaranteed retractable.

Preserve attempt correlation and allow late provider evidence without restoring send eligibility.

### Operational enablement

Introduce an independent reminder send gate:

    WHATSAPP_CUSTOMER_REMINDERS_ENABLED=false

Following S14 conventions, this controls actual sending, not obligation persistence or Business policy.

Keep it disabled until the required template and routing verification is complete.

## Acceptance criteria and tests

Extend existing delivery recovery, status callback and runtime tests.

Cover:

- Due-time and Appointment-start boundaries.
- Future reminders mixed with existing delivery sources.
- Lost dispatch, duplicate Jobs and bounded reconciliation.
- Expiry while transport is disabled, suspended or unavailable.
- Retry eligibility crossing Appointment start.
- Stale schedule revisions and changed Customer phones.
- Business policy changes without retroactive invalidation.
- Claim and final-authorization races with Appointment mutations.
- Global lock ordering using existing PostgreSQL concurrency tests.
- In-flight invalidation and late provider evidence.
- Existing retry and uncertainty guarantees for the reminder source.
- Failure isolation and existing reactive/Professional delivery regressions.

Use fake transport for normal automated tests.

---

# Task 4 — WhatsApp template transport

## Goal

Deliver the Customer reminder template through the existing proactive WhatsApp transport.

## Implementation

Extend `N8nWhatsAppTransport` and applicable delivery source accessors to support `customer_reminder`.

Reuse the existing S14 phone-based template contract, converting the canonical recipient to Meta's digits-only format.

Add `customer_appointment_reminder` and its exact five-parameter contract to the existing `Validate send request` node in:

    integrations/n8n/workflows/whatsapp-outbound.json

Preserve existing authentication, validation limits, provider mapping, attempt correlation and response normalization.

Do not introduce another workflow, automatic n8n retries or free-form fallback.

Do not modify the inbound workflow unless an actual incompatibility is discovered.

Receiving a reminder does not establish Customer identity or Appointment authorization. Replies continue through the existing conversational identity flow.

Do not introduce phone verification or cross-account identity linking.

Document new operational configuration in `.env.example` and the relevant runbook.

Keep live reminder sending disabled.

## Acceptance criteria and tests

Extend existing Laravel transport and status tests and `integrations/n8n/workflows.test.cjs`.

Cover:

- Correct recipient, template, language and ordered parameters.
- Invalid routing and invalid template parameters.
- Existing attempt and provider-status correlation.
- Regression coverage for the four Professional templates and reactive transport.

Run the complete workflow test suite.

---

# Task 5 — Final verification and acceptance

Run the complete backend and n8n validation required by the repository.

Extend the existing runtime test to verify automatic reminder scheduling, due dispatch, recovery, invalidation and callback handling using provider fakes.

Verify unchanged reconciliation cadences and existing Customer and Professional delivery behavior.

Review implementation against FR-12, BR-11 and this slice plan.

## Technical acceptance — 2026-12-15

All implementation tasks and automated acceptance requirements are complete.
The Developer accepted the implementation after review against FR-12, BR-11 and
this slice plan. Automated verification covered:

- Business-level reminder policy and configurable lead time, plus Customer
  phone normalization and optional phone registration.
- Durable scheduling within the authoritative Appointment transaction, with
  eligibility checks that prevent reminders for bookings without sufficient
  lead time or a usable Customer phone.
- Invalidation on cancellation and effective rescheduling, replacement
  scheduling when the new schedule is eligible, immutable delivery snapshots,
  and unique delivery obligations.
- Due-time enforcement, final send authorization, lost Redis job recovery
  through PostgreSQL reconciliation, and duplicate submission prevention.
- Retry, uncertainty and expiration handling, plus provider callbacks and
  attempt correlation.
- Isolation of reminder failures from Appointment validity and Customer
  Conversations, preservation of reactive and Professional delivery behavior,
  and reuse of the existing WhatsApp worker, Redis queue and scheduler.

The runtime integration test exercises real Appointment application actions,
automatic reminder scheduling and due dispatch, invalidation of an obsolete
queued reminder, recovery of a lost replacement job, duplicate job protection,
and delivery confirmation through a simulated provider callback. Reconciliation
cadences remain 30 seconds for WhatsApp and 60 seconds for Conversations.

The approved design limitations remain in effect: presentation snapshots are
immutable, Business reminder policy changes do not retroactively change existing
obligations, and a residual race remains between final authorization and
external submission. A request already in flight cannot be guaranteed
retractable.

## Final automated validation

| Check | Latest completed result |
| --- | --- |
| Full backend suite | 1,123 tests passed, 10,740 assertions |
| Focused backend validation | 150 tests passed |
| Standalone runtime validation | 2 tests passed |
| n8n workflow validation | 11 tests passed |
| Composer lint and validation | Passed |
| `git diff --check` | Passed |
| Public Web lint and build | Passed during Task 5 verification |

## Dependency maintenance

The latest separate dependency audit reported 16 advisories across five
existing locked packages. Dependencies were unchanged. The advisories remain
an outstanding maintenance concern separate from S15 functional acceptance.

## [Developer] Provider and local environment verification

- Both S15 database migrations were applied locally. Lúmina's Business
  reminder policy was configured as enabled with a lead time of 1,440 minutes.
- The configured WhatsApp sender was verified to resolve uniquely to Business
  ID `1`.
- The existing n8n outbound workflow was updated and published.
  **Validate send request** supports `customer_appointment_reminder` with the
  [five ordered body parameters](#template). Existing credentials, webhook
  configuration and inbound workflows were preserved.
- Meta Graph API confirmed `es_ES` for `customer_appointment_reminder`.
  Laravel generates both Professional notifications and Customer reminders with
  `es_ES`.
- The Developer inspected the local delivery ledger before enabling
  Professional notifications and found no legacy `es` deliveries requiring
  remediation. Continue to follow the
  [legacy delivery procedure](../../../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
  before enabling sends. Existing delivery snapshots stay immutable and
  retries use the stored language unchanged.

## Accepted residual external verification limitation

As of December 15, 2026, `customer_appointment_reminder` has been created in
Meta with `es_ES`; approval is pending. Implementation and automated
verification are complete. The [S14 live verification](S14-professional-notifications.md#live-verification-on-2026-12-15)
confirmed live template delivery and callback correlation through the shared
WhatsApp delivery infrastructure. Live scheduled delivery and actual receipt of
the specific Customer reminder template remain unverified. Simulated callbacks
and provider acceptance alone do not establish receipt.

The Developer explicitly accepts this residual limitation and authorizes S15 to
be marked **Done**. No further implementation is currently required. The
[deferred live smoke test](#deferred-verification-checklist) remains a Developer
verification obligation and does not block S16.

## [Developer] Live smoke test

### Deferred verification checklist

Pending Meta approval. Keep `WHATSAPP_CUSTOMER_REMINDERS_ENABLED=false` until
approval and the pre-enable checks below are complete. These are live manual
checks; existing automated coverage uses provider fakes.

- [ ] Confirm template approval, availability to the configured sender,
  language `es_ES` and the [five ordered body parameters](#template).
- [ ] Inspect existing pending reminder deliveries before enabling sends.
  Follow the
  [legacy delivery procedure](../../../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
  for any `es` snapshots.
- [ ] Configure an authorized test Customer with the Developer's phone number.
- [ ] Temporarily set a short positive reminder lead time, for example five minutes.
- [ ] Enable only `WHATSAPP_CUSTOMER_REMINDERS_ENABLED`, keep the independent
  Professional send gate off, and reload the runtime configuration.
- [ ] Book an eligible Appointment through the real WhatsApp Conversation flow.
- [ ] Verify the persisted reminder, its recipient, template parameters and `scheduled_at`.
- [ ] Confirm that no reminder is submitted before `scheduled_at`.
- [ ] Confirm the existing worker submits the approved template when due and
  the test Customer actually receives the correct reminder on WhatsApp.
- [ ] Verify provider acceptance, delivery evidence, attempt correlation and
  absence of duplicate submissions in PostgreSQL.
- [ ] Complete the remaining manual Task 5 checks:
  - [ ] Bookings without sufficient lead time or without a phone produce no reminder.
  - [ ] Cancellation prevents an unsent reminder.
  - [ ] Effective rescheduling prevents submission of the obsolete reminder
    and schedules an eligible replacement at the correct time.
  - [ ] Optional phone refusal and existing Customer identity behavior still work.
- [ ] Restore the Business reminder lead time to 1,440 minutes and remove
  temporary test configuration where appropriate.
- [ ] Disable the reminder send gate after verification and reload the runtime
  configuration.
- [ ] Record the actual results and close the residual external verification
  limitation.

## [Developer] Operational defaults

The intended configuration outside live verification is:

```dotenv
WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false
WHATSAPP_CUSTOMER_REMINDERS_ENABLED=false
```

Lúmina's Business reminder policy remains enabled with a lead time of 1,440
minutes. The gates control sending; they do not disable Business reminder policy
or the creation of eligible reminder obligations. The Developer intends to
restore the send gates to these defaults and remove the temporary notification
phone numbers from both Professionals. That cleanup has not been confirmed.

---

# Slice acceptance

S15 is complete when FR-12 and BR-11 are satisfied within the agreed send-boundary limitation, all task acceptance criteria pass, existing S13/S14 behavior remains valid, and live verification is completed or its limitations are explicitly accepted by the Developer.

S15 is **Done** as of December 15, 2026, with the
[explicitly accepted residual external verification limitation](#accepted-residual-external-verification-limitation).

Run the mandatory validation after each implementation task and follow the implementation and reporting protocol in `AGENTS.md`.

The Developer controls final acceptance, roadmap status and Git history.
