// The Code Pulse extension API, and nothing else.
//
// Three calls, exactly as the server defines them:
//   POST /papi/ext/activate   -> who this key is, and whether it may scan
//   POST /papi/ext/scan       -> upload a snapshot, get a scan id back
//   GET  /papi/ext/scan/:id   -> status and findings
//
// The key only ever appears in an Authorization header. It is never put in a URL, never
// included in an error message, and every message that leaves this module is scrubbed.
'use strict';

const { CodePulseError, ActivationRefused } = require('./errors');
const { scrubForOutput } = require('./redact');
const { POLL_INTERVAL_MS, POLL_TIMEOUT_MS } = require('./limits');

const REFUSAL_CODES = new Set(['invalid_key', 'revoked', 'account_suspended', 'no_active_subscription']);

// Hosts where plain http is a developer running the platform on their own machine, not a
// mistake that would put the key on the wire in cleartext.
const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '[::1]', '::1', '0.0.0.0', 'host.docker.internal']);

/** Refuse to send the key over plain http to anything but a local machine. */
function requireTls(baseUrl) {
  let url;
  try {
    url = new URL(baseUrl);
  } catch {
    return baseUrl; // a malformed URL fails later, with a clearer message
  }
  if (url.protocol === 'https:') return baseUrl;
  const host = url.hostname.toLowerCase();
  if (url.protocol === 'http:' && (LOCAL_HOSTS.has(host) || host.endsWith('.localhost'))) return baseUrl;
  throw new CodePulseError(`Refusing to send your Code Pulse key over ${url.protocol}// to ${url.host}.`, {
    code: 'insecure_url',
    hint: 'Use an https:// URL. Plain http would put the key on the wire in cleartext, where anything between you and the server can read it.',
  });
}

class CodePulseClient {
  /**
   * @param {object} opts
   * @param {string} opts.key
   * @param {string} opts.baseUrl
   * @param {string} opts.version - reported as extension_version
   * @param {string} opts.project - reported as project_name
   * @param {typeof fetch} [opts.fetch] - injected in tests
   */
  constructor({ key, baseUrl, version, project, fetch: fetchImpl, timeoutMs = 120000 }) {
    this.key = key;
    this.baseUrl = requireTls(String(baseUrl || '').replace(/\/+$/, ''));
    this.version = version;
    this.project = project;
    this.fetch = fetchImpl || globalThis.fetch;
    this.timeoutMs = timeoutMs;
    if (typeof this.fetch !== 'function') {
      throw new CodePulseError('This Node build has no fetch(). Code Pulse needs Node 20 or newer.', { code: 'no_fetch' });
    }
  }

  async request(method, pathname, body) {
    const url = `${this.baseUrl}/papi/ext${pathname}`;
    let res;
    try {
      res = await this.fetch(url, {
        method,
        headers: {
          // The only place the key ever appears.
          authorization: `Bearer ${this.key}`,
          'content-type': 'application/json',
          accept: 'application/json',
          'user-agent': `codepulse-extension/${this.version} (node)`,
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: AbortSignal.timeout(this.timeoutMs),
      });
    } catch (err) {
      const reason = err && err.name === 'TimeoutError' ? 'timed out' : scrubForOutput(err && err.message);
      throw new CodePulseError(`Could not reach Code Pulse at ${this.baseUrl} (${reason}).`, {
        code: 'network',
        hint: 'Check the machine can reach the Code Pulse host, and that CODEPULSE_URL is right if you set it.',
      });
    }

    const text = await res.text().catch(() => '');
    let payload = null;
    try {
      payload = text ? JSON.parse(text) : null;
    } catch {
      payload = null;
    }

    if (res.ok || res.status === 202) {
      if (!payload || payload.status !== true) {
        throw new CodePulseError(`Code Pulse returned an unexpected response (HTTP ${res.status}).`, { code: 'bad_response' });
      }
      return payload.data;
    }

    const message = scrubForOutput((payload && payload.message) || `Code Pulse refused the request (HTTP ${res.status}).`);
    const code = (payload && payload.code) || null;

    // The four refusals the server documents: show the server's own wording, it is written
    // for whoever is reading the build log.
    if (REFUSAL_CODES.has(code)) {
      throw new ActivationRefused(message, { code, status: res.status });
    }
    if (res.status === 429) {
      throw new CodePulseError('Too many requests for this key (the limit is 30 a minute). Wait a minute and try again.', { code: 'rate_limited' });
    }
    if (res.status === 413) {
      throw new CodePulseError(message, {
        code: 'too_large',
        hint: 'Narrow what is collected with "exclude" in codepulse.json, or run with --truncate.',
      });
    }
    throw new CodePulseError(message, { code: code || `http_${res.status}` });
  }

  /** Call before doing any work. Throws ActivationRefused with the server's message. */
  activate() {
    return this.request('POST', '/activate', {
      project_name: this.project,
      extension_version: this.version,
    });
  }

  /** @param {Array<{path:string,content:string}>} files */
  scan(files) {
    return this.request('POST', '/scan', {
      project_name: this.project,
      extension_version: this.version,
      files,
    });
  }

  getScan(id) {
    return this.request('GET', `/scan/${encodeURIComponent(id)}`);
  }

  /**
   * Poll until the scan finishes. Stays well inside the 30-requests-a-minute budget.
   * @param {number} id
   * @param {object} [opts]
   * @param {(status: string) => void} [opts.onTick]
   * @param {() => Promise<void>} [opts.sleep] - injected in tests
   */
  async waitForScan(id, opts = {}) {
    const intervalMs = opts.intervalMs || POLL_INTERVAL_MS;
    const timeoutMs = opts.timeoutMs === undefined ? POLL_TIMEOUT_MS : opts.timeoutMs;
    const sleep = opts.sleep || ((ms) => new Promise((r) => setTimeout(r, ms)));
    const startedAt = Date.now();

    for (;;) {
      const scan = await this.getScan(id);
      if (opts.onTick) opts.onTick(scan.status);
      if (scan.status === 'done' || scan.status === 'failed') return scan;
      if (Date.now() - startedAt > timeoutMs) {
        const err = new CodePulseError(`Scan ${id} is still ${scan.status} after ${Math.round(timeoutMs / 1000)}s.`, {
          code: 'poll_timeout',
          hint: `It is still running on the server. Check it later with: codepulse status ${id}`,
        });
        err.scan = scan;
        throw err;
      }
      await sleep(intervalMs);
    }
  }
}

module.exports = { CodePulseClient, REFUSAL_CODES, requireTls };
