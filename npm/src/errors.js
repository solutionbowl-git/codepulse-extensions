// Errors a developer should read, not a stack trace they have to decode.
//
// Everything the CLI prints goes through these: `expected` errors are printed as a message
// and nothing else, so a lapsed subscription or an oversized project reads as an
// instruction, while a genuine bug still shows its stack.
'use strict';

class CodePulseError extends Error {
  constructor(message, { code = 'error', hint = null } = {}) {
    super(message);
    this.name = 'CodePulseError';
    this.code = code;
    this.hint = hint;
    this.expected = true; // print the message, not the stack
  }
}

/** The server refused the key: invalid_key, revoked, account_suspended, no_active_subscription. */
class ActivationRefused extends CodePulseError {
  constructor(message, { code, status } = {}) {
    super(message, { code });
    this.name = 'ActivationRefused';
    this.status = status;
  }
}

/** The collected project is bigger than the server will accept. */
class LimitExceeded extends CodePulseError {
  constructor(message, { hint } = {}) {
    super(message, { code: 'limit_exceeded', hint });
    this.name = 'LimitExceeded';
  }
}

module.exports = { CodePulseError, ActivationRefused, LimitExceeded };
