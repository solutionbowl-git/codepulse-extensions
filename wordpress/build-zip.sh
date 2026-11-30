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

# Keep the public download on code-pulse.ai in step with what we would submit, so the
# install guide never points at a stale build.
WEB_COPY=/var/www/html/cto-website/public/downloads/code-pulse.zip
if [ -d "$(dirname "$WEB_COPY")" ]; then
  cp code-pulse.zip "$WEB_COPY"
  echo "copied to $WEB_COPY"
fi

echo "built code-pulse.zip ($(stat -c%s code-pulse.zip) bytes)"
unzip -l code-pulse.zip | tail -n +4 | head -n -2
