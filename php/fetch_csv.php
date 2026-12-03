<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

$dataDirectory = realpath($argv[1] ?? '');
$shouldCheck = ($argv[2] ?? null) === '--check';
$codeDirectory = dirname(__DIR__);
if ($argc < 2 || $argc > 3 || ($argc === 3 && !$shouldCheck)
    || $dataDirectory === false || !is_dir($dataDirectory) || !is_writable($dataDirectory)
    || (fileperms($dataDirectory) & 0077) !== 0
    || preg_match('~(^|/)public_html(/|$)~i', $dataDirectory)
    || $dataDirectory === $codeDirectory || str_starts_with($dataDirectory, $codeDirectory . '/')) {
    fwrite(STDERR, "公開領域・作業ツリーの外にあるデータディレクトリと、必要に応じて --check を指定してください。\n");
    exit(1);
}

$startedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$startedNanoseconds = hrtime(true);
$logDirectory = $dataDirectory . '/logs';
if (!is_dir($logDirectory) && !@mkdir($logDirectory) && !is_dir($logDirectory)) {
    fwrite(STDERR, "ログディレクトリを作成できませんでした。\n");
    exit(1);
}
$logPath = $logDirectory . '/' . $startedAt->format('Y-m-d') . '.jsonl';
$logFile = @fopen($logPath, 'ab');
if ($logFile === false) {
    fwrite(STDERR, "実行ログを開けませんでした。\n");
    exit(1);
}

$stage = 'setup';
$csvResult = 'failure';
$failure = null;
$notificationFailure = null;
$message = '';
$statePath = $dataDirectory . '/before_hash.txt';
$pendingPath = $statePath . '.pending';
try {
    if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 5
        || !extension_loaded('curl') || !extension_loaded('dom') || !extension_loaded('mbstring')) {
        throw new UnexpectedValueException('PHP 8.5系のCLIとcurl・dom・mbstring拡張が必要です。');
    }
    if (getenv('ETC_CONFIG_ERROR') === '1') {
        throw new UnexpectedValueException('check.env を読み込めませんでした。');
    }

    $stage = 'difference';
    $beforeHash = trim((string) @file_get_contents($statePath));
    if (!preg_match('/\A[0-9a-f]{64}\z/', $beforeHash)) {
        throw new UnexpectedValueException('既存の before_hash.txt を読み取れませんでした。');
    }

    $userId = getenv('USER_ID');
    $password = getenv('PASSWORD');
    if ($userId === false || $userId === '' || $password === false || $password === '') {
        $stage = 'login_page';
        throw new UnexpectedValueException('認証設定が見つかりません。');
    }

    $stage = 'setup';
    require __DIR__ . '/vendor/autoload.php';
    require __DIR__ . '/download.php';
    $stage = 'ETC';
    $csv = downloadEtcCsv($userId, $password);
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
    $expectedHeader = [
        '利用年月日（自）', '時分（自）', '利用年月日（至）', '時分（至）', '利用ＩＣ（自）', '利用ＩＣ（至）',
        '割引前料金', 'ＥＴＣ割引額', '通行料金', '還元額適用料金', '後納料金', '車種', '車両番号', 'ＥＣカード番号', '備考',
    ];
    if (array_shift($rows) !== $expectedHeader) {
        throw new UnexpectedValueException('利用明細CSVの見出しが確認済みの形式と一致しません。');
    }
    foreach ($rows as $row) {
        if (count($row) !== count($expectedHeader) || $row[2] === null || $row[3] === null) {
            throw new UnexpectedValueException('利用明細CSVの明細行の列数または必須項目が正しくありません。');
        }
    }
    $csvResult = 'success';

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

    if ($shouldCheck && !$hasStateMatch) {
        throw new UnexpectedValueException('取得範囲に before_hash.txt と一致する明細がありません。');
    }
    if (!$shouldCheck && $latestDigest !== null) {
        if (@file_put_contents($pendingPath, $latestDigest . "\n") !== 65) {
            throw new UnexpectedValueException('次回の差分判定に使う状態を書き込めませんでした。');
        }
        $message = "新しい ETC の利用が確認されました！\n\n" . implode("\n\n", $newDetails);
    }
} catch (UnexpectedValueException $error) {
    $failure = $stage . ' ' . $error->getMessage();
} catch (Throwable) {
    $failure = $stage . ' 予期しないエラーが発生しました。';
}

if (!$shouldCheck && ($message !== '' || ($failure !== null && $stage !== 'setup'))) {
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
$cleanupFailed = !$shouldCheck && file_exists($pendingPath) && !@unlink($pendingPath);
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

$record = json_encode([
    'started_at' => $startedAt->format(DATE_ATOM),
    'mode' => $shouldCheck ? 'check' : 'notify',
    'csv' => $csvResult,
    'exit' => $exitCode,
    'reason' => $failure ?? $notificationFailure,
    'notification_error' => $failure === null ? null : $notificationFailure,
    'elapsed_ms' => intdiv(hrtime(true) - $startedNanoseconds, 1_000_000),
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
$written = @fwrite($logFile, $record);
$isClosed = @fclose($logFile);
if ($written !== strlen($record) || !$isClosed) {
    fwrite(STDERR, "実行ログを書き込めませんでした。\n");
    exit(1);
}
if ($exitCode !== 0) {
    fwrite(STDERR, $record);
} elseif ($shouldCheck) {
    fwrite(STDOUT, $record);
}
exit($exitCode);
