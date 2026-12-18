const assert = require('node:assert/strict');
const test = require('node:test');

const inbound = require('./workflows/whatsapp-inbound.json');
const outbound = require('./workflows/whatsapp-outbound.json');
const calendar = require('./workflows/google-calendar-sync.json');

const phone = '100000000000001';
const sender = 'US.synthetic-participant';
const senderPhone = '0012025550100';
const attempt = '00000000-0000-4000-8000-000000000001';
const content = '  Hola 👋\n';
const providerId = 'wamid.synthetic-outbound';
const templatePhone = '12025550102';
const customerAndService = ['Ana García', 'Consulta inicial'];
const previousSlot = ['08/12/2026', '09:00–09:30'];
const newSlot = ['09/12/2026', '14:00–14:30'];
const templateRequest = {
  delivery_id: '2',
  attempt_id: attempt,
  phone_number_id: phone,
  message_type: 'template',
  recipient_phone: templatePhone,
  template_name: 'professional_appointment_created',
  template_language: 'es_ES',
  template_parameters: [...customerAndService, ...newSlot],
};
const reminderRequest = {
  ...templateRequest,
  template_name: 'customer_appointment_reminder',
  template_parameters: ['Ana', 'Consulta inicial', 'Dra. Laura', ...newSlot],
};
const invalidRequest = { valid: false, httpStatus: 400, response: { status: 'invalid_request' } };

function node(workflow, name) {
  const found = workflow.nodes.find((entry) => entry.name === name);
  assert.ok(found, `Missing node: ${name}`);
  return found;
}

function runCode(workflow, name, bindings) {
  const { jsCode } = node(workflow, name).parameters;
  return new Function(...Object.keys(bindings), jsCode)(...Object.values(bindings));
}

function normalize(...changes) {
  return runCode(inbound, 'Normalize provider events', {
    $input: { all: () => changes.map((json) => ({ json })) },
  }).map(({ json }) => json);
}

function checkForward(event, response) {
  return runCode(inbound, 'Check Laravel response', {
    $json: response,
    $: (name) => {
      assert.equal(name, 'Forwarding input');
      return { item: { json: event } };
    },
  }).json;
}

function jsonResponse(statusCode, body) {
  return { statusCode, body: JSON.stringify(body) };
}

function validate(body, contentType = 'application/json; charset=utf-8') {
  return runCode(outbound, 'Validate send request', {
    $json: { body, headers: { 'content-type': contentType } },
  }).json;
}

test('exports are inactive, fully connected, and have no credentials or pinned data', () => {
  for (const workflow of [inbound, outbound, calendar]) {
    assert.equal(workflow.active, false);
    assert.equal(workflow.pinData, undefined);
    const nodeIds = new Set(workflow.nodes.map(({ id }) => id));
    const seen = new Set();
    const pending = [workflow.nodes[0].name];
    while (pending.length) {
      const name = pending.pop();
      if (seen.has(name)) continue;
      seen.add(name);
      assert.equal(node(workflow, name).credentials, undefined);
      for (const connection of (workflow.connections[name]?.main ?? []).flat()) {
        pending.push(connection.node);
      }
    }
    assert.equal(seen.size, workflow.nodes.length);
    assert.equal(nodeIds.size, workflow.nodes.length);
  }
});

test('normalizes all relevant messages and statuses in a batch without losing content or identity', () => {
  const events = normalize(
    {
      field: 'messages',
      metadata: { phone_number_id: phone },
      messages: [
        { id: 'wamid.text', from: senderPhone, from_user_id: sender, type: 'text', text: { body: content } },
        { id: 'wamid.image', from: '12025550101', from_user_id: sender, type: 'image', image: { id: 'unused' } },
        { id: 'wamid.new', from: null, from_user_id: sender, type: 'new_message_format' },
        { id: 'wamid.malformed', from_user_id: sender },
        { id: 'wamid.reaction', from_user_id: sender, type: 'reaction' },
        { id: 'wamid.system', type: 'system' },
      ],
      statuses: [
        { id: providerId, status: 'sent', biz_opaque_callback_data: attempt, recipient_id: senderPhone, recipient_user_id: sender },
        { id: providerId, status: 'failed', biz_opaque_callback_data: attempt, errors: [{ code: {} }, { code: 131031, title: 'omitted' }] },
        { id: providerId, status: 'deleted' },
      ],
    },
    { field: 'account_update', messages: [{ id: 'ignored', type: 'text' }] },
    {
      field: 'messages',
      metadata: { phone_number_id: '100000000000002' },
      messages: [{ id: 'wamid.audio', from: senderPhone, type: 'audio' }],
      statuses: [{ id: providerId, status: 'delivered' }, { id: providerId, status: 'read' }],
    },
  );
  assert.deepEqual(events, [
    { route: 'inbound', attempt: 1, payload: { phone_number_id: phone, sender_id: sender, sender_phone: senderPhone, message_id: 'wamid.text', message_type: 'text', content } },
    { route: 'inbound', attempt: 1, payload: { phone_number_id: phone, sender_id: sender, sender_phone: '12025550101', message_id: 'wamid.image', message_type: 'image' } },
    { route: 'inbound', attempt: 1, payload: { phone_number_id: phone, sender_id: sender, message_id: 'wamid.new', message_type: 'unknown' } },
    { route: 'inbound', attempt: 1, payload: { phone_number_id: phone, sender_id: sender, message_id: 'wamid.malformed', message_type: null } },
    { route: 'status', attempt: 1, payload: { phone_number_id: phone, provider_message_id: providerId, attempt_id: attempt, status: 'sent' } },
    { route: 'status', attempt: 1, payload: { phone_number_id: phone, provider_message_id: providerId, attempt_id: attempt, status: 'failed', provider_error_code: '131031' } },
    { route: 'inbound', attempt: 1, payload: { phone_number_id: '100000000000002', sender_id: null, sender_phone: senderPhone, message_id: 'wamid.audio', message_type: 'audio' } },
    { route: 'status', attempt: 1, payload: { phone_number_id: '100000000000002', provider_message_id: providerId, status: 'delivered' } },
    { route: 'status', attempt: 1, payload: { phone_number_id: '100000000000002', provider_message_id: providerId, status: 'read' } },
  ]);
});

test('retries only transient forwarding failures up to three attempts and accepts unchanged replay', () => {
  const [event] = normalize({
    field: 'messages',
    metadata: { phone_number_id: phone },
    messages: [{ id: 'wamid.text', from: senderPhone, from_user_id: sender, type: 'text', text: { body: content } }],
  });
  assert.equal(event.payload.sender_phone, senderPhone);
  const second = checkForward(event, jsonResponse(503, {}));
  assert.deepEqual(second, { ...event, attempt: 2, retry: true });
  const third = checkForward(second, { error: 'connection closed' });
  assert.deepEqual(third, { ...event, attempt: 3, retry: true });
  const exhausted = checkForward(third, jsonResponse(429, {}));
  assert.deepEqual(exhausted, { route: 'inbound', statusCode: 429, accepted: false, attempts: 3, retry: false });

  for (const status of [301, 401, 403, 404, 409, 422]) {
    const result = checkForward(event, jsonResponse(status, {}));
    assert.equal(result.retry, false);
    assert.equal(result.accepted, false);
  }
  const unexpected = checkForward(event, jsonResponse(200, { status: 'accepted' }));
  assert.equal(unexpected.accepted, false);
  assert.equal(unexpected.retry, false);

  const accepted = checkForward(event, jsonResponse(202, { status: 'accepted' }));
  const duplicate = checkForward(event, jsonResponse(200, { status: 'duplicate' }));
  const status = checkForward({ route: 'status', attempt: 1 }, { statusCode: 204 });
  const summarize = (results) => runCode(inbound, 'Report forwarding failures', {
    $input: { all: () => results.map((json) => ({ json })) },
  });

  assert.throws(() => summarize([accepted, exhausted, status]), /1\/3 events.*inbound:429/);
  assert.equal(duplicate.accepted, true);
  assert.equal(status.accepted, true);
  assert.deepEqual(summarize([accepted, duplicate, status]), [{ json: { forwarded: 3 } }]);
});

test('forwarding credentials and replay are isolated from the outbound send', () => {
  const trigger = node(inbound, 'WhatsApp Trigger');
  assert.deepEqual(trigger.parameters.updates, ['messages']);
  assert.deepEqual(trigger.parameters.options.messageStatusUpdates, ['all']);
  assert.equal(node(inbound, 'Forward to Laravel').parameters.genericAuthType, 'httpHeaderAuth');
  assert.equal(node(inbound, 'Forward to Laravel').parameters.options.response.response.outputPropertyName, 'body');
  assert.equal(inbound.settings.saveDataErrorExecution, 'all');
  assert.equal(inbound.settings.saveExecutionProgress, true);

  const webhook = node(outbound, 'Receive Laravel send');
  assert.equal(webhook.parameters.authentication, 'headerAuth');
  assert.equal(webhook.parameters.httpMethod, 'POST');
  assert.equal(webhook.parameters.path, 'appointment-assistant/whatsapp/send');
  assert.equal(webhook.parameters.responseMode, 'responseNode');
  assert.equal(outbound.settings.saveDataErrorExecution, 'none');

  const providerCalls = outbound.nodes.filter(({ type }) => type === 'n8n-nodes-base.httpRequest');
  assert.equal(providerCalls.length, 1);
  const [send] = providerCalls;
  assert.equal(send.retryOnFail, false);
  assert.equal(send.parameters.genericAuthType, 'httpHeaderAuth');
  assert.equal(send.parameters.jsonBody, '={{ JSON.stringify($json.graphBody) }}');
  assert.equal(send.parameters.options.redirect.redirect.followRedirects, false);
  assert.equal(send.parameters.options.response.response.outputPropertyName, 'body');
  assert.equal(send.parameters.options.pagination, undefined);
  assert.match(send.parameters.url, /https:\/\/graph\.facebook\.com\/v27\.0\//);
  assert.deepEqual(outbound.connections['Valid send request?'].main.map((edges) => edges.map(({ node }) => node)), [
    ['Send once to Meta'], ['Respond to Laravel'],
  ]);
  assert.deepEqual(outbound.connections['Send once to Meta'].main[0].map((edge) => edge.node), [
    'Normalize provider outcome',
  ]);
  assert.deepEqual(outbound.connections['Normalize provider outcome'].main[0].map((edge) => edge.node), [
    'Respond to Laravel',
  ]);
  assert.equal(outbound.connections['Respond to Laravel'], undefined);
});

test('validates outbound JSON and sends either the phone or the BSUID with the same attempt correlation', () => {
  const request = {
    delivery_id: '1', attempt_id: attempt, phone_number_id: phone, recipient_id: sender, message_type: 'text', content,
  };
  const graphMessage = {
    messaging_product: 'whatsapp',
    recipient_type: 'individual',
    type: 'text',
    text: { body: content, preview_url: false },
    biz_opaque_callback_data: attempt,
  };
  assert.deepEqual(validate(request), {
    valid: true, phoneNumberId: phone, graphBody: { ...graphMessage, recipient: sender },
  });
  assert.deepEqual(validate({ ...request, recipient_phone: senderPhone }), {
    valid: true, phoneNumberId: phone, graphBody: { ...graphMessage, to: senderPhone },
  });
  assert.equal(validate({ ...request, content: '👋'.repeat(4096) }).valid, true);
  for (const body of [
    null, [], {}, { ...request, delivery_id: 1 }, { ...request, attempt_id: 'invalid' },
    { ...request, phone_number_id: '../messages' }, { ...request, recipient_id: ' ' },
    { ...request, recipient_id: null, recipient_phone: senderPhone },
    ...[null, 12025550100, '', '12025550100\n', '1'.repeat(16)].map((recipient_phone) => ({ ...request, recipient_phone })),
    { ...request, message_type: 'image' }, { ...request, content: 'bad\0text' },
    { ...request, content: '👋'.repeat(4097) },
  ]) {
    assert.deepEqual(validate(body), invalidRequest);
  }
  assert.deepEqual(validate(request, 'text/plain'), invalidRequest);
});

test('maps each Professional and Customer template to a phone-addressed Graph message with positional text parameters', () => {
  const templates = {
    professional_appointment_created: [...customerAndService, ...newSlot],
    professional_appointment_rescheduled: [...customerAndService, ...previousSlot, ...newSlot],
    professional_appointment_cancelled: [...customerAndService, ...newSlot],
    professional_appointment_unassigned: [...customerAndService, ...previousSlot],
    [reminderRequest.template_name]: reminderRequest.template_parameters,
  };
  for (const [template_name, template_parameters] of Object.entries(templates)) {
    assert.deepEqual(validate({ ...templateRequest, template_name, template_parameters }), {
      valid: true,
      phoneNumberId: phone,
      graphBody: {
        messaging_product: 'whatsapp',
        recipient_type: 'individual',
        to: templatePhone,
        type: 'template',
        template: {
          name: template_name,
          language: { code: 'es_ES' },
          components: [{
            type: 'body',
            parameters: template_parameters.map((text) => ({ type: 'text', text })),
          }],
        },
        biz_opaque_callback_data: attempt,
      },
    }, template_name);
  }
  for (const language of ['es', 'es_MX']) {
    const result = validate({ ...templateRequest, template_language: language, recipient_id: sender });
    assert.deepEqual(result.graphBody.template.language, { code: language });
    assert.equal(result.graphBody.to, templatePhone);
    assert.equal(result.graphBody.recipient, undefined);
  }
});

test('rejects invalid Professional template requests before producing a Graph message', () => {
  const invalidFields = {
    delivery_id: [undefined, 1, ' '],
    attempt_id: [undefined, 'not-a-uuid'],
    phone_number_id: [undefined, '../messages'],
    message_type: [undefined, 'image', 'Template'],
    recipient_phone: [undefined, null, 12025550102, '', '1', '02025550102', '+12025550102', '12025550102\n', '1'.repeat(16)],
    template_name: [undefined, null, ' ', 'Professional_appointment_created', 'other_template', 'constructor'],
    template_language: [undefined, null, '', 'en_US', 'es-mx', 'es_MX\n'],
    template_parameters: [
      undefined, null, 'Ana García', { 0: 'Ana García' }, [], [...customerAndService],
      [...customerAndService, ...previousSlot, ...newSlot],
      ...[null, 1, ' ', 'bad\0text', 'x'.repeat(1025), { type: 'text', text: 'Ana García' }].map(
        (value) => [value, customerAndService[1], ...newSlot],
      ),
    ],
  };
  for (const [field, values] of Object.entries(invalidFields)) {
    for (const value of values) {
      assert.deepEqual(validate({ ...templateRequest, [field]: value }), invalidRequest, `${field}: ${JSON.stringify(value)}`);
    }
  }
  assert.deepEqual(validate({ ...templateRequest, recipient_phone: undefined, recipient_id: sender }), invalidRequest);
  assert.deepEqual(validate({ ...templateRequest, template_name: 'professional_appointment_rescheduled' }), invalidRequest);
  assert.deepEqual(validate(templateRequest, 'text/plain'), invalidRequest);
});

test('rejects invalid Customer reminder routing, language and parameters before producing a Graph message', () => {
  const [firstName, ...remainingParameters] = reminderRequest.template_parameters;
  for (const overrides of [
    { phone_number_id: 'invalid-sender' },
    { recipient_phone: undefined, recipient_id: sender },
    { recipient_phone: '+34612345678' },
    { template_language: 'en_US' },
    { template_parameters: templateRequest.template_parameters },
    { template_parameters: [...reminderRequest.template_parameters, 'extra'] },
    ...[null, 1, ' ', 'bad\0text', 'x'.repeat(1025)].map((value) => ({
      template_parameters: [value, ...remainingParameters],
    })),
  ]) {
    assert.deepEqual(validate({ ...reminderRequest, ...overrides }), invalidRequest, JSON.stringify(overrides));
  }
  assert.equal(validate({ ...reminderRequest, template_parameters: [firstName.padEnd(1024, 'x'), ...remainingParameters] }).valid, true);
});

for (const request of [templateRequest, reminderRequest]) {
  test(`forwards phone-only ${request.template_name} statuses with the send attempt ID`, () => {
    const { graphBody } = validate(request);
    const statuses = ['sent', 'delivered', 'read', 'failed'];
    const events = normalize({
      field: 'messages',
      metadata: { phone_number_id: phone },
      statuses: statuses.map((status) => ({
        id: providerId,
        status,
        recipient_id: graphBody.to,
        biz_opaque_callback_data: graphBody.biz_opaque_callback_data,
        ...(status === 'failed' ? { errors: [{ code: 132001 }] } : {}),
      })),
    });
    assert.deepEqual(events, statuses.map((status) => ({
      route: 'status',
      attempt: 1,
      payload: {
        phone_number_id: phone,
        provider_message_id: providerId,
        attempt_id: attempt,
        status,
        ...(status === 'failed' ? { provider_error_code: '132001' } : {}),
      },
    })));
    for (const event of events) {
      assert.equal(checkForward(event, { statusCode: 204 }).accepted, true);
    }
  });
}

test('only explicit and unambiguous Graph outcomes become accepted or rejected', () => {
  const map = ($json) => runCode(outbound, 'Normalize provider outcome', { $json }).json;
  const accepted = { messages: [{ id: providerId }] };
  const rejection = { error: { code: 130429, type: 'OAuthException', message: 'do not forward' } };
  assert.deepEqual(map(jsonResponse(200, accepted)), {
    httpStatus: 200, response: { status: 'accepted', provider_message_id: providerId },
  });
  assert.deepEqual(map(jsonResponse(200, { messages: [{ id: providerId, message_status: 'accepted' }] })), {
    httpStatus: 200, response: { status: 'accepted', provider_message_id: providerId },
  });
  assert.deepEqual(map(jsonResponse(429, rejection)), {
    httpStatus: 200, response: { status: 'rejected', provider_error_code: '130429' },
  });
  assert.deepEqual(map(jsonResponse(400, { error: { code: 131030, type: 'OAuthException' } })), {
    httpStatus: 200, response: { status: 'rejected', provider_error_code: '131030' },
  });
  assert.deepEqual(map(jsonResponse(404, { error: { code: 132001, type: 'OAuthException' } })), {
    httpStatus: 200, response: { status: 'rejected', provider_error_code: '132001' },
  });
  for (const response of [
    { error: 'timeout' }, { statusCode: 200, body: '<html>gateway</html>' },
    jsonResponse(200, {}), jsonResponse(200, { ...accepted, ...rejection }),
    jsonResponse(200, { messages: [{ id: '' }] }),
    jsonResponse(200, { messages: [{ message_status: 'accepted' }] }),
    jsonResponse(200, { messages: [{ id: providerId }, { id: providerId }] }),
    jsonResponse(301, accepted), jsonResponse(400, { error: { code: 130429 } }),
    jsonResponse(408, rejection), jsonResponse(503, rejection),
  ]) {
    assert.deepEqual(map(response), { httpStatus: 200, response: { status: 'uncertain' } });
  }
});

const calendarId = 'synthetic/calendar%?@group.calendar.google.com';
const calendarEventId = '1c4123dd491d45a38e9caad52424b717';
const calendarEtag = '"before"';
const calendarNow = Date.UTC(2026, 11, 16, 10);
const managedEvent = {
  summary: 'Consultation — Synthetic Customer',
  description: 'Synthetic appointment',
  start: { dateTime: '2026-12-16T10:00:00+01:00', timeZone: 'Europe/Madrid' },
  end: { dateTime: '2026-12-16T10:30:00+01:00', timeZone: 'Europe/Madrid' },
  status: 'confirmed',
  colorId: '9',
  transparency: 'opaque',
  extendedProperties: { private: {
    owner: 'appointment-assistant', appointment_id: '13', calendar_id: calendarId, event_id: calendarEventId, audit_id: '19',
  } },
  reminders: { useDefault: false, overrides: [] },
  attendees: [],
};
const observedEvent = {
  ...managedEvent, kind: 'calendar#event', id: calendarEventId, etag: '"after"', organizer: { self: true },
};
const calendarRequest = (operation) => ({
  operation_id: attempt, operation, sync_id: '11', audit_id: '19', calendar_id: calendarId,
  event_id: operation === 'probe_calendar' ? null : calendarEventId,
  expected_etag: ['update_event', 'delete_event'].includes(operation) ? calendarEtag : null,
  deadline_at: calendarNow / 1000 + 30,
  event: ['insert_event', 'update_event'].includes(operation) ? managedEvent : null,
});
const calendarClock = class extends Date {
  static now() { return calendarNow; }
};

function validateCalendar(body, contentType = 'application/json; charset=utf-8') {
  return runCode(calendar, 'Validate Calendar request', {
    $json: { body, headers: { 'content-type': contentType } },
    Date: calendarClock,
  }).json;
}

function calendarLookup(request) {
  return (name) => {
    assert.equal(name, 'Validate Calendar request');
    return { first: () => ({ json: request }) };
  };
}

function evaluateCalendarExpression(expression, bindings) {
  return new Function(...Object.keys(bindings), `return (${expression.slice(3, -2)})`)(...Object.values(bindings));
}

function normalizeCalendar(operation, $json) {
  return runCode(calendar, 'Normalize Calendar outcome', {
    $json,
    $: calendarLookup(validateCalendar(calendarRequest(operation))),
    Date: calendarClock,
  }).json;
}

function calendarResponse(operation, status, outcome, reason = null, evidence = {}) {
  return { httpStatus: 200, response: {
    operation_id: attempt, operation, provider_status: status, outcome, reason, ...evidence,
  } };
}

test('Calendar uses one authenticated webhook and one bounded, non-replayable Google request', () => {
  const webhook = node(calendar, 'Receive Calendar request');
  assert.equal(webhook.parameters.authentication, 'headerAuth');
  assert.equal(webhook.parameters.httpMethod, 'POST');
  assert.equal(webhook.parameters.path, 'appointment-assistant/google-calendar/sync');
  assert.equal(webhook.parameters.responseMode, 'responseNode');
  assert.equal(calendar.settings.executionTimeout, 25);
  assert.equal(calendar.settings.saveExecutionProgress, false);
  assert.equal(calendar.settings.saveManualExecutions, false);
  assert.equal(calendar.settings.saveDataErrorExecution, 'none');
  assert.equal(calendar.settings.saveDataSuccessExecution, 'none');
  const calls = calendar.nodes.filter(({ type }) => type === 'n8n-nodes-base.httpRequest');
  assert.equal(calls.length, 1);
  const [call] = calls;
  assert.equal(call.parameters.authentication, 'predefinedCredentialType');
  assert.equal(call.parameters.nodeCredentialType, 'googleCalendarOAuth2Api');
  assert.equal(call.retryOnFail, false);
  assert.equal(call.parameters.options.redirect.redirect.followRedirects, false);
  assert.equal(call.parameters.options.pagination, undefined);
  assert.equal(call.onError, 'continueRegularOutput');
  assert.equal(call.parameters.options.response.response.fullResponse, true);
  assert.equal(call.parameters.options.response.response.neverError, true);
  assert.equal(call.parameters.sendBody, true);
  assert.equal(call.parameters.contentType, 'binaryData');
  const prepare = node(calendar, 'Prepare single-use request body');
  assert.equal(prepare.type, 'n8n-nodes-base.convertToFile');
  assert.equal(prepare.parameters.operation, 'toBinary');
  assert.equal(prepare.parameters.sourceProperty, 'requestBody');
  assert.equal(prepare.parameters.binaryPropertyName, call.parameters.inputDataFieldName);
  assert.equal(prepare.parameters.options.mimeType, 'application/json');
  assert.deepEqual(Object.fromEntries(Object.entries(calendar.connections).map(
    ([name, { main }]) => [name, main.map((edges) => edges.map(({ node }) => node))],
  )), {
    'Receive Calendar request': [['Validate Calendar request']],
    'Validate Calendar request': [['Valid Calendar request?']],
    'Valid Calendar request?': [['Prepare single-use request body'], ['Respond to Calendar worker']],
    'Prepare single-use request body': [['Check Calendar deadline before dispatch']],
    'Check Calendar deadline before dispatch': [['Within Calendar deadline?']],
    'Within Calendar deadline?': [['Call Google Calendar once'], ['Respond to Calendar worker']],
    'Call Google Calendar once': [['Normalize Calendar outcome']],
    'Normalize Calendar outcome': [['Respond to Calendar worker']],
  });

  const request = validateCalendar(calendarRequest('delete_event'));
  const evaluate = (expression, binary, now = calendarNow) => evaluateCalendarExpression(expression, {
    $binary: binary, $: calendarLookup(request), Date: { now: () => now },
  });
  const stored = { requestBody: { id: 'filesystem-v2:synthetic' } };
  assert.equal(evaluate(call.parameters.url, stored), request.url);
  assert.equal(evaluate(call.parameters.url, { requestBody: { data: '' } }), '');
  assert.equal(evaluate(call.parameters.options.timeout, stored), 20000);
  assert.equal(evaluate(call.parameters.options.timeout, stored, calendarNow + 24000), 5000);
  assert.deepEqual(JSON.parse(evaluate(call.parameters.jsonHeaders, stored)), request.headers);
});

test('Calendar returns correlated 408 before dispatch and preserves uncertainty after dispatch', () => {
  const operation = 'delete_event';
  const request = validateCalendar(calendarRequest(operation));
  assert.equal(request.valid, true);
  const binary = { requestBody: { id: 'filesystem-v2:synthetic' } };
  const providerCalls = [];
  const deadlineElapsed = {
    ...calendarResponse(operation, null, 'rejected', 'deadline_elapsed'),
    httpStatus: 408,
  };
  const $ = calendarLookup(request);

  function runDispatch(beforeBranch, beforeHttp, providerResponse) {
    const checked = runCode(calendar, 'Check Calendar deadline before dispatch', {
      $, $input: { item: { json: {}, binary } }, Date: { now: () => calendarNow + beforeBranch },
    });
    const condition = node(calendar, 'Within Calendar deadline?').parameters.conditions.conditions[0];
    const withinDeadline = evaluateCalendarExpression(condition.leftValue, { $json: checked.json });
    const [branch] = calendar.connections['Within Calendar deadline?'].main[withinDeadline ? 0 : 1];
    let response = checked.json;
    if (branch.node === 'Call Google Calendar once') {
      assert.equal(checked.binary, binary);
      const call = node(calendar, branch.node);
      const url = evaluateCalendarExpression(call.parameters.url, {
        $, $binary: checked.binary, Date: { now: () => calendarNow + beforeHttp },
      });
      let output;
      if (/^https?:\/\//.test(url)) {
        providerCalls.push(url);
        output = providerResponse;
      } else {
        // Model the pinned HTTP Request 4.5 URL validation, before its network handler.
        output = { error: `Invalid URL: ${url}. URL must start with "http" or "https".` };
      }
      const [normalizer] = calendar.connections[branch.node].main[0];
      response = runCode(calendar, normalizer.node, {
        $, $json: output, Date: { now: () => calendarNow + 31000 },
      }).json;
    } else {
      assert.equal(branch.node, 'Respond to Calendar worker');
    }

    const respond = node(calendar, 'Respond to Calendar worker').parameters;
    return {
      httpStatus: evaluateCalendarExpression(respond.options.responseCode, { $json: response }),
      response: JSON.parse(evaluateCalendarExpression(respond.responseBody, { $json: response })),
    };
  }

  assert.deepEqual(runDispatch(30000, 30000), deadlineElapsed);
  assert.deepEqual(runDispatch(28000, 30000), deadlineElapsed);
  assert.deepEqual(providerCalls, []);

  assert.deepEqual(runDispatch(28000, 28000, { error: 'timed out' }),
    calendarResponse(operation, null, 'uncertain', 'provider_unverified'));
  assert.deepEqual(runDispatch(28000, 28000, jsonResponse(408, { error: { code: 408 } })),
    calendarResponse(operation, 408, 'uncertain', 'provider_unverified'));
  assert.deepEqual(providerCalls, [request.url, request.url]);
});

test('Calendar routing encodes identifiers, inserts the allocated ID, and forwards If-Match only for conditional writes', () => {
  const methods = {
    get_event: 'GET', insert_event: 'POST', update_event: 'PATCH', delete_event: 'DELETE', probe_calendar: 'GET',
  };
  for (const [operation, method] of Object.entries(methods)) {
    const request = validateCalendar({ ...calendarRequest(operation), method: 'OPTIONS', url: 'https://other.invalid' });
    assert.equal(request.valid, true);
    assert.equal(request.method, method);
    assert.equal(request.operationId, attempt);
    const url = new URL(request.url);
    const exact = ['get_event', 'update_event', 'delete_event'].includes(operation);
    assert.equal(url.origin, 'https://www.googleapis.com');
    assert.equal(url.pathname, `/calendar/v3/calendars/${encodeURIComponent(calendarId)}/events${exact ? `/${calendarEventId}` : ''}`);
    assert.equal(request.headers['If-Match'], calendarRequest(operation).expected_etag ?? undefined);
    assert.equal(url.searchParams.get('sendUpdates'), method === 'GET' ? null : 'none');
    if (['POST', 'PATCH'].includes(method)) {
      const body = JSON.parse(Buffer.from(request.requestBody, 'base64'));
      assert.deepEqual(body, method === 'POST' ? { ...managedEvent, id: calendarEventId } : managedEvent);
    } else {
      assert.equal(request.requestBody, '');
    }
    if (operation === 'probe_calendar') {
      assert.deepEqual(Object.fromEntries(url.searchParams), { maxResults: '1', fields: 'kind,accessRole' });
    }
  }
});

test('Calendar rejects invalid or expired operation inputs before Google I/O', () => {
  const request = calendarRequest('update_event');
  for (const body of [
    null, [], {}, { ...request, operation_id: 'other' }, { ...request, operation: '__proto__' },
    { ...request, sync_id: 11 }, { ...request, audit_id: '0' }, { ...request, audit_id: '20' },
    { ...request, deadline_at: request.deadline_at + 1 }, { ...request, deadline_at: '1' },
    ...['', 'PRIMARY', '..', 'calendar\n', '\ud800'].map((calendar_id) => ({ ...request, calendar_id })),
    ...[null, '', 'abc../', 'ABCDE', 'abcdef\n'].map((event_id) => ({ ...request, event_id })),
    ...[null, '*', 'W/"weak"', '"x"\r\nInjected: true'].map((expected_etag) => ({ ...request, expected_etag })),
    { ...request, event: null }, { ...request, event: { ...managedEvent, id: calendarEventId } },
    { ...request, event: { ...managedEvent, end: managedEvent.start } },
    { ...request, event: { ...managedEvent, extendedProperties: {} } },
    { ...request, event: { ...managedEvent, reminders: { useDefault: true } } },
    { ...request, event: { ...managedEvent, attendees: [{ email: 'synthetic@example.test' }] } },
    { ...calendarRequest('insert_event'), expected_etag: calendarEtag },
    { ...calendarRequest('get_event'), event: managedEvent },
    { ...calendarRequest('probe_calendar'), event_id: calendarEventId },
    { ...calendarRequest('delete_event'), expected_etag: null },
  ]) {
    const rejected = validateCalendar(body);
    assert.equal(rejected.valid, false, JSON.stringify(body));
    assert.equal(rejected.httpStatus, 400);
    assert.equal(rejected.response.reason, 'invalid_request');
    assert.equal(rejected.url, undefined);
  }
  assert.equal(validateCalendar(request, 'text/plain').httpStatus, 400);
  for (const seconds of [-1, 0, 1]) {
    assert.deepEqual(validateCalendar({ ...request, deadline_at: calendarNow / 1000 + seconds }), {
      valid: false, httpStatus: 408, response: {
        operation_id: attempt, operation: 'update_event', provider_status: null, outcome: 'rejected', reason: 'deadline_elapsed',
      },
    });
  }
});

test('Calendar returns exact resource evidence and only the accessibility flag from a calendar probe', () => {
  for (const [operation, status] of [['get_event', 200], ['insert_event', 201], ['update_event', 200]]) {
    assert.deepEqual(normalizeCalendar(operation, jsonResponse(status, observedEvent)),
      calendarResponse(operation, status, 'succeeded', null, { event: observedEvent }));
  }
  assert.deepEqual(normalizeCalendar('delete_event', { statusCode: 204 }),
    calendarResponse('delete_event', 204, 'succeeded', null, { removed_event_id: calendarEventId }));
  const probeBody = { kind: 'calendar#events', accessRole: 'owner', items: [{ summary: 'discarded' }], nextPageToken: 'discarded' };
  assert.deepEqual(normalizeCalendar('probe_calendar', jsonResponse(200, probeBody)),
    calendarResponse('probe_calendar', 200, 'succeeded', null, { calendar_accessible: true }));
  assert.deepEqual(normalizeCalendar('probe_calendar', jsonResponse(200, { ...probeBody, accessRole: 'reader' })),
    calendarResponse('probe_calendar', 200, 'rejected', 'calendar_not_writable'));
});

test('Calendar forwards exact GET tombstones with and without ownership evidence', () => {
  const minimal = { id: calendarEventId, status: 'cancelled' };
  const privateProperties = { ...minimal, kind: 'calendar#event', extendedProperties: managedEvent.extendedProperties };
  const owned = { ...privateProperties, organizer: { self: true } };
  for (const event of [
    owned, minimal, privateProperties, { ...privateProperties, organizer: {} },
    { ...privateProperties, organizer: { self: false } },
  ]) {
    assert.deepEqual(normalizeCalendar('get_event', jsonResponse(200, event)),
      calendarResponse('get_event', 200, 'succeeded', null, { event }));
  }
  for (const event of [{ ...minimal, id: 'other' }, { ...minimal, kind: 'calendar#events' }]) {
    assert.deepEqual(normalizeCalendar('get_event', jsonResponse(200, event)),
      calendarResponse('get_event', 200, 'uncertain', 'provider_unverified'));
  }
  for (const operation of ['insert_event', 'update_event']) {
    assert.deepEqual(normalizeCalendar(operation, jsonResponse(200, { ...owned, etag: '"after"' })),
      calendarResponse(operation, 200, 'uncertain', 'provider_unverified'));
  }
});

test('Calendar distinguishes reason-specific failures from ambiguous outcomes and never treats absence as DELETE success', () => {
  const googleError = (status, reason) => jsonResponse(status, {
    error: { code: status, errors: [{ reason }], message: 'do not forward raw diagnostics' },
  });
  for (const [operation, status, reason, outcome, normalizedReason] of [
    ['insert_event', 401, 'authError', 'retryable', 'authentication_refreshed'],
    ['insert_event', 400, 'badRequest', 'rejected', 'provider_request_rejected'],
    ['update_event', 403, 'insufficientPermissions', 'rejected', 'permission_denied'],
    ['update_event', 403, 'userRateLimitExceeded', 'retryable', 'rate_limited'],
    ['insert_event', 429, 'rateLimitExceeded', 'retryable', 'rate_limited'],
    ['get_event', 404, 'notFound', 'missing', 'resource_missing'],
    ['probe_calendar', 404, 'notFound', 'missing', 'resource_missing'],
    ['delete_event', 404, 'notFound', 'conflict', 'resource_missing'],
    ['delete_event', 410, 'deleted', 'conflict', 'resource_missing'],
    ['insert_event', 409, 'duplicate', 'conflict', 'identity_conflict'],
    ['update_event', 412, 'conditionNotMet', 'conflict', 'etag_conflict'],
  ]) {
    assert.deepEqual(normalizeCalendar(operation, googleError(status, reason)),
      calendarResponse(operation, status, outcome, normalizedReason));
  }
  assert.deepEqual(normalizeCalendar('get_event', { error: { failure: { cause: 'credential-invalid' } } }),
    calendarResponse('get_event', null, 'rejected', 'authentication_failed'));

  for (const [operation, provider] of [
    ['update_event', { error: 'timed out' }],
    ['get_event', { statusCode: 200, body: '<html>gateway</html>' }],
    ['get_event', jsonResponse(200, { ...observedEvent, id: 'other' })],
    ['update_event', jsonResponse(200, { ...observedEvent, etag: calendarEtag })],
    ['insert_event', jsonResponse(200, { ...observedEvent, etag: 'missing-quotes' })],
    ['delete_event', jsonResponse(204, { unexpected: true })],
    ['delete_event', googleError(404, 'unknownReason')],
    ['delete_event', googleError(410, 'fullSyncRequired')],
    ['update_event', googleError(403, 'unknownReason')],
    ['update_event', googleError(503, 'backendError')],
    ['get_event', jsonResponse(302, observedEvent)],
    ['probe_calendar', jsonResponse(200, { kind: 'calendar#events' })],
  ]) {
    assert.deepEqual(normalizeCalendar(operation, provider),
      calendarResponse(operation, provider.statusCode ?? null, 'uncertain', 'provider_unverified'));
  }
  const limited = googleError(403, 'rateLimitExceeded');
  for (const header of ['120', new Date(calendarNow + 120000).toUTCString()]) {
    assert.deepEqual(normalizeCalendar('insert_event', { ...limited, headers: { 'retry-after': header } }),
      calendarResponse('insert_event', 403, 'retryable', 'rate_limited', { retry_after_seconds: 120 }));
  }
  for (const header of ['-1', '1.5', '99999999999999', ['120', '240'], 'invalid']) {
    assert.deepEqual(normalizeCalendar('insert_event', { ...limited, headers: { 'retry-after': header } }),
      calendarResponse('insert_event', 403, 'retryable', 'rate_limited'));
  }
});
