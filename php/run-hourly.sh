#!/bin/bash

set -u
set +x
umask 077
export PATH=/usr/bin:/bin TZ=Asia/Tokyo

directory=$(cd -- "$(dirname -- "$0")" && pwd -P) || exit 1
php=/usr/bin/php8.4
environmentFile="$HOME/.config/etc-use-service-scraping/check.env"
mode=verify
arguments=(--verify)
if [[ $# -eq 1 && $1 == --notify ]]; then
    mode=notify
    arguments=(--notify "$directory/state")
elif [[ $# -eq 1 && $1 == --verify-state ]]; then
    mode=verify-state
    arguments=(--verify "$directory/state")
elif [[ $# -ne 0 ]]; then
    printf '使い方: %s [--notify | --verify-state]\n' "$0" >&2
    exit 64
fi

exec 9>"$directory/hourly.lock" || exit 1
flock -n -E 75 9 || exit "$?"
log="$directory/hourly.log"
if [[ -f $log ]]; then
    size=$(wc -c < "$log") || exit 1
    if (( size >= 16384 )); then
        mv -f -- "$log" "$log.1" || exit 1
    fi
fi
touch -- "$log" || exit 1
startedAt=$(date '+%Y-%m-%dT%H:%M:%S%z') || exit 1
output=$(
    exec 2>&1
    if [[ ! -f $environmentFile || ! -r $environmentFile ]]; then
        exit 78
    fi
    set -a
    . "$environmentFile" >/dev/null 2>&1 || exit 78
    set +a
    exec "$php" "$directory/fetch_csv.php" "${arguments[@]}"
)
exitCode=$?

result=failure
if [[ $'\n'$output$'\n' == *$'\ncsv=success\n'* ]]; then
    result=success
elif (( exitCode == 0 )); then
    result=skipped
fi
printf '%s mode=%s csv=%s exit=%s\n' "$startedAt" "$mode" "$result" "$exitCode" >> "$log" || exit 1
exit "$exitCode"
