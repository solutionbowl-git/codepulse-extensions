// Programmatic API, for a build script that wants the pieces rather than the CLI.
'use strict';

module.exports = {
  ...require('./collect'),
  ...require('./ignore'),
  ...require('./redact'),
  ...require('./config'),
  ...require('./client'),
  ...require('./report'),
  ...require('./summary'),
  ...require('./errors'),
  ...require('./limits'),
  runScan: require('./scan').runScan,
  version: require('../package.json').version,
};
