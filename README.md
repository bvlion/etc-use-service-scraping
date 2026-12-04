# ETC利用明細をSlackに通知する

XserverのPHP 8.5系で動く個人用の毎時バッチです。ETC利用明細CSVから新着を判定し、Slackに通知します。

- `bin/etc-meisai` は既存の設定を読み込み、PHPを起動します。
- `src/` は取得、CSV・差分判定、Slack通知、実行結果の記録を担当します。
- `tests/` はPHPUnitの試験です。通信先はテストで差し替えます。

## 配置

XserverのSSHで作業します。正式運用は `/usr/bin/php8.5` とネイティブの `curl`・`dom`・`mbstring` を使います。ロック済み依存は `iconv` も必要とします。Git、Bash、配備用Composer 2のPHARを用意し、PHARを `$HOME/.local/bin/composer` に置きます。[Xserverのコマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php) · [Composer公式の入手手順](https://getcomposer.org/download/)

```bash
(
  set -eu
  umask 077
  base="$HOME/etc-use-service-scraping"
  test -r "$HOME/.config/etc-use-service-scraping/check.env"
  mkdir -p "$base"
  chmod 700 "$base"
  git clone --no-checkout https://github.com/bvlion/etc-use-service-scraping.git "$base/code"
)
```

`~/.config/etc-use-service-scraping/check.env` はBash形式で、権限600で管理します。`USER_ID`、`PASSWORD`、`SLACK_WEBHOOK_URL`、`SUCCESS_CHANNEL`、`SUCCESS_ICON_URL`、`ERROR_CHANNEL`、`ERROR_ICON_URL` は既存の設定を使います。

正式運用時に `GITHUB_TOKEN` を同じファイルに追加します。対象をこのリポジトリに限定した fine-grained personal access token を発行し、リポジトリ権限の **Contents** を **Read and write** に設定します。有効期限前に更新してください。この権限は単一ファイルには限定できないため、トークンは専用にし、GitやCIには登録しません。[GitHubのトークン管理](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens)

毎回GitHubの `main` から `before_hash.txt` を読み込みます。Xserverのファイルが消失した場合は、設定とコードを復元するだけで最新のハッシュを使って再開できます。Xserver側には `$HOME/etc-use-service-scraping/logs/` に実行ログを保持します。コードの更新・切り戻しはGitHub上のハッシュに影響しません。

## 初回のコード反映・更新・切り戻し

初回の配置と更新には同じ手順を使います。運用中はXserverサーバーパネルで本番Cronの設定を控えて削除し、実行中の処理が終了するまで待ちます。更新中の手動実行も控えます。

```bash
(
  set -eu
  cd "$HOME/etc-use-service-scraping/code"
  revision='確認済みの完全なコミットID'
  php=/usr/bin/php8.5
  composer="$HOME/.local/bin/composer"
  git fetch origin main
  git merge-base --is-ancestor "$revision" origin/main
  git rev-parse HEAD
  git switch --detach "$revision"
  "$php" "$composer" install --no-dev --no-interaction
  "$php" "$composer" check-platform-reqs --no-dev
  "$php" -l bin/etc-meisai.php
  /bin/bash -n bin/etc-meisai
)
```

配備後は `--check` でCSV取得、GitHubの保存済みハッシュとの一致、Slack設定の項目を確認できます。このモードはSlackに送信せず、GitHubの書き込み権限は検証しません。現在のCSVにハッシュが含まれない場合は、Slackの履歴と照合します。コード更新が失敗した場合はCronを停止したまま、表示された更新前のコミットIDで上の手順を再実行します。

```bash
/bin/bash "$HOME/etc-use-service-scraping/code/bin/etc-meisai" --check
```

正式運用の定期実行は、mainのスケジュールと同じく分 `11`、他の欄を `*` にします。`/home/サーバーID` を実際のホームディレクトリの絶対パスに置き換えて登録します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

```text
/bin/bash /home/サーバーID/etc-use-service-scraping/code/bin/etc-meisai
```

## 通知と障害対応

確認済み15列の見出しと並び順を持つCSVを対象とします。CSVの出力操作を画面上で特定できない場合は、取得失敗として記録します。

新着がある場合は従来と同じ宛先・文面で1通を送り、Slackの `HTTP 200` と `ok` を確認してから、GitHubに `Update before_hash` をコミットします。Slackの受領が不明な場合やGitHubに更新が反映されなかった場合は、次回に同じ明細が通知されることがあります。通常運用でハッシュが取得範囲から外れた場合は、取得範囲全体が通知対象になります。[GitHub Contents API](https://docs.github.com/en/rest/repos/contents#create-or-update-file-contents)

`logs/YYYY-MM-DD.jsonl` に日本時間の開始日時、CSV取得・解析の成否、終了コード、安全な失敗理由、所要時間を記録します。日別ファイル内の全記録が90日を過ぎたら毎時実行時に削除します。取得失敗時はSlackへエラー通知を試み、失敗時は非ゼロ終了します。ログファイルを開けない場合は通信前に停止します。成功時は標準出力が空です。

GitHubの読み取り・更新に失敗した場合は、実行ログの `github` とHTTPステータスで確認します。更新が競合した場合は、GitHubのファイル履歴とSlackの通知履歴を照合してください。GitHubのファイル自体を誤って削除した場合は、履歴から最後に通知済みの版を `main` に戻します。

## 開発と依存の更新

PHP 8.5系とComposer 2を使います。PHPUnitの開発依存は本番配備ではインストールしません。試験は通信レスポンスを注入し、実アカウントや検証用HTTPサーバーの設定を必要としません。

```bash
composer install
composer check
```

`composer check` はComposer定義・実行環境・脆弱性情報・PHPUnitをまとめて確認します。GitHub Actionsも同じコマンドを実行します。DependabotはルートのComposerとActionsを監視します。依存更新PRはテスト結果を確認してから、通常のコード更新手順で反映します。PHPとネイティブ拡張はXserverのセキュリティ更新を適用し、8.5系のパッチ番号は固定しません。DomCrawler 7.4 LTSは無効なフォーム項目の修正を含む7.4.22以降を対象にします。[PHPのサポート期間](https://www.php.net/supported-versions.php) · [DomCrawler 7.4.22の変更点](https://symfony.com/blog/symfony-7-4-22-released) · [Composer audit](https://getcomposer.org/doc/03-cli.md#audit)
