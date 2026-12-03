# XserverでETC利用明細CSVを検証する

`fetch_csv.php` は、ETC利用照会サービスにログインし、HTTP通信で利用明細CSVを取得するPHP CLIスクリプトです。Xserver上で一度実行し、終了コードと保存されたファイルで結果を確認します。サービスの利用規程に従い、ご自身のアカウントで実行してください。[利用規程](https://www.etc-meisai.jp/rules.html) · [アクセス制限のお知らせ](https://www.etc-meisai.jp/info/251127.html)

## 準備

- PHP 8.2以上のCLIと `curl`・`dom`・`mbstring` 拡張を使います。以下ではPHP 8.4のCLIを例にしています。利用中のサーバーに合わせてコマンドパスを選んでください。[Xserverのコマンドパス一覧](https://www.xserver.ne.jp/manual/man_program_soft.php)
- SSHで接続し、ホームディレクトリの下に作業用ディレクトリとCSV保存先を作ります。両方とも `public_html` とGitリポジトリの外に置きます。[XserverのSSH接続手順](https://www.xserver.ne.jp/manual/man_server_ssh.php)

```bash
mkdir -p "$HOME/etc-csv-check/output"
chmod 700 "$HOME/etc-csv-check" "$HOME/etc-csv-check/output"
```

PRの `php/fetch_csv.php` を `$HOME/etc-csv-check/fetch_csv.php` にSFTPなどで転送します。

```bash
/usr/bin/php8.4 -r 'printf("%s %s\n", PHP_VERSION, PHP_SAPI); foreach (["curl", "dom", "mbstring"] as $name) { if (!extension_loaded($name)) { fwrite(STDERR, "Missing extension: $name\n"); exit(1); } } exit(PHP_VERSION_ID >= 80200 && PHP_SAPI === "cli" ? 0 : 1);'
/usr/bin/php8.4 -l "$HOME/etc-csv-check/fetch_csv.php"
```

## 実行

Bashで次を実行します。ユーザーIDとパスワードは表示されない入力欄で受け取り、この実行にだけ渡します。

```bash
(
  IFS= read -rs -p 'ETC利用照会サービスのユーザーID > ' USER_ID || exit 1
  printf '\n'
  IFS= read -rs -p 'ETC利用照会サービスのパスワード > ' PASSWORD || exit 1
  printf '\n'
  export USER_ID PASSWORD
  /usr/bin/php8.4 "$HOME/etc-csv-check/fetch_csv.php" "$HOME/etc-csv-check/output"
)
status=$?
printf '終了コード %s\n' "$status"
```

終了コード `0` と保存ファイル名が出たら、`output` 内のCSVを確認します。CSVは権限600で保存されます。終了コード `1` の場合は、標準エラーに出た処理段階と理由をIssueに記録してください。認証情報、Cookie、応答の本文、CSVの内容は手元で取り扱います。

| 処理段階 | 失敗した処理 |
| --- | --- |
| `login_page` | ログイン画面の取得または通常のフォームの確認 |
| `login` | 認証送信または認証済み画面の確認 |
| `csv_page` | 認証後の遷移フォーム、CSV出力画面、または出力操作の確認 |
| `csv_download` | CSVの取得、形式の確認、または保存 |

`login 認証済みの画面を確認しました。` はログアウト操作がある画面を確認した時点で出力します。ログインフォームが再表示された場合や認証済み画面を識別できなかった場合は、認証を確認できなかった理由を出力します。CSVが出力画面から直接返る場合、形式の確認と保存も `csv_page` で報告します。アクセス拒否や追加認証の画面が表示された場合は、ETC利用照会サービスの案内に従ってください。

## STEP 2 差分管理とSlack通知

`--notify` を指定すると、CSVはメモリ内で処理し、出力ファイルを作らずに新着明細をSlackへ送ります。指定なしでの取得確認と、保存先を指定するCSV保存も引き続き利用できます。

1. Xserverの作業用ディレクトリに最新版の `fetch_csv.php` を転送し、公開ディレクトリとGitリポジトリの外に差分管理用ディレクトリを作ります。

   ```bash
   mkdir -p "$HOME/etc-csv-check/state"
   chmod 700 "$HOME/etc-csv-check/state"
   ```

2. Ruby版が最後に更新した最新の `before_hash.txt` を差分管理用ディレクトリへ転送し、権限を600にします。GitHub ActionsでRuby版を動かしている場合は、移行直前に `main` の最新版を取得してください。以後のPHP実行では、PHP版が更新したファイルを使います。

   ```bash
   chmod 600 "$HOME/etc-csv-check/state/before_hash.txt"
   ```

   PHP版は既存のハッシュと一致する明細より新しい分を通知します。一致する明細が取得範囲内にない場合は、Ruby版と同様に取得した明細をすべて通知します。Ruby版とPHP版が別々の状態ファイルで本番通知を並行して行うと、同じ明細を通知することがあります。

3. `state/slack.env` を権限600で作り、以下の5項目にRuby版の既存値を設定します。下の例の値は置き換えてください。

   ```bash
   SLACK_WEBHOOK_URL='既存のWebhook URL'
   SUCCESS_CHANNEL='既存の新着通知先'
   SUCCESS_ICON_URL='既存の新着通知アイコンURL'
   ERROR_CHANNEL='既存のエラー通知先'
   ERROR_ICON_URL='既存のエラー通知アイコンURL'
   ```

   既存のWebhookにRuby版と同じ `payload` を送り、通知先とアイコンの設定を引き継ぎます。SlackアプリのWebhookに置き換える場合、通知先やアイコンはSlack側の設定で決まります。[SlackのWebhook仕様](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/)

4. Bashで以下を実行します。Slack設定と認証情報はサブシェル内で読み込みます。

   ```bash
   (
     set -a
     . "$HOME/etc-csv-check/state/slack.env" || exit 1
     set +a
     IFS= read -rs -p 'ETC利用照会サービスのユーザーID > ' USER_ID || exit 1
     printf '\n'
     IFS= read -rs -p 'ETC利用照会サービスのパスワード > ' PASSWORD || exit 1
     printf '\n'
     export USER_ID PASSWORD
     /usr/bin/php8.4 "$HOME/etc-csv-check/fetch_csv.php" --notify "$HOME/etc-csv-check/state"
   )
   status=$?
   printf '終了コード %s\n' "$status"
   ```

新着があるときはSlackから `HTTP 200` と `ok` が返った後に `before_hash.txt` を置き換えます。新着なしなら通知せず、終了コード `0` になります。取得失敗時はエラー通知を試みて終了コード `1` を返します。Slack通知に失敗した場合も終了コード `1` になり、状態は更新されません。Slackの受信後に応答が途絶えた場合は、再実行の前にSlack上で受信状況を確認してください。[Slackの応答仕様](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/#handling-errors)

`before_hash.lock` は同じ状態ファイルへの同時実行を防ぐため再利用します。別の処理が実行中なら、取得や通知を行わずに終了コード `0` を返します。状態の更新に使う `before_hash.txt.pending` は処理後に片付けます。強制終了で残った場合は、次回の実行で片付けます。

## STEP 3 毎時実行と移行

### Xserverへの配置

現在のCron検証では、`$HOME/etc-csv-check` に配置済みのコミット `2087cac` の `php/fetch_csv.php` と `php/run-hourly.sh` を使います。認証情報とSlack設定は、既存の `$HOME/.config/etc-use-service-scraping/check.env` にあるシェル形式の変数を読み込みます。正式運用の配置は下の手順を参照してください。[検証時のコミット](https://github.com/bvlion/etc-use-service-scraping/tree/2087cac081da95c2f5038038b5968b31a0be321a/php)

```bash
chmod 700 "$HOME/etc-csv-check" "$HOME/etc-csv-check/run-hourly.sh"
test -r "$HOME/.config/etc-use-service-scraping/check.env"
command -v flock
/bin/bash -n "$HOME/etc-csv-check/run-hourly.sh"
/usr/bin/php8.4 -l "$HOME/etc-csv-check/fetch_csv.php"
```

### Cronでの取得検証

Xserverのサーバーパネルの「Cron設定」で「Cron設定を追加」を開き、分を `41`、時・日・月・曜日を `*` に設定します。現在のGitHub Actionsの予定時刻（毎時11分）とずらしています。コマンドには次を登録します。`/home/サーバーID` はSSHで `printf '%s\n' "$HOME"` を実行して確認した絶対パスに置き換えます。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

```text
/bin/bash /home/サーバーID/etc-csv-check/run-hourly.sh
```

このコマンドは毎時、認証からCSV取得・解析まで実行します。検証中の本番Slack通知と `before_hash.txt` の更新はRuby版が引き続き担当します。検証用のCSVはメモリ内で処理します。

```bash
cd "$HOME/etc-csv-check"
if [ -f hourly.log.1 ]; then cat hourly.log.1; fi
if [ -f hourly.log ]; then cat hourly.log; fi
```

ログには実行開始日時（日本時間）、実行モード、CSVの成否、終了コードを1行ずつ記録します。`csv=success exit=0` が取得・解析成功です。`csv=success exit=1` は取得後の処理での失敗です。`csv=skipped` や記録のない予定時刻は成功に数えません。`exit=78` の場合は既存の `check.env` を読み込めるか確認します。ログは16 KiBで切り替え、現行と直前の2ファイルを保持します。

正式採用の条件は、日本時間で3日以上に分散した10回以上の連続したCSV取得成功です。Cronの `mode=verify csv=success exit=0` を予定時刻順に確認し、失敗・未実行・スキップがあればそこから数え直します。毎時の成功が続く場合は、3日目にも成功が記録された時点で条件を確認します。

## 正式運用の配置と更新

本番作業はSTEP 3の採用条件を確認した後に行います。`$HOME/etc-csv-check` は検証用です。正式運用では、公開ディレクトリの外に次の構成を用意します。

```text
~/etc-use-service-scraping/
  code/        GitHubから取得したコード
  state/       before_hash.txt と差分管理のロック
  logs/        日本時間の日付ごとの実行ログ
  deploy.lock  Cronとコード更新を同時に実行しないためのロック
  hourly.lock  多重実行防止用のロック
~/.config/etc-use-service-scraping/check.env  既存の認証情報とSlack設定
```

### 初回配置

XserverのSSHで、既存の `check.env` が読めることと、`git`・`flock`・PHP 8.4 CLIが使えることを確認します。既存の設定ファイルはその場所から読み込みます。以下で権限700・600の運用ディレクトリとロックを用意し、コード用のリポジトリを取得します。

```bash
(
  set -eu
  umask 077
  base="$HOME/etc-use-service-scraping"
  test -r "$HOME/.config/etc-use-service-scraping/check.env"
  command -v git
  command -v flock
  /usr/bin/php8.4 -v
  mkdir -p "$base/state" "$base/logs"
  touch "$base/deploy.lock"
  git clone --no-checkout https://github.com/bvlion/etc-use-service-scraping.git "$base/code"
)
```

### 初回のコード反映・以降の更新・コードの切り戻し

`revision` にはGitHubの `main` に反映済みの、動作を確認した完全なコミットIDを指定します。コードの切り戻しでは、直前に使用していたコミットIDを指定して同じ操作を行います。表示される切り替え前後のコミットIDを作業記録に残します。更新前にPHPとBashの構文を確認し、Cronと共通のロックを取ってからコードを切り替えます。[Git switchの仕様](https://git-scm.com/docs/git-switch)

```bash
(
  set -euo pipefail
  base="$HOME/etc-use-service-scraping"
  revision='確認済みの完全なコミットID'
  [[ $revision =~ ^[0-9a-f]{40}$ ]]
  cd "$base/code"
  git fetch origin main
  git merge-base --is-ancestor "$revision" origin/main
  git show "$revision:php/fetch_csv.php" | /usr/bin/php8.4 -l
  git show "$revision:php/run-hourly.sh" | /bin/bash -n
  git rev-parse HEAD
  flock "$base/deploy.lock" git switch --detach "$revision"
  git rev-parse HEAD
)
```

毎時処理は配置済みのコードを使います。更新対象は `code/` 内だけなので、配置後の転送作業、Cronコマンドの変更、認証設定や差分状態の再配置は不要です。コードを切り戻しても、切り戻し直前に確定した `before_hash.txt` とログを引き継ぎます。

### 正式運用のログ

`logs/YYYY-MM-DD.log` に、日本時間の開始日時、動作モード、CSVの成否、終了コード、失敗理由の分類、処理時間（秒）を1行ずつ記録します。`csv=success exit=1` は取得後の処理での失敗です。`reason=slack_failed` はSlack通知の失敗、`reason=login_failed` はログイン判定の失敗を表します。ログは実行時に毎回整理し、全行が90日を過ぎた日別ファイルを自動で削除します。設定値やPHPの生の出力は記録しません。

### 正式運用へ切り替える

1. GitHubの「Actions」で `scraping`（`.github/workflows/scraping.yml`）を無効化し、待機中・実行中の処理の終了を確認します。最後のSlack通知に対応する、最新の `main` の `before_hash.txt` を本番の `state/before_hash.txt` へ転送し、権限600にします。[GitHub Actionsの無効化と再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows)
2. Xserverで以下を実行し、`logs/` に `mode=verify-state csv=success exit=0` が出たことを確認します。不一致の場合はSlackの履歴と照合し、差分の起点を確定してから通知を有効にします。

   ```bash
   base="$HOME/etc-use-service-scraping"
   flock "$base/deploy.lock" env ETC_DATA_DIR="$base" /bin/bash "$base/code/php/run-hourly.sh" --verify-state
   ```

3. Xserverの検証用Cron登録を止め、実行中の検証が終了してから、本番のCronを分 `41`、他の欄を `*` として登録します。`/home/サーバーID` をXserverの `$HOME` の絶対パスに置き換えます。最初の新着で、Slackの通知先・形式と差分状態の更新を確認します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

   ```text
   /usr/bin/flock /home/サーバーID/etc-use-service-scraping/deploy.lock /usr/bin/env ETC_DATA_DIR=/home/サーバーID/etc-use-service-scraping /bin/bash /home/サーバーID/etc-use-service-scraping/code/php/run-hourly.sh --notify
   ```

4. 本番の動作と検証記録の保存を確認した後、`$HOME/etc-csv-check` 内の旧スクリプト、検証ログ、検証用の `state/`、`output/` のCSVを必要に応じて整理します。検証結果を残す場合は、必要なログを手元に退避してから削除します。認証設定と本番データは検証ディレクトリの外にあります。

### Ruby版への切り戻し

1. Xserverの本番Cron登録を削除し、SSHで `flock "$HOME/etc-use-service-scraping/deploy.lock" true` を実行して処理の終了を待ちます。
2. 本番の `state/before_hash.txt` をGitHubの `main` に反映し、`scraping` を停止した状態で反映を確認します。Slackで受信できたか不明な通知は、履歴と照合してからハッシュを引き継ぎます。
3. GitHubの「Actions」で `scraping` を再有効化し、次回実行で引き継いだ状態が使われることを確認します。[GitHub Actionsの再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows#enabling-a-workflow)
