#!/usr/bin/env bash
# Build the plugin zip for wordpress.org.
#
# Screenshots are deliberately left out: wordpress.org reads them from the top-level
# /assets directory of the SVN repository, not from the plugin zip. See assets/README.md.
set -euo pipefail
cd "$(dirname "$0")"

rm -f codepulse.zip
zip -rq codepulse.zip codepulse \
  -x '*/.*' -x '*__MACOSX*' -x '*.zip'

echo "built codepulse.zip ($(stat -c%s codepulse.zip) bytes)"
unzip -l codepulse.zip | tail -n +4 | head -n -2
