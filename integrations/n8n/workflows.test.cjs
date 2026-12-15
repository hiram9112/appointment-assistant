const assert = require('node:assert/strict');
const test = require('node:test');

const inbound = require('./workflows/whatsapp-inbound.json');
const outbound = require('./workflows/whatsapp-outbound.json');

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
  for (const workflow of [inbound, outbound]) {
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
