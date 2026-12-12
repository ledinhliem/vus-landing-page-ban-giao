'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { VusOdoo } = require('../deploy/n8n/custom/VusOdoo.node.js');
const credential = { url: 'http://odoo:8069', db: 'demo', username: 'integration', password: 'test-secret-never-output' };
const candidate = {
  request_id: '7e4d6a88-e8be-4aca-9aa8-fd8db718f993', fingerprint: 'a'.repeat(64),
  source: 'wordpress_vus_ielts_landing', consent: { granted: true },
  values: { name: 'IELTS Demo', contact_name: 'Demo', phone: '0900000000', email_from: false, description: '<p>Demo</p>' },
};
async function execute(operation, payload, handler, extra = {}) {
  const calls = [];
  const context = {
    getCredentials: async () => credential,
    getInputData: () => [{ json: payload }],
    getNodeParameter: key => ({ operation, payload, pricelistId: 1, confirmOrder: true, ...extra })[key],
    helpers: { httpRequest: async options => {
      assert.equal(options.url, 'http://odoo:8069/jsonrpc');
      assert.equal(options.disableFollowRedirect, true);
      const { service, args } = options.body.params;
      if (service === 'common') return { result: 8 };
      const [, uid, password, model, method, positional, kwargs] = args;
      assert.equal(uid, 8);
      assert.equal(password, credential.password);
      calls.push({ model, method, positional, kwargs });
      return handler(model, method, positional, kwargs);
    } },
  };
  const result = await new VusOdoo().execute.call(context);
  assert.ok(!JSON.stringify(result).includes(credential.password));
  return { result: result[0][0].json, calls };
}
test('creates only mapped CRM fields and returns a confirmed lead ID', async () => {
  const { result, calls } = await execute('createLead', { ...candidate, values: { ...candidate.values, user_id: 1 } }, (model, method) => ({ result: method === 'search_read' ? [] : 51 }));
  assert.equal(result.lead_id, 51);
  assert.equal(calls[1].positional[0].user_id, undefined);
  assert.ok(calls[1].positional[0].description.includes(candidate.request_id));
});
test('replay after lost HTTP response finds existing lead instead of creating again', async () => {
  const { result, calls } = await execute('createLead', candidate, () => ({ result: [{ id: 51, description: candidate.fingerprint }] }));
  assert.equal(result.duplicate, true);
  assert.equal(calls.length, 1);
});
test('a reused request ID with another fingerprint fails', async () => {
  await assert.rejects(execute('createLead', candidate, () => ({ result: [{ id: 51, description: 'other fingerprint' }] })), /another payload/);
});
test('RPC errors and HTTP errors do not expose upstream response or API key', async () => {
  await assert.rejects(execute('createLead', candidate, () => ({ error: { message: credential.password } })), error => !error.message.includes(credential.password));
  await assert.rejects(execute('createLead', candidate, () => { throw new Error(credential.password); }), error => /timed out/.test(error.message) && !error.message.includes(credential.password));
});
test('accepts Odoo native _id payload and escapes Telegram HTML', async () => {
  const { result } = await execute('wonContext', { _id: 42, _model: 'crm.lead' }, model => {
    if (model === 'crm.lead') return { result: [{ id: 42, type: 'opportunity', name: 'A < B', stage_id: [3, 'Won'], create_uid: [8, 'A & B'], partner_id: [5, 'Demo'], expected_revenue: 1000, company_currency: [1, 'VND'] }] };
    if (model === 'crm.stage') return { result: [{ is_won: true }] };
    return { result: [] };
  });
  assert.equal(result.lead_id, 42);
  assert.match(result.telegram_text, /A &amp; B/);
  assert.match(result.telegram_text, /A &lt; B/);
});
test('retries uncommitted Won state instead of silently discarding webhook', async () => {
  await assert.rejects(execute('wonContext', { id: 42 }, model => ({ result: model === 'crm.lead' ? [{ type: 'opportunity', stage_id: [3, 'New'] }] : [{ is_won: false }] })), /not Won yet/);
});
test('chatter uses message_post with internal note subtype', async () => {
  const { calls } = await execute('postNote', { lead_id: 42, telegram_message_id: 12, text: 'Demo <test>' }, (_, method) => ({ result: method === 'search_read' ? [] : 19 }));
  assert.equal(calls[1].method, 'message_post');
  assert.equal(calls[1].kwargs.subtype_xmlid, 'mail.mt_note');
  assert.match(calls[1].kwargs.body, /&lt;test&gt;/);
});
test('existing chatter marker skips a duplicate note', async () => {
  const { result, calls } = await execute('postNote', { lead_id: 42, telegram_message_id: 12, text: 'Demo' }, () => ({ result: [{ id: 19 }] }));
  assert.equal(result.duplicate, true);
  assert.equal(calls.length, 1);
});
const order = { id: 11, site_url: 'http://wp:8080', status: 'processing', currency: 'VND', total_tax: '0', shipping_total: '0', fee_total: 0, total: '200', billing: { first_name: 'Demo', last_name: 'User', email: 'demo@example.invalid' }, line_items: [{ sku: 'IELTS-40', name: 'IELTS', quantity: 2, total: '200' }] };
function orderHandler(model, method) {
  if (method === 'search_read') return { result: model === 'product.product' ? [{ id: 33 }] : model === 'res.partner' ? [{ id: 7 }] : [] };
  if (model === 'product.pricelist') return { result: [{ currency_id: [1, 'VND'] }] };
  if (model === 'res.currency') return { result: [{ name: 'VND' }] };
  return { result: method === 'create' ? 91 : true };
}
test('Woo order maps SKU and discounted unit price then confirms sale', async () => {
  const { result, calls } = await execute('createOrder', order, orderHandler);
  assert.equal(result.odoo_order_id, 91);
  const create = calls.find(c => c.model === 'sale.order' && c.method === 'create');
  assert.equal(create.positional[0].order_line[0][2].price_unit, 100);
  assert.deepEqual(create.positional[0].order_line[0][2].tax_id, [[6, 0, []]]);
  assert.equal(calls.at(-1).method, 'action_confirm');
});
test('Woo export rejects unmapped tax/fee/shipping and missing SKU', async () => {
  await assert.rejects(execute('createOrder', { ...order, total_tax: '10' }, orderHandler), /total_tax/);
  await assert.rejects(execute('createOrder', order, (model, method) => model === 'product.product' ? { result: [] } : orderHandler(model, method)), /SKU/);
});
test('Woo export rejects currency and total mismatch', async () => {
  await assert.rejects(execute('createOrder', { ...order, currency: 'USD' }, orderHandler), /currencies/);
  await assert.rejects(execute('createOrder', { ...order, total: '300' }, orderHandler), /total/);
});
test('Woo replay reuses a draft after a lost confirmation response', async () => {
  const { createHash } = require('node:crypto');
  const fingerprint = createHash('sha256').update(JSON.stringify({ currency: order.currency, billing: order.billing, lines: order.line_items, total: order.total })).digest('hex');
  const { result, calls } = await execute('createOrder', order, (_, method) => ({ result: method === 'search_read' ? [{ id: 91, state: 'draft', note: fingerprint }] : true }));
  assert.equal(result.duplicate, true);
  assert.deepEqual(calls.map(c => c.method), ['search_read', 'action_confirm']);
});
