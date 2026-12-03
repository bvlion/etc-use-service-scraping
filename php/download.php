<?php

declare(strict_types=1);

use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\UriResolver;

function downloadEtcCsv(string $userId, string $password): string
{
    $origin = 'https://www2.etc-meisai.jp';
    $loginPath = '/etc/R?funccode=1013000000&nextfunc=1013000000';
    $exportPath = '/etc/R?funccode=1013000000&nextfunc=1013500000';
    $url = $origin . $loginPath;
    $referer = '';
    $postFields = null;
    $connection = curl_init();

    $stage = 'login_page';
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
                if ($isCsv && !preg_match('/^\s*</', $body)) {
                    return $body;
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
                $charsetName = trim(trim($charsetName), " \t\"'");
                $encoding = match (strtolower($charsetName)) {
                    'shift_jis', 'shift-jis', 'sjis', 'windows-31j', 'cp932' => 'CP932',
                    'utf-8', 'utf8' => 'UTF-8',
                    'euc-jp', 'euc_jp', 'x-euc-jp' => 'EUC-JP',
                    default => throw new UnexpectedValueException('画面の文字コードを確認できませんでした。'),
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
            $path = $loginPath;
            $form = null;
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
                $form = new Form($loginForm, $url, 'POST');
                $form->setValues(['risLoginId' => $userId, 'risPassword' => $password]);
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
                // Ruby版と同じ送信先を、認証後のフォームから開く。
                $stage = 'csv_page';
                $forms = $xpath->query('//form[@name="frm"]');
                if ($forms->length !== 1) {
                    throw new UnexpectedValueException('利用明細CSVの画面へ進むフォームを一意に確認できませんでした。');
                }
                $form = new Form($forms->item(0), $url, 'POST');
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
                        $forms = $xpath->query('//form[@name="' . $formName . '"]');
                        if ($forms->length !== 1) {
                            throw new UnexpectedValueException('CSVを送信するフォームを一意に確認できませんでした。');
                        }
                        $form = new Form($forms->item(0), $url, 'POST');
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

                    $form = new Form($control, $url);
                    if (!in_array($form->getMethod(), ['GET', 'POST'], true)) {
                        throw new UnexpectedValueException('CSVフォームの送信方法を確認できませんでした。');
                    }
                    $isGet = $form->getMethod() === 'GET';
                    $path = $form->getUri();
                }
            }

            if ($path === '' || $path[0] === '#' || str_starts_with($path, '//') || preg_match('/[[:cntrl:]\\\\]/', $path)) {
                throw new UnexpectedValueException('公式サイト内の送信先を確認できませんでした。');
            }
            $url = UriResolver::resolve($path, $url);
            $postFields = null;
            if ($form === null) {
                continue;
            }
            if (!in_array(strtolower($form->getFormNode()->getAttribute('enctype')), ['', 'application/x-www-form-urlencoded'], true)) {
                throw new UnexpectedValueException('フォームの送信形式を確認できませんでした。');
            }

            $values = $form->getValues();
            if ($stage !== 'login_page') {
                unset($values['risLoginId'], $values['risPassword']);
            }
            // DomCrawlerの送信対象を、ETCサイトの文字コードでURLエンコードする。
            $fields = [];
            foreach ($values as $name => $value) {
                $name = urlencode(mb_convert_encoding((string) $name, $encoding, 'UTF-8'));
                foreach ((array) $value as $entry) {
                    $fields[] = $name . '=' . urlencode(mb_convert_encoding($entry, $encoding, 'UTF-8'));
                }
            }

            if ($isGet) {
                $url = preg_split('/[?#]/', $url, 2)[0] . '?' . implode('&', $fields);
            } else {
                $postFields = implode('&', $fields);
            }
        }

        throw new UnexpectedValueException('利用明細CSVを取得できませんでした。');

    } catch (UnexpectedValueException $error) {
        throw new UnexpectedValueException($stage . ' ' . $error->getMessage());
    } catch (Throwable) {
        throw new UnexpectedValueException($stage . ' 通信または画面の処理で予期しないエラーが発生しました。');
    }
}
