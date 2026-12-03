#!/bin/bash

set -u
set +x
umask 077
export PATH=/usr/bin:/bin TZ=Asia/Tokyo LC_ALL=C

directory=$(cd -- "$(dirname -- "$0")" && pwd -P) || exit 1
dataDirectory=$(cd -- "${ETC_DATA_DIR:-$directory}" && pwd -P) || exit 1
if [[ "$dataDirectory/" == */public_html/* ]]; then
    printf '実行データを公開ディレクトリの外に置いてください。\n' >&2
    exit 1
fi
php=/usr/bin/php8.4
environmentFile="$HOME/.config/etc-use-service-scraping/check.env"
mode=verify
arguments=(--verify)
if [[ $# -eq 1 && $1 == --notify ]]; then
    mode=notify
    arguments=(--notify "$dataDirectory/state")
elif [[ $# -eq 1 && $1 == --verify-state ]]; then
    mode=verify-state
    arguments=(--verify "$dataDirectory/state")
elif [[ $# -ne 0 ]]; then
    printf '使い方: %s [--notify | --verify-state]\n' "$0" >&2
    exit 64
fi

startedAt=$(date '+%Y-%m-%dT%H:%M:%S%z') || exit 1
SECONDS=0
logDirectory="$dataDirectory/logs"
mkdir -p -- "$logDirectory" || exit 1
log="$logDirectory/${startedAt:0:10}.log"
touch -- "$log" || exit 1

result=failure
reason=runner_error
exitCode=1
if { exec 9>"$dataDirectory/hourly.lock"; }; then
    flock -n -E 75 9
    exitCode=$?
    if (( exitCode == 75 )); then
        result=skipped
        reason=already_running
    elif (( exitCode == 0 )); then
        # 日別ファイル内の最後の記録が90日を過ぎてからファイルを削除する。
        cutoff=$(date -d "${startedAt:0:10} 90 days ago" '+%F')
        if [[ -n $cutoff ]]; then
            for oldLog in "$logDirectory"/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].log; do
                if [[ -f $oldLog && ${oldLog##*/} < "$cutoff.log" ]]; then
                    rm -- "$oldLog" || { cutoff=; break; }
                fi
            done
        fi
        if [[ -z $cutoff ]]; then
            exitCode=1
            reason=log_cleanup_failed
        else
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

            if [[ $'\n'$output$'\n' == *$'\ncsv=success\n'* ]]; then
                result=success
            elif (( exitCode == 0 )); then
                result=skipped
            fi
            if (( exitCode == 0 )); then
                reason=none
                if [[ $result == skipped ]]; then
                    reason=already_running
                fi
            elif (( exitCode == 78 )); then
                reason=settings_unreadable
            else
                reason=php_failed
                # 応答やPHPの出力は保存せず、既知の診断だけを固定の分類名へ変換する。
                while IFS= read -r line; do
                    case "$line" in
                        'login 認証済みの画面を確認しました。') continue ;;
                        *'サービスから認証を要求されました。HTTP 401') reason=authentication_required ;;
                        *'アクセスを拒否または制限しました。HTTP '*|*'アクセスの拒否または制限を示す画面'*) reason=access_denied ;;
                        *'追加認証またはパスワード再設定を求める画面'*) reason=additional_authentication ;;
                        *'HTTP通信に失敗しました。'*|*'想定外のHTTPステータス'*) reason=http_failed ;;
                        *'画面の文字コード'*) reason=invalid_encoding ;;
                        'login_page 認証設定が見つかりません。') reason=credentials_missing ;;
                        'login_page '*) reason=login_page_failed ;;
                        'login '*) reason=login_failed ;;
                        'csv_page '*) reason=csv_page_failed ;;
                        'csv_download '*) reason=csv_download_failed ;;
                        'difference 取得範囲で before_hash.txt と一致する明細を確認できませんでした。') reason=state_not_found ;;
                        'difference 利用明細CSV'*) reason=invalid_csv ;;
                        'difference '*) reason=state_failed ;;
                        'slack Slack通知後に before_hash.txt を更新できませんでした。') reason=state_update_failed ;;
                        'slack '*) reason=slack_failed ;;
                        *) continue ;;
                    esac
                    break
                done <<< "$output"
            fi
        fi
    fi
fi

printf '%s mode=%s csv=%s exit=%s reason=%s elapsed_seconds=%s\n' \
    "$startedAt" "$mode" "$result" "$exitCode" "$reason" "$SECONDS" >> "$log" || exit 1
exit "$exitCode"
