#!/bin/bash

set -u
set +x
umask 077
export PATH=/usr/bin:/bin
dataDirectory="${ETC_DATA_DIR:-$HOME/etc-use-service-scraping}"

if (( $# > 1 )); then
    printf '実行モードは1つだけ指定してください。\n' >&2
    exit 64
fi

exec 9>"$dataDirectory/run.lock" || exit 1
flock 9 || exit 1
directory=$(cd -- "$(dirname -- "$0")" && pwd -P) || exit 1

unset ETC_CONFIG_ERROR
set -a
# shellcheck source=/dev/null
if ! . "$HOME/.config/etc-use-service-scraping/check.env" >/dev/null 2>&1; then
    export ETC_CONFIG_ERROR=1
fi
set +a

exec /usr/bin/php8.4 -d display_errors=0 -d log_errors=0 \
    "$directory/fetch_csv.php" "${1:---verify}" "$dataDirectory"
