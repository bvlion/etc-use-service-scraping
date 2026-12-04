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

`~/.config/etc-use-service-scraping/check.env` はBash形式で、権限600で管理します。読み込む項目は `USER_ID`、`PASSWORD`、`SLACK_WEBHOOK_URL`、`SUCCESS_CHANNEL`、`SUCCESS_ICON_URL`、`ERROR_CHANNEL`、`ERROR_ICON_URL` です。通知済みの `before_hash.txt` と `logs/` は `$HOME/etc-use-service-scraping` 直下に置きます。稼働前に、最後に通知した明細に対応するSHA-256の1行を `before_hash.txt` として権限600で配置します。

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

配備後は `--check` でCSV取得、保存済みハッシュとの一致、Slack設定の項目を確認できます。このモードはSlackに送信せず、ハッシュを更新しません。現在のCSVにハッシュが含まれない場合は、Slackの履歴と照合します。コード更新が失敗した場合はCronを停止したまま、表示された更新前のコミットIDで上の手順を再実行します。

```bash
/bin/bash "$HOME/etc-use-service-scraping/code/bin/etc-meisai" --check
```

正式運用の定期実行は、mainのスケジュールと同じく分 `11`、他の欄を `*` にします。`/home/サーバーID` を実際のホームディレクトリの絶対パスに置き換えて登録します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

```text
/bin/bash /home/サーバーID/etc-use-service-scraping/code/bin/etc-meisai
```

## 通知と障害対応

確認済み15列の見出しと並び順を持つCSVを対象とします。CSVの出力操作を画面上で特定できない場合は、取得失敗として記録します。

新着がある場合はRuby版と同じ文面でSlackへ送信し、`HTTP 200` と `ok` を確認してから `before_hash.txt` を更新します。受領結果が不明ならハッシュを保持し、通知漏れを避けるため次回も同じ明細を通知対象にします。重複通知は起こり得ます。Slackが切り詰める長さの本文は送信前に失敗として記録し、ハッシュを進めません。通常運用でハッシュが取得範囲から外れた場合は、Ruby版と同じく取得範囲全体が通知対象になります。[SlackのWebhook](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/) · [Slackの本文上限](https://docs.slack.dev/changelog/2018-truncating-really-long-messages/)

`logs/YYYY-MM-DD.jsonl` に日本時間の開始日時、CSV取得・解析の成否、終了コード、安全な失敗理由、所要時間を記録します。日別ファイル内の全記録が90日を過ぎたら毎時実行時に削除します。取得失敗時はSlackへエラー通知を試み、異常終了します。ログファイルを開けない場合は通信前に停止します。成功時は標準出力が空です。定期実行が止まった場合やSlack自体に接続できない場合に備え、XserverのCron結果通知先を設定し、エラー出力が届くことを運用開始時に確認します。

## 開発と依存の更新

PHP 8.5系とComposer 2を使います。PHPUnitの開発依存は本番配備ではインストールしません。試験は通信レスポンスを注入し、実アカウントや検証用HTTPサーバーの設定を必要としません。

```bash
composer install
composer check
```

`composer check` はComposer定義・実行環境・脆弱性情報・PHPUnitをまとめて確認します。GitHub Actionsも同じコマンドを実行します。DependabotはルートのComposerとActionsを監視します。依存更新PRはテスト結果を確認してから、通常のコード更新手順で反映します。PHPとネイティブ拡張はXserverのセキュリティ更新を適用し、8.5系のパッチ番号は固定しません。DomCrawler 7.4 LTSは無効なフォーム項目の修正を含む7.4.22以降を対象にします。[PHPのサポート期間](https://www.php.net/supported-versions.php) · [DomCrawler 7.4.22の変更点](https://symfony.com/blog/symfony-7-4-22-released) · [Composer audit](https://getcomposer.org/doc/03-cli.md#audit)
