<?php

declare(strict_types=1);

namespace Bvlion\Etc\Tests;

use Bvlion\Etc\EtcCsvClient;
use Bvlion\Etc\HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class EtcCsvClientTest extends TestCase
{
    private const ORIGIN = 'https://www2.etc-meisai.jp';
    private const LOGIN = '/etc/R?funccode=1013000000&nextfunc=1013000000';
    private const EXPORT = '/etc/R?funccode=1013000000&nextfunc=1013500000';

    public static function routes(): array
    {
        $login = new HttpResponse(200, '<form name="frm"><input name="risLoginId"><input name="risPassword">'
            . '<input name="p" value="token" type="hidden"><input type="button" name="focusTarget"'
            . ' onclick="submitPage(\'frm\',\'' . self::LOGIN . '\');"></form>', 'text/html; charset=x-euc-jp');
        $redirect = new HttpResponse(302, '', redirect: self::ORIGIN . '/signed-in');
        $signedIn = new HttpResponse(200, mb_convert_encoding(
            '<a href="/logout">ログアウト</a><form name="frm"><input type="hidden" name="risPassword" value="old"></form>',
            'EUC-JP',
        ), 'text/html; charset=x-euc-jp');
        $csv = new HttpResponse(200, 'csv contents', 'text/csv');
        $html = static fn (string $body): HttpResponse => new HttpResponse(200, $body, 'text/html; charset=UTF-8');
        $prefix = [$login, $redirect, $signedIn];

        return [
            'direct response' => [[...$prefix, $csv], null, null, null],
            'explicit CSV link' => [[...$prefix, $html('<a href="/file.csv">ファイル</a>'), $csv], null, '/file.csv', null],
            'HTML form' => [[...$prefix, new HttpResponse(200, mb_convert_encoding(
                '<form id="f" action="/wrong" method="get"><select name="期間"><option selected>今月</option></select>'
                . '<fieldset disabled><input name="skip" value="x"></fieldset></form>'
                . '<button type="submit" form="f" formaction="/file" formmethod="post" name="format" value="csv">利用明細CSV出力</button>',
                'EUC-JP',
            ), 'text/html; charset=x-euc-jp'), $csv], null, '/file', ['format' => 'csv', '期間' => '今月']],
            'ETC JavaScript' => [[...$prefix, $html('<form name="download"><input type="hidden" name="period" value="current"></form>'
                . '<a href="#" onclick="submitOpenPage(\'download\',\'/file\',\'self\');">利用明細ＣＳＶ出力</a>'), $csv],
                null, '/file', ['period' => 'current']],
            'unrelated list item' => [[...$prefix, $html('<center><div></div><div><ul>'
                . '<li>1</li><li>2</li><li>3</li><li>4</li><li>5</li><li>'
                . '<a href="/other" onclick="goPage(\'/other\')">別の操作</a></li></ul></div></center>')],
                'CSV出力の表示やリンク', null, null],
            'unrelated action overrides link' => [[...$prefix, $html('<a href="/file.csv" onclick="goPage(\'/other\')">別の操作</a>'
                . '<a href="/other" download="file.csv">利用明細CSV設定</a>')], 'CSV出力の表示やリンク', null, null],
            'foreign redirect' => [[$login, new HttpResponse(302, '', redirect: 'https://example.invalid/')],
                '同一オリジン', null, null],
            'credential preserving redirect' => [[$login, new HttpResponse(307, '', redirect: self::ORIGIN . '/signed-in')],
                'HTTP 307', null, null],
            'access denied' => [[new HttpResponse(403, '')], 'アクセスを拒否', null, null],
            'additional auth' => [[$login, $html('<h2>追加認証</h2>')], '追加認証', null, null],
            'unknown charset' => [[new HttpResponse(200, 'private', 'text/html; charset=private')], '文字コード', null, null],
        ];
    }

    #[DataProvider('routes')]
    public function testRequestSequence(array $responses, ?string $error, ?string $filePath, ?array $parameters): void
    {
        $calls = [];
        $client = new EtcCsvClient(static function (string $url, ?string $body, array $headers, string $referer) use (&$calls, &$responses): HttpResponse {
            $calls[] = [$url, $body, $headers, $referer];
            return array_shift($responses) ?? throw new UnexpectedValueException('Unexpected HTTP request');
        });

        if ($error === null) {
            self::assertSame('csv contents', $client->download('user', 'password'));
            if ($filePath !== null) {
                $last = end($calls);
                self::assertSame(self::ORIGIN . $filePath, $last[0]);
                if ($parameters === null) {
                    self::assertNull($last[1]);
                } else {
                    parse_str(mb_convert_encoding(urldecode($last[1]), 'UTF-8', 'EUC-JP'), $fields);
                    self::assertSame($parameters, $fields);
                }
            }
        } else {
            try {
                $client->download('user', 'password');
                self::fail('取得処理が失敗することを想定していました。');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString($error, $exception->getMessage());
                self::assertStringNotContainsString('private', $exception->getMessage());
            }
        }
        self::assertSame([], $responses);
        self::assertSame([self::ORIGIN . self::LOGIN, null, [], ''], $calls[0]);
        if (isset($calls[1])) {
            self::assertSame(self::ORIGIN . self::LOGIN, $calls[1][0]);
            self::assertStringContainsString('risPassword=password', $calls[1][1]);
            self::assertContains('Origin: ' . self::ORIGIN, $calls[1][2]);
        }
        if (isset($calls[2])) {
            self::assertNull($calls[2][1]);
            self::assertSame([self::ORIGIN . self::EXPORT, ''], array_slice($calls[3], 0, 2));
        }
    }
}
