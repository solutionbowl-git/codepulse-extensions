'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const { detect, THEME_EXCLUDES, APP_EXCLUDES } = require('../src/project');
const { collect } = require('../src/core');
const { run } = require('../src/cli');

function fixture(tree) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'codepulse-shopify-'));
  for (const [rel, content] of Object.entries(tree)) {
    const abs = path.join(root, rel);
    fs.mkdirSync(path.dirname(abs), { recursive: true });
    fs.writeFileSync(abs, content);
  }
  test.after(() => fs.rmSync(root, { recursive: true, force: true }));
  return root;
}

const THEME = {
  'layout/theme.liquid': '<html>{{ content_for_header }}</html>',
  'templates/index.json': '{"sections":{}}',
  'sections/header.liquid': '{% schema %}{}{% endschema %}',
  'snippets/price.liquid': '{{ price | money }}',
  'assets/theme.js': 'console.log(1);',
  'assets/theme.min.js': 'console.log(1)',
  'assets/logo.png': 'PNG',
  'config/settings_schema.json': '[{"name":"theme_info","theme_name":"Aurora"}]',
  'config/settings_data.json': '{"current":{"ga_key":"UA-123456-1"}}',
  'locales/en.default.json': '{"general":{}}',
  '.shopify/metadata.json': '{"secret":"x"}',
};

test('detects a pulled theme and names it from its settings schema', () => {
  const project = detect(fixture(THEME));
  assert.strictEqual(project.type, 'theme');
  assert.strictEqual(project.name, 'Aurora');
  assert.deepStrictEqual(project.excludes, THEME_EXCLUDES);
});

test('detects an app from shopify.app.toml and names it from the file', () => {
  const root = fixture({
    'shopify.app.toml': 'client_id = "abc"\nname = "Order Helper"\n',
    'app/routes/index.jsx': 'export default function () {}',
  });
  const project = detect(root);
  assert.strictEqual(project.type, 'app');
  assert.strictEqual(project.name, 'Order Helper');
  assert.deepStrictEqual(project.excludes, APP_EXCLUDES);
});

test('an unrecognised directory is still scannable, and says so', () => {
  const root = fixture({ 'index.js': 'x' });
  const project = detect(root);
  assert.strictEqual(project.type, 'unknown');
  assert.deepStrictEqual(project.excludes, []);
  assert.strictEqual(project.name, path.basename(root));
});

test('a theme with no settings schema still detects via layout/theme.liquid', () => {
  const root = fixture({ 'layout/theme.liquid': '<html></html>' });
  const project = detect(root);
  assert.strictEqual(project.type, 'theme');
  assert.strictEqual(project.name, path.basename(root));
});

test('collecting a theme uploads liquid source and skips the rest', async () => {
  const root = fixture(THEME);
  const project = detect(root);
  const result = await collect(root, { exclude: project.excludes });
  const paths = result.files.map((f) => f.path).sort();

  assert.deepStrictEqual(paths, [
    'assets/theme.js',
    'config/settings_schema.json',
    'layout/theme.liquid',
    'locales/en.default.json',
    'sections/header.liquid',
    'snippets/price.liquid',
    'templates/index.json',
  ]);
});

test('the merchant settings_data.json is never uploaded', async () => {
  const root = fixture(THEME);
  const result = await collect(root, { exclude: detect(root).excludes });
  const paths = result.files.map((f) => f.path);
  assert.ok(!paths.includes('config/settings_data.json'));
  assert.ok(!JSON.stringify(result.files).includes('UA-123456-1'));
});

test('minified theme bundles and the .shopify directory are skipped', async () => {
  const root = fixture(THEME);
  const result = await collect(root, { exclude: detect(root).excludes });
  const paths = result.files.map((f) => f.path);
  assert.ok(!paths.includes('assets/theme.min.js'));
  assert.ok(!paths.some((p) => p.startsWith('.shopify/')));
  assert.ok(!paths.includes('assets/logo.png'));
});

test('an app keeps its source but drops the machine-local CLI config', async () => {
  const root = fixture({
    'shopify.app.toml': 'name = "Order Helper"\n',
    'shopify.app.dev-store.toml': 'client_id = "local"\n',
    'app/routes/index.jsx': 'export default function () {}',
    'extensions/checkout/src/index.js': 'x',
    'extensions/checkout/dist/bundle.js': 'built',
  });
  const result = await collect(root, { exclude: detect(root).excludes });
  const paths = result.files.map((f) => f.path).sort();
  assert.deepStrictEqual(paths, ['app/routes/index.jsx', 'extensions/checkout/src/index.js', 'shopify.app.toml']);
});

// ------------------------------------------------------------------ CLI

const KEY = `cp_ext_${'k'.repeat(43)}`;

function harness(responses) {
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
  process.env.CODEPULSE_KEY = KEY;
  test.after(() => {
    if (before === undefined) delete process.env.CODEPULSE_KEY;
    else process.env.CODEPULSE_KEY = before;
  });
  return { io: { out: (s) => out.push(s), err: (s) => err.push(s), fetch: fetchImpl }, sent, stdout: () => out.join('\n'), stderr: () => err.join('\n') };
}

const OK_ACTIVATE = { status: 200, body: { status: true, data: { project: 'Aurora', platform: 'shopify', products: ['estimate'], capabilities: ['scan'], can_scan: true } } };

test('a scan reports the theme name as the project and uploads its source', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 9, status: 'received', files: 7 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 7, findings: [] } } },
  ]);
  const code = await run(['scan', '--path', fixture(THEME), '--no-color'], h.io);
  assert.strictEqual(code, 0);
  assert.strictEqual(h.sent[0].body.project_name, 'Aurora');
  const uploaded = h.sent[1].body.files.map((f) => f.path);
  assert.ok(uploaded.includes('layout/theme.liquid'));
  assert.ok(!uploaded.includes('config/settings_data.json'));
});

test('a lapsed subscription prints the server message and exits 3', async () => {
  const h = harness([{ status: 402, body: { status: false, code: 'no_active_subscription', message: 'No active Code Pulse subscription for this account — the extension is disabled until a plan is active.' } }]);
  const code = await run(['scan', '--path', fixture(THEME)], h.io);
  assert.strictEqual(code, 3);
  assert.match(h.stderr(), /No active Code Pulse subscription/);
  assert.ok(!h.stderr().includes('at Object'), 'must not print a stack trace');
});

test('preview sends nothing and still applies the Shopify exclusions', async () => {
  const h = harness([OK_ACTIVATE]);
  const code = await run(['preview', '--path', fixture(THEME)], h.io);
  assert.strictEqual(code, 0);
  assert.strictEqual(h.sent.length, 0);
  assert.match(h.stdout(), /layout\/theme\.liquid/);
  assert.ok(!h.stdout().includes('settings_data.json'));
});

test('nothing printed anywhere contains the key', async () => {
  const h = harness([
    OK_ACTIVATE,
    { status: 202, body: { status: true, data: { scan_id: 1, status: 'received', files: 1 } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 1, findings: [] } } },
  ]);
  await run(['scan', '--path', fixture(THEME)], h.io);
  assert.ok(!h.stdout().includes(KEY));
  assert.ok(!h.stderr().includes(KEY));
});
