'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const { collect, SKIP } = require('../src/collect');
const { LimitExceeded } = require('../src/errors');

/** Build a throwaway project on disk. `tree` maps relative paths to file contents. */
function fixture(tree) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'codepulse-collect-'));
  for (const [rel, content] of Object.entries(tree)) {
    const abs = path.join(root, rel);
    fs.mkdirSync(path.dirname(abs), { recursive: true });
    fs.writeFileSync(abs, content);
  }
  test.after(() => fs.rmSync(root, { recursive: true, force: true }));
  return root;
}

const paths = (result) => result.files.map((f) => f.path).sort();
const reasonFor = (result, p) => (result.skipped.find((s) => s.path === p || s.path === `${p}/`) || {}).reason;

test('collects text source and nothing else', async () => {
  const root = fixture({
    'src/app.js': 'console.log(1);',
    'src/styles.css': 'body{}',
    'README.md': '# hi',
    'package.json': '{"name":"x"}',
    'logo.png': 'PNG',
    'notes.bin': 'x',
  });
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['README.md', 'package.json', 'src/app.js', 'src/styles.css']);
  assert.strictEqual(reasonFor(result, 'logo.png'), SKIP.BINARY);
});

test('never walks into node_modules, vendor, .git or build output', async () => {
  const root = fixture({
    'src/app.js': 'ok',
    'node_modules/left-pad/index.js': 'bad',
    'vendor/autoload.php': '<?php',
    '.git/config': '[core]',
    'dist/bundle.js': 'bad',
    'build/out.js': 'bad',
    '.next/server/page.js': 'bad',
  });
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['src/app.js']);
  for (const d of ['node_modules', 'vendor', '.git', 'dist', 'build', '.next']) {
    assert.strictEqual(reasonFor(result, d), SKIP.DENIED, `${d} should be denied by policy`);
  }
});

test('never uploads lockfiles', async () => {
  const root = fixture({
    'package.json': '{}',
    'package-lock.json': '{"lockfileVersion":3}',
    'composer.lock': '{}',
    'yarn.lock': '# yarn',
  });
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['package.json']);
});

test('never uploads anything that could be a credential', async () => {
  const root = fixture({
    'src/app.js': 'ok',
    '.env': 'SECRET=1',
    '.env.production': 'SECRET=1',
    '.env.example': 'SECRET=',
    'certs/server.pem': 'x',
    'certs/server.key': 'x',
    'id_rsa': 'x',
    '.npmrc': '//registry:_authToken=abc',
    'config/credentials.json': '{}',
  });
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['src/app.js']);
  for (const f of ['.env', '.env.production', '.env.example', 'certs/server.pem', 'certs/server.key', 'id_rsa', '.npmrc', 'config/credentials.json']) {
    assert.ok(reasonFor(result, f), `${f} must be skipped`);
  }
});

test('honours the project .gitignore, including nested ones and negations', async () => {
  const root = fixture({
    '.gitignore': 'generated/\n*.gen.js\n!keep.gen.js\n',
    'src/app.js': 'ok',
    'src/schema.gen.js': 'no',
    'keep.gen.js': 'yes',
    'generated/schema.js': 'no',
    'packages/web/.gitignore': 'local/\n',
    'packages/web/index.js': 'ok',
    'packages/web/local/dev.js': 'no',
    'packages/api/local/dev.js': 'ok',
  });
  const result = await collect(root);
  // .gitignore files are themselves plain text source and go up; the files they name do not.
  assert.deepStrictEqual(paths(result), [
    '.gitignore',
    'keep.gen.js',
    'packages/api/local/dev.js',
    'packages/web/.gitignore',
    'packages/web/index.js',
    'src/app.js',
  ]);
  assert.strictEqual(reasonFor(result, 'generated'), SKIP.GITIGNORED);
});

test('useGitignore:false ignores the .gitignore but keeps the policy rules', async () => {
  const root = fixture({ '.gitignore': 'src/\n', 'src/app.js': 'ok', 'node_modules/x/i.js': 'bad' });
  const result = await collect(root, { useGitignore: false });
  assert.ok(paths(result).includes('src/app.js'));
  assert.ok(!paths(result).includes('node_modules/x/i.js'));
});

test('extra exclude patterns from config are applied', async () => {
  const root = fixture({ 'src/app.js': 'ok', 'src/app.test.js': 'test', 'docs/guide.md': 'doc' });
  const result = await collect(root, { exclude: ['*.test.js', 'docs/'] });
  assert.deepStrictEqual(paths(result), ['src/app.js']);
  assert.strictEqual(reasonFor(result, 'src/app.test.js'), SKIP.EXCLUDED);
});

test('skips a file over the per-file size limit', async () => {
  const root = fixture({ 'src/small.js': 'a', 'src/huge.js': 'x'.repeat(300 * 1024) });
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['src/small.js']);
  assert.strictEqual(reasonFor(result, 'src/huge.js'), SKIP.TOO_BIG);
});

test('skips a text file whose bytes are actually binary', async () => {
  const root = fixture({ 'src/ok.js': 'fine' });
  fs.writeFileSync(path.join(root, 'src', 'fake.js'), Buffer.from([0x41, 0x00, 0x42]));
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['src/ok.js']);
  assert.strictEqual(reasonFor(result, 'src/fake.js'), SKIP.BINARY);
});

test('never follows a symlink, which could point outside the project', async () => {
  const root = fixture({ 'src/app.js': 'ok' });
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'codepulse-outside-'));
  fs.writeFileSync(path.join(outside, 'id_rsa'), 'PRIVATE');
  test.after(() => fs.rmSync(outside, { recursive: true, force: true }));
  try {
    fs.symlinkSync(path.join(outside, 'id_rsa'), path.join(root, 'src', 'linked.js'));
    fs.symlinkSync(outside, path.join(root, 'elsewhere'));
  } catch {
    return; // no symlink permission on this platform; the rule is still covered by the code
  }
  const result = await collect(root);
  assert.deepStrictEqual(paths(result), ['src/app.js']);
  assert.strictEqual(reasonFor(result, 'src/linked.js'), SKIP.SYMLINK);
});

test('redacts secrets found inside collected files and reports what it did', async () => {
  const root = fixture({ 'src/config.js': 'module.exports = { awsKey: "AKIAIOSFODNN7EXAMPLE" };' });
  const result = await collect(root);
  assert.ok(!result.files[0].content.includes('AKIAIOSFODNN7EXAMPLE'));
  assert.deepStrictEqual(result.redactions, [{ rule: 'aws-access-key-id', count: 1 }]);
});

test('a key stored in codepulse.json is redacted before that file is uploaded', async () => {
  // codepulse.json is ordinary JSON, so it is collected like any other config file. The key
  // inside it must never travel back to us in a file body.
  const key = `cp_ext_${'m'.repeat(43)}`;
  const root = fixture({ 'codepulse.json': JSON.stringify({ key, project: 'demo' }) });
  const result = await collect(root);
  assert.strictEqual(result.files.length, 1);
  assert.ok(!result.files[0].content.includes(key));
  assert.ok(result.files[0].content.includes('[REDACTED:codepulse-key]'));
  assert.ok(result.files[0].content.includes('demo'), 'the rest of the file is still readable');
});

test('refuses to upload more files than the server accepts', async () => {
  const tree = {};
  for (let i = 0; i < 25; i += 1) tree[`src/f${i}.js`] = 'x';
  const root = fixture(tree);
  await assert.rejects(() => collect(root, { maxFiles: 10 }), (err) => {
    assert.ok(err instanceof LimitExceeded);
    assert.match(err.message, /larger than one scan can carry/);
    assert.match(err.hint, /Largest directories/);
    return true;
  });
});

test('refuses to upload more bytes than the server accepts', async () => {
  const root = fixture({ 'src/a.js': 'x'.repeat(5000), 'src/b.js': 'y'.repeat(5000) });
  await assert.rejects(() => collect(root, { maxTotalBytes: 6000 }), LimitExceeded);
});

test('--truncate keeps what fits, in a stable order, and lists the rest', async () => {
  const tree = {};
  for (let i = 0; i < 10; i += 1) tree[`src/f${String(i).padStart(2, '0')}.js`] = 'x';
  const root = fixture(tree);
  const result = await collect(root, { maxFiles: 4, onLimit: 'truncate' });
  assert.strictEqual(result.files.length, 4);
  assert.deepStrictEqual(paths(result), ['src/f00.js', 'src/f01.js', 'src/f02.js', 'src/f03.js']);
  assert.strictEqual(result.stats.truncated, true);
  assert.strictEqual(result.skipped.filter((s) => s.reason === SKIP.OVER_LIMIT).length, 6);
});

test('stats report what is actually going to be sent', async () => {
  const root = fixture({ 'a.js': '12345', 'b.js': '123' });
  const result = await collect(root);
  assert.strictEqual(result.stats.fileCount, 2);
  assert.strictEqual(result.stats.totalBytes, 8);
  assert.strictEqual(result.stats.truncated, false);
});

test('every collected file carries a relative posix path and its content', async () => {
  const root = fixture({ 'deep/nested/dir/app.js': 'hello' });
  const result = await collect(root);
  assert.deepStrictEqual(result.files, [{ path: 'deep/nested/dir/app.js', content: 'hello' }]);
});

test('an empty project collects nothing rather than throwing', async () => {
  const root = fixture({ 'logo.png': 'x' });
  const result = await collect(root);
  assert.strictEqual(result.files.length, 0);
  assert.strictEqual(result.stats.fileCount, 0);
});
