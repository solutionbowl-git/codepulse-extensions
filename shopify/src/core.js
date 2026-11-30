// The shared Code Pulse scanning core.
//
// This package deliberately does not reimplement file collection, ignore rules, limit
// enforcement, redaction or the API client: they live in the npm package next door, are
// tested there, and must behave identically everywhere. When this package is published the
// `codepulse` dependency resolves normally; inside this repository it resolves to the
// sibling directory.
'use strict';

let core;
try {
  // eslint-disable-next-line import/no-unresolved
  core = require('codepulse-scan');
} catch (err) {
  if (!err || err.code !== 'MODULE_NOT_FOUND') throw err;
  core = require('../../npm/src/index.js');
}

module.exports = core;
