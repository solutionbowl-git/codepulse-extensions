'use strict';

const test = require('node:test');
const assert = require('node:assert');
const { CodePulseClient } = require('../src/client');
const { ActivationRefused, CodePulseError } = require('../src/errors');

const KEY = `cp_ext_${'k'.repeat(43)}`;

/** A fetch stand-in that records calls and replays canned responses. */
function fakeFetch(responses) {
  const calls = [];
  const queue = Array.isArray(responses) ? [...responses] : [responses];
  const impl = async (url, init) => {
    calls.push({ url, init });
    const next = queue.length > 1 ? queue.shift() : queue[0];
    return {
      ok: next.status >= 200 && next.status < 300,
      status: next.status,
      text: async () => (typeof next.body === 'string' ? next.body : JSON.stringify(next.body)),
    };
  };
  impl.calls = calls;
  return impl;
}

const client = (fetchImpl, opts = {}) =>
  new CodePulseClient({ key: KEY, baseUrl: 'https://example.test/', version: '0.1.0', project: 'demo', fetch: fetchImpl, ...opts });

test('activate posts the documented body and returns data', async () => {
  const f = fakeFetch({ status: 200, body: { status: true, data: { project: 'demo', platform: 'node', products: ['estimate'], capabilities: ['scan'], can_scan: true } } });
  const data = await client(f).activate();
  assert.strictEqual(data.can_scan, true);
  assert.strictEqual(f.calls[0].url, 'https://example.test/papi/ext/activate');
  assert.strictEqual(f.calls[0].init.method, 'POST');
  assert.deepStrictEqual(JSON.parse(f.calls[0].init.body), { project_name: 'demo', extension_version: '0.1.0' });
});

test('the key travels in the Authorization header and nowhere else', async () => {
  const f = fakeFetch({ status: 200, body: { status: true, data: {} } });
  await client(f).activate();
  const { url, init } = f.calls[0];
  assert.strictEqual(init.headers.authorization, `Bearer ${KEY}`);
  assert.ok(!url.includes(KEY), 'key must never appear in the URL');
  assert.ok(!String(init.body).includes(KEY), 'key must never appear in the body');
});

test.describe('the four refusals surface the server message verbatim', () => {
  const cases = [
    [401, 'invalid_key', 'This Code Pulse key is not valid. Copy it again from your portal.'],
    [401, 'revoked', 'This key has been revoked. Create a new one in your portal.'],
    [403, 'account_suspended', 'This Code Pulse account is suspended.'],
    [402, 'no_active_subscription', 'No active Code Pulse subscription for this account — the extension is disabled until a plan is active.'],
  ];
  for (const [status, code, message] of cases) {
    test(code, async () => {
      const f = fakeFetch({ status, body: { status: false, code, message } });
      await assert.rejects(() => client(f).activate(), (err) => {
        assert.ok(err instanceof ActivationRefused);
        assert.strictEqual(err.code, code);
        assert.strictEqual(err.status, status);
        assert.strictEqual(err.message, message); // verbatim, no rewording
        return true;
      });
    });
  }
});

test('scan sends files and returns the scan id', async () => {
  const f = fakeFetch({ status: 202, body: { status: true, data: { scan_id: 42, status: 'received', files: 2 } } });
  const data = await client(f).scan([{ path: 'a.js', content: 'x' }, { path: 'b.js', content: 'y' }]);
  assert.strictEqual(data.scan_id, 42);
  const sent = JSON.parse(f.calls[0].init.body);
  assert.strictEqual(sent.files.length, 2);
  assert.deepStrictEqual(sent.files[0], { path: 'a.js', content: 'x' });
});

test('a 413 from the server becomes advice, not a stack trace', async () => {
  const f = fakeFetch({ status: 413, body: { status: false, message: 'Bundle too large (max 20 MB).' } });
  await assert.rejects(() => client(f).scan([]), (err) => {
    assert.strictEqual(err.code, 'too_large');
    assert.match(err.hint, /exclude|truncate/);
    return true;
  });
});

test('a 429 explains the rate limit', async () => {
  const f = fakeFetch({ status: 429, body: { status: false, message: 'slow down' } });
  await assert.rejects(() => client(f).scan([]), (err) => {
    assert.strictEqual(err.code, 'rate_limited');
    assert.match(err.message, /30 a minute/);
    return true;
  });
});

test('a network failure names the host, not the key', async () => {
  const boom = async () => { throw new Error(`connect ECONNREFUSED for ${KEY}`); };
  await assert.rejects(() => client(boom).activate(), (err) => {
    assert.ok(err instanceof CodePulseError);
    assert.ok(!err.message.includes(KEY), 'the key must not leak into an error message');
    assert.match(err.message, /Could not reach Code Pulse at https:\/\/example\.test/);
    return true;
  });
});

test('a non-JSON response is reported as such rather than crashing', async () => {
  const f = fakeFetch({ status: 200, body: '<html>maintenance</html>' });
  await assert.rejects(() => client(f).activate(), /unexpected response/);
});

test('waitForScan polls until done and reports each status change', async () => {
  const f = fakeFetch([
    { status: 200, body: { status: true, data: { status: 'received', file_count: 3, findings: [] } } },
    { status: 200, body: { status: true, data: { status: 'analysing', file_count: 3, findings: [] } } },
    { status: 200, body: { status: true, data: { status: 'done', file_count: 3, findings: [{ severity: 'high', title: 'x' }] } } },
  ]);
  const seen = [];
  const scan = await client(f).waitForScan(7, { sleep: async () => {}, onTick: (s) => seen.push(s) });
  assert.strictEqual(scan.status, 'done');
  assert.deepStrictEqual(seen, ['received', 'analysing', 'done']);
  assert.strictEqual(f.calls[0].url, 'https://example.test/papi/ext/scan/7');
  assert.strictEqual(f.calls[0].init.method, 'GET');
});

test('waitForScan stops on a failed scan instead of polling forever', async () => {
  const f = fakeFetch({ status: 200, body: { status: true, data: { status: 'failed', error: 'engine crashed' } } });
  const scan = await client(f).waitForScan(7, { sleep: async () => {} });
  assert.strictEqual(scan.status, 'failed');
});

test('waitForScan gives up with a usable message after the timeout', async () => {
  const f = fakeFetch({ status: 200, body: { status: true, data: { status: 'analysing' } } });
  await assert.rejects(() => client(f).waitForScan(9, { sleep: async () => {}, timeoutMs: -1 }), (err) => {
    assert.strictEqual(err.code, 'poll_timeout');
    assert.match(err.hint, /codepulse status 9/);
    return true;
  });
});

test('plain http is refused unless the host is local', () => {
  const KEY = 'cp_ext_' + 'a'.repeat(43);
  for (const [url, allowed] of [
    ['https://cp.test', true],
    ['http://localhost:3011', true],
    ['http://127.0.0.1:3011', true],
    ['http://dev.localhost:3011', true],
    ['http://cp.test', false],
    ['http://project-estimate.code-pulse.ai', false],
  ]) {
    let got = true;
    try {
      new CodePulseClient({ key: KEY, baseUrl: url, version: '1', project: 'p' });
    } catch (err) {
      got = false;
      assert.equal(err.code, 'insecure_url');
    }
    assert.equal(got, allowed, url);
  }
});
