<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');

if (PHP_VERSION_ID < 80200 || !extension_loaded('curl') || !extension_loaded('dom') || !extension_loaded('mbstring')) {
    fwrite(STDERR, "PHP 8.2以上のCLIとcurl・dom・mbstring拡張が必要です。\n");
    exit(1);
}

$outputDirectory = null;
$shouldNotify = ($argv[1] ?? null) === '--notify';
$shouldVerify = ($argv[1] ?? null) === '--verify';
$directoryArgument = $shouldNotify || $shouldVerify ? ($argv[2] ?? null) : ($argv[1] ?? null);
if ($argc > ($shouldNotify || $shouldVerify ? 3 : 2) || ($shouldNotify && $directoryArgument === null)) {
    fwrite(STDERR, "保存先、--verify [差分管理用ディレクトリ]、または --notify 差分管理用ディレクトリを指定してください。\n");
    exit(1);
}
if ($directoryArgument !== null) {
    $outputDirectory = realpath($directoryArgument);
    $repository = dirname(__DIR__);
    $isInRepository = (is_dir($repository . '/.git') || is_file($repository . '/.git'))
        && ($outputDirectory === $repository || str_starts_with((string) $outputDirectory, $repository . '/'));
    if ($outputDirectory === false || !is_dir($outputDirectory) || !is_writable($outputDirectory)
        || ((int) fileperms($outputDirectory) & 0077) !== 0 || $isInRepository
        || preg_match('~(^|/)public_html(/|$)~i', $outputDirectory)) {
        fwrite(STDERR, "公開ディレクトリとリポジトリの外に、権限700の保存先を用意してください。\n");
        exit(1);
    }
}
umask(0077);

$userId = getenv('USER_ID');
$password = getenv('PASSWORD');

$origin = 'https://www2.etc-meisai.jp';
$loginPath = '/etc/R?funccode=1013000000&nextfunc=1013000000';
$exportPath = '/etc/R?funccode=1013000000&nextfunc=1013500000';
$url = $origin . $loginPath;
$referer = '';
$postFields = null;
$stage = 'login_page';
$connection = curl_init();
$lock = null;
$pendingPath = null;
$latestDigest = null;
$message = '';
$failure = null;
$beforeHash = null;
$hasStateMatch = false;

try {
    if ($shouldNotify) {
        $stage = 'difference';
        $lock = @fopen($outputDirectory . '/before_hash.lock', 'c');
        if ($lock === false) {
            throw new UnexpectedValueException('差分管理のロックを開けませんでした。');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $isLocked)) {
            if ($isLocked) {
                fwrite(STDOUT, "別の実行が処理中です。\n");
                exit(0);
            }
            throw new UnexpectedValueException('差分管理のロックを取得できませんでした。');
        }
        $pendingPath = $outputDirectory . '/before_hash.txt.pending';
        if ((file_exists($pendingPath) || is_link($pendingPath)) && !@unlink($pendingPath)) {
            throw new UnexpectedValueException('差分管理の一時ファイルを片付けられませんでした。');
        }
    }
    if (($shouldNotify || $shouldVerify) && $outputDirectory !== null) {
        $stage = 'difference';
        $statePath = $outputDirectory . '/before_hash.txt';
        $state = is_file($statePath) && !is_link($statePath) ? @file_get_contents($statePath) : false;
        $beforeHash = $state === false ? '' : trim($state);
        if (!preg_match('/\A[0-9a-f]{64}\z/', $beforeHash)) {
            throw new UnexpectedValueException('既存の before_hash.txt を確認できませんでした。');
        }
    }
    $stage = 'login_page';
    if ($userId === false || $userId === '' || $password === false || $password === '') {
        throw new UnexpectedValueException('認証設定が見つかりません。');
    }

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

            if ($status === 401) {
                throw new UnexpectedValueException('サービスから認証を要求されました。HTTP 401');
            }
            if (in_array($status, [403, 429, 451], true)) {
                throw new UnexpectedValueException('サービスがアクセスを拒否または制限しました。HTTP ' . $status);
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
        $contentType = (string) curl_getinfo($connection, CURLINFO_CONTENT_TYPE);
        if ($stage === 'csv_page' || $stage === 'csv_download') {
            $headers = substr($response, 0, $headerSize);
            $isCsv = preg_match('/^(?:text|application)\/csv(?:;|$)/i', $contentType)
                || preg_match('/^Content-Disposition:[^\r\n]*\.csv(?:["\x27;\s]|$)/im', $headers);
            if ($isCsv) {
                $headerLine = strtok($body, "\r\n");
                if ($headerLine === false || preg_match('/^\s*</', $headerLine)
                    || count(str_getcsv($headerLine, ',', '"', '')) < 9) {
                    throw new UnexpectedValueException('利用明細CSVの形式を確認できませんでした。');
                }

                if ($shouldNotify || $shouldVerify) {
                    break;
                }
                if ($outputDirectory !== null) {
                    $fileName = 'etc-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.csv';
                    $outputPath = $outputDirectory . '/' . $fileName;
                    $output = @fopen($outputPath, 'xb');
                    if ($output === false) {
                        throw new UnexpectedValueException('CSVファイルを作成できませんでした。');
                    }
                    $written = @fwrite($output, $body);
                    $isClosed = @fclose($output);
                    if ($written !== strlen($body) || !$isClosed) {
                        @unlink($outputPath);
                        throw new UnexpectedValueException('CSVファイルを最後まで保存できませんでした。');
                    }
                    fwrite(STDOUT, "利用明細CSVを保存しました。 " . $fileName . "\n");
                } else {
                    fwrite(STDOUT, "利用明細CSVの取得を確認しました。\n");
                }
                exit(0);
            }
        }

        if ($stage === 'csv_download' && !preg_match('~^(?:text/html|application/xhtml\+xml)(?:;|$)~i', $contentType)) {
            throw new UnexpectedValueException('CSVを示す応答ヘッダーを確認できませんでした。');
        }

        $encoding = mb_check_encoding($body, 'UTF-8') ? 'UTF-8' : 'CP932';
        $charsetParameter = '/(?:^|;)\s*charset\s*=\s*([^;]*)/i';
        $charsetName = null;
        if (preg_match($charsetParameter, $contentType, $charset)) {
            $charsetName = $charset[1];
        } elseif ($body !== '') {
            $metadata = new DOMDocument();
            if ($metadata->loadHTML(substr($body, 0, 4096), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                foreach ($metadata->getElementsByTagName('meta') as $meta) {
                    if ($meta->hasAttribute('charset')) {
                        $charsetName = $meta->getAttribute('charset');
                        break;
                    }
                    if (strcasecmp($meta->getAttribute('http-equiv'), 'content-type') === 0
                        && preg_match($charsetParameter, $meta->getAttribute('content'), $charset)) {
                        $charsetName = $charset[1];
                        break;
                    }
                }
            }
        }

        if ($charsetName !== null) {
            $charsetName = trim($charsetName);
            if (preg_match('/\A(["\x27])(.*)\1\z/s', $charsetName, $quotedCharset)) {
                $charsetName = trim($quotedCharset[2]);
            }
            if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,39}\z/', $charsetName)) {
                throw new UnexpectedValueException('画面の文字コード指定が不正です。');
            }

            $encoding = match (strtolower($charsetName)) {
                'shift_jis', 'shift-jis', 'sjis', 'windows-31j', 'cp932' => 'CP932',
                'utf-8', 'utf8' => 'UTF-8',
                'euc-jp', 'euc_jp', 'x-euc-jp' => 'EUC-JP',
                default => throw new UnexpectedValueException('画面の文字コードを確認できませんでした（指定名 ' . $charsetName . '）。'),
            };
        }
        // DOMDocument が変換前の meta の文字コードで本文を再解釈しないようにする。
        $document = new DOMDocument();
        if ($body === '' || !$document->loadHTML(
            '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
                . mb_convert_encoding($body, 'UTF-8', $encoding),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        )) {
            throw new UnexpectedValueException('画面のHTMLを読み取れませんでした。');
        }
        $xpath = new DOMXPath($document);
        $referer = $url;
        $formName = 'frm';
        $path = $loginPath;
        $form = null;
        $submitter = null;
        $isGet = false;

        foreach ($xpath->query('//title | //h1 | //h2 | //h3') as $heading) {
            $label = trim(str_replace('　', ' ', $heading->textContent));
            if (preg_match('/追加認証|二段階認証|二要素認証|本人確認|認証コード|ワンタイムパスワード|パスワード再設定のお願い/u', $label)) {
                throw new UnexpectedValueException('追加認証またはパスワード再設定を求める画面を確認しました。');
            }
            if (preg_match('/アクセス(?:の拒否|拒否|制限|が拒否|が制限)|access denied/iu', $label)) {
                throw new UnexpectedValueException('アクセスの拒否または制限を示す画面を確認しました。');
            }
        }

        if ($stage !== 'login_page' && $xpath->query('//input[(@name="risLoginId" or @name="risPassword")
            and not(translate(@type, "HIDDEN", "hidden")="hidden")]')->length > 0) {
            $reason = $stage === 'login' ? 'ログインフォームが再表示され、認証を確認できませんでした。'
                : 'CSV取得中にログインフォームへ戻りました。';
            throw new UnexpectedValueException($reason);
        }

        if ($stage === 'csv_download') {
            throw new UnexpectedValueException('CSVを示す応答ヘッダーを確認できませんでした。');
        }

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
            $form = $loginForm;
        } elseif ($stage === 'login') {
            // 公式手順の利用明細画面と利用明細検索画面に共通する操作。
            $logoutControl = $xpath->query('//*[self::a[@href or @onclick] or self::button[not(@disabled)]
                or self::input[not(@disabled) and (@type="button" or @type="submit" or @type="image")]]
                [normalize-space(.)="ログアウト" or normalize-space(@value)="ログアウト"
                    or normalize-space(@title)="ログアウト" or normalize-space(@aria-label)="ログアウト"
                    or normalize-space(@alt)="ログアウト" or .//img[normalize-space(@alt)="ログアウト"]]')->item(0);
            if (!$logoutControl instanceof DOMElement) {
                throw new UnexpectedValueException('ログイン後の画面を識別できず、認証を確認できませんでした。');
            }
            fwrite(STDOUT, "login 認証済みの画面を確認しました。\n");

            // Ruby版と同じ送信先を、認証後のフォームから開く。
            $stage = 'csv_page';
            $forms = $xpath->query('//form[@name="frm"]');
            if ($forms->length !== 1) {
                throw new UnexpectedValueException('利用明細CSVの画面へ進むフォームを一意に確認できませんでした。');
            }
            $form = $forms->item(0);
            $path = $exportPath;
        } else {
            $legacyLink = $xpath->query('/html/body/center/div[2]/ul/li[6]/a')->item(0);
            $controls = [];
            foreach ($xpath->query('//a[@href or @onclick] | //button[not(@disabled)]
                | //input[not(@disabled) and (@type="button" or @type="submit")]') as $control) {
                $file = (string) parse_url($control->getAttribute('href'), PHP_URL_PATH);
                if (preg_match('/\.csv$/i', $file) || preg_match('/\.csv$/i', $control->getAttribute('download'))) {
                    $controls[] = $control;
                    continue;
                }

                $labels = [$control->textContent, $control->getAttribute('value'),
                    $control->getAttribute('title'), $control->getAttribute('aria-label')];
                foreach ($xpath->query('.//img[@alt]', $control) as $image) {
                    $labels[] = $image->getAttribute('alt');
                }
                foreach ($labels as $label) {
                    $label = trim(strtr($label, ['Ｃ' => 'C', 'Ｓ' => 'S', 'Ｖ' => 'V', '　' => ' ']));
                    if (preg_match('/^(?:利用)?明細\s*CSV|^CSV(?:\s*(?:出力|ダウンロード))?$/iu', $label)) {
                        $controls[] = $control;
                        break;
                    }
                }
            }

            if (count($controls) > 1) {
                throw new UnexpectedValueException('CSV出力の操作が複数あり、送信先を特定できませんでした。');
            }
            $control = $controls[0] ?? $legacyLink;
            if (!$control instanceof DOMElement) {
                throw new UnexpectedValueException('CSV出力の表示やリンクを確認できませんでした。');
            }

            $path = trim($control->getAttribute('href'));
            $action = trim($control->getAttribute('onclick'));
            if ($action === '' && str_starts_with($path, 'javascript:')) {
                $action = substr($path, strlen('javascript:'));
            }
            if ($action !== '') {
                if (preg_match("~^(?:return\s+)?submit(?:Open)?Page\\(\s*'([A-Za-z0-9_]+)'\s*,\s*'([^']+)'(?:\s*,\s*'[^']*')?\s*\\)\s*;?(?:\s*return false\s*;?)?$~", $action, $matches)) {
                    [, $formName, $path] = $matches;
                } elseif (preg_match("~^(?:return\s+)?goPage\\(\s*'([^']+)'\s*\\)\s*;?(?:\s*return false\s*;?)?$~", $action, $matches)) {
                    $path = $matches[1];
                    $isGet = true;
                } else {
                    throw new UnexpectedValueException('CSV出力の送信形式を確認できませんでした。');
                }
            } elseif ($control->tagName === 'a') {
                $isGet = true;
            } else {
                if (strtolower($control->getAttribute('type')) === 'button') {
                    throw new UnexpectedValueException('CSVボタンの送信形式を確認できませんでした。');
                }

                $formId = $control->getAttribute('form');
                $form = $formId === '' ? $xpath->query('ancestor::form[1]', $control)->item(0)
                    : $document->getElementById($formId);
                if (!$form instanceof DOMElement || $form->tagName !== 'form') {
                    throw new UnexpectedValueException('CSVを送信するフォームを確認できませんでした。');
                }
                $path = $control->hasAttribute('formaction') ? $control->getAttribute('formaction')
                    : $form->getAttribute('action');
                $path = trim($path) !== '' ? trim($path) : $url;
                $method = $control->getAttribute('formmethod') ?: $form->getAttribute('method');
                $isGet = $method === '' || strcasecmp($method, 'get') === 0;
                if (!$isGet && strcasecmp($method, 'post') !== 0) {
                    throw new UnexpectedValueException('CSVフォームの送信方法を確認できませんでした。');
                }
                $submitter = $control;
            }
        }

        if ($path === '' || $path[0] === '#' || str_starts_with($path, '//') || preg_match('/[[:cntrl:]\\\\]/', $path)) {
            throw new UnexpectedValueException('公式サイト内の送信先を確認できませんでした。');
        }
        if (str_starts_with($path, '/')) {
            $url = $origin . $path;
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $path)) {
            $url = $path;
        } else {
            $currentPath = (string) parse_url($url, PHP_URL_PATH);
            $url = $origin . (str_starts_with($path, '?') ? $currentPath : rtrim(dirname($currentPath), '/') . '/') . $path;
        }

        $postFields = null;
        if ($isGet && $form === null) {
            continue;
        }

        $form ??= $xpath->query('//form[@name="' . $formName . '"]')->item(0);
        if (!$form instanceof DOMElement) {
            throw new UnexpectedValueException('公式サイト内の送信フォームを確認できませんでした。');
        }

        $fields = [];
        foreach ($xpath->query('.//*[self::input or self::select or self::textarea][@name and not(@disabled)]', $form) as $input) {
            if ($input->hasAttribute('form') && $input->getAttribute('form') !== $form->getAttribute('id')) {
                continue;
            }
            $type = strtolower($input->getAttribute('type'));
            if (in_array($type, ['button', 'submit', 'reset', 'image', 'file'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }

            $name = $input->getAttribute('name');
            if ($stage !== 'login_page' && in_array($name, ['risLoginId', 'risPassword'], true)) {
                continue;
            }
            $values = [$input->getAttribute('value')];
            if ($input->tagName === 'select') {
                $options = $xpath->query('.//option[not(@disabled) and not(ancestor::optgroup[@disabled])]', $input);
                $selected = [];
                foreach ($options as $option) {
                    if ($option->hasAttribute('selected')) {
                        $selected[] = $option;
                    }
                }
                if (!$input->hasAttribute('multiple')) {
                    $selected = array_slice($selected, -1) ?: ($options->length ? [$options->item(0)] : []);
                }
                $values = [];
                foreach ($selected as $option) {
                    $values[] = $option->hasAttribute('value') ? $option->getAttribute('value') : trim($option->textContent);
                }
            } elseif ($input->tagName === 'textarea') {
                $values = [$input->textContent];
            } elseif (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('value')) {
                $values = ['on'];
            } elseif ($stage === 'login_page') {
                $values = match ($name) {
                    'risLoginId' => [$userId],
                    'risPassword' => [$password],
                    default => $values,
                };
            }
            foreach ($values as $value) {
                $fields[] = urlencode(mb_convert_encoding($name, $encoding, 'UTF-8')) . '='
                    . urlencode(mb_convert_encoding($value, $encoding, 'UTF-8'));
            }
        }
        if ($submitter && $submitter->getAttribute('name') !== '') {
            $fields[] = urlencode(mb_convert_encoding($submitter->getAttribute('name'), $encoding, 'UTF-8')) . '='
                . urlencode(mb_convert_encoding($submitter->getAttribute('value'), $encoding, 'UTF-8'));
        }

        if ($isGet) {
            $url = preg_split('/[?#]/', $url, 2)[0] . '?' . implode('&', $fields);
        } else {
            $postFields = implode('&', $fields);
        }
    }
    $stage = 'difference';
    if (!mb_check_encoding($body, 'SJIS')) {
        throw new UnexpectedValueException('利用明細CSVをShift_JISとして読み取れませんでした。');
    }
    $csv = mb_convert_encoding($body, 'UTF-8', 'SJIS');
    $rows = [];
    $row = [];
    // Ruby CSVと同様に、引用符付きの空文字と値なしを区別する。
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
    array_shift($rows);
    foreach (array_reverse($rows) as $row) {
        if (count($row) < 9 || $row[2] === null || $row[3] === null) {
            throw new UnexpectedValueException('利用明細CSVに必要な列がありません。');
        }
        if ($shouldVerify && $beforeHash === null) {
            continue;
        }
        $detail = '入: ';
        if ($row[0] !== null && $row[1] !== null) {
            $detail .= $row[0] . ' ' . $row[1];
        }
        if ($row[4] !== null) {
            $detail .= ' = ' . $row[4];
        }
        $detail .= "\n出: " . $row[2] . ' ' . $row[3];
        if ($row[5] !== null) {
            $detail .= ' = ' . $row[5];
        }
        $detail .= "\n暫定金額: ";
        if ($row[8] !== null) {
            $detail .= preg_replace('/(\d)(?=(\d{3})+(?!\d))/', '$1,', $row[8]) . ' 円';
        }
        $detail .= "\n";
        $digest = hash('sha256', $detail);
        if ($shouldVerify) {
            $hasStateMatch = $hasStateMatch || $digest === $beforeHash;
            continue;
        }
        if ($digest === $beforeHash) {
            break;
        }
        $message .= $latestDigest === null ? "新しい ETC の利用が確認されました！\n\n" : "\n\n";
        $message .= $detail;
        $latestDigest ??= $digest;
    }
    fwrite(STDOUT, "csv=success\n");
    if ($shouldVerify) {
        if ($beforeHash !== null && !$hasStateMatch) {
            throw new UnexpectedValueException('取得範囲で before_hash.txt と一致する明細を確認できませんでした。');
        }
        exit(0);
    }
    if ($latestDigest === null) {
        fwrite(STDOUT, "新着の利用明細はありません。\n");
        exit(0);
    }

    $pending = @fopen($pendingPath, 'xb');
    if ($pending === false) {
        throw new UnexpectedValueException('差分管理の一時ファイルを作成できませんでした。');
    }
    $written = @fwrite($pending, $latestDigest . "\n");
    $isClosed = @fclose($pending);
    if ($written !== 65 || !$isClosed) {
        throw new UnexpectedValueException('次回の差分判定に使う状態を書き込めませんでした。');
    }
} catch (UnexpectedValueException $error) {
    $failure = $stage . ' ' . $error->getMessage();
} catch (Throwable) {
    $failure = $stage . ' 処理中に予期しないエラーが発生しました。';
}

if ($failure !== null) {
    fwrite(STDERR, $failure . "\n");
}
if (!$shouldNotify) {
    exit(1);
}

try {
    $webhookUrl = getenv('SLACK_WEBHOOK_URL');
    $channel = getenv($failure === null ? 'SUCCESS_CHANNEL' : 'ERROR_CHANNEL');
    $iconUrl = getenv($failure === null ? 'SUCCESS_ICON_URL' : 'ERROR_ICON_URL');
    if ($webhookUrl === false || filter_var($webhookUrl, FILTER_VALIDATE_URL) === false
        || parse_url($webhookUrl, PHP_URL_SCHEME) !== 'https'
        || $channel === false || $iconUrl === false) {
        throw new UnexpectedValueException('Slack通知の設定を確認できませんでした。');
    }
    if ($failure !== null) {
        $message = "取得できなかったためエラーメッセージの確認をお願いいたします(´･ω･`)\n\n" . $failure;
    }
    $webhook = curl_init($webhookUrl);
    curl_setopt_array($webhook, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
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
    $status = curl_getinfo($webhook, CURLINFO_RESPONSE_CODE);
    if ($acknowledgement === false || $status !== 200 || trim($acknowledgement) !== 'ok') {
        throw new UnexpectedValueException('Slack通知の成功を確認できませんでした。');
    }
    if ($failure === null) {
        if (!@rename($pendingPath, $statePath)) {
            throw new UnexpectedValueException('Slack通知後に before_hash.txt を更新できませんでした。');
        }
        fwrite(STDOUT, "新着の利用明細をSlackへ通知し、差分管理の状態を更新しました。\n");
    }
} catch (UnexpectedValueException $error) {
    fwrite(STDERR, 'slack ' . $error->getMessage() . "\n");
    $failure ??= 'slack';
} catch (Throwable) {
    fwrite(STDERR, "slack 通知処理中に予期しないエラーが発生しました。\n");
    $failure ??= 'slack';
} finally {
    if ($pendingPath !== null && file_exists($pendingPath)) {
        @unlink($pendingPath);
    }
    if (is_resource($lock)) {
        fclose($lock);
    }
}

exit($failure === null ? 0 : 1);
