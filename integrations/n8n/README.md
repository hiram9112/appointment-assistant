# n8n integration runbook

## WhatsApp transport

Import [whatsapp-inbound.json](workflows/whatsapp-inbound.json) and
[whatsapp-outbound.json](workflows/whatsapp-outbound.json) into the existing
self-hosted n8n instance. Meta sends signed message and status events to n8n;
n8n forwards normalized JSON to Laravel. In the other direction, Laravel
authorizes each outbound attempt and n8n makes one Graph API call. Laravel owns
Customer identity, Conversation processing, delivery state and retries.

## Baseline and provider setup

- **n8n:** `2.49.7`, the S13 Task 1 baseline. The exports use WhatsApp Trigger
  `1`, Webhook `2.2`, HTTP Request `4.5`, Code `2`, If `2.4`, Loop Over Items
  `3`, No Operation `1`, Wait `1.1`, and Respond to Webhook `1.5`.
- **Meta:** official WhatsApp Cloud API, Graph `v27.0` for sending and the WABA
  subscription check. Use the Developer test WABA, test number and authorized
  test recipients for controlled development verification.
- The native trigger registers the App webhook for `whatsapp_business_account`
  and subscribes to `messages`; it handles the callback challenge with its
  node ID as the verify token. Use the production callback for the controlled
  test run. Meta supports one callback per App for this object; remove the
  temporary Task 1 subscription if it points elsewhere, and avoid switching
  the same App between n8n test and production listeners.
- The App webhook registration and the WABA subscription are distinct.
  Verify that `GET /v27.0/{WABA_ID}/subscribed_apps` lists the App; use
  `POST /v27.0/{WABA_ID}/subscribed_apps` with an authorized management token
  if it is missing. Confirm both registrations even if simulated webhook
  events appear in n8n.
- The canonical participant is the Business-Scoped User ID (BSUID) from
  `messages[].from_user_id`. Laravel uses it for Conversation and Customer
  resolution. The optional phone from the originating message is transport
  metadata; see [outbound addressing and outcomes](#outbound-outcomes-and-incidents).
- Reactive free-form text is sent within Meta's 24-hour customer-service
  window. The outbound workflow enforces a 4,096-character text limit and
  also supports approved templates for proactive Professional notifications
  and Customer reminders.

Provider references: [text messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/text-messages),
[template messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/overview),
[Business-scoped user IDs](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids/),
[status webhooks](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/status/),
and [access tokens](https://developers.facebook.com/documentation/business-messaging/whatsapp/access-tokens/).

## Import and configure

**Developer:** In the n8n editor, import each JSON file via **Import from File**.
Keep the workflows unpublished while configuring them. Bind these four
credentials in n8n; the exports deliberately omit credential references:

| Workflow node | n8n credential | Values |
| --- | --- | --- |
| Inbound → **WhatsApp Trigger** | WhatsApp OAuth API (`whatsAppTriggerApi`) | Meta App ID as Client ID; App Secret as Client Secret |
| Inbound → **Forward to Laravel** | Header Auth (`httpHeaderAuth`) | Name `Authorization`, value `Bearer <N8N_TO_LARAVEL_TOKEN>` |
| Outbound → **Receive Laravel send** | Header Auth (`httpHeaderAuth`) | Name `Authorization`, value `Bearer <LARAVEL_TO_N8N_TOKEN>` |
| Outbound → **Send once to Meta** | Header Auth (`httpHeaderAuth`) | Name `Authorization`, value `Bearer <Meta Graph access token>` |

Use independent randomly generated tokens for the two n8n/Laravel directions.
Keep secrets in n8n Credentials and Laravel's environment; never place them
in node expressions or workflow exports.

Configure the backend using the names in [`backend/.env.example`](../../backend/.env.example):

```dotenv
N8N_TO_LARAVEL_TOKEN=
LARAVEL_TO_N8N_TOKEN=
N8N_WHATSAPP_SEND_URL=https://n8n.example.invalid/webhook/appointment-assistant/whatsapp/send
WHATSAPP_BUSINESS_PHONE_NUMBER_MAP='{"100000000000001":1}'
```

Replace the example phone-number ID with Meta's `phone_number_id` and `1`
with the existing internal Business primary key (a JSON integer). The WABA
ID and the displayed phone number are different values. Confirm the
association before testing: Laravel rejects unknown IDs with `422`. Use the
outbound webhook's actual **Production URL** for `N8N_WHATSAPP_SEND_URL`.
Reload Laravel configuration as appropriate for the environment and restart
long-running workers after changing it.

In inbound **Forward to Laravel**, replace only the
`https://laravel.example.invalid` origin in the URL expression with the
approved HTTPS origin. For a remote n8n instance forwarding to a local
development server, use the [development SSH reverse tunnel](#development-ssh-reverse-tunnel).
Keep the two fixed destinations:

| Laravel path | Successful response |
| --- | --- |
| `POST /api/integrations/whatsapp/inbound` | `202 {"status":"accepted"}` or `200 {"status":"duplicate"}` |
| `POST /api/integrations/whatsapp/status` | `204` |

For a fresh setup, publish the outbound workflow once its credentials are
bound. Publish the inbound workflow after the local runtime and HTTPS routing
are ready. Confirm the App and WABA subscriptions before controlled verification.

### Enable S14 Professional notifications

**Developer:** Keep `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED=false`
until the template-capable outbound workflow is deployed and the
Professional routing and templates are verified.

1. Replace the existing outbound workflow with the updated export, keeping
   the production webhook path and rebinding the existing Laravel and Meta
   credentials before publishing. The same webhook continues to serve
   reactive text requests. Keep the existing inbound workflow for callbacks.
2. Meta Graph API verification confirmed all four
   [Professional templates](#proactive-templates) are approved with `es_ES`.
   Confirm availability to the configured sender, static Spanish content,
   and positional parameters in the documented order.
3. Apply the reviewed backend migrations and verify the sender's Business
   association in `WHATSAPP_BUSINESS_PHONE_NUMBER_MAP`. If a Business has
   multiple senders, select one explicitly in
   `WHATSAPP_PROFESSIONAL_NOTIFICATION_SENDERS` (JSON mapping Business IDs
   to `phone_number_id` strings). Once the full delivery path is available,
   configure only authorized Professional test recipients in international
   E.164 format.
4. Review [legacy template deliveries](../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
   before enabling `WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED`. Reload Laravel
   configuration and restart its workers. Follow the
   [S14 live smoke test](../../docs/plans/v1/slices/S14-professional-notifications.md#developer-live-smoke-test)
   for provider acceptance, actual receipt, and callback correlation. Use
   the [backend delivery inspection procedure](../../backend/README.md#inspect-professional-whatsapp-notifications)
   to check the persisted evidence.

### Enable S15 Customer reminders

**Developer:** Keep `WHATSAPP_CUSTOMER_REMINDERS_ENABLED=false` until the
reminder template and sender routing are verified. This gate controls
sending only; Laravel still schedules eligible reminders according to each
Business's reminder policy. The Professional send gate is independent.

1. Meta Graph API verification confirmed `es_ES` for the
   [Customer reminder template](../../docs/plans/v1/slices/S15-customer-reminders.md#template).
   Approval is still pending. Once approved, confirm
   `customer_appointment_reminder` is available to the configured sender
   with the five ordered body parameters below.
2. Apply the reviewed migrations and verify the Business reminder policy
   and sender mapping. Reminders use `WHATSAPP_BUSINESS_PHONE_NUMBER_MAP` and
   the same explicit per-Business selection in
   `WHATSAPP_PROFESSIONAL_NOTIFICATION_SENDERS` when a Business has multiple
   senders, even if Professional sending is disabled.
3. Update **Validate send request** in the existing outbound workflow from
   the export and publish it with the existing webhook path and credentials.
   The existing inbound workflow handles status callbacks and Customer replies.
4. Review [legacy template deliveries](../../backend/README.md#review-legacy-proactive-template-deliveries-before-enabling-sends)
   and configure authorized test recipients before enabling the gate. Reload
   Laravel configuration and restart its workers after enabling it. Follow the
   [S15 live smoke test](../../docs/plans/v1/slices/S15-customer-reminders.md#developer-live-smoke-test)
   to verify receipt, timing and callback correlation.

Receiving a reminder does not establish Customer identity or Appointment
authorization. Replies go through the existing conversational identity flow.

### Meta System User access token

The Developer created a System User in the existing Meta Business portfolio
and assigned it access to the App, Test WhatsApp Account and Test Messaging
Account. The Developer generated a token with no scheduled expiration,
confirmed its validity and expiry settings in Meta Access Token Debugger,
tested it directly against the Graph API, and configured it in the existing
**Send once to Meta** Header Auth credential. Real end-to-end communication
then succeeded.

The working token has these permissions:

- `whatsapp_business_messaging`
- `whatsapp_business_management`
- `whatsapp_business_manage_events`
- `manage_app_solution`

The Developer accepted this token for development. The minimum production
permission set has not been established. Meta errors `10` and `190` occurred
during setup; the precise causes of all intermediate failures were not
independently isolated.

A token with no scheduled expiration can still be revoked or invalidated.
For a credential failure:

1. Check the persisted provider error and whether the integration is
   suspended using the [backend incident procedure](../../backend/README.md#inspect-whatsapp-incidents-and-resume-a-suspended-integration).
   In Meta Access Token Debugger, check the token's validity, expiration,
   App and granted permissions. In the Business portfolio, check the System
   User's access to the App and relevant WhatsApp assets.
2. Repair asset access or generate a replacement token as needed. Verify
   the repaired credential or replacement in the debugger and directly
   against the Graph API in the controlled test environment. Update only
   the Meta send Header Auth credential with the working token. If the
   App Secret changed, update the separate trigger credential and re-verify
   the webhook challenge and signatures.
3. If Laravel suspended the integration, run the documented resume command
   after verifying the repair. Confirm communication with a new controlled
   message. Leave recovery of eligible queued work to Laravel.

## Local development runtime

Start [PostgreSQL and Redis](../../backend/README.md#1-start-infrastructure)
and complete backend setup and migrations. From `backend/`, run these in
separate terminals:

```bash
php artisan serve --host=127.0.0.1 --port=8000
composer dev:worker
composer dev:whatsapp-worker
composer dev:scheduler
```

Both workers are required: `default` processes Conversations and
`whatsapp-delivery` processes outbound sends. The Developer confirmed that
outbound deliveries stayed pending with only the `default` worker running.
Check the scheduler with `php artisan schedule:list`: WhatsApp delivery
reconciliation runs every 30 seconds; Conversation reconciliation runs every
minute. See the [backend timing table](../../backend/README.md#whatsapp-delivery-timings)
for the worker, Redis reservation, claim and retry limits.

### Development SSH reverse tunnel

The tunnel is required when the remote n8n instance needs to reach the local
Laravel development server, for example to forward WhatsApp messages and status
callbacks. Outbound Google Calendar synchronization (Laravel → n8n → Google)
does not use the tunnel. The intended production deployment uses its own
Laravel endpoint and does not require the development tunnel.

Start Laravel on `127.0.0.1:8000` as shown above. Use an SSH account on the
remote server that is authorized for remote TCP forwarding. From the local
development machine, replace `ssh-user@ssh-host.example.invalid` with the SSH
destination and keep this command running while testing:

```bash
ssh -NT -o ExitOnForwardFailure=yes -R 127.0.0.1:18080:127.0.0.1:8000 ssh-user@ssh-host.example.invalid
```

The remote loopback listener on port `18080` forwards to Laravel's local port
`8000`. Configure DNS for an approved development hostname to resolve to the
remote proxy. Set that HTTPS origin in **Forward to Laravel** and bind its
matching [Header Auth credential](#import-and-configure). On the remote server,
have Caddy terminate TLS with a valid certificate and proxy only the two
integration paths, preserving the POST body and `Authorization` header. For
host-side Caddy, replace `laravel.example.invalid` in this example:

```caddyfile
laravel.example.invalid {
    @whatsapp {
        method POST
        path /api/integrations/whatsapp/inbound /api/integrations/whatsapp/status
    }
    handle @whatsapp {
        reverse_proxy 127.0.0.1:18080
    }
    handle {
        respond 404
    }
}
```

If Caddy runs in Docker and cannot reach host loopback, use an approved
private route from Caddy to the tunnel. Keep the tunnel listener private.

### WhatsApp proxy requirements

Use valid TLS certificates in both directions and preserve Meta's raw POST
body and signature header on the n8n route.
Disable proxy retries for the outbound send webhook. The Graph request has
a 20-second timeout inside Laravel's 30-second HTTP limit; verify the proxy
allows the normalized response to return within that budget.

## Inbound forwarding and recovery

The native trigger flattens every `entry[].changes[]` into notification items.
The workflow handles all `messages[]` and `statuses[]` across those items.
It forwards text unchanged, routes unsupported user-message types to the
same inbound endpoint without media content, and ignores reactions, system
messages and unrelated events. Each forwarded message has a required BSUID
in `sender_id` and may have `sender_phone` from `messages[].from` (a JSON
string of 1–15 ASCII digits). Laravel stores the phone at first acceptance as
transport metadata on that event. A matching replay does not change it, and
an event without a phone does not reuse a number from another event or a
Customer record. The Business `phone_number_id` is a separate field.

The workflow processes `sent`, `delivered`, `read` and
`failed` independently through the status endpoint. The payload carries
`biz_opaque_callback_data` as `attempt_id` when present, and a bounded error
code for a failure when available. The same route handles reactive,
Professional and Customer reminder statuses without requiring a recipient
BSUID. Laravel records delivery evidence when it receives the callback; it
does not backdate receipt using provider timestamps.

The workflow forwards items serially within a notification. It allows up to
three attempts per item, with a two-second delay and a ten-second request
timeout. Only transport failures and HTTP `408`, `429`, `500`, `502`, `503`
and `504` retry automatically. Identifiers, message type and content are
preserved. Other non-success outcomes are recorded as failures; the remaining
items still run. The failed production execution reports routes and status
codes once the batch finishes.

### Execution retention and privacy

The native trigger acknowledges on receipt: an HTTP acknowledgement to Meta
does not prove durable acceptance by Laravel.

- **Repository exports:** Inbound saves failed production executions and node
  progress; successful and manual execution history are disabled. The outbound
  export does not save execution bodies.
- **Current development instance:** The Developer intentionally saves successful
  and failed inbound executions for debugging and controlled demonstrations,
  using the instance's default retention settings. Keep this development
  override out of the repository export.
- **Recommended production settings:** Disable successful and manual execution
  history, retain failed inbound input and node progress for the recovery
  window, and keep outbound execution bodies disabled.

Saved inbound data can include names, phone numbers, message text, raw
provider payloads and headers that may contain credentials. Restrict access
to authorized integration maintainers, avoid logging bodies and headers, and
protect n8n's database, encryption key and backups. For production, keep only
the data needed for recovery and configure pruning for that window. For
example, enable pruning with `EXECUTIONS_DATA_PRUNE=true` and
`EXECUTIONS_DATA_MAX_AGE=168` (seven days); review the instance-wide
`EXECUTIONS_DATA_PRUNE_MAX_COUNT` so normal traffic does not shorten that
window. Inspect failures before they age out.

### Replay a failed inbound execution

To recover a **saved inbound** failure:

1. In **Executions**, open the failed inbound run and inspect the failed
   route/status and node data. Repair HTTPS connectivity, credentials or
   Business mapping as applicable. A `422` can indicate a missing BSUID or
   invalid provider fields, including a malformed `from`; inspect the original
   event. A `409` means
   an idempotency or correlation conflict and needs investigation before
   replay. For a status `404`, check the attempt / provider message reference
   in Laravel before trying again.
2. n8n's **Retry with currently saved workflow** resumes at the failed node
   with its saved input. Use it when that will re-run a forwarding step.
   For **Report forwarding failures**, retrying that node would only
   summarize the saved responses. Use **Debug in editor** to pin the saved
   trigger output and run from it instead. If that option is unavailable,
   copy the original **WhatsApp Trigger** output from the execution JSON
   view, paste it into that node's **Edit Output** in the editor, and run from
   the pinned output. Use all items, without editing their identifiers,
   types, content or status correlation. Remove pinned data immediately
   after the replay and before exporting or publishing.
3. Already accepted messages return `200 duplicate`; repeated status
   callbacks are handled transactionally by Laravel. Confirm the replay
   resolved the failure and didn't create another turn or unsupported
   reply. Do not retry more than one saved copy of the same failed run.

See n8n's [retry behavior](https://docs.n8n.io/workflows/executions/all-executions/#retry-failed-workflows)
and [data pinning](https://docs.n8n.io/data/data-pinning/).

The Developer verified replay of retained failed production executions,
survival of previously saved executions across a restart, and recovery of a
failed execution after a representative abrupt interruption. These results
do not establish recovery for every interruption. A notification can
potentially be lost if n8n acknowledges it to Meta before its trigger input
is durably stored.

## Outbound outcomes and incidents

The production webhook requires Header Auth and a JSON request from Laravel
with `delivery_id` (string), `attempt_id` (UUID v4), `phone_number_id` (digits
as a string), and `message_type` (`text` or `template`). Invalid payloads
return `400 {"status":"invalid_request"}` before calling Meta. For either
message type, n8n makes one send with the attempt UUID as
`biz_opaque_callback_data`. That value correlates status webhooks to the
attempt; it is not Meta-level idempotency.

### Reactive text

For `text`, Laravel sends `content` and a required `recipient_id` (the BSUID).
If Laravel includes `recipient_phone` (a string of 1–15 ASCII digits), n8n
sets only Meta's `to` field. Otherwise it sets only `recipient` to the BSUID.
The address is selected before the call and does not change after a
rejection, including `131030`.

Phone-based delivery and callback correlation succeeded in controlled
verification. BSUID-only sends returned `131030` both through n8n and directly
against Meta; the cause remains unconfirmed. Deterministic tests cover the
BSUID-only request shape. Successful live delivery using that address was
not verified.

### Proactive templates

For `template`, Laravel sends `recipient_phone` (E.164 digits without `+`),
`template_name`, `template_language` (`es_ES` for new deliveries), and
`template_parameters` (an ordered array of nonblank strings, up to 1,024
characters each). `recipient_id` and `content` are not needed. n8n uses
Meta's `to` field, passes the name and language unchanged, and maps the
array to positional `text` parameters in a single `body` component.

| `template_name` | Ordered `template_parameters` |
| --- | --- |
| `professional_appointment_created` | Customer name, Service name, date, time range |
| `professional_appointment_rescheduled` | Customer name, Service name, previous date, previous time range, new date, new time range |
| `professional_appointment_cancelled` | Customer name, Service name, date, time range |
| `professional_appointment_unassigned` | Customer name, Service name, previous date, previous time range |
| `customer_appointment_reminder` | Customer first name, Service name, Professional display name, date, time range |

Laravel supplies Business-local dates (`DD/MM/YYYY`) and time ranges
(`HH:mm–HH:mm`). n8n validates the template name and parameter count and does
not translate values or fall back to another language, address or message
type.

### Shared response contract

| Graph outcome | Response to Laravel (HTTP `200`) |
| --- | --- |
| `2xx` with a single provider message ID | `{"status":"accepted","provider_message_id":"wamid.example"}` |
| Explicit, structured Graph `4xx` rejection with an error code (excluding timeouts) | `{"status":"rejected","provider_error_code":"130429"}` |
| Timeout, `5xx`, redirect, invalid or ambiguous response | `{"status":"uncertain"}` |

The HTTP Request node has no retries, pagination or redirects. Never retry
or replay the outbound workflow from n8n. Use Laravel's
[incident diagnosis and channel resume procedure](../../backend/README.md#inspect-whatsapp-incidents-and-resume-a-suspended-integration)
to inspect a delivery using its delivery or attempt ID, correlate provider
status and determine whether an Appointment operation already committed.
Use Laravel's reconciliation and attempt budget for eligible work.

## Google Calendar synchronization

The [Calendar workflow](workflows/google-calendar-sync.json) is inactive on
import. It routes a dedicated authenticated POST from Laravel to a single
Calendar operation. Laravel owns the Appointment, synchronization decisions,
retries and recovery. Keep `GOOGLE_CALENDAR_SYNC_ENABLED=false` until the
workflow and backend are configured for the target environment.

### OAuth and workflow configuration

**Developer:** Use separate Cloud projects, OAuth clients, n8n credentials,
machine tokens and dedicated secondary calendars for development and production.
The Google account connected to n8n should own the mapped calendars. Share a
Professional's assigned calendar with read-only permissions. Do not map
primary or publicly shared calendars.

1. Enable the Google Calendar API. In Google Auth Platform, configure the
   audience and consent screen, then create a **Web application** OAuth client.
   Register the exact HTTPS **OAuth Redirect URL** displayed by the n8n
   credential. Declare `https://www.googleapis.com/auth/calendar.events.owned`
   under **Data Access**. The workflow's event operations and minimal events
   list probe use this scope; it does not need Calendar List or ACL access.
2. Import the workflow into the self-hosted n8n baseline (`2.49.7`). On
   **Receive Calendar request**, bind a dedicated **Header Auth** credential:
   name `Authorization`, value `Bearer <LARAVEL_TO_N8N_CALENDAR_TOKEN>`.
   On **Call Google Calendar once**, bind one **Google Calendar OAuth2 API**
   credential. Enter the client ID and secret, enable **Custom Scopes**, set
   **Enabled Scopes** to the owned-events scope above, and connect the owner
   account. This credential requests offline access and n8n stores and
   refreshes the token. Keep TLS certificate validation enabled.
3. Development can use an **External / Testing** app with the owner listed as a
   test user. Google expires refresh tokens for these Calendar grants after
   seven days. For production, use an eligible Workspace/Cloud Identity
   **Internal** app (organization-owned project; obtain admin approval where
   required), or an **External / In production** app. For an external app,
   check the scope classification and requirements in Google's Verification
   Center; complete applicable brand and sensitive-scope verification unless
   the deployment qualifies for a
   [documented exception](https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification#exceptions).
   Plan for authorized domain ownership, public app/privacy-policy links and
   scope justification when verification is required. Connect the production
   credential after publishing the consent configuration so it obtains a
   production refresh token.
4. Use n8n's stored binary data mode (the baseline defaults to `filesystem`
   for regular executions and `database` for queue mode). **Prepare single-use
   request body** stores a stream for the HTTP Request node, including a
   zero-byte body for GET and DELETE. The single-use body is intended to prevent
   Calendar request replay during n8n's OAuth refresh after a Google `401`.
   Laravel schedules the next attempt. An inline binary body is rejected before
   provider I/O because it would allow the OAuth helper to replay the request.
   Keep Calendar execution history and progress disabled and protect the n8n
   storage, credentials and encryption key.
5. Publish the configured workflow and use its actual HTTPS
   **Production URL** for `N8N_GOOGLE_CALENDAR_SYNC_URL`. Turn off proxy retries
   for the webhook and keep clocks synchronized. The Google HTTP timeout is
   at most 20 seconds, n8n execution is capped at 25 seconds, and Laravel
   connects within 10 seconds and waits at most 30 seconds total. Confirm that
   the proxy and n8n queue fit those budgets. Complete the
   [backend setup and recovery procedures](../../backend/README.md#calendar-synchronization-and-recovery).

### Calendar webhook contract and incidents

Laravel sends a UUID `operation_id`, `operation`, decimal string `sync_id`
and `audit_id`, `calendar_id`, nullable `event_id`, nullable `expected_etag`,
Unix-seconds `deadline_at`, and nullable managed `event`. Invalid or expired
requests return HTTP `400` or `408` before provider I/O. n8n rechecks the
deadline after preparing the stored body and at HTTP Request URL evaluation.
A correlated `408 deadline_elapsed` proves no Calendar request was initiated
and lets Laravel authorize a fresh attempt. A timeout once dispatch may have
begun leaves the outcome uncertain. For Google outcomes,
n8n returns HTTP `200` with the original operation and correlation ID,
`provider_status` (nullable), `outcome`, a safe `reason` (nullable), and
`retry_after_seconds` when usable. It returns evidence only for the addressed
event, an exact successful deletion, or the calendar's writable access.

| Operation | Google request | Required evidence or behavior |
| --- | --- | --- |
| `get_event` | GET exact event | Event ID and ETag for a live event; an exact cancelled event is returned as received, even without an ETag |
| `insert_event` | POST to events | Uses Laravel's event ID; returns that ID and its ETag |
| `update_event` | PATCH exact event | Forwards `If-Match`; requires the same event ID and a new ETag |
| `delete_event` | DELETE exact event | Forwards `If-Match`; only an empty `204` confirms removal directly |
| `probe_calendar` | GET events, `maxResults=1`, `fields=kind,accessRole` | Only returns an accessibility flag for `owner` or `writer`; no event content |

A rate-limited `403` is retryable; an unrecognized `403` or a transient or
malformed response is uncertain. An event `404` or a `410` with Google's
`deleted` reason can lead to read-back and probing; it is not confirmation
that a conditional deletion succeeded. Do not replay a Calendar execution
from n8n.

For a cancelled event, Laravel verifies the private ownership marker and
`organizer.self` before corroborating absence with a calendar probe. A minimal
tombstone or one that does not confirm ownership leaves the stored event
identity and unresolved evidence in place for investigation.

If OAuth refresh fails, check whether the owner revoked consent, a development
grant expired, the OAuth client changed, or a Workspace policy blocked the
grant. Restore Calendar API access or reconnect the affected environment's
credential as the calendar owner. If scope or client changed, obtain a fresh
offline grant. Verify access with a calendar probe in the controlled
environment, then use the backend reconciliation command for the affected
Appointment. To rotate the machine credential, update n8n Header Auth and the
Laravel environment together and restart long-running processes.

Provider references: [Calendar scopes](https://developers.google.com/workspace/calendar/api/auth),
[provider errors](https://developers.google.com/workspace/calendar/api/guides/errors),
and [Google OAuth refresh token expiration](https://developers.google.com/identity/protocols/oauth2#expiration).

### Calendar verification record

See the [S16 live verification results](../../docs/plans/v1/slices/S16-google-calendar-synchronization.md#live-verification-on-2026-12-17)
and the [accepted residual external verification limitations](../../docs/plans/v1/slices/S16-google-calendar-synchronization.md#accepted-residual-external-verification-limitations)
for the distinction between automated contract coverage and deployed workflow observations.

## Verification

Use Node.js 24, the version used in CI. From the repository root, run:

```bash
node --test integrations/n8n/workflows.test.cjs
```

GitHub Actions runs this suite on pushes and pull requests. Run it locally
before opening or updating a pull request that changes the workflow exports,
the test suite, or the Laravel–n8n contract.

The tests exercise the committed node code and connections with synthetic
events and responses, including WhatsApp templates and status callbacks and the
five Calendar operations. They require no package installation, running
services, or credentials. Workflow import, OAuth refresh and live delivery
with real providers are verified separately.

The Developer accepted S13 for development after the
[Task 8 live smoke test](../../docs/plans/v1/slices/S13-whatsapp-transport.md#live-verification-developer).
See the [reused Task 7 workflow evidence](../../docs/plans/v1/slices/S13-whatsapp-transport.md#execution-results--2026-12-09)
and the [accepted residual limitations](../../docs/plans/v1/slices/S13-whatsapp-transport.md#accepted-residual-limitations)
that remain open for production.

For reproducing the controlled checks on the existing instance:

1. Verify node versions and settings, plus the provider App and WABA
   subscriptions. In controlled verification, send an unsigned POST, a POST
   with a wrong signature and a correctly signed synthetic POST to the n8n
   production callback. Calculate HMAC-SHA256 with the App Secret over the
   exact bytes sent and pass it as `X-Hub-Signature-256: sha256=<hex>`. Also
   change the synthetic body after signing it and verify that the original
   signature no longer works. Only the correctly signed body should produce
   forwarding; verify a real Meta test notification as well. An HTTP
   acknowledgement alone is not evidence that n8n authenticated the POST.
2. From the n8n environment, POST `{}` as JSON to both actual HTTPS Laravel
   endpoints. With `Accept: application/json`, missing or wrong credentials
   should return `401`; the correct credential should reach validation and
   return `422`. From Laravel's network, verify that the actual outbound
   webhook rejects missing or wrong credentials (`403` on the Task 1
   baseline) and that authorized `{}` returns `400` with no Graph call.
3. Verify batched events, a transient forwarding failure, and a deliberately
   failed production execution followed by safe replay of messages and statuses.
   Record when the trigger acknowledges relative to durable execution storage.
   Check retained execution data and interruption recovery, and record any
   remaining loss window.
4. With an authorized test recipient inside the customer-service window,
   verify that an inbound message containing both identifiers produces one
   outbound request with `to`, a `wamid` response, and a status callback
   with the same attempt UUID. Verify the BSUID-only request shape in the
   automated suite and record any live BSUID-only results separately.

When exporting verified changes, remove credential references, pinned data,
personal data, real provider identifiers, real hostnames and instance
metadata. Restore the reserved Laravel origin and repository execution
settings in the inbound export, and keep both definitions inactive.
