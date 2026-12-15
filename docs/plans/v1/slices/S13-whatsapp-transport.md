# S13 — WhatsApp transport through n8n

**Status:** Done — accepted by the Developer on December 9, 2026, with [three explicit exceptions](#accepted-residual-limitations).<br>
**Depends on:** S10, S11, S12, S12A  
**Covers:** FR-08; FR-14; BR-07

## Goal

Connect real inbound and outbound WhatsApp messaging to the existing Laravel conversational application through n8n and the official Meta WhatsApp Cloud API.

Reuse the existing Business, Customer, Conversation, AI and Appointment capabilities without introducing another conversational agent or duplicating Business logic.

Ensure that outbound responses are delivered through a durable, recoverable process and that terminal transport failures interrupt affected Conversations without compromising authoritative Business operations.

## Expected outcome

- Customers can interact with Appointment Assistant through WhatsApp.
- Trusted WhatsApp identity supports existing Customer resolution and registration.
- Inbound messages initiate the asynchronous processing established in S12A.
- Accepted assistant responses produce durable outbound deliveries.
- Delivery retries are bounded and safe.
- Missing responses do not cause incoherent conversational continuation.
- Transport failures never revert or duplicate committed Appointment operations.
- Unresolved incidents remain persistent and diagnosable.

---

## 1. Existing implementation and relevant constraints

S04 establishes persistent Customer identity and registration through trusted channel identifiers.

S10 provides Conversation persistence, participant-scoped synchronization, inactivity handling and inbound message idempotency.

S11 and S12 provide ordered AI-turn processing, claim ownership, durable proposals, explicit confirmation and recoverable authoritative Appointment results.

S12A provides automatic asynchronous Conversation processing, persistent retry budgets, scheduled reconciliation and deterministic emergency responses.

Inspect the relevant existing implementation before extending these boundaries. Reuse compatible components and conventions without introducing a generalized recovery or messaging framework.

### Applicable architectural decisions

- **ADR-0001:** Maintain the pragmatic Laravel modular monolith.
- **ADR-0002:** PostgreSQL remains authoritative for durable application state.
- **ADR-0004:** Laravel AI SDK remains responsible for conversational AI integration.
- **ADR-0005:** Use Laravel Queues backed by Redis.
- **ADR-0006:** Use n8n for provider-specific transport, not Business logic.

Read the Product requirements identified by `Covers`, the applicable architecture sections, ADRs and repository instructions.

---

## 2. Design decisions

### 2.1. Provider and integration boundaries

Use the official Meta WhatsApp Cloud API directly.

Reuse the Developer's existing self-hosted n8n instance. Do not deploy another instance or add n8n to the project Docker Compose runtime.

Use Meta's Developer test number and authorized test recipients during development. A dedicated production telephone number is not required for S13.

Prefer native n8n WhatsApp nodes where they satisfy the required integration contract. Use the n8n HTTP Request node against the official API when native nodes cannot support required identity or correlation fields.

Responsibilities:

- n8n verifies provider communications, normalizes events, forwards requests and executes provider-specific message delivery.
- Laravel owns Customer identity, Conversation processing, Business authorization, outbound delivery state, retry eligibility and recovery.

Maintain three independent completion boundaries:

1. **Business operation completion:** Appointment, audit and authoritative operation result have committed.
2. **Internal conversation completion:** Assistant response and AI turn have committed.
3. **External message delivery:** Meta accepts the outbound request and may subsequently confirm delivery.

A failure at the third boundary must never revert or repeat work completed at the first two boundaries.

### 2.2. Authentication and configuration

Verify Meta's initial webhook subscription challenge and authenticate subsequent events using the provider's signature-verification mechanism.

Use the native WhatsApp Trigger only after verifying that the installed version correctly validates `X-Hub-Signature-256` against the original request body.

Use independent, dedicated Bearer credentials for machine-to-machine communication:

- `N8N_TO_LARAVEL_TOKEN`
- `LARAVEL_TO_N8N_TOKEN`

Use HTTPS for external communications.

Protect Laravel integration endpoints through a narrowly scoped authentication middleware using constant-time token comparison. Missing, invalid or unconfigured credentials must fail closed.

Protect the outbound n8n webhook using its supported header authentication mechanism.

Store secrets in n8n Credentials and environment-backed Laravel configuration. Access environment variables through configuration files.

Document new application configuration variables in `.env.example`, including safe example values for non-secret settings. Do not add unrelated Laravel configuration variables.

Do not expose secrets, unnecessary Customer information or raw provider payloads through logs, repository files or workflow exports.

Integration authentication does not replace existing application authorization.

### 2.3. Business and Customer identity

Configure an explicit association between Meta's Business `phone_number_id` and the internal Business.

Reject unknown Business phone-number identifiers and invalid Business configuration. Do not select the first Business or hardcode Lúmina-specific behavior.

Use the Business-Scoped User ID (BSUID) from `messages[].from_user_id` as the canonical WhatsApp participant identity.

Keep participant identity separate from outbound addressing. Use the phone number exposed by Meta on the originating message when available, and otherwise address the reply by BSUID as described in section 2.7.

Verify stable inbound availability and identity scope in the controlled environment. Report any remaining limitations. A telephone number cannot substitute for a missing BSUID or merge participant identities.

Treat external identifiers as opaque strings.

Reuse the canonical participant identity through existing S04 and S10 capabilities.

Preserve existing registration behavior:

- Unregistered Contacts may request information and availability.
- Registration is required before creating a real Appointment.
- First name and surname remain required registration data.
- Contact phone remains optional.
- Returning Customers resolve through their persistent channel identity.
- WhatsApp profile names, message content and telephone numbers are not identity evidence. The phone supplied by Meta is transport metadata and does not populate the optional Customer contact phone.

Do not introduce new Customer identity infrastructure or multi-Business channel configuration tables.

### 2.4. Inbound transport contract

Introduce an authenticated endpoint conceptually named:

`POST /api/integrations/whatsapp/inbound`

Accept a normalized payload equivalent to this synthetic example:

```json
{
  "phone_number_id": "123456789012345",
  "sender_id": "US.example-sender",
  "sender_phone": "12025550100",
  "message_id": "wamid.example123",
  "message_type": "text",
  "content": "Quiero reservar una limpieza facial mañana"
}
```

The WhatsApp channel is implicit. Laravel resolves internal Business, Customer and Conversation identifiers.

`phone_number_id` identifies the Business sender; `sender_id` is the required participant BSUID. Include `sender_phone` only when Meta supplies `messages[].from` on that message. When present it must be a JSON string of 1–15 ASCII digits without normalization. Do not derive it from a contact record, a status event, or message content.

Validate inputs using existing Laravel validation conventions, including required identifiers, field lengths, recognized message types and non-empty text.

Preserve opaque identifiers and message content without silently truncating or transforming them.

Reuse the existing inbound acceptance and idempotency mechanisms. Use the original Meta message identifier.

Store the optional phone on the inbound event at first durable acceptance. A matching replay does not add, replace or remove the stored phone; existing conflict checks continue to apply.

The endpoint must not invoke OpenAI synchronously or return an assistant response.

| Outcome                                     | HTTP status    |
| ------------------------------------------- | -------------- |
| Newly accepted message                      | `202`          |
| Matching duplicate                          | `200`          |
| Invalid integration credentials             | `401`          |
| Conflicting idempotency reuse               | `409`          |
| Invalid payload or unknown Business         | `422`          |
| Technical failure before durable acceptance | `500` or `503` |

Successful responses contain an explicit `accepted` or `duplicate` status.

If PostgreSQL commits the message and turn but Redis dispatch fails, the message remains accepted and recoverable through S12A.

If persistence fails, do not acknowledge durable acceptance.

n8n may perform bounded forwarding retries using the original payload and message identifier.

Meta webhook acknowledgement and Laravel durable acceptance are separate boundaries. Verify the installed n8n trigger's acknowledgement and execution-persistence behavior.

If Meta is acknowledged before Laravel commits, establish a recoverable forwarding-failure procedure using existing n8n facilities. Failed forwarding must remain visible and safely replayable without replaying outbound provider sends.

If an acceptable recovery path cannot be established, report the integration blocker.

### 2.5. Supported messages

Support reactive text-based Customer interaction.

| Message or event                                                                   | Behavior                                |
| ---------------------------------------------------------------------------------- | --------------------------------------- |
| Text                                                                               | Existing Conversation processing.       |
| Audio, image, video, document, location and other unsupported user-message formats | Deterministic text response.            |
| Reaction or irrelevant event                                                       | Ignore.                                 |
| Delivery status event                                                              | Independent delivery-status processing. |

Use the following initial unsupported-message response:

> Por el momento, solo puedo atender consultas mediante mensajes de texto. Por favor, escríbeme tu consulta.

Generate this response in Laravel without calling OpenAI, downloading media or creating artificial Conversation history.

Durably accept the unsupported event and create its outbound delivery atomically.

Repeated events must not produce repeated replies. Conflicting reuse of an original message identifier across supported and unsupported types must be rejected.

Unsupported-message replies participate in the same participant ordering and delivery guarantees as normal assistant responses.

Respect verified Meta text limits and reactive messaging restrictions. Do not introduce proactive template messaging in S13.

### 2.6. Durable outbound delivery

Introduce a narrow Transactional Outbox for WhatsApp deliveries, conceptually:

`WhatsAppMessageDelivery`

Table:

`whatsapp_message_deliveries`

Create the outbound delivery within the same PostgreSQL transaction that accepts the assistant response, completes the AI turn and performs existing proposal finalization.

This applies to normal AI-generated responses and accepted S12A emergency responses.

If delivery persistence fails, internal Conversation completion must roll back. Previously committed Appointment operations remain authoritative and recoverable through the existing S12A mechanisms.

Dispatch outbound processing after commit.

Conceptual delivery data:

- Internal delivery identifier and Business reference.
- Nullable assistant-message reference.
- Conversation, turn or original inbound-event correlation.
- Unique logical idempotency key.
- Business phone-number identifier and recipient identity.
- Immutable outbound text.
- Delivery status and nullable provider message identifier.
- Attempt count, attempt identity and claim lease.
- Retry eligibility and uncertainty deadline.
- Failure classification and bounded diagnostic information.
- Relevant acceptance, delivery and terminal-disposition metadata.
- Standard persistence timestamps.

Use the minimum fields, constraints and indexes necessary to enforce the approved behavior.

Read the transport address from the related inbound event for normal, emergency and unsupported-message replies. Existing events without a stored phone continue to use BSUID; do not backfill them or use a phone from another event.

Each accepted assistant message produces at most one logical outbound delivery. Unsupported events similarly produce at most one deterministic delivery.

Do not duplicate Customer or Appointment data unnecessarily.

Supported delivery states:

| State       | Meaning                                               |
| ----------- | ----------------------------------------------------- |
| `pending`   | Persisted work awaiting an eligible send.             |
| `sending`   | An authorized send attempt is in progress.            |
| `accepted`  | Meta has accepted the send request.                   |
| `delivered` | Confirmed provider delivery evidence exists.          |
| `failed`    | A known failure, classified as retryable or terminal. |
| `uncertain` | Provider acceptance cannot be determined.             |

Preserve terminal Conversation handling independently from subsequent provider evidence.

An unresolved uncertain outcome must not be misrepresented as confirmed non-delivery.

Non-WhatsApp paths must not create WhatsApp deliveries.

### 2.7. Asynchronous outbound transport

Introduce a thin Laravel Job conceptually named:

`SendWhatsAppMessage`

Pass only the stable delivery identifier. Retrieve current authoritative state from PostgreSQL during execution.

Use a separate logical delivery queue, conceptually `whatsapp-delivery`, backed by the existing Redis infrastructure.

Use separate workers for the `default` Conversation queue and the `whatsapp-delivery` queue in local development. See the [local runtime instructions](../../../../integrations/n8n/README.md#local-development-runtime).

Conceptual n8n endpoint:

`POST /webhook/appointment-assistant/whatsapp/send`

Normalized request (synthetic example):

```json
{
  "delivery_id": "delivery-reference",
  "attempt_id": "attempt-reference",
  "phone_number_id": "123456789012345",
  "recipient_id": "US.example-sender",
  "recipient_phone": "12025550100",
  "message_type": "text",
  "content": "Tu cita ha quedado confirmada."
}
```

The delivery identifier remains stable across attempts. The attempt identifier uniquely identifies an authorized send.

`recipient_id` remains the required BSUID. Laravel includes `recipient_phone` only when the related inbound event has a stored phone. Before calling Meta, n8n validates the request and sets only `to` when `recipient_phone` is present, or only `recipient` when absent. n8n executes one provider call and returns a normalized result. Reject an invalid supplied phone before a provider call; never switch address or make another call in response to rejection. Laravel-authorized retries of the same delivery use the same address.

Conceptual responses:

```json
{
  "status": "accepted",
  "provider_message_id": "wamid.example456"
}
```

```json
{
  "status": "rejected",
  "provider_error_code": "example_error_code"
}
```

```json
{
  "status": "uncertain"
}
```

Include only the bounded failure information necessary for Laravel to classify the outcome.

A successful HTTP status alone does not prove provider acceptance.

Laravel is the only component responsible for authorizing outbound retries. Disable automatic outbound HTTP retries, n8n provider-send retries and automatic replay of outbound workflows.

Use `attempt_id` as Meta's `biz_opaque_callback_data`, subject to Task 1 verification.

This provides correlation, not provider-level idempotency.

### 2.8. Retry lifecycle and reconciliation

Use the following initial configurable policy:

| Parameter                              | Value                            |
| -------------------------------------- | -------------------------------- |
| Maximum authorized attempts            | 3, including the initial attempt |
| First retry delay                      | 30 seconds                       |
| Second retry delay                     | 120 seconds                      |
| Delivery reconciliation interval       | 30 seconds                       |
| Uncertain-outcome wait                 | 180 seconds                      |
| Automatic resend of uncertain outcomes | Never                            |

Acquire delivery claims through short PostgreSQL transactions using row locking and the required participant synchronization.

An authorized claim atomically consumes one attempt and establishes its unique identity and lease.

Duplicate Jobs, reconciliation scans, busy claims and ineligible work do not consume attempts.

Commit the claim before making external HTTP calls. Validate attempt ownership and current delivery state when persisting results.

Retry only when reliable evidence establishes that:

- Meta did not accept the previous send.
- The failure is temporary.
- The delivery remains eligible.
- The retry budget has not been exhausted.

Timeouts, ambiguous provider responses and generic infrastructure errors must not automatically be treated as safe rejections.

An expired `sending` claim becomes `uncertain`, even if the worker may have terminated before making the external request.

Never automatically resend an uncertain delivery.

Wait up to 180 seconds from entry into `uncertain` for reliable provider evidence. Do not reset the deadline during reconciliation.

If uncertainty remains unresolved, establish a terminal outcome and interrupt the affected Conversation.

Use Laravel Scheduler to perform bounded reconciliation every 30 seconds.

Recover:

- Pending deliveries with missing or lost dispatch.
- Eligible retryable failures.
- Expired sending claims.
- Expired uncertainty deadlines.
- Interrupted terminal handling.

Normal dispatch remains immediate. Reconciliation is the recovery mechanism.

Keep S12A's existing reconciliation interval unchanged.

Align provider, n8n, Laravel HTTP, worker, Redis reservation and delivery-claim timeouts. Verify actual runtime configuration rather than introducing speculative timeout values.

No database transaction or lock may remain open during external HTTP calls.

### 2.9. Provider status events

Introduce an authenticated endpoint conceptually named:

`POST /api/integrations/whatsapp/status`

Normalized payload:

```json
{
  "phone_number_id": "123456789012345",
  "attempt_id": "attempt-reference",
  "provider_message_id": "wamid.example456",
  "status": "delivered"
}
```

Include normalized failure information and provider timestamps where necessary.

Use verified attempt correlation or an already established, correctly scoped provider message identifier.

Handle provider statuses as follows:

- `sent`: evidence of acceptance.
- `delivered`: evidence of confirmed delivery.
- `read`: equivalent delivery evidence without separate read tracking.
- `failed`: classify and record the failure.

Apply status updates transactionally.

Handle duplicate, delayed, out-of-order and callback-before-HTTP-response events without regressing stronger evidence or authorizing stale attempts.

Unknown or conflicting references must not modify unrelated deliveries. Preserve sufficient diagnostic evidence for investigation and safe replay where applicable.

Once Meta has accepted a message, a subsequent delivery failure must not trigger an automatic resend.

Late evidence may improve the recorded transport outcome, but must not reopen an interrupted Conversation, reactivate a proposal or restart terminal work.

### 2.10. Conversation ordering and confirmation safety

Maintain FIFO processing for the same Business, channel and participant.

Preserve independent processing across participants.

Persist new inbound messages even while earlier work is awaiting delivery.

A subsequent normal WhatsApp turn must not begin processing while an earlier response is:

- Pending.
- Sending.
- Awaiting an eligible retry.
- Uncertain within its evidence-wait period.

Similarly, subsequent outbound deliveries must not overtake preceding unresolved work.

Provider acceptance is sufficient to continue ordinary Conversation processing. Confirmed device delivery is not required for every response.

Use durable inbound acceptance ordering and existing participant synchronization. Do not rely solely on Redis ordering or outbound-record creation order.

This also applies when unsupported events arrive between normal text messages.

Blocked work must not consume processing attempts. Release eligible work promptly when its predecessor is accepted, retaining scheduled recovery for lost continuation dispatches.

This guarantees application-controlled submission ordering, not absolute device reception ordering.

#### Appointment confirmation

Preserve every existing S12 confirmation and authorization guarantee.

For real WhatsApp interactions, additionally require confirmed delivery evidence for the exact accepted assistant confirmation-request message before the confirming inbound message was durably accepted.

Provider acceptance alone is insufficient.

A callback received after the confirming inbound message must not retroactively authorize that message.

Establish the required causal ordering using durable evidence and existing participant synchronization.

If delivery evidence is unavailable, do not execute the proposed Appointment operation. Use the existing proposal lifecycle to request fresh explicit confirmation.

Do not introduce another conversational agent, deterministic proposal renderer or semantic validator.

A subsequent provider failure for an earlier accepted response must interrupt the affected active Conversation without modifying already committed Business operations.

### 2.11. Terminal interruption and operational incidents

Use one controlled interruption mechanism for:

- Definitive delivery failure.
- Exhausted safe retry budget.
- Unresolved uncertainty after the configured deadline.

Do not send another emergency response through the same channel following a terminal delivery failure.

S12A emergency responses continue to use the normal durable delivery mechanism.

Terminal handling must:

1. Persist the failure or unresolved uncertainty.
2. Mark the affected Conversation interrupted.
3. Invalidate its unexecuted `prepared` and `pending` proposals.
4. Fence active claims and safely terminate dependent unfinished turns and unsent deliveries.
5. Preserve Conversation history, accepted responses and completed operation results.
6. Leave an actionable persistent incident.

Use the existing participant synchronization and proposal invalidation mechanisms.

If terminal disposition and Conversation interruption cannot complete atomically, unfinished terminal handling must remain recoverable. Dependent work must not continue between these steps.

A later new inbound message may start a fresh Conversation for the same Customer when the channel is operational, without waiting for the normal inactivity threshold.

Do not replay abandoned messages, proposals or intent.

Known channel-wide configuration failures must suspend processing and delivery for the affected WhatsApp integration.

Use a minimal durable operational control and a documented Developer-controlled resume procedure.

Do not consume retry budgets repeatedly while the channel is suspended, stop unrelated Laravel work or introduce a complex circuit breaker.

Preserve sufficient correlation to determine whether the failed delivery concerns:

- An informational response.
- A confirmation request.
- A successfully created, rescheduled or cancelled Appointment.
- An unchanged or unsuccessful authoritative operation.

Reuse the persisted result belonging to the relevant confirming turn. Do not infer historical outcomes from mutable Appointment state or generated prose.

Provide a documented procedure for inspecting unresolved incidents using existing application facilities, or a minimal read-only inspection mechanism if required.

Administrator notification through email, Telegram or another secondary channel belongs to S22.

### 2.12. Workflow versioning

Maintain two importable, sanitized n8n workflow definitions:

```text
integrations/
└── n8n/
    ├── README.md
    └── workflows/
        ├── whatsapp-inbound.json
        └── whatsapp-outbound.json
```

The inbound workflow verifies and classifies provider events, normalizes messages and statuses, and forwards them to authenticated Laravel interfaces.

The outbound workflow authenticates Laravel, validates the normalized request, performs one provider send and returns the normalized result.

Handle every relevant event in a provider notification. Do not silently discard additional batched events.

The Agent prepares the workflow definitions and documentation. The Developer configures credentials, imports workflows and verifies the actual integration.

Exported workflows must not contain real credentials, personal test data or sensitive instance configuration.

---

## 3. Scope boundaries

S13 does not implement:

- Professional notifications or Customer reminders.
- Google Calendar synchronization.
- Public web demo transport or Business Admin.
- Media processing, voice interaction or proactive template messaging.
- Customer identity merging or multi-Business infrastructure.
- Message batching or debouncing.
- Administrator notification delivery.
- A generalized outbox, alerting or recovery framework.
- Another AI agent or scheduling implementation.
- A new n8n deployment or production rollout.

Broader resilience and observability remain within S21 and S22.

---

# Task 1 — WhatsApp Cloud API and n8n foundation [Developer]

## Goal

Verify the real provider and integration prerequisites before implementing Laravel interfaces.

## Implementation [Developer]

1. Create and configure the Meta Developer application and WhatsApp Cloud API test environment.
2. Obtain the test number, authorize a test recipient and exchange real text messages.
3. Configure temporary test credentials and workflows in the existing n8n instance.
4. Verify webhook challenge handling, signature verification and authenticated webhook capabilities.
5. Inspect sanitized inbound text, unsupported-message and delivery-status payloads. Verify canonical sender identity, Business phone-number identity and original message identifiers.
6. Verify outbound addressing and `biz_opaque_callback_data` correlation using native nodes or the official HTTP API.
7. Determine webhook acknowledgement timing and demonstrate recovery of failed forwarding using existing n8n facilities.
8. Establish authenticated HTTPS connectivity between n8n and the Laravel development environment.

Record the installed n8n/node versions, Meta API version, credential-renewal requirements, relevant provider restrictions and verified limitations.

Do not record credentials or personal test data in Git.

## Acceptance criteria and verification

- Real messages can be exchanged using Meta's test environment.
- Webhook verification and required integration authentication are supported.
- Canonical inbound identity and outbound addressing are verified.
- Provider message and attempt correlation are understood.
- Failed inbound forwarding remains diagnosable and safely recoverable.
- Required network connectivity and runtime configuration are identified.
- Unsupported provider capabilities are explicitly reported.

If signature verification, identity, correlation or forwarding recovery cannot satisfy the approved design, resolve the issue with the Developer before implementing the affected functionality.

No Laravel feature implementation is required in this task.

**Developer accepts Task 1 before starting Task 2.**

## Execution results — 2026-11-29

**Outcome:** Accepted for implementation with the outstanding integration checks explicitly identified below.

### Verified environment and provider configuration

- Official Meta WhatsApp Cloud API, Graph API `v27.0`, Developer test WABA, test number and authorized recipient.
- Existing self-hosted n8n Docker instance, version `2.49.7`, with Caddy providing HTTPS.
- Native WhatsApp Trigger node version `1`, Webhook and HTTP Request nodes. The individual versions of the latter two nodes were not recorded.
- Local Laravel development environment with PostgreSQL and Redis running through Docker.

The verified n8n baseline is `2.49.7`. Runtime instability was encountered with `2.49.8`, but its cause was not conclusively established.

Receiving real WhatsApp events required both application-level webhook registration and explicit application subscription to the test WABA through `/{WABA_ID}/subscribed_apps`.

The native WhatsApp Trigger uses Meta application credentials. Authorized Graph API operations were performed using a temporary User Access Token with `whatsapp_business_management` and `whatsapp_business_messaging` permissions.

The exact token expiration period was not measured. Document credential validity and renewal during Task 7.

### Provider communication and payload evidence

Real inbound text, inbound image events, outbound template delivery and outbound free-form text delivery were verified. Free-form messages were sent using telephone-based addressing within an active customer-service window.

Real `delivered` and `failed` status notifications were received through the native WhatsApp Trigger with message-status updates enabled.

The native trigger flattens the original Meta `entry[].changes[]` envelope into notification items. The original WABA entry identifier is not retained in the observed output.

The following fields were verified in actual notifications:

| Provider field                        | Integration purpose                         |
| ------------------------------------- | ------------------------------------------- |
| `metadata.phone_number_id`            | Business transport association              |
| `messages[].from_user_id`             | Candidate canonical sender identity (BSUID) |
| `contacts[].user_id`                  | Contact BSUID                               |
| `messages[].from`                     | Traditional telephone-based sender identity |
| `messages[].id`                       | Original inbound message identifier         |
| `messages[].type`                     | Message classification                      |
| `messages[].text.body`                | Original text content                       |
| `messages[].timestamp`                | Provider event timestamp                    |
| `statuses[].id`                       | Provider outbound message identifier        |
| `statuses[].status`                   | Delivery status                             |
| `statuses[].recipient_user_id`        | Recipient BSUID                             |
| `statuses[].biz_opaque_callback_data` | Application-defined attempt correlation     |
| `statuses[].timestamp`                | Provider status timestamp                   |
| `statuses[].errors[]`                 | Provider failure information                |

Image events expose their message type and media metadata without requiring media download.

An outbound Graph API request containing `biz_opaque_callback_data` successfully returned a `wamid`. The subsequent `delivered` notification contained exactly the same `wamid` and custom callback value.

This confirms the correlation mechanism defined in sections 2.7 and 2.9. No provider-level idempotency guarantee was established.

### BSUID limitation and decision

The same BSUID was consistently observed in the tested participant's inbound events and outbound status notifications.

An outbound request addressed exclusively through the `recipient` BSUID field failed with error `131030` (recipient not in the allowed list). Addressing the same authorized recipient through the telephone-based `to` field succeeded.

The cause of the BSUID rejection remains unconfirmed. A sandbox-specific restriction is possible but has not been demonstrated. Identity scope and behavior when Meta does not expose a telephone number also remain unverified.

The Developer approved retaining BSUID provisionally as the canonical participant identity and continuing with the internal implementation.

Preserve the opaque identifier contracts and existing identity design. Do not introduce automatic fallback, identity merging or additional identity infrastructure.

See Task 7 for the subsequent addressing decision and Task 8 for the outstanding live checks.

### Provider failure evidence

Meta initially accepted outbound requests and returned `wamid` identifiers, but subsequent status notifications reported delivery failures, including error `131031` (Business Account locked).

Real delivery succeeded following a Meta support review. Health diagnostics continued to report blocking conditions despite successful delivery.

This confirms the relevance of separating provider acceptance from delivery evidence and retaining the planned channel suspension mechanism.

Provider health diagnostics alone do not establish whether a particular message was delivered. The observed errors do not establish automatic retry eligibility.

### Authentication and connectivity

The native WhatsApp Trigger successfully registered its webhook and received real provider events. Inspection of the installed node implementation confirmed challenge handling and HMAC-SHA256 signature verification against the original request body using `X-Hub-Signature-256`.

Unsigned and incorrectly signed synthetic requests produced no workflow output, despite receiving HTTP acknowledgement responses. A positive synthetic signature test was inconclusive. Subsequent real Meta notifications were received successfully.

Retain the native trigger as the intended inbound mechanism, subject to completing signature verification before enabling the definitive live integration.

Native n8n Header Auth was verified over HTTPS using the `Authorization: Bearer <token>` header. Missing and incorrect credentials returned `403`; valid credentials returned `200`.

Authenticated HTTPS forwarding from n8n to a temporary receiving webhook was also demonstrated.

An SSH reverse tunnel successfully forwarded requests from the VPS to the local Laravel development server, whose `/up` endpoint returned `200`.

The complete authenticated HTTPS route from n8n to the actual Laravel integration endpoints remains to be configured during Task 7.

### Webhook acknowledgement and forwarding recovery

Source inspection identified the native trigger's `onReceived` response mode. Meta acknowledgement is therefore expected to occur independently of downstream forwarding completion and Laravel durable acceptance.

Precise acknowledgement timing relative to durable n8n execution persistence was not experimentally established.

A real inbound message was intentionally forwarded to a nonexistent endpoint, producing an HTTP `404` and a saved failed manual execution.

After correcting the destination, the execution was recovered using n8n's `Retry with currently saved workflow` facility. The authenticated HTTPS receiver obtained the original event without requiring another WhatsApp message.

The original content, `wamid`, BSUID, `phone_number_id`, timestamp and message type were preserved.

This demonstrates manual recovery of a recorded forwarding failure using existing n8n facilities. Automatic forwarding retries, production execution persistence, process-interruption behavior and safe replay against Laravel remain to be verified during Tasks 7–8.

Execution inspection also revealed that saved n8n data can contain authentication headers and personal provider payloads. Configure appropriate retention and access restrictions without compromising failed-inbound recovery.

### Implementation disposition

The approved architecture, normalized contracts, persistence model and task sequence remain unchanged.

Tasks 2–6 may proceed without additional preliminary provider experiments. Tasks 7–8 incorporate the outstanding checks.

This acceptance does not establish successful BSUID-only addressing, complete signature verification, authenticated end-to-end Laravel connectivity or loss-free recovery across every interruption scenario.

No Laravel feature implementation was introduced during Task 1.

---

# Task 2 — Integration authentication and inbound messaging

## Goal

Expose an authenticated inbound WhatsApp interface using existing durable Conversation processing.

## Implementation

1. Introduce environment-backed integration configuration and the approved authentication middleware.
2. Implement Business association resolution, request validation and a thin inbound controller.
3. Delegate accepted text messages to existing S10/S12A capabilities.
4. Implement the agreed HTTP acceptance, duplicate, validation and failure outcomes.
5. Establish message-type classification. Complete unsupported-message acceptance in Task 3.

Do not acknowledge unsupported messages as durably handled before their reply persistence exists.

Do not activate the live integration during this task.

## Acceptance criteria

- Unauthorized or invalid requests produce no application side effects.
- New text messages receive durable acceptance and automatic processing.
- Duplicate messages do not create additional turns or renew Conversation activity.
- Conflicting idempotency reuse is rejected.
- Trusted sender identity reaches existing Customer-resolution capabilities.
- Post-commit dispatch failures remain recoverable.
- No synchronous AI processing occurs inside the controller.

## Tests

- Valid, missing, invalid and unconfigured integration credentials.
- Invalid payloads and unknown Business associations.
- Text acceptance, matching duplicates and conflicting duplicates.
- Distinct messages containing identical text.
- Concurrent duplicate acceptance and duplicates across Conversation expiration.
- Trusted identity, returning Customers and unregistered Contacts.
- Persistence rollback and post-commit dispatch failure.
- Existing S04, S10 and S12A regressions.

**Stop after Task 2.**

---

# Task 3 — Durable outbound delivery persistence

## Goal

Establish the WhatsApp delivery ledger and atomic outbound acceptance guarantees.

## Implementation

1. Introduce the delivery migration, model, states, constraints and indexes.
2. Extend existing assistant-response acceptance to persist one outbound delivery within the same transaction.
3. Include accepted S12A emergency responses.
4. Establish the after-commit dispatch integration point.
5. Implement atomic unsupported-event acceptance and deterministic reply creation.
6. Establish the minimal durable acceptance-order reference required for later participant ordering.

Preserve existing proposal, turn-completion and Business-operation guarantees.

If reliable ordering or cross-type idempotency requires a significant structural change, report the conflict before introducing it.

The outbound Job is implemented in Task 4.

## Acceptance criteria

- Every accepted WhatsApp assistant response has one durable delivery.
- Internal completion and delivery persistence are atomic.
- Delivery-persistence failures do not revert previously committed Appointment operations.
- Unsupported events produce one deterministic reply without AI or artificial history.
- Cross-type conflicting duplicates are rejected.
- Immutable outbound content and required correlation are preserved.
- Non-WhatsApp paths remain unaffected.

## Tests

- Delivery persistence, foreign keys and uniqueness constraints.
- Normal and emergency assistant-response acceptance.
- Duplicate completion and stale claims.
- Delivery insertion failure and internal completion rollback.
- Preservation and recovery of committed Appointment results.
- Unsupported-message acceptance, duplication and rollback.
- Conflicting text/non-text reuse.
- Ignored reactions and irrelevant events.
- Concurrent and interleaved inbound acceptance ordering.

**Stop after Task 3.**

---

# Task 4 — Asynchronous delivery and provider integration

## Goal

Execute persisted WhatsApp deliveries asynchronously through the authenticated n8n transport interface.

## Implementation

1. Introduce the delivery claim capability and thin `SendWhatsAppMessage` Job.
2. Implement atomic attempt authorization, persistent attempt counting and ownership-fenced result persistence.
3. Implement the outbound HTTP adapter using the approved normalized contract.
4. Validate provider acceptance and persist the provider message identifier.
5. Wire after-commit dispatch through the dedicated logical delivery queue.
6. Establish bounded HTTP execution and disable automatic outbound retries.

Full retry policy, scheduled reconciliation and status handling belong to Task 5.

Conversation ordering and terminal interruption belong to Task 6.

## Acceptance criteria

- A committed delivery can initiate one authorized provider send.
- Concurrent or duplicate Jobs cannot authorize simultaneous sends for the same delivery.
- Accepted messages cannot be resent through duplicate Job execution.
- Missing or malformed provider acceptance evidence is not treated as success.
- Stale results cannot overwrite current delivery state.
- Network calls execute outside database transactions.
- Delivery processing does not invoke AI or Appointment-changing capabilities.
- Dispatch failures leave durable pending work.

## Tests

- Authenticated HTTP request and normalized payload.
- Accepted, rejected and uncertain transport results.
- Missing provider identifier, malformed response, timeout and generic HTTP errors.
- Duplicate Jobs and concurrent claim acquisition.
- Attempt counting and stale-result fencing.
- After-commit dispatch, rollback and lost dispatch.
- Absence of AI calls, Appointment mutations and additional audits.

**Stop after Task 4.**

---

# Task 5 — Delivery retries, reconciliation and status handling

## Goal

Provide bounded, safe and recoverable outbound delivery processing.

## Implementation

1. Implement the approved failure classification and persistent retry policy using verified provider semantics.
2. Introduce the authenticated delivery-status endpoint.
3. Implement transactional status correlation and evidence updates.
4. Introduce bounded reconciliation every 30 seconds.
5. Recover lost dispatch, eligible retryable failures and expired claims.
6. Apply the 180-second uncertainty deadline without automatic resend.
7. Establish durable terminal outcomes for subsequent Conversation interruption.
8. Align delivery timeouts with existing worker and Redis configuration.

Do not invent provider guarantees or classify ambiguous failures as safe rejections.

## Acceptance criteria

- No delivery exceeds its configured authorized-attempt budget.
- Retry eligibility survives worker and Redis restarts.
- Only proven recoverable non-acceptance permits automatic retry.
- Expired sending claims become uncertain.
- Uncertain sends are never automatically resent.
- Reliable provider evidence may resolve uncertainty.
- Expired uncertainty establishes a durable terminal outcome.
- Status callbacks cannot regress stronger evidence or modify unrelated deliveries.
- Reconciliation is bounded and does not repeatedly dispatch ineligible work.

## Tests

- Retry eligibility immediately before and at configured boundaries.
- Three-attempt exhaustion and persistent backoff.
- Temporary rejection, permanent failure and ambiguous provider outcomes.
- Lost dispatch and worker interruption before or after an external call.
- Expired claims and stale results.
- Callback arrival before HTTP-response persistence.
- Duplicate, late and out-of-order callbacks.
- Invalid authentication and mismatched correlation.
- Uncertainty expiration at 180 seconds without deadline renewal.
- Late evidence after terminal disposition.
- Concurrent reconciliation and duplicate Job delivery.

**Stop after Task 5.**

---

# Task 6 — Conversation ordering and terminal failure handling

## Goal

Prevent missing responses from causing incoherent Conversations or unsafe Appointment confirmation.

## Implementation

1. Extend existing participant-scoped processing eligibility to enforce the approved outbound acceptance barrier.
2. Enforce FIFO across normal responses and unsupported-message replies.
3. Release eligible continuation work after provider acceptance, retaining automatic recovery.
4. Extend the existing S12 confirmation boundary with exact-message delivery evidence established before inbound confirmation acceptance.
5. Implement controlled terminal Conversation interruption, proposal invalidation, claim fencing and dependent-work disposition.
6. Ensure interrupted terminal handling remains recoverable and cannot release blocked work prematurely.
7. Implement minimal channel-wide configuration suspension and Developer-controlled resume.
8. Make terminal incident diagnosis available through existing facilities or a minimal read-only inspection mechanism.

Preserve existing participant lock ordering and establish consistent locking for delivery-related checks.

Do not introduce a new conversational coordinator or administrator notification delivery.

## Acceptance criteria

- Later turns and deliveries cannot overtake unresolved preceding work.
- Blocked work does not consume AI or delivery attempts.
- Provider acceptance releases ordinary processing without waiting for device delivery.
- Appointment confirmation requires prior confirmed delivery of the exact confirmation request.
- Delayed callbacks cannot retroactively authorize an inbound confirmation.
- Terminal failure interrupts affected Conversations and invalidates unexecuted proposals.
- Dependent unfinished work cannot execute or send after interruption.
- Committed Appointment operations and audit records remain intact.
- A later new message may start a fresh Conversation.
- Late provider evidence cannot reactivate interrupted work.
- Channel suspension prevents repeated failing processing attempts.
- Unresolved incidents remain actionable.

## Tests

- Pending, sending, retryable and uncertain predecessors blocking subsequent work.
- Accepted predecessor releasing eligible continuation.
- Lost continuation dispatch and independent participant progress.
- Interleaved supported and unsupported inbound messages.
- Confirmation with valid prior delivery evidence.
- Missing, unrelated, delayed or insufficient delivery evidence.
- Fresh proposal followed by a valid subsequent confirmation.
- Terminal failure of an informational response or confirmation request.
- Terminal failure after committed creation, rescheduling or cancellation.
- Failure racing with authorized writes or response finalization.
- Interrupted terminal handling and safe recovery.
- Proposal invalidation and rejection of stale confirmations.
- Late callbacks and newer Conversation isolation.
- Channel suspension, restart and explicit resume.
- Existing S10–S12A authorization, ordering and recovery regressions.

**Stop after Task 6.**

---

# Task 7 — n8n workflows and integration documentation

**Status:** Complete — the Developer completed controlled integration verification and confirmed that the full backend test suite passed.

## Goal

Provide reproducible, version-controlled n8n integration workflows.

## Implementation

1. Prepare `whatsapp-inbound.json` using verified provider authentication, event classification, normalization and Laravel forwarding.
2. Implement bounded forwarding retries and documented failed-execution recovery using existing n8n facilities.
3. Prepare `whatsapp-outbound.json` using authenticated webhook reception, request validation, one provider send and normalized outcome mapping.
4. Document credential configuration, workflow import, Business mapping, HTTPS connectivity, provider restrictions, forwarding recovery and operational diagnosis in `integrations/n8n/README.md`.
5. Sanitize workflow definitions and configuration examples.

### Task 1 integration findings

Use the verified runtime versions and provider payload fields recorded in Task 1 as the initial implementation baseline.

Document application and WABA subscriptions, credential validity and renewal, and the actual node versions used by the definitive workflows.

Complete the outstanding native-trigger signature verification before enabling the definitive live integration. Use HTTP Request for outbound provider calls if native nodes cannot expose the required addressing and correlation fields.

### Task 7 addressing decision

The Developer confirmed BSUID as the canonical participant identity. The optional telephone number supplied by Meta is transport metadata stored on the originating inbound event. Before making one provider call, n8n selects `to` when that event has a phone or `recipient` with the BSUID otherwise. Rejection never triggers an automatic send to an alternative address.

The Developer observed both `from` and `from_user_id` on inbound messages and confirmed the same participant in status notifications. Phone-based delivery and callback correlation succeeded. BSUID-only sends returned `131030` both through n8n and directly against Meta. The cause remains unconfirmed. Deterministic tests cover the BSUID-only request shape; successful live delivery using it was not verified.

### Integration runbook

The [n8n runbook](../../../../integrations/n8n/README.md) records the reproducible import and configuration steps, local services and HTTPS routing, Meta credential diagnosis and replacement, and inbound replay procedure. The repository workflow definitions remain inactive and sanitized.

## Acceptance criteria

- Both workflows are importable and follow the approved contracts.
- Provider messages and status events reach the correct Laravel interfaces.
- With both identifiers available, one Graph request uses `to` and the callback correlates to the same attempt. Without a phone, the BSUID-only request shape is verified independently of provider acceptance.
- Failed inbound forwarding remains visible and safely replayable.
- Outbound workflows never automatically repeat provider sends.
- Workflow definitions and documentation contain no real credentials or unnecessary personal data.
- The integration can be reproduced using the committed instructions.

## Tests and verification

- Workflow structure and contract consistency.
- Event classification and normalization.
- Phone capture, stable addressing on duplicate replay and authorized retries, and mutually exclusive `to`/`recipient` payloads.
- Multiple relevant events within a provider notification.
- Authentication and invalid-payload rejection.
- Simulated forwarding failure and safe duplicate replay.
- Provider acceptance, rejection and uncertainty mapping.
- Verification that outbound automatic retry is disabled.
- Verification of the applicable Task 1 configuration findings and authenticated HTTPS connectivity.

### Automated verification results

- Previously reported successful: focused Laravel tests, migration verification, all six n8n workflow tests, and Pint checks.
- Complete backend test suite (Developer-verified): 945 tests passed, with 9,551 assertions in 413.74 seconds and no failures.

## Execution results — 2026-12-09

### Developer-verified integration

- Both workflows were imported, configured, published and exercised on the existing n8n instance. Meta App webhook registration and WABA subscription were verified. Unsigned and incorrectly signed synthetic notifications did not reach Laravel; correctly signed synthetic notifications and real Meta notifications were processed by the native WhatsApp Trigger.
- Authenticated HTTPS connectivity was verified in both directions. Both Laravel endpoints and the outbound n8n webhook rejected missing or incorrect credentials. Authenticated invalid payloads reached request validation.
- Real inbound WhatsApp messages were normalized and persisted. Transient forwarding failures triggered the configured bounded retries. Failed production executions retained their input and were recovered using the documented manual replay procedure. Replaying an already accepted message returned `200 duplicate` without creating another Conversation turn.
- Previously stored executions survived an n8n restart. A representative abrupt interruption also left a recoverable failed execution.
- Real AI-generated replies were received on WhatsApp. PostgreSQL recorded the corresponding deliveries as `delivered`, each with one authorized attempt, a provider message identifier and the appropriate delivery timestamps. The callback attempt UUID and provider message identifier both matched the persisted delivery.
- Running only the `default` worker left outbound deliveries pending. Starting the dedicated `whatsapp-delivery` worker processed multiple queued `SendWhatsAppMessage` Jobs; only one provider attempt was authorized for the observed rejected delivery.
- Provider credential failures were recorded as terminal rejections without uncontrolled retries. Communication resumed after credential repair and the existing integration resume command.

### Batched notification — n8n execution #64

On December 9, 2026, the workflow processed a signed notification containing an already accepted inbound message, a status notification for an unknown delivery, and a status notification for a known delivery. The final workflow result was:

`Laravel forwarding failed for 1/3 events: {"status:404":1}`

This was expected. All three events were processed despite the unknown delivery returning `404`. The `404` did not trigger automatic forwarding retries.

### Credentials and execution retention

The Developer created a System User in the existing Meta Business portfolio and assigned access to the App, Test WhatsApp Account and Test Messaging Account. The token had no scheduled expiration. The Developer verified its validity and expiration settings in Meta Access Token Debugger, tested it directly against the Graph API, and verified end-to-end WhatsApp communication after configuring the existing n8n Header Auth credential. Errors `10` and `190` occurred during configuration; the precise causes of all intermediate failures were not independently isolated. The runbook records the working permissions; the minimum production permission set remains unestablished.

The Developer chose to retain successful and failed inbound executions on the development instance for debugging and controlled demonstrations, using the instance's default retention settings. The runbook distinguishes this setting from the sanitized exports and production recommendations and documents access restrictions for retained data. The interruption checks demonstrate that retained data can be recovered in the observed cases. They do not establish recovery for every interruption or eliminate the potential loss window between acknowledgement to Meta and durable execution persistence.

**Stop after Task 7.**

---

# Task 8 — Runtime integration and final verification

**Status:** Complete — the Developer completed the live smoke test, approved the development runtime, and accepted the residual limitations documented below.

## Goal

Verify the complete asynchronous WhatsApp interaction and recovery path.

## Implementation

1. Integrate delivery processing into the existing Redis worker and Laravel Scheduler configuration.
2. Verify sub-minute delivery reconciliation without changing S12A's existing reconciliation policy.
3. Review provider, HTTP, worker, Redis reservation, claim and retry timings together.
4. Consolidate deterministic end-to-end and failure-injection tests.
5. Document runtime commands, delivery inspection, forwarding recovery, channel suspension and controlled resumption.
6. Run complete required backend validation and review the implementation against the applicable Product and architecture constraints.

## Acceptance criteria

- Real WhatsApp interaction uses existing Laravel conversational capabilities.
- Trusted identity and registration work through the real channel.
- Accepted responses are durably delivered or receive an explicit unresolved disposition.
- Duplicate delivery and interrupted execution cannot repeat Appointment operations.
- Conversation ordering and confirmation safety remain enforced.
- Terminal failures preserve authoritative Business state and produce actionable incidents.
- Required runtime and automated verification passes.
- Original criterion: Outstanding Task 1 limitations affecting security, identity and recovery are resolved before final acceptance. The Developer approved the three [documented exceptions](#accepted-residual-limitations) to this criterion.

## Automated verification

Run and report:

- All S13 automated tests.
- Relevant S04 and S10–S12A regression tests.
- PostgreSQL transaction and concurrency tests.
- HTTP integration tests using fakes.
- Laravel AI SDK integration tests using fakes.
- Queue and scheduled-reconciliation verification.
- End-to-end failure-injection tests.
- Complete backend test suite.
- Mandatory formatting, linting and other applicable repository checks.

Do not weaken existing tests to satisfy S13 or make live provider calls during ordinary automated test execution.

### Latest automated results

- Complete backend suite: 947 tests passed, with 9,602 assertions. Existing regression tests were preserved.
- All 16 focused tests for the WhatsApp presentation correction and all six n8n workflow tests passed.
- Pint, Composer lint and validation, and `git diff --check` passed.
- The Composer dependency audit passed during the preceding Task 8 verification.

### Local runtime verification

- The [backend runbook](../../../../backend/README.md#redis-workers-and-scheduler)
  documents the two independent Redis workers, the timing chain and incident
  inspection. The Developer approved the existing development configuration:
  both workers, the 30-second WhatsApp reconciliation cadence, the unchanged
  60-second Conversation reconciliation cadence, and the documented timeout,
  claim and retry policies.
- `WhatsAppRuntimeTest` runs both Redis workers against PostgreSQL with faked AI
  and n8n responses. It observes delivery reconciliation at `:00` and `:30`,
  while S12A Conversation reconciliation runs only at `:00`. It verifies
  prior delivery evidence for a cancellation request, scheduled recovery from a
  temporary send rejection, and terminal uncertainty after transport loss.
  Replaying the confirmation and the delivery Job leaves one committed
  cancellation and one audit, with no additional send.
- `php artisan schedule:list --no-interaction` showed the two configured
  cadences, and the dedicated Composer worker command started successfully
  against an isolated, empty Redis queue.
- The review against FR-08, FR-14, BR-07 and the applicable ADRs found that
  Conversation continuity and Appointment authorization remain in Laravel,
  registration uses the persistent channel identity with optional contact
  phone, and transport recovery uses PostgreSQL state independently of the
  Appointment operation. The n8n workflow remains responsible for provider
  transport only.

## Live verification [Developer]

On December 9, 2026, the Developer verified the following using the Meta test number and authorized test recipients:

- The Business name, address, operating hours, Services, prices and durations matched PostgreSQL records. Availability ranges returned through WhatsApp matched the authoritative `CheckAvailabilityTool` results.
- A new Customer was registered with a null contact phone and associated with a persistent WhatsApp BSUID.
- Appointment creation, retrieval, rescheduling and cancellation worked through WhatsApp. No Appointment was created or modified before explicit confirmation. All three Appointment proposals completed with the correct persisted outcomes, and the same Appointment ID was preserved throughout its lifecycle.
- Exactly three corresponding audit records were created: `created`, `rescheduled` and `cancelled`, all attributed to the Customer with source `whatsapp`.
- Conversation continuity was preserved. After inactivity expiration was simulated by adjusting `last_activity_at` in the development database, a new Conversation recognized the existing Customer without duplicating the Customer or ChannelIdentity.
- An unsupported audio message received the deterministic text-only response. The ledger showed a standalone delivery without an AI turn, and the dedicated automated regression passed.
- Three consecutive messages received their corresponding responses in FIFO order.
- All 17 inspected deliveries were delivered on their first attempt, with correlation identifiers and acceptance and delivery timestamps present, and no terminal failures.
- Observed successful n8n outbound execution durations fit the configured HTTP budgets. Execution #134 completed in 859 ms.

### WhatsApp presentation correction

Live verification identified a presentation issue with Markdown-style formatting in WhatsApp replies. `ConversationAgent` now receives channel-specific instructions to generate natural plain-text replies without Markdown emphasis or decorative formatting. The correction was technically reviewed and approved. Automated verification confirmed that the instructions apply to WhatsApp prompts only. A live Services reply was clean and readable, with correct factual details.

The correction is prompt guidance. No output formatter, sanitizer or transport normalization was introduced, so formatting is not guaranteed deterministically.

### Reused verification evidence

The Developer confirmed that neither deployed workflow had been manually modified since Task 7. Final acceptance reuses the [Task 7 evidence](#execution-results--2026-12-09) for deployed workflow verification, including signature checks, authenticated HTTPS, phone-based delivery and callback correlation.

Transport interruption and recovery, duplicate processing, channel suspension, controlled resumption, and preservation of committed Appointment operations and audits were accepted using the recorded Task 7 results and deterministic automated tests, including the runtime test described above. These failure scenarios were not repeated during the Task 8 live smoke test.

### Accepted residual limitations

The Developer explicitly accepted the following unresolved limitations as exceptions to the original Task 8 criterion requiring resolution before final acceptance. They remain open before the corresponding production guarantees can be established:

1. **BSUID-only outbound addressing:** Successful live delivery remains unverified. Previous live attempts returned Meta error `131030`, whose cause remains unconfirmed. Phone-based transport is verified, and BSUID remains the canonical participant identity.
2. **Inbound execution durability:** Recovery of retained n8n executions is verified. Durable recovery during the potential window between Meta acknowledgement and durable n8n execution persistence is not guaranteed.
3. **System User access token:** The current token is accepted for development. The minimum production permissions remain undetermined.

### Developer actions

- **Completed by the Developer:** Approved the runtime configuration, completed the bounded real-provider smoke test, and accepted S13 with the documented exceptions.
- **[Developer]** Update the corresponding roadmap status.
- **[Developer]** Control Git commits and repository history.

---

## 4. Slice acceptance

The Developer accepted S13 on December 9, 2026, subject to the [explicit exceptions above](#accepted-residual-limitations).

S13 is complete when:

1. Verified WhatsApp events reach authenticated Laravel interfaces through n8n.
2. Trusted WhatsApp identity resolves the correct Customer and supports registration.
3. Inbound messages reuse existing durable asynchronous processing.
4. Accepted assistant responses and unsupported-message replies produce durable, unique outbound deliveries.
5. Outbound attempts are bounded, ownership-fenced and safely recoverable.
6. Uncertain results cannot trigger unsafe automatic resends.
7. Provider status events are correlated and applied without duplicate effects or state regression.
8. Conversation ordering and delivery-aware confirmation prevent unsafe continuation.
9. Terminal failures interrupt affected Conversations, preserve committed Business operations and leave actionable incidents.
10. The integration workflows and runtime configuration are reproducible.
11. Relevant automated and live verification requirements are satisfied and the Developer accepts the implementation.

---

## 5. Implementation protocol

Follow repository `AGENTS.md` and applicable nested instructions.

Implement only the task explicitly requested by the Developer.

After each implementation task:

- Stop before starting the next task.
- Run the complete automated validation relevant to the affected application.
- Report implementation changes, affected files, tests, commands and results.
- Identify remaining Developer actions, blockers and unverified behavior.
- Report genuine conflicts with the approved design rather than silently redesigning the implementation.

Do not implement future slices or introduce speculative abstractions.

The Agent must not perform actions marked `[Developer]` or modify Git state.

The Developer owns task approval, commits and the final roadmap status update.
