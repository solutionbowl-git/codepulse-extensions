// The `codepulse-shopify` command.
//
// A Shopify theme or app is ordinary source on disk once you have pulled it, so this is the
// shared scanner plus the handful of Shopify-specific exclusions in project.js. There is no
// OAuth here and no Shopify API call: see the README for exactly what an embedded app would
// add and why it is not pretended at here.
'use strict';

const core = require('./core');
const { detect } = require('./project');

const VERSION = require('../package.json').version;
const { loadConfig, requireKey, CodePulseClient, runScan, formatFindings, exitCodeFor, scrubForOutput, CodePulseError, ActivationRefused, SEVERITY_ORDER } = core;

const USAGE = `
codepulse-shopify ${VERSION} — analyse a Shopify theme or app with Code Pulse.

Usage
  codepulse-shopify scan [options]       collect, upload, wait for findings
  codepulse-shopify activate [options]   check the key and what the account can do
  codepulse-shopify preview [options]    list what WOULD be uploaded; sends nothing
  codepulse-shopify status <scan-id>     fetch the findings of an earlier scan

Pull a theme first, then point this at it:
  shopify theme pull --path ./my-theme
  CODEPULSE_KEY=cp_ext_... codepulse-shopify scan --path ./my-theme

Options
  --path <dir>        theme or app directory (default: the current directory)
  --project <name>    project name reported to Code Pulse (default: the theme or app name)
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
  Set CODEPULSE_KEY in the environment, or put {"key": "cp_ext_..."} in codepulse.json
  in the project directory and add that file to .gitignore. It is shown once in your portal.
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
      case '--json': flags.json = true; break;
      case '--limit': flags.limit = Number(take()); break;
      case '--fail-on': flags.failOn = take(); break;
      case '--no-color': flags.noColor = true; break;
      case '-h': case '--help': flags.help = true; break;
      case '-v': case '--version': flags.version = true; break;
      default:
        if (arg.startsWith('-')) throw new CodePulseError(`Unknown option ${arg}. Run "codepulse-shopify --help".`, { code: 'bad_usage' });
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

  // Shopify-specific: work out what we are looking at, and fold in its extra exclusions.
  const project = detect(config.root);
  config.exclude = [...project.excludes, ...config.exclude];
  if (!flags.project && !process.env.CODEPULSE_PROJECT) config.project = project.name;

  const log = flags.json ? () => {} : (line) => err(line);

  if (command === 'scan' || command === 'preview') {
    log(`Shopify ${project.type === 'unknown' ? 'project (no theme or app markers found)' : project.type}: ${project.name}`);
    if (project.type === 'unknown') {
      log('  Scanning it as ordinary source. Point --path at a pulled theme or an app repository');
      log('  to get the Shopify-specific exclusions as well.');
    }
  }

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
        dryRun: command === 'preview',
      });

      if (result.dryRun) {
        if (flags.json) {
          out(JSON.stringify({ project, stats: result.collected.stats, files: result.collected.files.map((f) => f.path) }, null, 2));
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
        else out(`Scan ${result.submitted.scan_id} queued. Fetch it later with: codepulse-shopify status ${result.submitted.scan_id}`);
        return 0;
      }

      if (flags.json) out(JSON.stringify(result.scan, null, 2));
      else out(formatFindings(result.scan, { colour: flags.noColor ? false : undefined, limit: flags.limit === 0 ? 0 : flags.limit || 50 }));
      return exitCodeFor(result.scan, flags.failOn);
    }

    case 'status': {
      const id = positional[1];
      if (!id) throw new CodePulseError('Which scan? Usage: codepulse-shopify status <scan-id>', { code: 'bad_usage' });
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

/** Turns expected failures into a clean message rather than a stack trace. */
async function run(argv, io = {}) {
  const err = io.err || ((s) => process.stderr.write(`${s}\n`));
  try {
    return await main(argv, io);
  } catch (error) {
    if (error instanceof ActivationRefused) {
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
    err(scrubForOutput((error && error.stack) || String(error)));
    return 1;
  }
}

module.exports = { run, main, parseArgs, USAGE, VERSION };
