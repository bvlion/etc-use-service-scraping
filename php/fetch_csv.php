<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');

if (PHP_VERSION_ID < 80200 || !extension_loaded('curl') || !extension_loaded('dom')) {
    fwrite(STDERR, "PHP 8.2以上のCLIとcurl・dom拡張が必要です。\n");
    exit(1);
}

$userId = getenv('USER_ID');
$password = getenv('PASSWORD');
if ($userId === false || $userId === '' || $password === false || $password === '') {
    fwrite(STDERR, "認証設定が見つかりません。\n");
    exit(1);
}

$origin = 'https://www2.etc-meisai.jp';
$loginPath = '/etc/R?funccode=1013000000&nextfunc=1013000000';
$exportPath = '/etc/R?funccode=1013000000&nextfunc=1013500000';
$url = $origin . $loginPath;
$referer = '';
$postFields = null;
$stage = 'login_page';
$connection = curl_init();

try {
    curl_setopt_array($connection, [
        CURLOPT_COOKIEFILE => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 75,
        CURLOPT_USERAGENT => 'etc-use-service-scraping-php',
    ]);

    foreach (['login_page', 'login', 'csv_page', 'csv_download'] as $stage) {
        for ($redirects = 0; ; ++$redirects) {
            if (!str_starts_with($url, $origin . '/') || preg_match('/[[:cntrl:]\\\\]/', $url)) {
                throw new UnexpectedValueException('送信先が公式サイトの同一オリジンではありません。');
            }

            curl_setopt_array($connection, [
                CURLOPT_URL => $url,
                CURLOPT_REFERER => $referer,
                CURLOPT_HTTPHEADER => $postFields === null ? [] : [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Origin: ' . $origin,
                ],
            ]);
            if ($postFields === null) {
                curl_setopt($connection, CURLOPT_HTTPGET, true);
            } else {
                curl_setopt($connection, CURLOPT_POSTFIELDS, $postFields);
            }

            $response = curl_exec($connection);
            if ($response === false) {
                throw new UnexpectedValueException('HTTP通信に失敗しました。cURLコード ' . curl_errno($connection));
            }

            $status = curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
            if ($status === 200) {
                break;
            }

            if ($redirects >= 2 || !in_array($status, [301, 302, 303], true)) {
                throw new UnexpectedValueException('想定外のHTTPステータスを受信しました。HTTP ' . $status);
            }

            $referer = $url;
            $url = curl_getinfo($connection, CURLINFO_REDIRECT_URL);
            $postFields = null;
        }

        $headerSize = curl_getinfo($connection, CURLINFO_HEADER_SIZE);
        $body = substr($response, $headerSize);
        if ($stage === 'csv_download') {
            $contentType = (string) curl_getinfo($connection, CURLINFO_CONTENT_TYPE);
            $headers = substr($response, 0, $headerSize);
            $isCsv = preg_match('/^text\/csv(?:;|$)/i', $contentType)
                || preg_match('/^Content-Disposition:[^\r\n]*\.csv(?:["\x27;\s]|$)/im', $headers);
            $headerLine = strtok($body, "\r\n");
            if (!$isCsv || $headerLine === false || preg_match('/^\s*</', $headerLine)
                || count(str_getcsv($headerLine, ',', '"', '')) < 9) {
                throw new UnexpectedValueException('利用明細CSVの形式を確認できませんでした。');
            }

            fwrite(STDOUT, "利用明細CSVの取得を確認しました。\n");
            exit(0);
        }

        $document = new DOMDocument();
        if ($body === '' || !$document->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new UnexpectedValueException('画面のHTMLを読み取れませんでした。');
        }
        $xpath = new DOMXPath($document);
        $referer = $url;
        $formName = 'frm';
        $path = $loginPath;

        if ($stage === 'login_page') {
            $loginForm = $xpath->query('//form[@name="frm"][.//input[@name="risLoginId" and not(@disabled)]
                and .//input[@name="risPassword" and not(@disabled)]
                and .//input[@name="p" and @type="hidden" and not(@disabled)]]')->item(0);
            $loginButton = $loginForm ? $xpath->query('.//input[@name="focusTarget" and not(@disabled)]', $loginForm)->item(0) : null;
            $loginAction = "submitPage('frm','" . $loginPath . "');";
            $hasExtraControls = $loginForm && $xpath->query(
                './/input[not(@type="hidden") and not(@name="risLoginId" or @name="risPassword" or @name="focusTarget")] | .//select | .//textarea',
                $loginForm
            )->length > 0;
            if (!$loginButton || trim($loginButton->getAttribute('onclick')) !== $loginAction || $hasExtraControls) {
                throw new UnexpectedValueException('通常のログインフォームを確認できませんでした。');
            }
        } elseif ($stage === 'login') {
            if ($xpath->query('//input[@name="risLoginId" or @name="risPassword"]')->length > 0
                || !str_contains($body, 'nextfunc=1013500000')) {
                throw new UnexpectedValueException('ログイン後の利用明細CSVへの導線を確認できませんでした。');
            }
            $path = $exportPath;
        } else {
            $link = $xpath->query('/html/body/center/div[2]/ul/li[6]/a')->item(0);
            if (!$link instanceof DOMElement) {
                throw new UnexpectedValueException('Ruby版と同じCSVリンクを確認できませんでした。');
            }

            $path = trim($link->getAttribute('href'));
            $handler = trim($link->getAttribute('onclick'));
            if ($handler === '' && !str_starts_with($path, 'javascript:')) {
                $url = str_starts_with($path, '/') && !str_starts_with($path, '//') ? $origin . $path : $path;
                $postFields = null;
                continue;
            }

            $action = $handler !== '' ? $handler : substr($path, strlen('javascript:'));
            if (!preg_match("~^(?:return\s+)?submit(?:Open)?Page\\(\s*'([A-Za-z0-9_]+)'\s*,\s*'([^']+)'(?:\s*,\s*'[^']*')?\s*\\)\s*;?(?:\s*return false\s*;?)?$~", $action, $matches)) {
                throw new UnexpectedValueException('CSVリンクの送信形式を確認できませんでした。');
            }
            [, $formName, $path] = $matches;
        }

        $form = $xpath->query('//form[@name="' . $formName . '"]')->item(0);
        if (!$form || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new UnexpectedValueException('公式サイト内の送信フォームを確認できませんでした。');
        }

        $fields = [];
        foreach ($xpath->query('.//input[@name and not(@disabled)]', $form) as $input) {
            $type = strtolower($input->getAttribute('type'));
            if (in_array($type, ['button', 'submit', 'reset', 'image', 'file'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }

            $name = $input->getAttribute('name');
            $value = $input->getAttribute('value');
            if ($stage === 'login_page') {
                $value = match ($name) {
                    'risLoginId' => $userId,
                    'risPassword' => $password,
                    default => $value,
                };
            }
            $fields[] = urlencode($name) . '=' . urlencode($value);
        }

        $url = $origin . $path;
        $postFields = implode('&', $fields);
    }
} catch (UnexpectedValueException $error) {
    fwrite(STDERR, $stage . ' ' . $error->getMessage() . "\n");
} catch (Throwable) {
    fwrite(STDERR, $stage . " 処理中に予期しないエラーが発生しました。\n");
}

exit(1);
