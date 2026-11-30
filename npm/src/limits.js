// The server's limits, mirrored here so we never send a request that is going to be refused.
// These must stay in step with apps/api/src/routes/extensionApi.js.
'use strict';

const MAX_FILES = 2000; // server answers 413 above this
const MAX_TOTAL_BYTES = 20 * 1024 * 1024; // server answers 413 above this
const MAX_FILE_BYTES = 200 * 1024; // our own rule: a single source file over ~200 KB is generated, not written

// The server also rate limits to 30 requests/minute per key. One run costs 1 activate +
// 1 scan + one poll per interval, so the poll interval has to stay well under that budget.
const RATE_LIMIT_PER_MINUTE = 30;
const POLL_INTERVAL_MS = 4000;
const POLL_TIMEOUT_MS = 10 * 60 * 1000;

module.exports = {
  MAX_FILES,
  MAX_TOTAL_BYTES,
  MAX_FILE_BYTES,
  RATE_LIMIT_PER_MINUTE,
  POLL_INTERVAL_MS,
  POLL_TIMEOUT_MS,
};
