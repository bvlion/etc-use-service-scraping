# XserverでETC利用明細を定期取得する

PHP 8.5系のCLIでETC利用明細を取得し、既存Ruby版と同じ書式・ハッシュで新着を判定してSlackに通知します。現在のXserver検証はコミット `2087cac` を使い、以下は正式運用の手順です。[検証時の構成](https://github.com/bvlion/etc-use-service-scraping/tree/2087cac081da95c2f5038038b5968b31a0be321a/php) · [ETC利用照会サービスの利用規程](https://www.etc-meisai.jp/rules.html)

## 初回配置

必要なのは `/usr/bin/php8.5`、Bash、Git、配備用のComposer 2です。PHPの直接依存はネイティブの `curl`・`dom`・`mbstring` で、現在のロックでは推移依存として `iconv` も必要です。Composer公式の検証手順でPHARを入手し、`$HOME/.local/bin/composer` に置きます。[Xserverのコマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php) · [Composerの入手手順](https://getcomposer.org/download/)

XserverのSSHで次を実行します。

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

既存の `~/.config/etc-use-service-scraping/check.env` をBashで読み込みます。権限600で管理し、既存の `USER_ID`、`PASSWORD`、`SLACK_WEBHOOK_URL`、`SUCCESS_CHANNEL`、`SUCCESS_ICON_URL`、`ERROR_CHANNEL`、`ERROR_ICON_URL` を引き継ぎます。運用ディレクトリ直下に `before_hash.txt`、`logs/`、Gitの作業ツリー `code/` を置きます。コード更新の対象は `code/` です。

## コードの反映・更新・切り戻し

初回は下のコマンドでコードと依存関係を配置します。運用開始後の更新では、Xserverサーバーパネルで本番Cronの登録内容を控えて登録を削除し、実行中のバッチが終了するまで待ちます。更新中は手動実行も控えます。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

`revision` に `main` の確認済みコミットIDを指定します。切り替え前に表示されるコミットIDは、切り戻しに使います。

```bash
(
  set -eu
  code="$HOME/etc-use-service-scraping/code"
  revision='確認済みの完全なコミットID'
  php=/usr/bin/php8.5
  composer="$HOME/.local/bin/composer"
  cd "$code"
  git fetch origin main
  git merge-base --is-ancestor "$revision" origin/main
  git rev-parse HEAD
  "$php" -r 'if (!extension_loaded("mbstring")) { fwrite(STDERR, "mbstring拡張が必要です。\n"); exit(1); }'
  git switch --detach "$revision"
  "$php" "$composer" --working-dir=php install --no-dev --no-interaction
  "$php" "$composer" --working-dir=php check-platform-reqs --no-dev
  "$php" -l php/fetch_csv.php
  "$php" -l php/download.php
  /bin/bash -n php/run-hourly.sh
)
```

成功したら、更新前と同じ内容でCronを再登録します。失敗した場合はCronを止めたまま、以前のコミットIDで同じ手順を実行します。`composer install` は選んだコミットのロックファイルに従います。設定・通知済みハッシュ・ログは切り替え中も保持されます。PHP要件は `8.5.*` で、パッチ更新を許容します。[Composer install](https://getcomposer.org/doc/03-cli.md#install-i)

## Ruby版からの移行とCron登録

1. 採用判定後に、検証用CronとGitHub Actionsの `scraping` を止め、実行中・待機中の処理が終わるのを待ちます。[GitHub Actionsの無効化](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/disable-and-enable-workflows)
2. 最後のSlack通知に対応する `main` の `before_hash.txt` を本番の `$HOME/etc-use-service-scraping/before_hash.txt` に転送し、権限を600にします。
3. 次のコマンドでCSVを取得し、引き継いだハッシュが今回の明細に含まれるか確認します。この確認では通知とハッシュの更新を行いません。不一致や配信結果が不明な通知があれば、Slackの履歴と照合します。

   ```bash
   /bin/bash "$HOME/etc-use-service-scraping/code/php/run-hourly.sh" --check
   ```

4. XserverのCronに分 `41`、他の欄を `*` として以下を登録します。`/home/サーバーID` は実際のホームディレクトリの絶対パスに置き換えます。最初の新着でSlackの通知先・表示形式・状態更新を確認します。[XserverのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

   ```text
   /bin/bash /home/サーバーID/etc-use-service-scraping/code/php/run-hourly.sh
   ```

Ruby版に切り戻す場合は、本番Cronを削除してバッチの終了を待ち、最終 `before_hash.txt` をGitHubの `main` に反映してから `scraping` を再有効化します。

## 通知とログ

CSVは、Xserverで確認した15列の見出しと列順に一致し、各明細行の列数が揃っている場合に処理します。画面操作が必要な場合は、CSV出力の表示またはCSVファイルへの直接リンクで特定できる操作だけを選びます。特定できない場合は取得失敗として記録します。

新着なしの場合は通知しません。Slackが `HTTP 200` と `ok` を返した後に `before_hash.txt` を更新します。取得に失敗した場合はエラー通知を試み、異常終了します。Slackの受領結果が不明な場合は、通知漏れを避けるためハッシュを保持し、次回も同じ明細を通知対象にします。実際には受領していた場合や受領後のハッシュ保存に失敗した場合は、通知が重複することがあります。通常運用でハッシュが取得範囲にない場合は、Ruby版と同様に取得範囲の明細が通知対象です。[Slackの応答仕様](https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/#handling-errors)

`logs/YYYY-MM-DD.jsonl` に日本時間の実行日時、CSV取得・解析の成否、終了コード、失敗理由、処理時間を記録します。日別ファイルの全記録が90日を過ぎたら、毎時実行時に削除します。認証情報・Cookie・応答本文・利用明細はログに含めません。実行ログを開けない場合は通信を始める前に異常終了します。Cronのエラー出力で確認してください。成功時は標準出力を空にします。

## セキュリティ更新

- **PHPと拡張**　アプリの要件は `8.5.*` です。Xserverが提供する8.5系のセキュリティ更新を適用し、`/usr/bin/php8.5 -v` でCLIに反映されたことを確認します。拡張やリンク先ライブラリは同じ環境の更新に従います。アプリから拡張の版番号を個別に固定する必要はありません。PHP 8.5のセキュリティサポートは2029年12月末までです。終了前に次の対応系列を検証します。[PHPのサポート期間](https://www.php.net/supported-versions.php)
- **Composer依存**　DomCrawlerは無効なフィールドセットの項目を除外する修正を含む7.4.22以降の7.4系を使います。実際の版は `php/composer.lock` に固定します。月1回と脆弱性の通知時に `composer --working-dir=php audit --locked` を実行します。更新する場合は開発環境のPHP 8.5系で `composer --working-dir=php update symfony/dom-crawler --with-all-dependencies` を実行し、監査と下記のテストを通したロックファイルを配備します。PHARのセキュリティ更新もComposer公式手順で適用します。DomCrawler 7.4系列は2029年11月までセキュリティ修正の対象です。[DomCrawlerの修正が入ったリリース](https://symfony.com/blog/symfony-7-4-22-released) · [Symfony 7.4のサポート期間](https://symfony.com/releases/7.4) · [Composer audit](https://getcomposer.org/doc/03-cli.md#audit)

## 移行完了後の整理

PHPの定期取得、実Slackへの新着通知、`before_hash.txt` の更新を確認するまでは、Ruby版へ切り戻せる状態を維持します。撤去はこの確認と移行完了の判断を経て、別の変更として行います。

- `scraper.rb`、`Gemfile`、`Gemfile.lock`、`Intel/`、`M1/`、`.env.local.sample`、引き継ぎ済みのルート `before_hash.txt` を削除します。
- `.github/workflows/scraping.yml` と、そのスケジュールを維持するための `.github/workflows/extend.yml`、Bundler用の `.github/dependabot.yml` を削除します。旧検証ブランチの `PHP STEP 0 verification` も無効化します。この検証を含めて `ENV_BASE64` の用途が残っていないことを確認し、GitHub Actionsのシークレットから削除します。
- ルートの `.gitignore` はRuby専用項目を整理し、明細の誤追加を避ける `*.csv` は残します。`.github/CODEOWNERS` はブランチ保護で必要かを確認します。PHP版のコード・Composer定義・統合テスト・手順書を残します。

移行後の取得スケジューラはXserverのCronです。テストとComposer依存の確認は配備前に開発環境で行います。GitHubではComposerのロックファイルが依存関係グラフに反映され、Dependabotアラートの対象になることを確認します。[Dependabotアラート](https://docs.github.com/en/code-security/concepts/supply-chain-security/dependabot-alerts)

## ローカルテスト

PHP 8.5系と必要な拡張、Composer 2、サポート期間中のPython 3.11以降、OpenSSL、タイムゾーンデータを開発環境に用意し、リポジトリのルートで実行します。Pythonの標準ライブラリでローカルにETC用HTTPサーバーとSlack用TLSサーバーを立て、実際のPHPランチャーを試験します。Python用パッケージの追加は不要です。正式運用のXserverにはテスト用のPythonやOpenSSLコマンドを入れる必要はありません。[PythonのHTTPサーバー](https://docs.python.org/3/library/http.server.html)

```bash
export PHP_BINARY="${PHP_BINARY:-$(command -v php)}"
COMPOSER_PHAR="${COMPOSER_PHAR:-$HOME/.local/bin/composer}"
"$PHP_BINARY" "$COMPOSER_PHAR" --working-dir=php install
python3 php/test_job.py
```
