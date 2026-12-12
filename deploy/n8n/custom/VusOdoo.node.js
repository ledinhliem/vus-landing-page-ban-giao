'use strict';

// Local n8n node: Odoo 17 JSON-RPC with the built-in encrypted Odoo credential.
// No credentials or raw RPC errors are copied into execution output.
const { createHash } = require('node:crypto');

function positiveId(value, label = 'ID') {
  const id = Number(value);
  if (!Number.isSafeInteger(id) || id <= 0) throw new Error(`${label} must be a positive integer`);
  return id;
}
function escapeHtml(value) {
  return String(value).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
}
function text(value, limit, label) {
  if (typeof value !== 'string' || !value.trim() || value.length > limit) throw new Error(`Invalid ${label}`);
  return value.trim();
}

class Rpc {
  constructor(context, credential) {
    this.context = context;
    this.credential = credential;
    const url = new URL(credential.url);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || url.search || url.hash) throw new Error('Invalid Odoo credential URL');
    this.url = `${url.origin}${url.pathname.replace(/\/$/, '')}/jsonrpc`;
  }
  async request(service, method, args) {
    let response;
    try {
      response = await this.context.helpers.httpRequest({
        method: 'POST', url: this.url, json: true, timeout: 10000,
        disableFollowRedirect: true,
        body: { jsonrpc: '2.0', method: 'call', params: { service, method, args }, id: 1 },
      });
    } catch {
      throw new Error('Odoo request failed or timed out. Verify network and credentials; a write may already have committed.');
    }
    if (!response || response.error || !Object.hasOwn(response, 'result')) {
      throw new Error('Odoo rejected the RPC call. Check access rights, installed apps and field mapping.');
    }
    return response.result;
  }
  async login() {
    const c = this.credential;
    this.uid = positiveId(await this.request('common', 'authenticate', [c.db, c.username, c.password, {}]), 'Odoo user');
  }
  call(model, method, args = [], kwargs = {}) {
    const c = this.credential;
    return this.request('object', 'execute_kw', [c.db, this.uid, c.password, model, method, args, kwargs]);
  }
  search(model, domain, fields, limit = 2) {
    return this.call(model, 'search_read', [domain], { fields, limit });
  }
}

async function createLead(rpc, data) {
  const requestId = String(data.request_id || '');
  if (!/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(requestId)) throw new Error('Invalid request_id');
  if (data.source !== 'wordpress_vus_ielts_landing' || data.consent?.granted !== true) throw new Error('Missing source or consent');
  const fingerprint = String(data.fingerprint || '');
  if (!/^[a-f0-9]{64}$/.test(fingerprint)) throw new Error('Invalid request fingerprint');
  const input = data.values || {};
  const marker = `VUS request: ${requestId}`;
  const existing = await rpc.search('crm.lead', [['description', 'like', marker]], ['id', 'description']);
  if (existing.length > 1) throw new Error('Multiple leads match this request; reconcile in Odoo before retrying');
  if (existing.length) {
    if (!existing[0].description.includes(fingerprint)) throw new Error('Request ID already belongs to another payload');
    return { ok: true, request_id: requestId, lead_id: existing[0].id, duplicate: true };
  }
  const values = {
    type: 'lead', name: text(input.name, 250, 'lead name'),
    contact_name: text(input.contact_name, 100, 'contact name'),
    phone: text(input.phone, 40, 'phone'), email_from: input.email_from ? text(input.email_from, 254, 'email') : false,
    // WordPress has already escaped this field; Odoo sanitizes its HTML field too.
    description: text(input.description, 12000, 'description') + `<p>${marker} / ${fingerprint}</p>`,
  };
  const id = positiveId(await rpc.call('crm.lead', 'create', [values]), 'lead_id');
  return { ok: true, request_id: requestId, lead_id: id, duplicate: false };
}

async function wonContext(rpc, data) {
  if (data._model && data._model !== 'crm.lead') throw new Error('Expected crm.lead webhook');
  const id = positiveId(data.id || data._id || data.lead_id, 'lead_id');
  const leads = await rpc.call('crm.lead', 'read', [[id]], { fields: ['name', 'type', 'stage_id', 'partner_id', 'create_uid', 'expected_revenue', 'company_currency'] });
  const lead = leads[0];
  if (!lead || lead.type !== 'opportunity') throw new Error('Expected an existing CRM opportunity');
  const stages = await rpc.call('crm.stage', 'read', [[positiveId(lead.stage_id?.[0])]], { fields: ['is_won'] });
  if (!stages[0]?.is_won) throw new Error('Opportunity is not Won yet; retry after the Odoo transaction commits');
  const marker = `VUS Telegram Won #${id}`;
  const notes = await rpc.search('mail.message', [['model', '=', 'crm.lead'], ['res_id', '=', id], ['body', 'like', marker]], ['id']);
  if (notes.length) return { lead_id: id, skip: true, reason: 'already_notified' };
  const creator = lead.create_uid?.[1] || 'Nhân viên';
  const customer = lead.partner_id?.[1] || 'Chưa có khách hàng';
  const amount = Number(lead.expected_revenue).toLocaleString('vi-VN');
  const currency = lead.company_currency?.[1] || '';
  const message = `Chúc mừng ${creator} đã chốt thành công cơ hội ${lead.name}, khách hàng ${customer}, doanh thu ${amount} ${currency}!`;
  return { lead_id: id, skip: false, text: message, telegram_text: escapeHtml(message) };
}

async function postNote(rpc, data) {
  const id = positiveId(data.lead_id, 'lead_id');
  const messageId = positiveId(data.telegram_message_id, 'Telegram message ID');
  const marker = `VUS Telegram Won #${id}`;
  const existing = await rpc.search('mail.message', [['model', '=', 'crm.lead'], ['res_id', '=', id], ['body', 'like', marker]], ['id']);
  if (existing.length) return { ok: true, lead_id: id, message_id: existing[0].id, duplicate: true };
  const body = `${marker}. Đã gửi lời chúc mừng Telegram (message ${messageId}): ${text(data.text, 4000, 'message')}`;
  const result = await rpc.call('crm.lead', 'message_post', [[id]], {
    body: escapeHtml(body), message_type: 'comment', subtype_xmlid: 'mail.mt_note',
  });
  return { ok: true, lead_id: id, message_id: positiveId(result), duplicate: false };
}

async function createOrder(rpc, data, pricelistId, confirmOrder) {
  const id = positiveId(data.id, 'WooCommerce order ID');
  const site = new URL(text(data.site_url, 250, 'site URL')).origin;
  const reference = `VUS-WOO-${createHash('sha256').update(site).digest('hex').slice(0, 12)}-${id}`;
  if (!['processing', 'completed', 'on-hold'].includes(data.status)) throw new Error('Order is not ready for export');
  if (!Array.isArray(data.line_items) || !data.line_items.length || data.line_items.length > 100) throw new Error('Invalid order lines');
  // Explicit demo scope: no implicit tax, shipping, fee or FX conversion.
  for (const field of ['total_tax', 'shipping_total', 'fee_total']) {
    if (!Number.isFinite(Number(data[field])) || Number(data[field]) !== 0) throw new Error(`This mapping requires ${field}=0; configure tax/shipping/fees before exporting this order`);
  }
  const fingerprint = createHash('sha256').update(JSON.stringify({ currency: data.currency, billing: data.billing, lines: data.line_items, total: data.total })).digest('hex');
  const orders = await rpc.search('sale.order', [['client_order_ref', '=', reference]], ['id', 'state', 'note']);
  if (orders.length > 1) throw new Error('Multiple matching sales orders; reconcile before retrying');
  if (orders.length) {
    if (!String(orders[0].note).includes(fingerprint)) throw new Error('Woo order was changed after export; reconcile the existing Odoo order');
    if (orders[0].state === 'cancel') throw new Error('The existing Odoo order was cancelled');
    if (confirmOrder && ['draft', 'sent'].includes(orders[0].state)) await rpc.call('sale.order', 'action_confirm', [[orders[0].id]]);
    return { ok: true, order_id: id, odoo_order_id: orders[0].id, duplicate: true };
  }
  const lists = await rpc.call('product.pricelist', 'read', [[positiveId(pricelistId, 'pricelist ID')]], { fields: ['currency_id'] });
  const currencyId = positiveId(lists[0]?.currency_id?.[0], 'pricelist currency');
  const currencies = await rpc.call('res.currency', 'read', [[currencyId]], { fields: ['name'] });
  if (currencies[0]?.name !== data.currency) throw new Error('WooCommerce and Odoo pricelist currencies must match');
  const billing = data.billing || {};
  const email = text(billing.email, 254, 'billing email');
  const partners = await rpc.search('res.partner', [['email', '=ilike', email], ['parent_id', '=', false]], ['id']);
  if (partners.length > 1) throw new Error('Multiple customers have this email; resolve before export');
  const lines = [];
  let total = 0;
  for (const line of data.line_items) {
    const sku = text(line.sku, 100, 'product SKU');
    const products = await rpc.search('product.product', [['default_code', '=', sku], ['sale_ok', '=', true]], ['id']);
    if (products.length !== 1) throw new Error('Each Woo SKU must match exactly one saleable Odoo product');
    const quantity = Number(line.quantity);
    const lineTotal = Number(line.total);
    if (!Number.isFinite(quantity) || quantity <= 0 || !Number.isFinite(lineTotal) || lineTotal < 0) throw new Error('Invalid quantity or line total');
    total += lineTotal;
    lines.push([0, 0, { product_id: products[0].id, name: text(line.name, 250, 'product name'), product_uom_qty: quantity, price_unit: lineTotal / quantity, tax_id: [[6, 0, []]] }]);
  }
  if (!Number.isFinite(Number(data.total)) || Math.abs(total - Number(data.total)) > 0.01) throw new Error('Order total does not match mapped line totals');
  const partnerId = partners[0]?.id || positiveId(await rpc.call('res.partner', 'create', [{
    name: text(`${billing.first_name || ''} ${billing.last_name || ''}`, 200, 'customer name'), email,
    phone: String(billing.phone || '').slice(0, 40), street: String(billing.address_1 || '').slice(0, 250),
    city: String(billing.city || '').slice(0, 100), customer_rank: 1,
  }]));
  const orderId = positiveId(await rpc.call('sale.order', 'create', [{
    partner_id: partnerId, pricelist_id: pricelistId, client_order_ref: reference,
    origin: reference, note: `VUS Woo fingerprint: ${fingerprint}`, order_line: lines,
  }]));
  if (confirmOrder) await rpc.call('sale.order', 'action_confirm', [[orderId]]);
  return { ok: true, order_id: id, odoo_order_id: orderId, duplicate: false };
}

class VusOdoo {
  constructor() {
    this.description = {
      displayName: 'VUS Odoo 17', name: 'vusOdoo', group: ['transform'], version: 1,
      description: 'Create leads/orders and post Won notes through Odoo 17 JSON-RPC',
      defaults: { name: 'VUS Odoo 17' }, inputs: ['main'], outputs: ['main'],
      credentials: [{ name: 'odooApi', required: true }],
      properties: [
        { displayName: 'Operation', name: 'operation', type: 'options', default: 'createLead', options: [
          { name: 'Create Lead', value: 'createLead' }, { name: 'Read Won Opportunity', value: 'wonContext' },
          { name: 'Post Telegram Note', value: 'postNote' }, { name: 'Create WooCommerce Order', value: 'createOrder' },
        ] },
        { displayName: 'Payload', name: 'payload', type: 'json', default: '={{ $json.body ?? $json }}', required: true },
        { displayName: 'Odoo Pricelist ID', name: 'pricelistId', type: 'number', default: 1, displayOptions: { show: { operation: ['createOrder'] } } },
        { displayName: 'Confirm Sales Order', name: 'confirmOrder', type: 'boolean', default: false, displayOptions: { show: { operation: ['createOrder'] } } },
      ],
    };
  }
  async execute() {
    const rpc = new Rpc(this, await this.getCredentials('odooApi'));
    await rpc.login();
    const output = [];
    for (let i = 0; i < this.getInputData().length; i++) {
      let data = this.getNodeParameter('payload', i);
      if (typeof data === 'string') data = JSON.parse(data);
      if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('Expected an object payload');
      const op = this.getNodeParameter('operation', i);
      let result;
      if (op === 'createLead') result = await createLead(rpc, data);
      else if (op === 'wonContext') result = await wonContext(rpc, data);
      else if (op === 'postNote') result = await postNote(rpc, data);
      else if (op === 'createOrder') result = await createOrder(rpc, data, this.getNodeParameter('pricelistId', i), this.getNodeParameter('confirmOrder', i));
      else throw new Error('Unsupported operation');
      output.push({ json: result, pairedItem: { item: i } });
    }
    return [output];
  }
}

module.exports = { VusOdoo };
