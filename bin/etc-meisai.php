<?php

declare(strict_types=1);

use Bvlion\Etc\Batch;
use Bvlion\Etc\CurlSession;
use Bvlion\Etc\EtcCsvClient;
use Bvlion\Etc\SlackWebhook;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

$codeDirectory = dirname(__DIR__);
$dataDirectory = realpath($argv[1] ?? '');
$shouldCheck = ($argv[2] ?? null) === '--check';
if ($argc < 2 || $argc > 3 || ($argc === 3 && !$shouldCheck)
    || $dataDirectory === false || !is_dir($dataDirectory) || !is_writable($dataDirectory)
    || (fileperms($dataDirectory) & 0077) !== 0
    || preg_match('~(^|/)public_html(/|$)~i', $dataDirectory)
    || $dataDirectory === $codeDirectory || str_starts_with($dataDirectory, $codeDirectory . '/')) {
    fwrite(STDERR, "作業ツリー・公開領域の外にあるデータディレクトリと、必要に応じて --check を指定してください。\n");
    exit(1);
}
if (PHP_MAJOR_VERSION !== 8 || PHP_MINOR_VERSION !== 5
    || !extension_loaded('curl') || !extension_loaded('dom') || !extension_loaded('mbstring')) {
    fwrite(STDERR, "PHP 8.5系のCLIとcurl・dom・mbstring拡張が必要です。\n");
    exit(1);
}
$autoload = $codeDirectory . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Composerの依存関係をインストールしてください。\n");
    exit(1);
}
require $autoload;

$batch = new Batch(
    new EtcCsvClient((new CurlSession(useCookies: true))(...)),
    new SlackWebhook((new CurlSession(timeout: 30))(...)),
    (new CurlSession(timeout: 30))(...),
);
exit($batch->run($dataDirectory, $shouldCheck, getenv(), STDOUT, STDERR));
