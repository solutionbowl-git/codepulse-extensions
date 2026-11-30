// Redaction of credential-shaped strings, applied to every file's contents before upload.
//
// This is a safety net, not a licence to be careless: files that are *about* secrets
// (.env, *.pem, id_rsa, ...) are excluded wholesale by ignore.js and never reach here.
// What this catches is the key someone pasted into a config file or a test fixture.
'use strict';

// Each rule replaces only the secret itself, keeping the surrounding line readable so the
// analysis still sees "there is an AWS key configured here" without receiving the key.
const RULES = [
  // A Code Pulse extension key: ours, and the one thing we must never echo back to ourselves.
  { name: 'codepulse-key', re: /cp_ext_[A-Za-z0-9_-]{20,}/g },
  // Whole PEM blocks, including the body across newlines.
  {
    name: 'private-key-block',
    re: /-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----[\s\S]*?-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----/g,
  },
  { name: 'aws-access-key-id', re: /\b(?:AKIA|ASIA|AGPA|AIDA|AROA|ANPA|ANVA)[0-9A-Z]{16}\b/g },
  { name: 'github-token', re: /\bgh[pousr]_[A-Za-z0-9]{36,}\b/g },
  { name: 'slack-token', re: /\bxox[abposr]-[A-Za-z0-9-]{10,}\b/g },
  { name: 'stripe-key', re: /\b[sr]k_(?:live|test)_[A-Za-z0-9]{16,}\b/g },
  { name: 'razorpay-key', re: /\brzp_(?:live|test)_[A-Za-z0-9]{10,}\b/g },
  { name: 'google-api-key', re: /\bAIza[0-9A-Za-z_-]{35}\b/g },
  { name: 'openai-key', re: /\bsk-(?:proj-)?[A-Za-z0-9_-]{20,}\b/g },
  { name: 'jwt', re: /\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/g },
  { name: 'bearer-token', re: /\b(?:[Bb]earer|BEARER)\s+[A-Za-z0-9._~+/=-]{16,}/g, keepPrefix: true },
  // Database URLs with inline credentials: keep the scheme and host, drop user:password.
  {
    name: 'url-credentials',
    re: /\b([a-z][a-z0-9+.-]*:\/\/)[^\s:/@'"]+:[^\s:/@'"]+@/gi,
    replace: (m, scheme) => `${scheme}[REDACTED:url-credentials]@`,
  },
  // define('DB_PASSWORD', '...') — PHP, but Node projects do ship PHP and config fixtures.
  {
    name: 'php-define-secret',
    re: /(\bdefine\s*\(\s*["'][A-Za-z0-9_]*(?:PASS|PASSWORD|SECRET|TOKEN|KEY|SALT|NONCE|AUTH|USER)[A-Za-z0-9_]*["']\s*,\s*)(["'])([^"'\n]{6,})\2/gi,
    replace: (m, prefix, quote) => `${prefix}${quote}[REDACTED:php-define-secret]${quote}`,
    valueGroup: 2,
  },
  // assignment-shaped: password = "..." / API_KEY: '...' / "secret" => "..."
  {
    name: 'assigned-secret',
    re: /\b([A-Za-z0-9_.-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth)[A-Za-z0-9_.-]*)(["']?\s*(?:=>|[:=])\s*)(["'])([^"'\n]{6,})(\3)/gi,
    replace: (m, name, sep, q) => `${name}${sep}${q}[REDACTED:assigned-secret]${q}`,
    valueGroup: 3,
  },
  // Unquoted values, one per line: docker-compose, YAML, INI and Makefile style.
  //   POSTGRES_PASSWORD: s3cret-value
  // The value may not contain whitespace or a bracket, so prose and calls such as
  // `password = getPassword(user)` are left alone.
  {
    name: 'assigned-secret',
    re: /^([ \t]*(?:-[ \t]+)?["']?)([A-Za-z0-9_.-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth)[A-Za-z0-9_.-]*)(["']?[ \t]*(?:=>|[:=])[ \t]*)([^\s"'#=\n][^\s#\n]{4,})[ \t]*$/gim,
    replace: (m, lead, name, sep) => `${lead}${name}${sep}[REDACTED:assigned-secret]`,
    valueGroup: 3,
    skipIf: (value) => value.includes('('),
  },
];

// Values that look like a secret but carry no risk and would hurt the analysis if blanked.
const PLACEHOLDER = /^(?:x+|y+|\*+|\.+|-+|changeme|change[-_]me|placeholder|your[-_ ][\w -]*|my[-_ ][\w -]*|todo|example|example[-_][\w-]*|null|none|undefined|false|true|secret|password|test|dummy|\$\{[^}]*\}|\$[A-Z_]+|\{\{[^}]*\}\}|<[^>]*>|%[A-Za-z_]+%|process\.env\..*)$/i;

/**
 * Redact credential-shaped substrings in a file's contents.
 * @param {string} content
 * @returns {{content: string, redactions: Array<{rule: string, count: number}>}}
 */
function redact(content) {
  let out = String(content == null ? '' : content);
  const counts = new Map();

  for (const rule of RULES) {
    out = out.replace(rule.re, (...args) => {
      const match = args[0];
      const groups = args.slice(1, -2);

      // Leave obvious placeholders alone — redacting "password: changeme" tells us nothing.
      const value = typeof rule.valueGroup === 'number' ? groups[rule.valueGroup] : match;
      if (typeof value === 'string' && PLACEHOLDER.test(value.trim())) return match;
      // An earlier rule already took this one out; redacting it again would only throw away
      // the hint about what kind of secret it was.
      if (typeof value === 'string' && value.includes('[REDACTED:')) return match;
      // A rule can refuse a value that is really code, not a credential.
      if (typeof rule.skipIf === 'function' && typeof value === 'string' && rule.skipIf(value)) return match;

      counts.set(rule.name, (counts.get(rule.name) || 0) + 1);
      if (typeof rule.replace === 'function') return rule.replace(match, ...groups);
      if (rule.keepPrefix) {
        const prefix = match.split(/\s+/)[0];
        return `${prefix} [REDACTED:${rule.name}]`;
      }
      return `[REDACTED:${rule.name}]`;
    });
  }

  return {
    content: out,
    redactions: [...counts.entries()].map(([rule, count]) => ({ rule, count })),
  };
}

/**
 * Strip anything key-shaped out of text we are about to print or log. Used on every error
 * message and every line of CLI output, so a key in a URL or a header can never surface in
 * a build log.
 */
function scrubForOutput(text) {
  return String(text == null ? '' : text).replace(/cp_ext_[A-Za-z0-9_-]{6,}/g, 'cp_ext_***');
}

module.exports = { redact, scrubForOutput, RULES };
