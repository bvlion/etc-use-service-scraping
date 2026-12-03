# ETC利用照会サービスの定期取得

PHP 8.5系のCLIを使う、Xserver向けの個人用バッチです。ETC利用明細のCSVから新着を判定してSlackへ通知します。[PHP版の配置・実行・保守手順](php/README.md)

正式移行までは既存のRuby版とGitHub Actionsが本番通知を担当します。移行後にRuby版、関連ワークフロー、移行済みの状態ファイルを撤去します。[移行後の整理](php/README.md#移行完了後の整理)
