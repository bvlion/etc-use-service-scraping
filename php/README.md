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
