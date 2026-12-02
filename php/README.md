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

STEP 2で使用した `$HOME/etc-csv-check` に、このPRの `php/fetch_csv.php` と `php/run-hourly.sh` をSFTPで配置します。認証情報とSlack設定は、既存の `$HOME/.config/etc-use-service-scraping/check.env` にあるシェル形式の変数を読み込みます。通知モードではSTEP 2と同じ `$HOME/etc-csv-check/state` を使います。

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

### 採用後の切り替え

1. GitHubの「Actions」で既存の `scraping`（`.github/workflows/scraping.yml`）を選び、メニューの「Disable workflow」で停止します。実行中・待機中の実行がすべて終わるまで待ち、最後の実行結果と `main` の `before_hash.txt` の反映を確認します。[GitHub Actionsの無効化と再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows)
2. 最新の `main` から取得した `before_hash.txt` をXserverの `$HOME/etc-csv-check/state/before_hash.txt` に転送し、権限を600にします。最後のSlack通知と状態ファイルが一致していることを確認します。
3. Xserverで `/bin/bash "$HOME/etc-csv-check/run-hourly.sh" --verify-state` を実行し、最新のログが `mode=verify-state csv=success exit=0` であることを確認します。この実行はCSV内に引き継いだハッシュと一致する明細があるか調べます。一致しなければSlackの履歴と突き合わせ、通知を始める前に差分の起点を確定します。
4. GitHub Actionsの停止と状態の引き継ぎが済んだら、Cronの同じ登録のコマンド末尾へ `--notify` を追加します。最初の新着通知で実Slackへの到達、通知先・表示形式、終了コード、状態ファイルの更新を確認します。

```text
/bin/bash /home/サーバーID/etc-csv-check/run-hourly.sh --notify
```

### Ruby版への切り戻し

1. Xserverの通知用Cron登録を削除して新規実行を止め、実行中の処理が終わるのを待ちます。`$HOME/etc-csv-check` で `flock -n hourly.lock true` が成功すれば、毎時実行用スクリプトは動作中ではありません。
2. PHP版が最後に確定した `state/before_hash.txt` をGitHubの `main` の `before_hash.txt` に反映し、`scraping` は停止したまま反映を確認します。Slackが受信したか不明な通知があれば、履歴と照合してからハッシュを引き継ぎます。
3. GitHubの「Actions」の `scraping` で「Enable workflow」を選び、次回実行で引き継いだ状態が使われることを確認します。[GitHub Actionsの再有効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows#enabling-a-workflow)
