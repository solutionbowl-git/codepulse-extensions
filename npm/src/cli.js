// The `codepulse` command.
//
// Deliberately no `--key` flag: a key passed on the command line lands in shell history and
// in the process list, where other users on the box can read it. It comes from the
// environment or from codepulse.json, and nothing here ever prints it back.
'use strict';

const { loadConfig, requireKey, CONFIG_FILE } = require('./config');
const { CodePulseClient } = require('./client');
const { runScan } = require('./scan');
const { formatFindings, exitCodeFor, SEVERITY_ORDER } = require('./report');
const { scrubForOutput } = require('./redact');
const { CodePulseError, ActivationRefused } = require('./errors');

const VERSION = require('../package.json').version;

const USAGE = `
codepulse ${VERSION} — upload this project to Code Pulse for analysis, no Git credentials needed.

Usage
  npx codepulse scan [options]        collect, upload, wait for findings
  npx codepulse activate [options]    check the key and show what the account can do
  npx codepulse preview [options]     list what WOULD be uploaded; sends nothing
  npx codepulse status <scan-id>      fetch the findings of an earlier scan

Options
  --path <dir>        project directory (default: the current directory)
  --project <name>    project name reported to Code Pulse (default: package.json name)
  --url <base>        Code Pulse base URL (default: https://project-estimate.code-pulse.ai)
  --exclude <glob>    extra gitignore-syntax pattern to skip; repeatable
  --truncate          if the project exceeds the scan limits, upload as much as fits
  --no-wait           upload and exit without waiting for findings
  --json              print machine-readable JSON instead of text
  --limit <n>         show at most n findings (0 = all, default 50)
  --fail-on <sev>     exit 1 if any finding is this severity or worse
                      (${SEVERITY_ORDER.join(' | ')} | none; default none)
  --no-color          plain output
  -h, --help          this message
  -v, --version       print the version

The key
  Set CODEPULSE_KEY in the environment, or put {"key": "cp_ext_..."} in ${CONFIG_FILE}
  and add that file to .gitignore. Create a key in your Code Pulse portal; it is shown once.
  There is no --key flag on purpose: it would be visible in your shell history.
`.trim();

function parseArgs(argv) {
  const flags = { exclude: [] };
  const positional = [];
  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    const take = () => argv[++i];
    switch (arg) {
      case '--path': flags.path = take(); break;
      case '--project': flags.project = take(); break;
      case '--url': flags.url = take(); break;
      case '--exclude': flags.exclude.push(take()); break;
      case '--truncate': flags.truncate = true; break;
      case '--no-wait': flags.noWait = true; break;
      case '--dry-run': flags.dryRun = true; break;
      case '--json': flags.json = true; break;
      case '--limit': flags.limit = Number(take()); break;
      case '--fail-on': flags.failOn = take(); break;
      case '--no-color': flags.noColor = true; break;
      case '-h': case '--help': flags.help = true; break;
      case '-v': case '--version': flags.version = true; break;
      default:
        if (arg.startsWith('-')) throw new CodePulseError(`Unknown option ${arg}. Run "codepulse --help".`, { code: 'bad_usage' });
        positional.push(arg);
    }
  }
  return { flags, positional };
}

async function main(argv, io = {}) {
  const out = io.out || ((s) => process.stdout.write(`${s}\n`));
  const err = io.err || ((s) => process.stderr.write(`${s}\n`));
  const { flags, positional } = parseArgs(argv);

  if (flags.help || (!positional.length && !flags.version)) {
    out(USAGE);
    return 0;
  }
  if (flags.version) {
    out(VERSION);
    return 0;
  }

  const command = positional[0];
  const config = loadConfig({ flags, cwd: io.cwd });
  // Progress goes to stderr so `--json` on stdout stays pipeable.
  const log = flags.json ? () => {} : (line) => err(line);

  switch (command) {
    case 'activate': {
      const key = requireKey(config);
      const client = new CodePulseClient({ key, baseUrl: config.baseUrl, version: VERSION, project: config.project, fetch: io.fetch });
      const data = await client.activate();
      if (flags.json) {
        out(JSON.stringify(data, null, 2));
      } else {
        out(`Key accepted for ${data.project || config.project}.`);
        out(`  platform:     ${data.platform}`);
        out(`  products:     ${(data.products || []).join(', ') || 'none'}`);
        out(`  capabilities: ${(data.capabilities || []).join(', ') || 'none'}`);
        out(`  can scan:     ${data.can_scan ? 'yes' : 'no'}`);
      }
      return data.can_scan ? 0 : 1;
    }

    case 'preview':
    case 'scan': {
      const result = await runScan({
        config,
        version: VERSION,
        log,
        fetch: io.fetch,
        wait: !flags.noWait,
        dryRun: command === 'preview' || flags.dryRun,
      });

      if (result.dryRun) {
        if (flags.json) {
          out(JSON.stringify({ stats: result.collected.stats, files: result.collected.files.map((f) => f.path), skipped: result.collected.skipped }, null, 2));
        } else {
          out('Would upload:');
          for (const f of result.collected.files) out(`  ${f.path}`);
          out('');
          out(`${result.collected.stats.fileCount} files, ${(result.collected.stats.totalBytes / 1024 / 1024).toFixed(2)} MB. Nothing was sent.`);
        }
        return 0;
      }

      if (flags.noWait || !result.scan) {
        if (flags.json) out(JSON.stringify(result.submitted, null, 2));
        else out(`Scan ${result.submitted.scan_id} queued. Fetch it later with: codepulse status ${result.submitted.scan_id}`);
        return 0;
      }

      if (flags.json) {
        out(JSON.stringify(result.scan, null, 2));
      } else {
        out(formatFindings(result.scan, { colour: flags.noColor ? false : undefined, limit: flags.limit === 0 ? 0 : flags.limit || 50 }));
      }
      return exitCodeFor(result.scan, flags.failOn);
    }

    case 'status': {
      const id = positional[1];
      if (!id) throw new CodePulseError('Which scan? Usage: codepulse status <scan-id>', { code: 'bad_usage' });
      const key = requireKey(config);
      const client = new CodePulseClient({ key, baseUrl: config.baseUrl, version: VERSION, project: config.project, fetch: io.fetch });
      const scan = await client.getScan(id);
      if (flags.json) out(JSON.stringify(scan, null, 2));
      else {
        out(`Scan ${id}: ${scan.status}`);
        out(formatFindings(scan, { colour: flags.noColor ? false : undefined, limit: flags.limit === 0 ? 0 : flags.limit || 50 }));
      }
      return exitCodeFor(scan, flags.failOn);
    }

    default:
      err(`Unknown command "${scrubForOutput(command)}".`);
      err('');
      err(USAGE);
      return 2;
  }
}

/** Entry point used by bin/codepulse.js: turns expected failures into a clean message. */
async function run(argv, io = {}) {
  const err = io.err || ((s) => process.stderr.write(`${s}\n`));
  try {
    return await main(argv, io);
  } catch (error) {
    if (error instanceof ActivationRefused) {
      // The server's own words, which say what to do about it.
      err('');
      err(`Code Pulse refused this key: ${scrubForOutput(error.message)}`);
      err('');
      return 3;
    }
    if (error instanceof CodePulseError || (error && error.expected)) {
      err('');
      err(scrubForOutput(error.message));
      if (error.hint) {
        err('');
        err(scrubForOutput(error.hint));
      }
      err('');
      return 1;
    }
    // A real bug: the stack is the useful thing, scrubbed just in case.
    err(scrubForOutput((error && error.stack) || String(error)));
    return 1;
  }
}

module.exports = { run, main, parseArgs, USAGE, VERSION };
