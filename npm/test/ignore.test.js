'use strict';

const test = require('node:test');
const assert = require('node:assert');
const { compileGitignore, isDeniedPath, isDeniedDir, looksLikeTextSource, looksBinary } = require('../src/ignore');

test('gitignore: a bare name matches at any depth', () => {
  const ig = compileGitignore('secrets.txt');
  assert.ok(ig('secrets.txt'));
  assert.ok(ig('deep/nested/secrets.txt'));
  assert.ok(!ig('other.txt'));
});

test('gitignore: a leading slash anchors to the root', () => {
  const ig = compileGitignore('/build');
  assert.ok(ig('build', true));
  assert.ok(!ig('src/build', true));
});

test('gitignore: a trailing slash matches directories only', () => {
  const ig = compileGitignore('cache/');
  assert.ok(ig('cache', true));
  assert.ok(!ig('cache', false));
});

test('gitignore: ignoring a directory ignores everything under it', () => {
  const ig = compileGitignore('coverage');
  assert.ok(ig('coverage/lcov-report/index.html'));
});

test('gitignore: wildcards and ** behave', () => {
  assert.ok(compileGitignore('*.log')('src/app.log'));
  assert.ok(!compileGitignore('*.log')('src/app.logger.js'));
  assert.ok(compileGitignore('src/**/*.spec.js')('src/a/b/x.spec.js'));
  assert.ok(compileGitignore('src/*.js')('src/a.js'));
  assert.ok(!compileGitignore('src/*.js')('src/sub/a.js'));
  assert.ok(compileGitignore('file?.txt')('file1.txt'));
});

test('gitignore: a later negation re-includes a file', () => {
  const ig = compileGitignore('*.env\n!keep.env');
  assert.ok(ig('a.env'));
  assert.ok(!ig('keep.env'));
});

test('gitignore: comments and blank lines are skipped', () => {
  const ig = compileGitignore('# a comment\n\n  \nnode_modules');
  assert.ok(ig('node_modules', true));
  assert.ok(!ig('# a comment'));
});

test('gitignore: a nested ignore file only applies below its own directory', () => {
  const ig = compileGitignore('out', 'packages/web');
  assert.ok(ig('packages/web/out', true));
  assert.ok(!ig('packages/api/out', true));
});

test('policy denies dependency and build directories at any depth', () => {
  for (const p of ['node_modules/left-pad/index.js', 'a/b/vendor/x.php', '.git/config', 'dist/app.js', 'build/x.js', '.next/server/page.js']) {
    assert.ok(isDeniedPath(p), `should deny ${p}`);
  }
  assert.ok(!isDeniedPath('src/app.js'));
});

test('policy denies lockfiles', () => {
  for (const f of ['package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'composer.lock', 'Gemfile.lock', 'Cargo.lock']) {
    assert.ok(isDeniedPath(f), `should deny ${f}`);
  }
});

test('policy denies anything that could hold a credential', () => {
  const denied = [
    '.env', '.env.local', '.env.production', '.env.example',
    'certs/server.pem', 'app.key', 'id_rsa', 'id_rsa.pub', 'id_ed25519',
    'keystore.jks', 'cert.p12', '.npmrc', '.netrc',
    'config/credentials.json', 'service-account-prod.json', 'secrets.yml',
  ];
  for (const f of denied) assert.ok(isDeniedPath(f), `should deny ${f}`);
});

test('policy does not deny ordinary source that merely mentions a denied word', () => {
  for (const f of ['src/environment.ts', 'src/keyboard.js', 'app/Models/Secretary.php']) {
    assert.ok(!isDeniedPath(f), `should not deny ${f}`);
  }
});

test('isDeniedDir covers the usual suspects', () => {
  assert.ok(isDeniedDir('node_modules'));
  assert.ok(isDeniedDir('.git'));
  assert.ok(!isDeniedDir('src'));
  // bin/obj/env are intentionally allowed: they hold real source in Node and PHP projects
  assert.ok(!isDeniedDir('bin'));
});

test('only text source extensions are uploadable', () => {
  for (const f of ['a.js', 'b.tsx', 'c.php', 'd.py', 'e.yml', 'Dockerfile', 'Makefile', 'README.md', 'schema.sql']) {
    assert.ok(looksLikeTextSource(f), `${f} should be text source`);
  }
  for (const f of ['logo.png', 'font.woff2', 'photo.jpg', 'archive.zip', 'app.wasm', 'video.mp4', 'noextension']) {
    assert.ok(!looksLikeTextSource(f), `${f} should not be text source`);
  }
});

test('a NUL byte means binary whatever the extension says', () => {
  assert.ok(looksBinary(Buffer.from([0x50, 0x4b, 0x00, 0x01])));
  assert.ok(!looksBinary(Buffer.from('const a = 1;', 'utf8')));
});
