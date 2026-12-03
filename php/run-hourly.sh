#!/bin/bash

set -u
set +x

directory=$(dirname -- "$0")
unset ETC_CONFIG_ERROR
set -a
# shellcheck source=/dev/null
if ! . "$HOME/.config/etc-use-service-scraping/check.env" >/dev/null 2>&1; then
    export ETC_CONFIG_ERROR=1
fi
set +a

exec /usr/bin/php8.5 -d display_errors=0 -d log_errors=0 \
    "$directory/fetch_csv.php" "$HOME/etc-use-service-scraping" "$@"
