#!/bin/bash

set -euo pipefail
umask 077

base="$HOME/etc-use-service-scraping"
revision="${1:-}"
php=/usr/bin/php8.5
composer="$HOME/.local/bin/composer"
if [[ ! $revision =~ ^[0-9a-f]{40}$ ]]; then
    printf 'mainにある完全なコミットIDを1つ指定してください。\n' >&2
    exit 64
fi

git -C "$base/source" merge-base --is-ancestor "$revision" origin/main

staging=$(mktemp -d "$base/.release.XXXXXX")
trap 'rm -rf -- "$staging"' EXIT
git -C "$base/source" archive "$revision" php | tar -x --strip-components=1 -C "$staging"
"$php" "$composer" --working-dir="$staging" install --no-dev --no-interaction --prefer-dist --no-progress
"$php" "$composer" --working-dir="$staging" check-platform-reqs --no-dev
# Composerはpolyfillでもmbstringの要件を満たすため、ネイティブ拡張を確認する。
"$php" -r 'if (!extension_loaded("mbstring")) { fwrite(STDERR, "mbstring拡張が必要です。\n"); exit(1); }'
"$php" -l "$staging/download.php"
"$php" -l "$staging/fetch_csv.php"
bash -n "$staging/run-hourly.sh"
printf '%s\n' "$revision" > "$staging/.revision"

exec 9>"$base/run.lock"
flock 9
target=release-a
if [[ -L $base/current ]]; then
    active=$(readlink "$base/current")
    case $active in
        release-a) target=release-b ;;
        release-b) ;;
        *) printf '現在の配置先を確認できませんでした。\n' >&2; exit 1 ;;
    esac
    printf '切り替え前 %s\n' "$(cat "$base/current/.revision")"
elif [[ -e $base/current ]]; then
    printf 'current はリリースを指すリンクにしてください。\n' >&2
    exit 1
fi

rm -rf -- "${base:?}/${target:?}"
mv -T -- "$staging" "$base/$target"
ln -sfnT -- "$target" "$base/.current-next"
mv -Tf -- "$base/.current-next" "$base/current"
printf '切り替え後 %s\n' "$revision"
