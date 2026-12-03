# XserverでETC利用明細を定期取得する

PHP CLIが公式サイトからCSVを取得し、既存Ruby版の before_hash.txt を起点に、新着だけを既存のSlack設定で通知します。[ETC利用照会サービスの利用規程](https://www.etc-meisai.jp/rules.html)

現在のSTEP 3検証は、配置済みのコミット 2087cac と ~/etc-csv-check で継続します。正式採用の条件は、日本時間で3日以上に分散した10回以上の連続CSV取得成功です。以下は正式運用用の手順です。[検証時の構成](https://github.com/bvlion/etc-use-service-scraping/tree/2087cac081da95c2f5038038b5968b31a0be321a/php)

## 初回配置

XserverへSSHで接続します。PHP 8.2以上のCLIと curl・dom・mbstring、Git、Bash、flock が必要です。ランチャーは検証時と同じ /usr/bin/php8.4 を使用します。[Xserverのコマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php)

```bash
(
  set -eu
  umask 077
  base="$HOME/etc-use-service-scraping"
  test -r "$HOME/.config/etc-use-service-scraping/check.env"
  command -v git
  command -v flock
  /usr/bin/php8.4 -m
  mkdir -p "$base/state" "$base/logs"
  chmod 700 "$base" "$base/state" "$base/logs"
  touch "$base/deploy.lock"
  git clone --no-checkout https://github.com/bvlion/etc-use-service-scraping.git "$base/code"
)
```

既存の ~/.config/etc-use-service-scraping/check.env から USER_ID、PASSWORD、SLACK_WEBHOOK_URL、SUCCESS_CHANNEL、SUCCESS_ICON_URL、ERROR_CHANNEL、ERROR_ICON_URL を読み込みます。運用データは state/before_hash.txt と logs/ に置き、コード用の code/ と分けます。

## コードの反映・更新・切り戻し

revision に GitHub の main にある承認済みの完全なコミットIDを指定します。初回も更新も同じ手順です。コードの切り戻しではこの配置構成に対応する以前の正常なコミットを指定します。

```bash
(
  set -euo pipefail
  base="$HOME/etc-use-service-scraping"
  revision='確認済みの完全なコミットID'
  [[ $revision =~ ^[0-9a-f]{40}$ ]]
  cd "$base/code"
  git fetch origin main
  git merge-base --is-ancestor "$revision" origin/main
  git show "$revision:php/download.php" | /usr/bin/php8.4 -l
  git show "$revision:php/fetch_csv.php" | /usr/bin/php8.4 -l
  git show "$revision:php/run-hourly.sh" | /bin/bash -n
  flock "$base/deploy.lock" /bin/bash -ec '
    git rev-parse --verify HEAD
    git switch --detach "$1"
    git rev-parse --verify HEAD
  ' -- "$revision"
)
```

Cronは配置済みのコードを実行します。Gitの切り替えとCronでは共通の deploy.lock を使います。PHPの run.lock は手動実行を含めた重複実行を防ぎます。切り替え前後のコミットIDは作業記録に残します。設定・差分状態・ログは更新とコードの切り戻し後も使い続けます。[Git switch](https://git-scm.com/docs/git-switch)

## 取得確認と運用ログ

初回は通知せずにCSVの取得・解析を確認できます。SSHから手動実行するときも deploy.lock を使います。

```bash
base="$HOME/etc-use-service-scraping"
flock -s "$base/deploy.lock" /bin/bash "$base/code/php/run-hourly.sh" --verify
```

logs/YYYY-MM-DD.jsonl に、実行開始日時（日本時間）、実行モード、CSV成否、終了コード、失敗理由、処理時間（ミリ秒）を1行ずつ保存します。取得後に通知だけが失敗した場合は csv が success、終了コードが 1 です。別の実行が処理中の場合は skipped と終了コード 75 を記録します。毎時実行の中で、その日の全記録が90日を過ぎた日別ファイルを削除します。ログには認証情報、Cookie、応答本文、利用明細を含めません。

## 正式運用への切り替え

1. GitHub Actionsの scraping を無効化し、待機中・実行中の処理の終了を確認します。最後のSlack通知に対応する main の before_hash.txt を、Xserverの本番ディレクトリの state/before_hash.txt に権限600で転送します。[GitHub Actionsの無効化と再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows)
2. Xserverの検証用Cronを止め、処理の終了を待ちます。取得確認コマンドを --verify-state で実行し、ログの csv が success、終了コードが 0 であることを確認します。不一致や配信結果が不明な通知がある場合は、Slackの履歴と差分状態を突き合わせてから進みます。
3. 本番Cronを分 41、他の欄を * として登録します。コマンドの /home/サーバーID を実際のホームディレクトリの絶対パスに置き換えます。最初の新着で、実Slackへの到達・通知先・形式・差分状態の更新を確認します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

   ```text
   /usr/bin/flock -s /home/サーバーID/etc-use-service-scraping/deploy.lock /bin/bash /home/サーバーID/etc-use-service-scraping/code/php/run-hourly.sh --notify
   ```

4. 本番動作を確認した後、必要な検証ログを手元に退避し、~/etc-csv-check にある検証用コード・ログ・CSV・状態ファイルを整理します。

新着なしの場合はSlackへ通知しません。新着ありの場合はSlackが HTTP 200 と ok を返してから状態ファイルを置き換えます。取得・解析に失敗した場合はエラー通知を試み、異常終了します。Slackの受信状況が不明な場合や、通知成功後に状態更新だけが失敗した場合は、Slackの履歴と状態を照合してください。通常運用で既存ハッシュが取得範囲にない場合は、Ruby版と同じく取得範囲の明細を通知対象とします。[Slackの応答仕様](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/#handling-errors)

### Ruby版への切り戻し

1. 本番Cronを削除し、SSHで flock "$HOME/etc-use-service-scraping/deploy.lock" true を実行して処理の終了を待ちます。
2. Xserverの最終 state/before_hash.txt をGitHubの main に反映します。配信結果が不明な通知は先にSlackの履歴と照合します。
3. scraping を再有効化し、次回実行で引き継いだ状態を使うことを確認します。

## ローカルテスト

PHP CLIと必要な拡張、Python 3、OpenSSLを用意し、リポジトリのルートから実行します。ETCサービスとSlackの代わりにローカルの試験用サーバーを使います。

```bash
python3 php/test_job.py
```
