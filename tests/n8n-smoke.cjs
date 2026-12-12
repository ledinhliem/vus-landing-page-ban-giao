'use strict';
// Run inside the n8n image with --network none. The only HTTP endpoint is a
// fake Odoo service on container loopback; no real credentials or Telegram calls.
const { createServer } = require('node:http');
const { spawn } = require('node:child_process');
const { writeFileSync, mkdtempSync } = require('node:fs');
const { tmpdir } = require('node:os');
const assert = require('node:assert/strict');
const { join } = require('node:path');
let created;
let creates = 0;
let mainProcess;
const server = createServer(async (request, response) => {
  let body = '';
  for await (const chunk of request) body += chunk;
  const rpc = JSON.parse(body);
  let result;
  if (rpc.params.service === 'common') result = 8;
  else {
    const [, , , model, method, args] = rpc.params.args;
    assert.equal(model, 'crm.lead');
    if (method === 'search_read') result = created ? [created] : [];
    else if (method === 'create') {
      creates++;
      created = { ...args[0], id: 51 };
      result = 51;
    } else throw new Error(`Unexpected method: ${method}`);
  }
  response.writeHead(200, { 'Content-Type': 'application/json' });
  response.end(JSON.stringify({ jsonrpc: '2.0', id: rpc.id, result }));
});
function cli(args) {
  return new Promise((resolve, reject) => {
    const child = spawn('n8n', args, { env: { ...process.env, N8N_LOG_LEVEL: args[0] === 'execute' ? 'info' : 'error', N8N_DIAGNOSTICS_ENABLED: 'false' } });
    let output = '';
    child.stdout.on('data', chunk => { output += chunk; });
    child.stderr.on('data', chunk => { output += chunk; });
    child.on('error', reject);
    child.on('close', code => code === 0 ? resolve(output) : reject(new Error(`n8n ${args[0]} failed (${code}): ${output.slice(-4000)}`)));
  });
}
(async () => {
  await new Promise(resolve => server.listen(18069, '127.0.0.1', resolve));
  // n8n 3 seeds its deployment encryption keys during normal server startup.
  // Boot it once, as Compose does, before importing test credentials via CLI.
  mainProcess = spawn('n8n', ['start'], { env: { ...process.env, N8N_LOG_LEVEL: 'error', N8N_DIAGNOSTICS_ENABLED: 'false' } });
  let startupLog = '';
  mainProcess.stdout.on('data', chunk => { startupLog += chunk; });
  mainProcess.stderr.on('data', chunk => { startupLog += chunk; });
  let ready = false;
  for (let i = 0; i < 90; i++) {
    if (mainProcess.exitCode !== null) throw new Error(`n8n startup failed: ${startupLog.slice(-3000)}`);
    try {
      const response = await fetch('http://127.0.0.1:5678/healthz/readiness', { signal: AbortSignal.timeout(1000) });
      if (response.ok) { ready = true; break; }
    } catch {}
    await new Promise(resolve => setTimeout(resolve, 1000));
  }
  if (!ready) throw new Error(`n8n readiness timeout: ${startupLog.slice(-3000)}`);
  await new Promise(resolve => { mainProcess.once('close', resolve); mainProcess.kill('SIGTERM'); });
  mainProcess = null;
  const directory = mkdtempSync(join(tmpdir(), 'vus-smoke-'));
  const credentialId = 'VusSmokeCredential';
  writeFileSync(join(directory, 'credentials.json'), JSON.stringify([{ id: credentialId, name: 'VUS Smoke', type: 'odooApi', data: { url: 'http://127.0.0.1:18069', db: 'mock', username: 'mock', password: 'dummy-test-only' } }]));
  const workflow = require('../deploy/n8n/workflows/wordpress-lead.json');
  workflow.id = 'VusSmokeWorkflow';
  workflow.name = 'VUS smoke only';
  const operation = workflow.nodes.find(n => n.name === 'Create Lead');
  operation.credentials.odooApi = { id: credentialId, name: 'VUS Smoke' };
  operation.parameters.payload = JSON.stringify({ request_id: '7e4d6a88-e8be-4aca-9aa8-fd8db718f993', fingerprint: 'a'.repeat(64), source: 'wordpress_vus_ielts_landing', consent: { granted: true }, values: { name: 'Smoke', contact_name: 'Demo', phone: '0900000000', email_from: false, description: '<p>Smoke</p>' } });
  workflow.nodes = [{ id: 'start', name: 'Start', type: 'n8n-nodes-base.manualTrigger', typeVersion: 1, position: [0, 0], parameters: {} }, operation];
  workflow.connections = { Start: { main: [[{ node: 'Create Lead', type: 'main', index: 0 }]] } };
  writeFileSync(join(directory, 'workflow.json'), JSON.stringify(workflow));
  await cli(['import:credentials', `--input=${join(directory, 'credentials.json')}`]);
  await cli(['import:workflow', `--input=${join(directory, 'workflow.json')}`]);
  for (let i = 0; i < 2; i++) {
    const output = await cli(['execute', '--id=VusSmokeWorkflow', '--rawOutput']);
    assert.match(output, /"lead_id"\s*:\s*51/, output.slice(-4000));
  }
  assert.equal(creates, 1, 'Replay must reuse the existing lead');
  console.log('n8n runtime smoke passed: custom node loaded, encrypted credential resolved, HTTP JSON-RPC succeeded, replay reused the lead.');
})().catch(error => { console.error(error.message); process.exitCode = 1; }).finally(() => { mainProcess?.kill('SIGTERM'); server.close(); });
