// The run itself: activate, collect, upload, wait, report.
//
// Activation comes first and always. If the subscription has lapsed or the key was revoked
// we stop there, having read nothing from disk and sent nothing anywhere.
'use strict';

const { CodePulseClient } = require('./client');
const { collect } = require('./collect');
const { requireKey } = require('./config');
const { CodePulseError } = require('./errors');
const { summariseSkips } = require('./summary');

/**
 * @param {object} opts
 * @param {object} opts.config - from loadConfig()
 * @param {string} opts.version
 * @param {(line: string) => void} [opts.log]
 * @param {typeof fetch} [opts.fetch]
 * @param {boolean} [opts.wait=true] - poll for findings
 * @param {boolean} [opts.dryRun=false] - collect and report, upload nothing
 */
async function runScan(opts) {
  const { config, version, wait = true, dryRun = false } = opts;
  const log = opts.log || (() => {});

  if (config.keyIsExposed) {
    log('! Your key is in codepulse.json and that file is not in .gitignore.');
    log('  Add "codepulse.json" to .gitignore, or move the key to the CODEPULSE_KEY environment variable.');
  }

  // `preview` uploads nothing, so it needs neither a key nor a network: a developer can see
  // exactly what we would send before they ever have an account.
  let activation = null;
  let client = null;
  if (!dryRun) {
    const key = requireKey(config);
    client = new CodePulseClient({
      key,
      baseUrl: config.baseUrl,
      version,
      project: config.project,
      fetch: opts.fetch,
    });

    log(`Activating ${config.project} against ${config.baseUrl} ...`);
    activation = await client.activate();
    log(`  account: ${activation.project || config.project}  platform: ${activation.platform}`);
    log(`  products: ${(activation.products || []).join(', ') || 'none'}`);
    if (!activation.can_scan) {
      throw new CodePulseError('This key is valid but the account has no product that can run a scan.', {
        code: 'cannot_scan',
        hint: 'Subscribe to a product in your Code Pulse portal, then run the scan again.',
      });
    }
  }

  log(`Collecting source from ${config.root} ...`);
  const collected = await collect(config.root, {
    exclude: config.exclude,
    useGitignore: config.useGitignore,
    onLimit: config.onLimit,
  });

  const mb = (collected.stats.totalBytes / 1024 / 1024).toFixed(2);
  log(`  ${collected.stats.fileCount} files, ${mb} MB to upload`);
  for (const line of summariseSkips(collected.skipped)) log(`  ${line}`);
  if (collected.redactions.length) {
    const detail = collected.redactions.map((r) => `${r.rule} x${r.count}`).join(', ');
    log(`  redacted before upload: ${detail}`);
  }
  if (collected.stats.truncated) {
    log('  ! truncated to fit the scan limits — some files were not uploaded (see the skip list)');
  }
  if (!collected.stats.fileCount) {
    throw new CodePulseError('No source files to scan in this directory.', {
      code: 'nothing_to_scan',
      hint: 'Run it from your project root, or point at the project with --path. Check your .gitignore is not excluding everything.',
    });
  }

  if (dryRun) {
    return { activation, collected, scan: null, dryRun: true };
  }

  log('Uploading ...');
  const submitted = await client.scan(collected.files);
  log(`  scan ${submitted.scan_id} accepted (${submitted.files} files)`);

  if (!wait) {
    return { activation, collected, scan: { ...submitted, status: submitted.status, findings: [] }, submitted };
  }

  let lastStatus = null;
  const scan = await client.waitForScan(submitted.scan_id, {
    onTick: (status) => {
      if (status !== lastStatus) {
        lastStatus = status;
        log(`  ${status} ...`);
      }
    },
  });

  return { activation, collected, scan: { ...scan, scan_id: submitted.scan_id }, submitted };
}

module.exports = { runScan };
