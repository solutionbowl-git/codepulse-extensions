'use strict';

const test = require('node:test');
const assert = require('node:assert');
const { formatFindings, summaryLine, exitCodeFor } = require('../src/report');
const { summariseSkips } = require('../src/summary');

const scan = {
  status: 'done',
  file_count: 12,
  findings: [
    { kind: 'security', severity: 'medium', file_path: 'src/b.js', line_start: 9, title: 'Unvalidated input', detail: 'd', suggestion: 's' },
    { kind: 'security', severity: 'critical', file_path: 'src/a.js', line_start: 3, title: 'SQL injection', detail: 'Concatenated query', suggestion: 'Use a prepared statement' },
    { kind: 'quality', severity: 'low', file_path: 'src/c.js', line_start: null, title: 'Dead code' },
  ],
};

test('findings are printed worst first, with file, line and suggestion', () => {
  const text = formatFindings(scan, { colour: false });
  const order = ['SQL injection', 'Unvalidated input', 'Dead code'].map((t) => text.indexOf(t));
  assert.deepStrictEqual(order, [...order].sort((a, b) => a - b));
  assert.ok(text.includes('src/a.js:3'));
  assert.ok(text.includes('-> Use a prepared statement'));
  assert.ok(text.includes('src/c.js'));
  assert.ok(text.includes('3 findings in 12 files: 1 critical, 1 medium, 1 low'));
});

test('--limit truncates and says how many are left', () => {
  const text = formatFindings(scan, { colour: false, limit: 1 });
  assert.ok(text.includes('SQL injection'));
  assert.ok(!text.includes('Dead code'));
  assert.ok(text.includes('and 2 more'));
});

test('a clean scan says so', () => {
  assert.strictEqual(formatFindings({ status: 'done', file_count: 5, findings: [] }, { colour: false }), 'No findings in 5 files.');
});

test('a failed scan is reported honestly, not as a clean result', () => {
  const text = formatFindings({ status: 'failed', error: 'engine timeout', findings: [] }, { colour: false });
  assert.match(text, /analysis failed/);
  assert.match(text, /engine timeout/);
});

test('a key appearing in a finding is scrubbed before printing', () => {
  const key = `cp_ext_${'q'.repeat(43)}`;
  const text = formatFindings(
    { status: 'done', file_count: 1, findings: [{ severity: 'high', file_path: 'a.js', title: `leaked ${key}` }] },
    { colour: false }
  );
  assert.ok(!text.includes(key));
  assert.ok(text.includes('cp_ext_***'));
});

test('summaryLine counts by severity', () => {
  assert.strictEqual(summaryLine(scan.findings), '1 critical, 1 medium, 1 low');
  assert.strictEqual(summaryLine([]), 'no findings');
});

test('--fail-on sets the exit code at or above the given severity', () => {
  assert.strictEqual(exitCodeFor(scan, 'none'), 0);
  assert.strictEqual(exitCodeFor(scan, undefined), 0);
  assert.strictEqual(exitCodeFor(scan, 'critical'), 1);
  assert.strictEqual(exitCodeFor(scan, 'high'), 1); // critical is worse than high
  assert.strictEqual(exitCodeFor({ findings: [{ severity: 'low' }] }, 'high'), 0);
  assert.strictEqual(exitCodeFor({ findings: [{ severity: 'low' }] }, 'low'), 1);
  assert.strictEqual(exitCodeFor({ findings: [] }, 'critical'), 0);
});

test('the skip summary groups reasons for the developer', () => {
  const lines = summariseSkips([
    { path: 'node_modules/', reason: 'excluded-by-policy' },
    { path: '.env', reason: 'excluded-by-policy' },
    { path: 'logo.png', reason: 'not-text' },
  ]);
  assert.strictEqual(lines[0], 'skipped 2: excluded by policy (dependencies, build output, lockfiles, credential files)');
  assert.strictEqual(lines[1], 'skipped 1: not text source (binary, image, archive, font, ...)');
});
