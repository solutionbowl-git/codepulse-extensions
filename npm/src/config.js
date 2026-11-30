// Where the key, the server and the project settings come from.
//
// Order of preference: command-line flag, then environment, then codepulse.json. The key is
// a credential, so the environment is the recommended home for it; if it is in
// codepulse.json we check that the file is gitignored and say so loudly if it is not.
'use strict';

const fs = require('fs');
const path = require('path');
const { CodePulseError } = require('./errors');

const DEFAULT_BASE_URL = 'https://project-estimate.code-pulse.ai';
const CONFIG_FILE = 'codepulse.json';
const KEY_SHAPE = /^cp_ext_[A-Za-z0-9_-]{43}$/;

function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (err) {
    if (err && err.code === 'ENOENT') return null;
    throw new CodePulseError(`${path.basename(file)} is not valid JSON: ${err.message}`, { code: 'bad_config' });
  }
}

/** True when codepulse.json is covered by a .gitignore line, so a key in it cannot be committed. */
function configIsGitignored(root) {
  for (const dir of [root, path.join(root, '..')]) {
    try {
      const text = fs.readFileSync(path.join(dir, '.gitignore'), 'utf8');
      if (text.split(/\r?\n/).some((l) => l.trim().replace(/^\/+/, '') === CONFIG_FILE)) return true;
    } catch {
      /* no .gitignore */
    }
  }
  return false;
}

function projectNameFrom(root, fileConfig) {
  if (fileConfig && fileConfig.project) return String(fileConfig.project);
  const pkg = readJson(path.join(root, 'package.json'));
  if (pkg && pkg.name) return String(pkg.name);
  return path.basename(path.resolve(root));
}

/**
 * @param {object} [opts]
 * @param {string} [opts.cwd]
 * @param {NodeJS.ProcessEnv} [opts.env]
 * @param {object} [opts.flags] - parsed CLI flags
 */
function loadConfig(opts = {}) {
  const cwd = opts.cwd || process.cwd();
  const env = opts.env || process.env;
  const flags = opts.flags || {};

  const root = path.resolve(flags.path || cwd);
  const file = readJson(path.join(root, CONFIG_FILE));

  const key = flags.key || env.CODEPULSE_KEY || (file && file.key) || '';
  const keyFromFile = !flags.key && !env.CODEPULSE_KEY && !!(file && file.key);

  const baseUrl = String(
    flags.url || env.CODEPULSE_URL || (file && file.baseUrl) || DEFAULT_BASE_URL
  ).replace(/\/+$/, '');

  const exclude = []
    .concat((file && file.exclude) || [])
    .concat(flags.exclude || []);

  return {
    root,
    key,
    keyFromFile,
    keyIsExposed: keyFromFile && !configIsGitignored(root),
    baseUrl,
    project: flags.project || env.CODEPULSE_PROJECT || projectNameFrom(root, file),
    exclude,
    useGitignore: file && file.useGitignore === false ? false : true,
    onLimit: flags.truncate ? 'truncate' : 'fail',
    configPath: file ? path.join(root, CONFIG_FILE) : null,
  };
}

/** Fail early and clearly rather than sending a key that cannot possibly work. */
function requireKey(config) {
  if (!config.key) {
    throw new CodePulseError(
      'No Code Pulse key found.',
      {
        code: 'no_key',
        hint: [
          'Set it in your environment:',
          '  export CODEPULSE_KEY=cp_ext_...',
          '',
          `or put it in ${CONFIG_FILE} (and add that file to .gitignore):`,
          '  { "key": "cp_ext_..." }',
          '',
          'Create a key in your Code Pulse portal under Extensions. It is shown once.',
        ].join('\n'),
      }
    );
  }
  if (!KEY_SHAPE.test(config.key)) {
    throw new CodePulseError(
      'That does not look like a Code Pulse extension key.',
      {
        code: 'bad_key_shape',
        hint: 'A key is "cp_ext_" followed by 43 characters. Copy it again from your portal — a key is shown only once, so create a new one if you no longer have it.',
      }
    );
  }
  return config.key;
}

module.exports = { loadConfig, requireKey, configIsGitignored, DEFAULT_BASE_URL, CONFIG_FILE, KEY_SHAPE };
