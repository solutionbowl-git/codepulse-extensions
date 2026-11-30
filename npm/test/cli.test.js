'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const { run } = require('../src/cli');

const KEY = `cp_ext_${'k'.repeat(43)}`;

function project() {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'codepulse-cli-'));
  fs.mkdirSync(path.join(root, 'src'));
  fs.writeFileSync(path.join(root, 'package.json'), '{"name":"demo"}');
  fs.writeFileSync(path.join(root, 'src', 'app.js'), 'console.log(1);');
  fs.writeFileSync(path.join(root, '.env'), 'DB_PASSWORD=realsecretvalue');
  test.after(() => fs.rmSync(root, { recursive: true, force: true }));
  return root;
}

function harness(responses, env = { CODEPULSE_KEY: KEY }) {
  const out = [];
  const err = [];
  const queue = [...responses];
  const sent = [];
  const fetchImpl = async (url, init) => {
    sent.push({ url, body: init.body ? JSON.parse(init.body) : null });
    const next = queue.length > 1 ? queue.shift() : queue[0];
    return { ok: next.status < 300, status: next.status, text: async () => JSON.stringify(next.body) };
  };
  const before = process.env.CODEPULSE_KEY;
  process.env.CODEPULSE_KEY = env.CODEPULSE_KEY;
  test.after(() => {
    if (before === undefined) delete process.env.CODEPULSE_KEY;
    else process.env.CODEPULSE_KEY = before;
  });
  return {
    io: { out: (s) => out.push(s), err: (s) => err.push(s), fetch: fetchImpl },
    out, err, sent,
    stdout: () => out.join('\n'),
    stderr: () => err.join('\n'),
  };
}

const OK_ACTIVATE = { status: 200, body: { status: true, data: { project: 'demo', platform: 'node', products: ['estimate'], capabilities: ['scan'], can_scan: true } } };

test('a lapsed subscription prints the server message and exits 3, with no stack trace', async () => {
  const h = harness([{ status: 402, body: { status: false, code: 'no_active_subscription', message: 'No active Code Pulse subscription for this account — the extension is disabled until a plan is active.' } }]);
  const code = await run(['scan', '--path', project()], h.io);
  assert.strictEqual(code, 3);
  assert.match(h.stderr(), /No active Code Pulse subscription/);
  assert.ok(!h.stderr().includes('at Object'), 'must not print a stack trace');
  assert.ok(!h.stderr().includes('Error:'), 'must not look like a crash');
});

test('a revoked key prints the server message verbatim', async () => {
  const h = harness([{ status: 401, body: { status: false, code: 'revoked', message: 'This key has been revoked. Create a new one in your portal.' } }]);
  assert.strictEqual(await run(['activate'], h.io), 3);
  assert.match(h.stderr(), /This key has been revoked\. Create a new one in your portal\./);
});

test('a missing key explains where to put one and exits 1', async () => {
  const h = harness([OK_ACTIVATE], { CODEPULSE_KEY: '' });
  delete process.env.CODEPULSE_KEY;
  const code = await run(['scan', '--path', project()], h.io);
  assert.strictEqual(code, 1);
  assert.match(h.stderr(), /No Code Pulse key found/);
  assert.match(h.stderr(), /CODEPULSE_KEY/);
});

test('a full scan activates, uploads and prints findings', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 77, status: 'received', files: 2 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 2, findings: [{ kind: 'security', severity: 'high', file_path: 'src/app.js', line_start: 1, title: 'Logs to console', detail: 'd', suggestion: 'Use a logger' }] } } },
  ]);
  const code = await run(['scan', '--path', project(), '--no-color'], h.io);
  assert.strictEqual(code, 0);
  assert.match(h.stdout(), /Logs to console/);
  assert.match(h.stdout(), /src\/app\.js:1/);
  assert.match(h.stdout(), /-> Use a logger/);

  // activate came first, then the upload
  assert.match(h.sent[0].url, /\/papi\/ext\/activate$/);
  assert.match(h.sent[1].url, /\/papi\/ext\/scan$/);
});

test('the .env file is never part of the upload', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 1, status: 'received', files: 2 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 2, findings: [] } } },
  ]);
  await run(['scan', '--path', project(), '--no-color'], h.io);
  const uploaded = h.sent[1].body.files.map((f) => f.path);
  assert.ok(!uploaded.includes('.env'));
  assert.ok(uploaded.includes('src/app.js'));
  assert.ok(!JSON.stringify(h.sent[1].body).includes('realsecretvalue'));
});

test('--fail-on turns findings into a non-zero exit for CI', async () => {
  const responses = [
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 3, status: 'received', files: 1 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 1, findings: [{ severity: 'critical', file_path: 'a.js', title: 'SQLi' }] } } },
  ];
  assert.strictEqual(await run(['scan', '--path', project(), '--fail-on', 'high'], harness(responses).io), 1);
  assert.strictEqual(await run(['scan', '--path', project()], harness(responses).io), 0);
});

test('--no-wait uploads and leaves without polling', async () => {
  const h = harness([OK_ACTIVATE, { status: 202, body: { status: true, data: { scan_id: 12, status: 'received', files: 1 } } }]);
  assert.strictEqual(await run(['scan', '--path', project(), '--no-wait'], h.io), 0);
  assert.match(h.stdout(), /codepulse status 12/);
  assert.strictEqual(h.sent.length, 2, 'should not have polled');
});

test('preview sends nothing at all and needs no key', async () => {
  const h = harness([OK_ACTIVATE], { CODEPULSE_KEY: '' });
  delete process.env.CODEPULSE_KEY;
  const code = await run(['preview', '--path', project()], h.io);
  assert.strictEqual(code, 0);
  assert.strictEqual(h.sent.length, 0, 'preview must make no request');
  assert.match(h.stdout(), /Nothing was sent/);
  assert.ok(!h.stdout().includes('.env'));
});

test('--json puts only JSON on stdout, progress on stderr', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 5, status: 'received', files: 1 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 1, findings: [] } } },
  ]);
  await run(['scan', '--path', project(), '--json'], h.io);
  assert.doesNotThrow(() => JSON.parse(h.stdout()));
  assert.strictEqual(h.stderr(), '', 'progress is suppressed in json mode');
});

test('an unknown option is a usage error, not a crash', async () => {
  const h = harness([OK_ACTIVATE]);
  assert.strictEqual(await run(['scan', '--nope'], h.io), 1);
  assert.match(h.stderr(), /Unknown option --nope/);
});

test('an unknown command prints the usage', async () => {
  const h = harness([OK_ACTIVATE]);
  assert.strictEqual(await run(['frobnicate'], h.io), 2);
  assert.match(h.stderr(), /Unknown command "frobnicate"/);
});

test('no arguments prints the usage and succeeds', async () => {
  const h = harness([OK_ACTIVATE]);
  assert.strictEqual(await run([], h.io), 0);
  assert.match(h.stdout(), /Usage/);
});

test('nothing printed anywhere ever contains the key', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 1, status: 'received', files: 1 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 1, findings: [] } } },
  ]);
  await run(['scan', '--path', project()], h.io);
  assert.ok(!h.stdout().includes(KEY));
  assert.ok(!h.stderr().includes(KEY));
});
