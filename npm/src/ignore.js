// What we will and will not walk into, and what counts as a text source file.
//
// Three layers, applied in this order:
//   1. hard-coded deny rules   — dependencies, build output, lockfiles, credentials
//   2. the project's .gitignore files (plus .codepulseignore, same syntax)
//   3. extra `exclude` patterns from codepulse.json / --exclude
// A hard-coded deny rule cannot be un-ignored by a `!` line: we would rather miss a file
// than upload someone's private key because their .gitignore had a negation in it.
'use strict';

const path = require('path');

// Directories we never descend into, matched on the directory's own name at any depth.
const DENY_DIRS = new Set([
  'node_modules', 'bower_components', 'jspm_packages',
  'vendor', 'Pods', 'Carthage', 'DerivedData',
  '.git', '.hg', '.svn',
  'dist', 'build', 'out', '.next', '.nuxt', '.svelte-kit', '.output', '.parcel-cache',
  '.turbo', '.cache', '.yarn', '.pnp', 'coverage', '.nyc_output',
  'target', '__pycache__', '.pytest_cache', '.mypy_cache', '.tox', '.venv', 'venv',
  '.idea', '.vscode', '.vs', '.gradle', '.terraform', '.serverless', '.aws-sam',
  'tmp', 'temp', 'logs',
  // Deliberately NOT denied: `bin`, `obj`, `env`. They are build output in .NET and Python,
  // but hand-written source in Node and PHP projects, and the project's own .gitignore
  // already covers them where they are generated.
]);

// Exact filenames we never upload.
const DENY_FILES = new Set([
  // lockfiles: huge, generated, and tell the analysis nothing the manifest does not
  'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'npm-shrinkwrap.json', 'bun.lockb',
  'composer.lock', 'Gemfile.lock', 'poetry.lock', 'Pipfile.lock', 'Cargo.lock', 'go.sum',
  'podfile.lock', 'packages.lock.json',
  // credential files
  '.npmrc', '.yarnrc', '.netrc', '_netrc', '.htpasswd', '.pgpass',
  'credentials', 'credentials.json', 'secrets.json', 'secrets.yml', 'secrets.yaml',
  'id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519',
  '.dockercfg', '.docker/config.json',
]);

// Filename patterns we never upload — anything that is, or might hold, a credential.
const DENY_FILE_PATTERNS = [
  /^\.env(\..*)?$/i, // .env, .env.local, .env.production ... including .env.example
  /^id_rsa.*/i, /^id_dsa.*/i, /^id_ecdsa.*/i, /^id_ed25519.*/i,
  /\.(pem|key|p12|pfx|jks|keystore|ppk|asc|gpg|kdbx)$/i,
  /\.(crt|cer|der)$/i,
  /(^|[._-])credentials?([._-]|$)/i,
  /service[-_]?account.*\.json$/i,
  /^\.?secrets?\b/i,
];

// Text extensions we are willing to upload. An allowlist, not a blocklist: a new binary
// format should be skipped by default, not uploaded because nobody added it to a list.
const TEXT_EXTENSIONS = new Set([
  // web / node
  'js', 'jsx', 'mjs', 'cjs', 'ts', 'tsx', 'mts', 'cts', 'vue', 'svelte', 'astro',
  'html', 'htm', 'ejs', 'hbs', 'handlebars', 'pug', 'jade', 'twig', 'blade', 'liquid',
  'css', 'scss', 'sass', 'less', 'styl',
  // backend languages
  'php', 'rb', 'py', 'go', 'rs', 'java', 'kt', 'kts', 'scala', 'groovy', 'cs', 'fs', 'vb',
  'c', 'h', 'cc', 'cpp', 'cxx', 'hpp', 'hh', 'm', 'mm', 'swift', 'dart', 'ex', 'exs',
  'erl', 'hrl', 'clj', 'cljs', 'lua', 'pl', 'pm', 'r', 'jl', 'hs', 'elm', 'zig', 'nim',
  // config / data / docs
  'json', 'jsonc', 'json5', 'yml', 'yaml', 'toml', 'ini', 'cfg', 'conf', 'properties',
  'xml', 'xsd', 'xsl', 'csv', 'tsv', 'sql', 'graphql', 'gql', 'proto', 'prisma',
  'md', 'mdx', 'markdown', 'rst', 'txt', 'adoc',
  // shell / build
  'sh', 'bash', 'zsh', 'fish', 'ps1', 'bat', 'cmd', 'make', 'mk', 'cmake', 'gradle',
  'tf', 'tfvars', 'nix', 'dockerfile', 'editorconfig', 'gitattributes',
]);

// Extension-less files that are still source.
const TEXT_FILENAMES = new Set([
  'Dockerfile', 'Makefile', 'Rakefile', 'Gemfile', 'Procfile', 'Jenkinsfile', 'Brewfile',
  'Vagrantfile', 'CMakeLists.txt', 'LICENSE', 'README', 'CHANGELOG', 'CODEOWNERS',
  '.gitignore', '.gitattributes', '.editorconfig', '.eslintrc', '.prettierrc', '.babelrc',
  '.dockerignore', '.nvmrc',
]);

/** Turn one .gitignore line into a matcher. Supports the subset real projects use. */
function compilePattern(line) {
  let pattern = line;
  let negated = false;
  let dirOnly = false;

  if (pattern.startsWith('!')) {
    negated = true;
    pattern = pattern.slice(1);
  }
  if (pattern.endsWith('/')) {
    dirOnly = true;
    pattern = pattern.slice(0, -1);
  }

  // A pattern with no slash (other than a trailing one) matches at any depth.
  const anchored = pattern.includes('/');
  if (pattern.startsWith('/')) pattern = pattern.slice(1);

  let re = '';
  for (let i = 0; i < pattern.length; i += 1) {
    const ch = pattern[i];
    if (ch === '*') {
      if (pattern[i + 1] === '*') {
        // `**/` crosses directories; a bare `**` matches anything.
        if (pattern[i + 2] === '/') {
          re += '(?:.*/)?';
          i += 2;
        } else {
          re += '.*';
          i += 1;
        }
      } else {
        re += '[^/]*';
      }
    } else if (ch === '?') {
      re += '[^/]';
    } else if (ch === '[') {
      const close = pattern.indexOf(']', i + 1);
      if (close === -1) {
        re += '\\[';
      } else {
        let cls = pattern.slice(i + 1, close);
        if (cls.startsWith('!')) cls = `^${cls.slice(1)}`;
        re += `[${cls}]`;
        i = close;
      }
    } else {
      re += ch.replace(/[.+^${}()|[\]\\]/g, '\\$&');
    }
  }

  const prefix = anchored ? '^' : '^(?:.*/)?';
  // Matching the path itself, or anything beneath it (ignoring a directory ignores its contents).
  const regex = new RegExp(`${prefix}${re}(?:/.*)?$`);
  return { regex, negated, dirOnly, source: line };
}

/**
 * Build a matcher from the text of one or more ignore files.
 * @param {string} text - contents of a .gitignore
 * @param {string} [base] - directory the file lives in, relative to the project root
 */
function compileGitignore(text, base = '') {
  const rules = [];
  for (const raw of String(text || '').split(/\r?\n/)) {
    const line = raw.replace(/\s+$/, '');
    if (!line || line.startsWith('#')) continue;
    const rule = compilePattern(line.replace(/^\\(?=[#!])/, ''));
    rule.base = base ? base.replace(/\/*$/, '/') : '';
    rules.push(rule);
  }

  /**
   * @param {string} relPath - posix path relative to the project root
   * @param {boolean} isDir
   * @returns {boolean} true when the path is ignored
   */
  return function isIgnored(relPath, isDir = false) {
    let ignored = false;
    for (const rule of rules) {
      if (rule.base && !relPath.startsWith(rule.base)) continue;
      if (rule.dirOnly && !isDir) continue;
      const subject = rule.base ? relPath.slice(rule.base.length) : relPath;
      if (rule.regex.test(subject)) ignored = !rule.negated;
    }
    return ignored;
  };
}

/** True when a hard deny rule covers this path. Not overridable by a `!` line. */
function isDeniedPath(relPath) {
  const parts = relPath.split('/');
  const name = parts[parts.length - 1];
  for (const dir of parts.slice(0, -1)) {
    if (DENY_DIRS.has(dir)) return 'dependency-or-build-directory';
  }
  if (DENY_DIRS.has(name)) return 'dependency-or-build-directory';
  if (DENY_FILES.has(name)) return 'generated-or-credential-file';
  for (const re of DENY_FILE_PATTERNS) {
    if (re.test(name)) return 'possible-credential-file';
  }
  return null;
}

/** True when a directory name is one we refuse to walk into. */
function isDeniedDir(name) {
  return DENY_DIRS.has(name);
}

/** True when the filename looks like text source we can usefully analyse. */
function looksLikeTextSource(name) {
  if (TEXT_FILENAMES.has(name)) return true;
  const ext = path.extname(name).slice(1).toLowerCase();
  if (!ext) return false;
  return TEXT_EXTENSIONS.has(ext);
}

/** Last-resort binary check on the bytes themselves: a NUL byte means it is not source. */
function looksBinary(buffer) {
  const len = Math.min(buffer.length, 8000);
  for (let i = 0; i < len; i += 1) {
    if (buffer[i] === 0) return true;
  }
  return false;
}

module.exports = {
  DENY_DIRS,
  DENY_FILES,
  DENY_FILE_PATTERNS,
  TEXT_EXTENSIONS,
  TEXT_FILENAMES,
  compileGitignore,
  compilePattern,
  isDeniedPath,
  isDeniedDir,
  looksLikeTextSource,
  looksBinary,
};
