// Walks a project and produces exactly the payload the server's /scan endpoint takes.
//
// Everything that decides "does this file go up" lives here and in ignore.js, and it is all
// pure enough to test without a network or a real server: give it a directory, get back the
// files, the skip list and the reasons.
'use strict';

const fs = require('fs/promises');
const path = require('path');
const { compileGitignore, isDeniedPath, isDeniedDir, looksLikeTextSource, looksBinary } = require('./ignore');
const { redact } = require('./redact');
const { MAX_FILES, MAX_TOTAL_BYTES, MAX_FILE_BYTES } = require('./limits');
const { LimitExceeded } = require('./errors');

const SKIP = {
  DENIED: 'excluded-by-policy',
  GITIGNORED: 'gitignored',
  EXCLUDED: 'excluded-by-config',
  BINARY: 'not-text',
  TOO_BIG: 'over-file-size-limit',
  SYMLINK: 'symlink',
  UNREADABLE: 'unreadable',
  OVER_LIMIT: 'over-scan-limit',
};

const toPosix = (p) => p.split(path.sep).join('/');

/**
 * Collect the uploadable source of a project.
 *
 * @param {string} root - project directory
 * @param {object} [opts]
 * @param {string[]} [opts.exclude] - extra gitignore-syntax patterns
 * @param {boolean} [opts.useGitignore=true]
 * @param {number} [opts.maxFiles]
 * @param {number} [opts.maxTotalBytes]
 * @param {number} [opts.maxFileBytes]
 * @param {'fail'|'truncate'} [opts.onLimit='fail']
 * @returns {Promise<{files: Array<{path:string,content:string}>, skipped: Array<{path:string,reason:string}>, stats: object, redactions: Array<{rule:string,count:number}>}>}
 */
async function collect(root, opts = {}) {
  const {
    exclude = [],
    useGitignore = true,
    maxFiles = MAX_FILES,
    maxTotalBytes = MAX_TOTAL_BYTES,
    maxFileBytes = MAX_FILE_BYTES,
    onLimit = 'fail',
  } = opts;

  const absRoot = path.resolve(root);
  const skipped = [];
  const collected = [];
  const redactionCounts = new Map();

  // Extra patterns from config behave exactly like .gitignore lines.
  const extraIgnore = compileGitignore(exclude.join('\n'));
  // One matcher per directory that has an ignore file, applied to paths below it.
  const ignoreMatchers = [];

  async function loadIgnoreFiles(dirRel, dirAbs) {
    for (const name of ['.gitignore', '.codepulseignore']) {
      if (name === '.gitignore' && !useGitignore) continue;
      try {
        const text = await fs.readFile(path.join(dirAbs, name), 'utf8');
        ignoreMatchers.push(compileGitignore(text, dirRel));
      } catch {
        /* no ignore file here */
      }
    }
  }

  const isGitignored = (rel, isDir) => ignoreMatchers.some((m) => m(rel, isDir));

  async function walk(dirAbs, dirRel) {
    await loadIgnoreFiles(dirRel, dirAbs);

    let entries;
    try {
      entries = await fs.readdir(dirAbs, { withFileTypes: true });
    } catch {
      skipped.push({ path: dirRel || '.', reason: SKIP.UNREADABLE });
      return;
    }
    entries.sort((a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0));

    for (const entry of entries) {
      const rel = dirRel ? `${dirRel}/${entry.name}` : entry.name;
      const abs = path.join(dirAbs, entry.name);

      // A symlink can point anywhere, including at ~/.ssh. We never follow one.
      if (entry.isSymbolicLink()) {
        skipped.push({ path: rel, reason: SKIP.SYMLINK });
        continue;
      }

      if (entry.isDirectory()) {
        if (isDeniedDir(entry.name)) {
          skipped.push({ path: `${rel}/`, reason: SKIP.DENIED });
          continue;
        }
        if (isGitignored(rel, true)) {
          skipped.push({ path: `${rel}/`, reason: SKIP.GITIGNORED });
          continue;
        }
        if (extraIgnore(rel, true)) {
          skipped.push({ path: `${rel}/`, reason: SKIP.EXCLUDED });
          continue;
        }
        await walk(abs, rel);
        continue;
      }

      if (!entry.isFile()) continue;

      if (isDeniedPath(rel)) {
        skipped.push({ path: rel, reason: SKIP.DENIED });
        continue;
      }
      if (!looksLikeTextSource(entry.name)) {
        skipped.push({ path: rel, reason: SKIP.BINARY });
        continue;
      }
      if (isGitignored(rel, false)) {
        skipped.push({ path: rel, reason: SKIP.GITIGNORED });
        continue;
      }
      if (extraIgnore(rel, false)) {
        skipped.push({ path: rel, reason: SKIP.EXCLUDED });
        continue;
      }

      let stat;
      try {
        stat = await fs.stat(abs);
      } catch {
        skipped.push({ path: rel, reason: SKIP.UNREADABLE });
        continue;
      }
      if (stat.size > maxFileBytes) {
        skipped.push({ path: rel, reason: SKIP.TOO_BIG, bytes: stat.size });
        continue;
      }

      let buffer;
      try {
        buffer = await fs.readFile(abs);
      } catch {
        skipped.push({ path: rel, reason: SKIP.UNREADABLE });
        continue;
      }
      if (looksBinary(buffer)) {
        skipped.push({ path: rel, reason: SKIP.BINARY });
        continue;
      }

      const { content, redactions } = redact(buffer.toString('utf8'));
      for (const r of redactions) redactionCounts.set(r.rule, (redactionCounts.get(r.rule) || 0) + r.count);
      collected.push({ path: rel, content, bytes: Buffer.byteLength(content, 'utf8') });
    }
  }

  await walk(absRoot, '');

  // --- limits, enforced here so we never post a request the server will refuse ---
  let files = collected;
  let totalBytes = files.reduce((n, f) => n + f.bytes, 0);

  if (files.length > maxFiles || totalBytes > maxTotalBytes) {
    if (onLimit !== 'truncate') {
      throw new LimitExceeded(
        `This project is larger than one scan can carry: ${files.length} files, ${mb(totalBytes)} MB ` +
          `(limit ${maxFiles} files, ${mb(maxTotalBytes)} MB).`,
        { hint: limitHint(files) }
      );
    }
    const kept = [];
    let bytes = 0;
    for (const f of files) {
      if (kept.length >= maxFiles || bytes + f.bytes > maxTotalBytes) {
        skipped.push({ path: f.path, reason: SKIP.OVER_LIMIT });
        continue;
      }
      kept.push(f);
      bytes += f.bytes;
    }
    files = kept;
    totalBytes = bytes;
  }

  return {
    files: files.map((f) => ({ path: f.path, content: f.content })),
    skipped,
    redactions: [...redactionCounts.entries()].map(([rule, count]) => ({ rule, count })),
    stats: {
      fileCount: files.length,
      totalBytes,
      skippedCount: skipped.length,
      truncated: files.length < collected.length,
      maxFiles,
      maxTotalBytes,
      maxFileBytes,
    },
  };
}

const mb = (bytes) => (bytes / 1024 / 1024).toFixed(1);

/** "Your project is too big" is useless on its own; say which directories to exclude. */
function limitHint(files) {
  const byDir = new Map();
  for (const f of files) {
    const top = f.path.includes('/') ? f.path.slice(0, f.path.indexOf('/')) : '.';
    const cur = byDir.get(top) || { files: 0, bytes: 0 };
    cur.files += 1;
    cur.bytes += f.bytes;
    byDir.set(top, cur);
  }
  const worst = [...byDir.entries()]
    .sort((a, b) => b[1].bytes - a[1].bytes)
    .slice(0, 5)
    .map(([dir, s]) => `  ${dir.padEnd(24)} ${String(s.files).padStart(5)} files  ${mb(s.bytes).padStart(6)} MB`);
  return [
    'Largest directories in the collected set:',
    ...worst,
    '',
    'Exclude what the analysis does not need, with "exclude" in codepulse.json or --exclude,',
    'or run with --truncate to send as much as fits (the skipped files are listed).',
  ].join('\n');
}

module.exports = { collect, SKIP, limitHint };
