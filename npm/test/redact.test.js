'use strict';

const test = require('node:test');
const assert = require('node:assert');
const { redact, scrubForOutput } = require('../src/redact');

test('redacts an AWS access key id but keeps the surrounding line', () => {
  const { content, redactions } = redact('const id = "AKIAIOSFODNN7EXAMPLE";');
  assert.ok(!content.includes('AKIAIOSFODNN7EXAMPLE'));
  assert.ok(content.includes('const id ='));
  assert.deepStrictEqual(redactions, [{ rule: 'aws-access-key-id', count: 1 }]);
});

test('redacts a whole private key block', () => {
  const pem = [
    '-----BEGIN RSA PRIVATE KEY-----',
    'MIIEowIBAAKCAQEAxyz1234567890abcdef',
    'anotherlineofbase64payloadhere==',
    '-----END RSA PRIVATE KEY-----',
  ].join('\n');
  const { content } = redact(`before\n${pem}\nafter`);
  assert.ok(!content.includes('MIIEowIBAAKCAQEA'));
  assert.ok(!content.includes('BEGIN RSA PRIVATE KEY'));
  assert.ok(content.includes('before'));
  assert.ok(content.includes('after'));
});

test('redacts our own extension key wherever it appears', () => {
  const key = `cp_ext_${'a'.repeat(43)}`;
  const { content, redactions } = redact(`CODEPULSE_KEY=${key}`);
  assert.ok(!content.includes(key));
  assert.strictEqual(redactions[0].rule, 'codepulse-key');
});

test('redacts assigned secrets of several shapes', () => {
  const samples = [
    'password = "hunter2hunter2"',
    "api_key: 'sk_abc123456789'",
    "'client_secret' => 'zzzzzyyyyyxxxxx1'",
    'DB_PASSWORD="s3cr3t-value-here"',
  ];
  for (const s of samples) {
    const { content } = redact(s);
    assert.ok(content.includes('[REDACTED:'), `expected redaction in: ${s} -> ${content}`);
  }
});

test('leaves obvious placeholders alone', () => {
  for (const s of ['password = "changeme"', 'api_key: "your-api-key"', 'secret = "xxxxxxxxxx"', 'token = "${TOKEN}"']) {
    const { content, redactions } = redact(s);
    assert.strictEqual(content, s, `should not have touched: ${s}`);
    assert.strictEqual(redactions.length, 0);
  }
});

test('redacts credentials inside connection URLs but keeps the host', () => {
  const { content } = redact('DATABASE_URL=mysql://appuser:sup3rs3cret@db.internal:3306/app');
  assert.ok(!content.includes('sup3rs3cret'));
  assert.ok(content.includes('@db.internal:3306/app'));
  assert.ok(content.includes('mysql://'));
});

test('redacts github, slack, stripe, razorpay, google and openai tokens and JWTs', () => {
  const cases = {
    'github-token': `ghp_${'A'.repeat(36)}`,
    'slack-token': 'xoxb-123456789012-abcdefghijkl',
    'stripe-key': `sk_live_${'a'.repeat(24)}`,
    'razorpay-key': 'rzp_live_ABCDEF123456',
    'google-api-key': `AIza${'b'.repeat(35)}`,
    jwt: `eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.${'c'.repeat(20)}`,
  };
  for (const [rule, value] of Object.entries(cases)) {
    const { content, redactions } = redact(`token ${value} end`);
    assert.ok(!content.includes(value), `${rule} not redacted: ${content}`);
    assert.ok(redactions.some((r) => r.rule === rule), `${rule} not reported, got ${JSON.stringify(redactions)}`);
  }
});

test('redacts a bearer token but keeps the word Bearer', () => {
  const { content } = redact('Authorization: Bearer abcdefghijklmnopqrstuvwxyz');
  assert.ok(content.includes('Bearer [REDACTED:bearer-token]'));
  assert.ok(!content.includes('abcdefghijklmnopqrstuvwxyz'));
});

test('redacts a PHP define() credential, keeping the constant name', () => {
  const { content, redactions } = redact("define( 'DB_PASSWORD', 'realpassword123' );");
  assert.ok(!content.includes('realpassword123'));
  assert.ok(content.includes("define( 'DB_PASSWORD', '[REDACTED:php-define-secret]' );"));
  assert.strictEqual(redactions[0].rule, 'php-define-secret');
});

test('a value another rule already redacted is left as it is', () => {
  // The bearer rule fires first; the assigned-secret rule must not then blank the whole thing.
  const { content } = redact(`'Authorization' => 'Bearer abcdefghijklmnopqrstuvwx'`);
  assert.ok(content.includes('Bearer [REDACTED:bearer-token]'));
  assert.ok(!content.includes('[REDACTED:assigned-secret]'));
});

test('redaction is stable: redacting twice changes nothing more', () => {
  const once = redact('aws = "AKIAIOSFODNN7EXAMPLE"').content;
  assert.strictEqual(redact(once).content, once);
});

test('scrubForOutput hides a key in anything we are about to print', () => {
  const key = `cp_ext_${'z'.repeat(43)}`;
  assert.strictEqual(scrubForOutput(`failed with ${key}`), 'failed with cp_ext_***');
  assert.strictEqual(scrubForOutput(null), '');
});

test('unquoted config values are redacted (docker-compose, ini, yaml)', () => {
  for (const [src, secret] of [
    ['services:\n  db:\n    environment:\n      POSTGRES_PASSWORD: s3cret-real-value\n', 's3cret-real-value'],
    ['api_token = abcdef1234567890\n', 'abcdef1234567890'],
  ]) {
    assert.ok(!redact(src).content.includes(secret), src);
  }
});

test('the unquoted rule leaves code and prose alone', () => {
  for (const src of [
    'password = getPassword(user)\n',
    'const key = process.env.API_KEY\n',
    '// the password is stored hashed with bcrypt\n',
    '      POSTGRES_PASSWORD: ${DB_PASS}\n',
  ]) {
    assert.equal(redact(src).content, src, src);
  }
});
