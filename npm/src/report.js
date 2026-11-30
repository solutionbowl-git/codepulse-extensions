// Turning a scan result into something readable in a terminal or a CI log.
'use strict';

const { scrubForOutput } = require('./redact');

const SEVERITY_ORDER = ['critical', 'high', 'medium', 'low'];
const COLOURS = { critical: '\u001b[31;1m', high: '\u001b[31m', medium: '\u001b[33m', low: '\u001b[36m' };
const RESET = '\u001b[0m';

function useColour(stream) {
  if (process.env.NO_COLOR) return false;
  if (process.env.FORCE_COLOR) return true;
  return Boolean(stream && stream.isTTY);
}

const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

function severityCounts(findings) {
  const counts = {};
  for (const f of findings) counts[f.severity] = (counts[f.severity] || 0) + 1;
  return counts;
}

/** A one-line summary like: 2 critical, 5 high, 11 medium */
function summaryLine(findings) {
  const counts = severityCounts(findings);
  const parts = SEVERITY_ORDER.filter((s) => counts[s]).map((s) => `${counts[s]} ${s}`);
  return parts.length ? parts.join(', ') : 'no findings';
}

/**
 * @param {object} scan - the /scan/:id payload
 * @param {object} [opts]
 * @param {boolean} [opts.colour]
 * @param {number} [opts.limit]
 */
function formatFindings(scan, opts = {}) {
  const findings = Array.isArray(scan.findings) ? scan.findings : [];
  const colour = opts.colour === undefined ? useColour(process.stdout) : opts.colour;
  const paint = (sev, text) => (colour && COLOURS[sev] ? `${COLOURS[sev]}${text}${RESET}` : text);
  const lines = [];

  if (scan.status === 'failed') {
    lines.push('The analysis failed on the server. Nothing was reported for this scan.');
    if (scan.error) lines.push(`  ${scrubForOutput(scan.error)}`);
    return lines.join('\n');
  }

  if (!findings.length) {
    lines.push(`No findings in ${plural(scan.file_count || 0, 'file', 'files')}.`);
    return lines.join('\n');
  }

  const sorted = [...findings].sort((a, b) => {
    const d = SEVERITY_ORDER.indexOf(a.severity) - SEVERITY_ORDER.indexOf(b.severity);
    if (d !== 0) return d;
    return String(a.file_path).localeCompare(String(b.file_path));
  });

  const shown = opts.limit ? sorted.slice(0, opts.limit) : sorted;

  for (const f of shown) {
    const where = f.line_start ? `${f.file_path}:${f.line_start}` : f.file_path;
    lines.push('');
    lines.push(`${paint(f.severity, (f.severity || '?').toUpperCase().padEnd(8))} ${where}`);
    lines.push(`  ${scrubForOutput(f.title)}`);
    if (f.detail) lines.push(`  ${scrubForOutput(f.detail)}`);
    if (f.suggestion) lines.push(`  -> ${scrubForOutput(f.suggestion)}`);
    if (f.kind) lines.push(`  [${f.kind}]`);
  }

  if (shown.length < sorted.length) {
    lines.push('');
    lines.push(`... and ${sorted.length - shown.length} more. Run with --limit 0 to see them all.`);
  }

  lines.push('');
  lines.push(`${plural(sorted.length, 'finding', 'findings')} in ${plural(scan.file_count || 0, 'file', 'files')}: ${summaryLine(sorted)}`);
  return lines.join('\n');
}

/**
 * Exit code for CI. `failOn` is a severity: anything at or above it makes the run fail.
 * @returns {number}
 */
function exitCodeFor(scan, failOn) {
  if (!failOn || failOn === 'none') return 0;
  const threshold = SEVERITY_ORDER.indexOf(failOn);
  if (threshold === -1) return 0;
  const findings = Array.isArray(scan.findings) ? scan.findings : [];
  const hit = findings.some((f) => {
    const idx = SEVERITY_ORDER.indexOf(f.severity);
    return idx !== -1 && idx <= threshold;
  });
  return hit ? 1 : 0;
}

module.exports = { formatFindings, summaryLine, severityCounts, exitCodeFor, SEVERITY_ORDER };
