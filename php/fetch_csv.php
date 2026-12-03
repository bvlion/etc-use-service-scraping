<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

$mode = $argv[1] ?? '--verify';
$dataDirectory = realpath($argv[2] ?? '');
if ($argc !== 3 || !in_array($mode, ['--verify', '--verify-state', '--notify'], true)
    || $dataDirectory === false || !is_dir($dataDirectory) || !is_writable($dataDirectory)
    || (fileperms($dataDirectory) & 0077) !== 0
    || preg_match('~(^|/)public_html(/|$)~i', $dataDirectory)
    || $dataDirectory === dirname(__DIR__) || str_starts_with($dataDirectory, dirname(__DIR__) . '/')) {
    fwrite(STDERR, "実行モードと、公開領域・作業ツリーの外にある権限700のデータディレクトリを指定してください。\n");
    exit(1);
}

$startedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$startedNanoseconds = hrtime(true);
$logDirectory = $dataDirectory . '/logs';
if (!is_dir($logDirectory) && !@mkdir($logDirectory) && !is_dir($logDirectory)) {
    fwrite(STDERR, "ログディレクトリを作成できませんでした。\n");
    exit(1);
}

$shouldNotify = $mode === '--notify';
$stage = 'setup';
$csvResult = 'failure';
$failure = null;
$notificationFailure = null;
$exitCode = 0;
$message = '';
$pendingPath = null;
$lock = @fopen($dataDirectory . '/run.lock', 'c');

if ($lock === false) {
    $failure = 'setup 実行ロックを開けませんでした。';
    $exitCode = 1;
} elseif (!flock($lock, LOCK_EX | LOCK_NB, $isBusy)) {
    $csvResult = $isBusy ? 'skipped' : 'failure';
    $failure = $isBusy ? 'setup 別の実行が処理中です。' : 'setup 実行ロックを取得できませんでした。';
    $exitCode = $isBusy ? 75 : 1;
} else {
    try {
        if (PHP_VERSION_ID < 80200 || !extension_loaded('curl') || !extension_loaded('dom') || !extension_loaded('mbstring')) {
            throw new UnexpectedValueException('PHP 8.2以上のCLIとcurl・dom・mbstring拡張が必要です。');
        }
        if (getenv('ETC_CONFIG_ERROR') === '1') {
            throw new UnexpectedValueException('check.env を読み込めませんでした。');
        }

        $beforeHash = null;
        if ($mode !== '--verify') {
            $stage = 'difference';
            $statePath = $dataDirectory . '/state/before_hash.txt';
            $beforeHash = trim((string) @file_get_contents($statePath));
            if (!preg_match('/\A[0-9a-f]{64}\z/', $beforeHash)) {
                throw new UnexpectedValueException('既存の before_hash.txt を読み取れませんでした。');
            }
            if ($shouldNotify) {
                $pendingPath = $statePath . '.pending';
                if ((file_exists($pendingPath) || is_link($pendingPath)) && !@unlink($pendingPath)) {
                    throw new UnexpectedValueException('差分更新の一時ファイルを削除できませんでした。');
                }
            }
        }

        $csv = require __DIR__ . '/download.php';
        $stage = 'csv_parse';
        if (!mb_check_encoding($csv, 'SJIS')) {
            throw new UnexpectedValueException('利用明細CSVをShift_JISとして読み取れませんでした。');
        }

        $csv = mb_convert_encoding($csv, 'UTF-8', 'SJIS');
        $rows = [];
        $row = [];
        // PHPの標準CSV関数は、Rubyが区別する値なしと引用符付き空文字を同じ値にする。
        $fieldPattern = '~\G("[^"]*+(?:""[^"]*+)*+"|[^",\r\n]*)(,|\r\n|\n|\r|\z)~';
        for ($offset = 0, $size = strlen($csv); $offset < $size || $row !== []; ) {
            if (!preg_match($fieldPattern, $csv, $field, 0, $offset)) {
                throw new UnexpectedValueException('利用明細CSVの行を読み取れませんでした。');
            }
            $value = $field[1];
            $row[] = str_starts_with($value, '"') ? str_replace('""', '"', substr($value, 1, -1))
                : ($value === '' ? null : $value);
            $offset += strlen($field[0]);
            if ($field[2] !== ',') {
                $rows[] = $row;
                $row = [];
            }
        }
        if (count(array_shift($rows) ?? []) < 9) {
            throw new UnexpectedValueException('利用明細CSVの見出しに必要な列がありません。');
        }
        foreach ($rows as $row) {
            if (count($row) < 9 || $row[2] === null || $row[3] === null) {
                throw new UnexpectedValueException('利用明細CSVに必要な列がありません。');
            }
        }
        $csvResult = 'success';

        if ($beforeHash !== null) {
            $stage = 'difference';
            $newDetails = [];
            $latestDigest = null;
            $hasStateMatch = false;
            foreach (array_reverse($rows) as $row) {
                $entry = $row[0] !== null && $row[1] !== null ? $row[0] . ' ' . $row[1] : '';
                $exit = $row[2] . ' ' . $row[3];
                $amount = $row[8] === null ? '' : preg_replace('/(\d)(?=(\d{3})+(?!\d))/', '$1,', $row[8]) . ' 円';
                $detail = '入: ' . $entry . ($row[4] === null ? '' : ' = ' . $row[4]) . "\n"
                    . '出: ' . $exit . ($row[5] === null ? '' : ' = ' . $row[5]) . "\n"
                    . '暫定金額: ' . $amount . "\n";
                $digest = hash('sha256', $detail);
                if ($digest === $beforeHash) {
                    $hasStateMatch = true;
                    break;
                }
                $latestDigest ??= $digest;
                $newDetails[] = $detail;
            }

            if ($mode === '--verify-state' && !$hasStateMatch) {
                throw new UnexpectedValueException('取得範囲に before_hash.txt と一致する明細がありません。');
            }
            if ($shouldNotify && $latestDigest !== null) {
                if (@file_put_contents($pendingPath, $latestDigest . "\n") !== 65) {
                    throw new UnexpectedValueException('次回の差分判定に使う状態を書き込めませんでした。');
                }
                $message = "新しい ETC の利用が確認されました！\n\n" . implode("\n\n", $newDetails);
            }
        }
    } catch (UnexpectedValueException $error) {
        $failure = $stage . ' ' . $error->getMessage();
    } catch (Throwable) {
        $failure = $stage . ' 予期しないエラーが発生しました。';
    }

    if ($shouldNotify && ($message !== '' || ($failure !== null && $stage !== 'setup'))) {
        try {
            $webhookUrl = getenv('SLACK_WEBHOOK_URL');
            $channel = getenv($failure === null ? 'SUCCESS_CHANNEL' : 'ERROR_CHANNEL');
            $iconUrl = getenv($failure === null ? 'SUCCESS_ICON_URL' : 'ERROR_ICON_URL');
            if ($webhookUrl === false || !filter_var($webhookUrl, FILTER_VALIDATE_URL)
                || parse_url($webhookUrl, PHP_URL_SCHEME) !== 'https' || $channel === false || $iconUrl === false) {
                throw new UnexpectedValueException('Slack通知の設定を確認できませんでした。');
            }
            if ($failure !== null) {
                $message = "取得できなかったためエラーメッセージの確認をお願いいたします(´･ω･`)\n\n" . $failure;
            }

            $webhook = curl_init($webhookUrl);
            curl_setopt_array($webhook, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_POSTFIELDS => http_build_query(['payload' => json_encode([
                    'channel' => $channel,
                    'text' => $message,
                    'icon_url' => $iconUrl,
                    'username' => 'ETC 利用明細 scraper',
                ], JSON_THROW_ON_ERROR)]),
            ]);
            $acknowledgement = curl_exec($webhook);
            if ($acknowledgement === false || curl_getinfo($webhook, CURLINFO_RESPONSE_CODE) !== 200
                || trim($acknowledgement) !== 'ok') {
                throw new UnexpectedValueException('Slack通知の成功を確認できませんでした。');
            }
            if ($failure === null && !@rename($pendingPath, $statePath)) {
                throw new UnexpectedValueException('Slack通知後に before_hash.txt を更新できませんでした。');
            }
        } catch (UnexpectedValueException $error) {
            $notificationFailure = 'slack ' . $error->getMessage();
        } catch (Throwable) {
            $notificationFailure = 'slack 予期しないエラーが発生しました。';
        }
    }

    $cutoff = $startedAt->modify('-90 days')->format('Y-m-d');
    $cleanupFailed = $pendingPath !== null && file_exists($pendingPath) && !@unlink($pendingPath);
    foreach (glob($logDirectory . '/*.jsonl') ?: [] as $oldLog) {
        $name = basename($oldLog);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\.jsonl\z/', $name) && $name < $cutoff . '.jsonl'
            && !@unlink($oldLog)) {
            $cleanupFailed = true;
        }
    }
    if ($cleanupFailed) {
        $failure ??= 'cleanup 期限切れログまたは一時ファイルを削除できませんでした。';
    }
    $exitCode = $failure === null && $notificationFailure === null ? 0 : 1;
}

$record = json_encode([
    'started_at' => $startedAt->format(DATE_ATOM),
    'mode' => substr($mode, 2),
    'csv' => $csvResult,
    'exit' => $exitCode,
    'reason' => $failure ?? $notificationFailure,
    'notification_error' => $failure === null ? null : $notificationFailure,
    'elapsed_ms' => intdiv(hrtime(true) - $startedNanoseconds, 1_000_000),
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
$logPath = $logDirectory . '/' . $startedAt->format('Y-m-d') . '.jsonl';
if (@file_put_contents($logPath, $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
    fwrite(STDERR, "実行ログを書き込めませんでした。\n");
    exit(1);
}
fwrite($exitCode === 0 ? STDOUT : STDERR, $record);
exit($exitCode);
