import { mkdirSync, writeFileSync } from 'node:fs';
const root = new URL('../deploy/n8n/workflows/', import.meta.url);
mkdirSync(root, { recursive: true });
const node = (name, type, parameters, x, extra = {}) => ({ id: name.toLowerCase().replaceAll(' ', '-'), name, type, typeVersion: 1, position: [x, 300], parameters, ...extra });
const webhook = (name, path, auth, responseMode = 'responseNode') => node(name, 'n8n-nodes-base.webhook', {
  httpMethod: 'POST', path, authentication: auth ? 'headerAuth' : 'none', responseMode, options: {},
}, 0, { typeVersion: 2, webhookId: path, ...(auth ? { credentials: { httpHeaderAuth: { id: '', name: auth } } } : {}) });
const odoo = (name, operation, x, payload = '={{ $json.body ?? $json }}', extra = {}) => node(name, 'CUSTOM.vusOdoo', {
  operation, payload, ...extra,
}, x, { credentials: { odooApi: { id: '', name: 'Odoo 17 Integration' } } });
const respond = x => node('Respond', 'n8n-nodes-base.respondToWebhook', { respondWith: 'json', responseBody: '={{ $json }}', options: { responseCode: 200 } }, x, { typeVersion: 1.4 });
const settings = { executionOrder: 'v1', timezone: 'Asia/Ho_Chi_Minh', saveDataSuccessExecution: 'none', saveDataErrorExecution: 'none', saveManualExecutions: false };
function save(filename, name, nodes, connections) {
  writeFileSync(new URL(filename, root), JSON.stringify({ name, nodes, connections, active: false, settings, pinData: {}, tags: [] }, null, 2) + '\n');
}
const connection = target => ({ main: [[{ node: target, type: 'main', index: 0 }]] });
save('wordpress-lead.json', 'VUS - WordPress to Odoo 17 Lead', [
  webhook('WordPress Lead', 'vus-lead', 'VUS WordPress Webhook'), odoo('Create Lead', 'createLead', 260), respond(520),
], { 'WordPress Lead': connection('Create Lead'), 'Create Lead': connection('Respond') });

save('woocommerce-order.json', 'VUS - WooCommerce to Odoo 17 Sales Order', [
  webhook('Woo Order', 'vus-woo-order', 'VUS Woo Webhook'),
  odoo('Create Sales Order', 'createOrder', 260, '={{ $json.body }}', { pricelistId: 1, confirmOrder: true }), respond(520),
], { 'Woo Order': connection('Create Sales Order'), 'Create Sales Order': connection('Respond') });

const won = odoo('Read Won Opportunity', 'wonContext', 440, "={{ $('Odoo Won').item.json.body }}");
// Read-only retry allows Odoo's transaction time to commit after its webhook returns.
Object.assign(won, { retryOnFail: true, maxTries: 5, waitBetweenTries: 3000 });
save('odoo-won-telegram.json', 'VUS - Odoo 17 Won to Telegram and Chatter', [
  webhook('Odoo Won', 'odoo-won-REPLACE_WITH_RANDOM_TOKEN', null, 'onReceived'),
  node('Wait For Commit', 'n8n-nodes-base.wait', { resume: 'timeInterval', amount: 3, unit: 'seconds' }, 220, { typeVersion: 1.1, webhookId: 'vus-won-wait' }),
  won,
  node('Needs Notification', 'n8n-nodes-base.if', { conditions: { options: { caseSensitive: true, leftValue: '', typeValidation: 'strict', version: 2 }, conditions: [{ id: 'not-sent', leftValue: '={{ $json.skip }}', rightValue: false, operator: { type: 'boolean', operation: 'false', singleValue: true } }], combinator: 'and' }, options: {} }, 660, { typeVersion: 2.2 }),
  node('Send Telegram', 'n8n-nodes-base.telegram', { resource: 'message', operation: 'sendMessage', chatId: 'REPLACE_TELEGRAM_CHAT_ID', text: '={{ $json.telegram_text }}', additionalFields: { appendAttribution: false, parse_mode: 'HTML' } }, 880, { typeVersion: 1.2, credentials: { telegramApi: { id: '', name: 'VUS Telegram Bot' } } }),
  odoo('Record Chatter Note', 'postNote', 1100, "={{ { lead_id: $('Read Won Opportunity').item.json.lead_id, text: $('Read Won Opportunity').item.json.text, telegram_message_id: $json.result?.message_id ?? $json.message_id } }}"),
], {
  'Odoo Won': connection('Wait For Commit'), 'Wait For Commit': connection('Read Won Opportunity'),
  'Read Won Opportunity': connection('Needs Notification'), 'Needs Notification': { main: [[{ node: 'Send Telegram', type: 'main', index: 0 }], []] },
  'Send Telegram': connection('Record Chatter Note'),
});
console.log('Generated 3 inactive workflows. Select credentials, replace placeholders and publish in n8n.');
