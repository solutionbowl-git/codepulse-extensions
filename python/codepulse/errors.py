"""Errors a developer should read, not a traceback they have to decode.

Everything the CLI prints goes through these. An ``expected`` error is printed as a message
and nothing else, so a lapsed subscription or an oversized project reads as an instruction,
while a genuine bug still shows its traceback.
"""


class CodePulseError(Exception):
    expected = True  # print the message, not the traceback

    def __init__(self, message, code="error", hint=None):
        super().__init__(message)
        self.message = message
        self.code = code
        self.hint = hint


class ActivationRefused(CodePulseError):
    """The server refused the key: invalid_key, revoked, account_suspended, no_active_subscription."""

    def __init__(self, message, code=None, status=None):
        super().__init__(message, code=code or "refused")
        self.status = status


class LimitExceeded(CodePulseError):
    """The collected project is bigger than the server will accept."""

    def __init__(self, message, hint=None):
        super().__init__(message, code="limit_exceeded", hint=hint)
