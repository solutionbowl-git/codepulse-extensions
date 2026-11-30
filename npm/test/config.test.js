'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const { loadConfig, requireKey, DEFAULT_BASE_URL } = require('../src/config');
const { CodePulseError } = require('../src/errors');

const KEY = `cp_ext_${'a'.repeat(43)}`;
const OTHER = `cp_ext_${'b'.repeat(43)}`;

function fixture(tree) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'codepulse-config-'));
  for (const [rel, content] of Object.entries(tree)) {
    const abs = path.join(root, rel);
    fs.mkdirSync(path.dirname(abs), { recursive: true });
    fs.writeFileSync(abs, content);
  }
  test.after(() => fs.rmSync(root, { recursive: true, force: true }));
  return root;
}

test('the key comes from the environment', () => {
  const root = fixture({ 'package.json': '{"name":"demo"}' });
  const cfg = loadConfig({ cwd: root, env: { CODEPULSE_KEY: KEY }, flags: {} });
  assert.strictEqual(cfg.key, KEY);
  assert.strictEqual(cfg.keyFromFile, false);
});

test('the key can come from codepulse.json', () => {
  const root = fixture({ 'codepulse.json': JSON.stringify({ key: KEY }) });
  const cfg = loadConfig({ cwd: root, env: {}, flags: {} });
  assert.strictEqual(cfg.key, KEY);
  assert.strictEqual(cfg.keyFromFile, true);
});

test('the environment wins over codepulse.json', () => {
  const root = fixture({ 'codepulse.json': JSON.stringify({ key: OTHER }) });
  const cfg = loadConfig({ cwd: root, env: { CODEPULSE_KEY: KEY }, flags: {} });
  assert.strictEqual(cfg.key, KEY);
});

test('a key in codepulse.json is flagged as exposed unless the file is gitignored', () => {
  const exposed = loadConfig({ cwd: fixture({ 'codepulse.json': JSON.stringify({ key: KEY }) }), env: {}, flags: {} });
  assert.strictEqual(exposed.keyIsExposed, true);

  const safe = loadConfig({
    cwd: fixture({ 'codepulse.json': JSON.stringify({ key: KEY }), '.gitignore': 'node_modules\ncodepulse.json\n' }),
    env: {},
    flags: {},
  });
  assert.strictEqual(safe.keyIsExposed, false);
});

test('the base URL defaults to the live host and is overridable', () => {
  const root = fixture({});
  assert.strictEqual(loadConfig({ cwd: root, env: {}, flags: {} }).baseUrl, DEFAULT_BASE_URL);
  assert.strictEqual(loadConfig({ cwd: root, env: { CODEPULSE_URL: 'http://localhost:4000/' }, flags: {} }).baseUrl, 'http://localhost:4000');
  assert.strictEqual(loadConfig({ cwd: root, env: {}, flags: { url: 'https://staging.test' } }).baseUrl, 'https://staging.test');
});

test('the project name falls back from config to package.json to the directory name', () => {
  assert.strictEqual(loadConfig({ cwd: fixture({ 'codepulse.json': '{"project":"from-config"}', 'package.json': '{"name":"from-pkg"}' }), env: {}, flags: {} }).project, 'from-config');
  assert.strictEqual(loadConfig({ cwd: fixture({ 'package.json': '{"name":"from-pkg"}' }), env: {}, flags: {} }).project, 'from-pkg');
  const bare = fixture({ 'index.js': '' });
  assert.strictEqual(loadConfig({ cwd: bare, env: {}, flags: {} }).project, path.basename(bare));
});

test('exclude patterns from the file and the flags are combined', () => {
  const root = fixture({ 'codepulse.json': '{"exclude":["docs/"]}' });
  const cfg = loadConfig({ cwd: root, env: {}, flags: { exclude: ['*.spec.js'] } });
  assert.deepStrictEqual(cfg.exclude, ['docs/', '*.spec.js']);
});

test('a broken codepulse.json says so instead of throwing a JSON error', () => {
  const root = fixture({ 'codepulse.json': '{ not json' });
  assert.throws(() => loadConfig({ cwd: root, env: {}, flags: {} }), (err) => {
    assert.ok(err instanceof CodePulseError);
    assert.match(err.message, /not valid JSON/);
    return true;
  });
});

test('a missing key explains where to put one', () => {
  assert.throws(() => requireKey({ key: '' }), (err) => {
    assert.strictEqual(err.code, 'no_key');
    assert.match(err.hint, /CODEPULSE_KEY/);
    assert.match(err.hint, /shown once/);
    return true;
  });
});

test('a mistyped key is caught before any request is made', () => {
  for (const bad of ['not-a-key', 'cp_ext_tooshort', `cp_ext_${'a'.repeat(44)}`, `cp_ext_${'a'.repeat(42)}`]) {
    assert.throws(() => requireKey({ key: bad }), (err) => {
      assert.strictEqual(err.code, 'bad_key_shape');
      return true;
    }, `should have rejected ${bad}`);
  }
  assert.strictEqual(requireKey({ key: KEY }), KEY);
});

test('a well-formed key with url-safe characters is accepted', () => {
  const key = `cp_ext_${'aA0-_'.repeat(8)}abc`;
  assert.strictEqual(key.length, 'cp_ext_'.length + 43);
  assert.strictEqual(requireKey({ key }), key);
});
