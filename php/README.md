# XserverでETC利用明細を定期取得する

PHP CLIが公式サイトからCSVを取得し、既存Ruby版の before_hash.txt を起点に、新着だけを既存のSlack設定で通知します。[ETC利用照会サービスの利用規程](https://www.etc-meisai.jp/rules.html)

現在のSTEP 3検証は、配置済みのコミット 2087cac と ~/etc-csv-check で継続します。正式採用の条件は、日本時間で3日以上に分散した10回以上の連続CSV取得成功です。以下は正式運用用の手順です。[検証時の構成](https://github.com/bvlion/etc-use-service-scraping/tree/2087cac081da95c2f5038038b5968b31a0be321a/php)

## 初回配置

XserverへSSHで接続します。正式運用と配備では `/usr/bin/php8.5` を使います。PHP 8.5系のCLIと `curl`・`dom`・`mbstring`、Git、Bash、`flock`、配備用のComposer 2が必要です。ComposerのPHP要件は `8.5.*` で、8.5系のパッチ更新を許容します。[Xserverのコマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php) · [Composerのバージョン制約](https://getcomposer.org/doc/articles/versions.md#wildcard-version-range-)

Composer公式の検証手順でComposer 2を取得し、PHARを `$HOME/.local/bin/composer` に置きます。配備時は `/usr/bin/php8.5` でこのPHARを実行し、実際のPHPと拡張で要件を確認します。[Composer公式のインストール手順](https://getcomposer.org/download/)

```bash
(
  set -eu
  umask 077
  base="$HOME/etc-use-service-scraping"
  test -r "$HOME/.config/etc-use-service-scraping/check.env"
  command -v git
  command -v flock
  /usr/bin/php8.5 -v
  /usr/bin/php8.5 -m
  mkdir -p "$base/logs"
  chmod 700 "$base" "$base/logs"
  test -r "$HOME/.local/bin/composer"
  git clone --no-checkout https://github.com/bvlion/etc-use-service-scraping.git "$base/source"
)
```

既存の ~/.config/etc-use-service-scraping/check.env から USER_ID、PASSWORD、SLACK_WEBHOOK_URL、SUCCESS_CHANNEL、SUCCESS_ICON_URL、ERROR_CHANNEL、ERROR_ICON_URL を読み込みます。通知の基準は運用ディレクトリ直下の `before_hash.txt` 1ファイルです。Ruby版と名前・内容を揃え、専用のサブディレクトリは設けません。ログは `logs/` に保持します。Git取得用の `source/` と実行用リリースは交換できます。

## コードの反映・更新・切り戻し

revision に GitHub の main にある承認済みの完全なコミットIDを指定します。初回も更新も同じ手順です。コードの切り戻しではこの配置構成に対応する以前の正常なコミットを指定します。

```bash
(
  set -euo pipefail
  base="$HOME/etc-use-service-scraping"
  revision='確認済みの完全なコミットID'
  [[ $revision =~ ^[0-9a-f]{40}$ ]]
  git -C "$base/source" fetch origin main
  git -C "$base/source" merge-base --is-ancestor "$revision" origin/main
  git -C "$base/source" show "$revision:php/deploy.sh" | /bin/bash -s -- "$revision"
)
```

更新は作業用ディレクトリにコードを展開し、`composer.lock` から依存関係をインストールしてから、構文とプラットフォーム要件を確認します。準備完了後に `current` を切り替えます。現行と直前のリリースを2つの置き場で保持し、切り替え前後のコミットIDを表示します。切り戻しも同じ手順です。毎時実行と切り替えは同じ `run.lock` を使うため、手動実行が重なっても通知状態を順に処理し、実行中にリリースを交換しません。[Composer install](https://getcomposer.org/doc/03-cli.md#install-i)

## 取得確認と運用ログ

初回は通知せずにCSVの取得・解析を確認できます。SSHからもCronと同じランチャーを使用します。

```bash
base="$HOME/etc-use-service-scraping"
/bin/bash "$base/current/run-hourly.sh" --verify
```

logs/YYYY-MM-DD.jsonl に、実行開始日時（日本時間）、実行モード、CSV成否、終了コード、失敗理由、処理時間（ミリ秒）を1行ずつ保存します。取得後に通知だけが失敗した場合は csv が success、終了コードが 1 です。別の実行が処理中の場合は、ランチャーがその終了を待って実行します。毎時実行の中で、その日の全記録が90日を過ぎた日別ファイルを削除します。ログには認証情報、Cookie、応答本文、利用明細を含めません。

## 正式運用への切り替え

1. GitHub Actionsの scraping を無効化し、待機中・実行中の処理の終了を確認します。最後のSlack通知に対応する main の before_hash.txt を、Xserverの本番ディレクトリ直下の before_hash.txt に権限600で転送します。[GitHub Actionsの無効化と再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows)
2. Xserverの検証用Cronを止め、処理の終了を待ちます。取得確認コマンドを --verify-state で実行し、ログの csv が success、終了コードが 0 であることを確認します。不一致や配信結果が不明な通知がある場合は、Slackの履歴と差分状態を突き合わせてから進みます。
3. 本番Cronを分 41、他の欄を * として登録します。コマンドの /home/サーバーID を実際のホームディレクトリの絶対パスに置き換えます。最初の新着で、実Slackへの到達・通知先・形式・差分状態の更新を確認します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

   ```text
   /bin/bash /home/サーバーID/etc-use-service-scraping/current/run-hourly.sh --notify
   ```

4. 本番動作を確認した後、必要な検証ログを手元に退避し、~/etc-csv-check にある検証用コード・ログ・CSV・状態ファイルを整理します。

新着なしの場合はSlackへ通知しません。新着ありの場合はSlackが HTTP 200 と ok を返してから状態ファイルを置き換えます。取得・解析に失敗した場合はエラー通知を試み、異常終了します。Slackの受信状況が不明な場合や、通知成功後に状態更新だけが失敗した場合は、Slackの履歴と状態を照合してください。通常運用で既存ハッシュが取得範囲にない場合は、Ruby版と同じく取得範囲の明細を通知対象とします。[Slackの応答仕様](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/#handling-errors)

### Ruby版への切り戻し

1. 本番Cronを削除し、SSHで flock "$HOME/etc-use-service-scraping/run.lock" true を実行して処理の終了を待ちます。
2. Xserverの最終 before_hash.txt をGitHubの main に反映します。配信結果が不明な通知は先にSlackの履歴と照合します。
3. scraping を再有効化し、次回実行で引き継いだ状態を使うことを確認します。

## ローカルテスト

Linux上でPHP 8.5系のCLIと必要な拡張、Composer 2のPHAR、Python 3、OpenSSL、`flock` を用意します。リポジトリのルートで以下を実行します。`php` がPHP 8.5系を指していることを確認し、必要に応じて `PHP_BINARY` と `COMPOSER_PHAR` のパスを指定します。ETCサービスとSlackの代わりにローカルの試験用サーバーを使います。

```bash
export PHP_BINARY="${PHP_BINARY:-$(command -v php)}"
COMPOSER_PHAR="${COMPOSER_PHAR:-$HOME/.local/bin/composer}"
"$PHP_BINARY" -v
"$PHP_BINARY" "$COMPOSER_PHAR" --working-dir=php install
python3 php/test_job.py
```
