"""Replace credential-shaped strings before anything leaves the machine.

The goal is not to find every secret — that is impossible — but to make the common,
high-damage ones impossible to leak by accident, while keeping the surrounding line
readable so the analysis can still reason about the code.

Placeholders (``changeme``, ``your-api-key``, ``${TOKEN}``) are left alone: redacting them
tells the reader nothing and hides the fact that a real value is still missing.
"""

import re

PLACEHOLDER = re.compile(
    r"^(?:x+|y+|\*+|\.+|-+|changeme|change[-_]me|placeholder|your[-_ ][\w -]*|my[-_ ][\w -]*"
    r"|todo|example|example[-_][\w-]*|null|none|undefined|false|true|secret|password|test|dummy"
    r"|\$\{[^}]*\}|\$[A-Z_]+|\{\{[^}]*\}\}|<[^>]*>|%[A-Za-z_]+%"
    r"|os\.environ.*|os\.getenv.*|env\([^)]*\))$",
    re.I,
)

# Whole-value patterns: the match itself is the secret.
VALUE_PATTERNS = [
    ("codepulse-key", re.compile(r"cp_ext_[A-Za-z0-9_-]{20,}")),
    ("private-key-block", re.compile(
        r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----[\s\S]*?"
        r"-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----")),
    ("aws-access-key-id", re.compile(r"\b(?:AKIA|ASIA|AGPA|AIDA|AROA|ANPA|ANVA)[0-9A-Z]{16}\b")),
    ("github-token", re.compile(r"\bgh[pousr]_[A-Za-z0-9]{36,}\b")),
    ("slack-token", re.compile(r"\bxox[abposr]-[A-Za-z0-9-]{10,}\b")),
    ("stripe-key", re.compile(r"\b[sr]k_(?:live|test)_[A-Za-z0-9]{16,}\b")),
    ("razorpay-key", re.compile(r"\brzp_(?:live|test)_[A-Za-z0-9]{10,}\b")),
    ("google-api-key", re.compile(r"\bAIza[0-9A-Za-z_-]{35}\b")),
    ("openai-key", re.compile(r"\bsk-(?:proj-)?[A-Za-z0-9_-]{20,}\b")),
    ("django-secret-key", re.compile(r"\bdjango-insecure-[A-Za-z0-9!@#$%^&*()_+\-=\[\]{};:,.<>?]{20,}")),
    ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b")),
]

BEARER = re.compile(r"\b([Bb]earer|BEARER)\s+([A-Za-z0-9._~+/=-]{16,})")
URL_CREDENTIALS = re.compile(r"\b([a-z][a-z0-9+.-]*://)([^\s:/@'\"]+):([^\s:/@'\"]+)@", re.I)

# The name half of an assignment: anything whose name says it holds a credential.
_SECRET_NAME = (
    r"[A-Za-z0-9_.-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key"
    r"|private[_-]?key|client[_-]?secret|auth)[A-Za-z0-9_.-]*"
)

# Quoted values: `SECRET_KEY = "..."`, `"PASSWORD": '...'`, `api_key => "..."`.
# The optional quote before the separator matters: a Django settings dict is written
# `{"PASSWORD": "..."}`, and without it the most common Python leak of all walks straight
# past this rule.
ASSIGNMENT = re.compile(
    r"(" + _SECRET_NAME + r")"
    r"(['\"]?\s*(?:=>|[:=])\s*)"
    r"(['\"])([^'\"\n]{6,})\3",
    re.I,
)

# Unquoted values, one per line: docker-compose, YAML, INI and Makefile style.
#   POSTGRES_PASSWORD: s3cret-value
#   api_token = abcdef123456
# The value may not contain whitespace or a bracket, so prose and function calls such as
# `password = get_password(user)` are left alone.
BARE_ASSIGNMENT = re.compile(
    r"(?m)^([ \t]*(?:-[ \t]+)?['\"]?)"
    r"(" + _SECRET_NAME + r")"
    r"(['\"]?[ \t]*(?:=>|[:=])[ \t]*)"
    r"([^\s'\"#=\n][^\s#\n]{4,})[ \t]*$",
    re.I,
)

ALREADY = re.compile(r"^\[REDACTED:[a-z-]+\]$")


def _mark(kind):
    return "[REDACTED:%s]" % kind


def redact(text):
    """Return (redacted_text, {kind: count})."""
    if not text:
        return text, {}
    counts = {}

    def bump(kind, n=1):
        counts[kind] = counts.get(kind, 0) + n

    out = text
    for kind, pattern in VALUE_PATTERNS:
        def repl(match, _kind=kind):
            bump(_kind)
            return _mark(_kind)
        out, n = pattern.subn(repl, out)

    def bearer_repl(match):
        bump("bearer-token")
        return "%s %s" % (match.group(1), _mark("bearer-token"))
    out = BEARER.sub(bearer_repl, out)

    def url_repl(match):
        bump("url-credentials")
        return "%s%s:%s@" % (match.group(1), match.group(2), _mark("url-credentials"))
    out = URL_CREDENTIALS.sub(url_repl, out)

    def assign_repl(match):
        name, sep, quote, value = match.group(1), match.group(2), match.group(3), match.group(4)
        # Leave placeholders and anything we have already handled exactly as it is.
        if PLACEHOLDER.match(value.strip()) or ALREADY.match(value.strip()):
            return match.group(0)
        bump("assigned-secret")
        return "%s%s%s%s%s" % (name, sep, quote, _mark("assigned-secret"), quote)
    out = ASSIGNMENT.sub(assign_repl, out)

    def bare_repl(match):
        lead, name, sep, value = match.group(1), match.group(2), match.group(3), match.group(4)
        if PLACEHOLDER.match(value.strip()) or ALREADY.match(value.strip()) or "(" in value:
            return match.group(0)
        bump("assigned-secret")
        return "%s%s%s%s" % (lead, name, sep, _mark("assigned-secret"))
    out = BARE_ASSIGNMENT.sub(bare_repl, out)

    return out, counts


def scrub(text):
    """Hide an extension key in anything we are about to print."""
    if not text:
        return text
    return re.sub(r"cp_ext_[A-Za-z0-9_-]{6,}", "cp_ext_***", str(text))
