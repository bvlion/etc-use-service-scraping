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
