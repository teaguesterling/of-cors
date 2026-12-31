#!/bin/sh
# Dry run by default. `./deploy.sh --go` sends. Set DEPLOY_TARGET (an rsync destination).
# Sends only public/, src/ and web/. Never deletes remote files. Never sends config.local.php.
set -eu
cd "$(dirname "$0")"
: "${DEPLOY_TARGET:?set DEPLOY_TARGET to an rsync destination}"
mode=-n
[ "${1:-}" = "--go" ] && mode=
# shellcheck disable=SC2086
exec rsync -rlv $mode --exclude 'config.local.php' --exclude '.git*' --exclude '.phpunit*' \
    public src web "$DEPLOY_TARGET"
