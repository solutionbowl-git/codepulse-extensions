#!/usr/bin/env bash
# Build the plugin zip for wordpress.org.
#
# Screenshots are deliberately left out: wordpress.org reads them from the top-level
# /assets directory of the SVN repository, not from the plugin zip. See assets/README.md.
set -euo pipefail
cd "$(dirname "$0")"

rm -f code-pulse.zip
zip -rq code-pulse.zip code-pulse \
  -x '*/.*' -x '*__MACOSX*' -x '*.zip'

echo "built code-pulse.zip ($(stat -c%s code-pulse.zip) bytes)"
unzip -l code-pulse.zip | tail -n +4 | head -n -2
