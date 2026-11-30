// A short, honest account of what was left behind, so nobody has to guess whether their
// .env went up. Every skipped path has a reason; this groups them for the terminal.
'use strict';

const LABELS = {
  'excluded-by-policy': 'excluded by policy (dependencies, build output, lockfiles, credential files)',
  gitignored: 'gitignored',
  'excluded-by-config': 'excluded by your config',
  'not-text': 'not text source (binary, image, archive, font, ...)',
  'over-file-size-limit': 'larger than the per-file limit',
  symlink: 'symlinks (never followed)',
  unreadable: 'unreadable',
  'over-scan-limit': 'dropped to fit the scan limits',
};

/** @param {Array<{path:string,reason:string}>} skipped @returns {string[]} */
function summariseSkips(skipped) {
  const counts = new Map();
  for (const s of skipped) counts.set(s.reason, (counts.get(s.reason) || 0) + 1);
  return [...counts.entries()]
    .sort((a, b) => b[1] - a[1])
    .map(([reason, n]) => `skipped ${n}: ${LABELS[reason] || reason}`);
}

module.exports = { summariseSkips, LABELS };
