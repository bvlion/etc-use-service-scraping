<?php

declare(strict_types=1);

namespace Bvlion\Etc\Tests;

use Bvlion\Etc\Batch;
use Bvlion\Etc\EtcCsvClient;
use Bvlion\Etc\HttpResponse;
use Bvlion\Etc\SlackWebhook;
use Bvlion\Etc\UsageDetails;
use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class BatchTest extends TestCase
{
    private const HEADER = "利用年月日（自）,時分（自）,利用年月日（至）,時分（至）,利用ＩＣ（自）,利用ＩＣ（至）,割引前料金,ＥＴＣ割引額,通行料金,還元額適用料金,後納料金,車種,車両番号,ＥＣカード番号,備考\r\n";
    private const OLD = "入: 2026/12/01 12:00 = 入口\n出: 2026/12/01 13:00 = 出口\n暫定金額: 1,234 円\n";
    private const MIDDLE = "入: \n出: 2026/12/02 10:00 = 第一\r\n出口\n暫定金額: \n";
    private const NEW = "入:  = \n出: 2026/12/02 13:00 = 道路,「中央」\"Ａ\"\n暫定金額:  円\n";
    private const ROWS = "2026/12/01,12:00,2026/12/01,13:00,入口,出口,,,1234,,,,,,\r\n"
        . ",,2026/12/02,10:00,,\"第一\r\n出口\",,,,,,,,,\r\n"
        . ",,2026/12/02,13:00,\"\",\"道路,「中央」\"\"Ａ\"\"\",,,\"\",,,,,,\r\n";
    private const SETTINGS = [
        'USER_ID' => 'private-user',
        'PASSWORD' => 'private-password',
        'SLACK_WEBHOOK_URL' => 'https://example.invalid/private-hook',
        'SUCCESS_CHANNEL' => '#new',
        'SUCCESS_ICON_URL' => 'https://example.invalid/new.png',
        'ERROR_CHANNEL' => '#errors',
        'ERROR_ICON_URL' => 'https://example.invalid/error.png',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/etc-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/logs', 0700);
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory . '/logs') as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory . '/logs');
        foreach (new FilesystemIterator($this->directory) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public static function outcomes(): array
    {
        return [
            'new details' => ['new', false, 0, 'success', '#new', true],
            'unchanged' => ['unchanged', false, 0, 'success', null, false],
            'header alone' => ['empty', false, 0, 'success', null, false],
            'migration check' => ['new', true, 0, 'success', null, false],
            'migration hash absent' => ['unmatched', true, 1, 'success', null, false],
            'migration Slack setup missing' => ['missing Slack config', true, 1, 'success', null, false],
            'malformed CSV' => ['wrong header', false, 1, 'failure', '#errors', false],
            'invalid state' => ['invalid state', false, 1, 'failure', '#errors', false],
            'configuration unavailable' => ['missing config', false, 1, 'failure', null, false],
            'Slack error' => ['Slack error', false, 1, 'success', '#new', false],
            'Slack non-OK success' => ['Slack non-OK', false, 1, 'success', '#new', false],
            'Slack response uncertain' => ['Slack uncertain', false, 1, 'success', '#new', false],
        ];
    }

    #[DataProvider('outcomes')]
    public function testBatch(string $scenario, bool $check, int $exit, string $csvResult, ?string $channel, bool $advances): void
    {
        $before = match ($scenario) {
            'unchanged' => hash('sha256', self::NEW) . "\n",
            'unmatched' => str_repeat('0', 64) . "\n",
            'invalid state' => "invalid\n",
            default => hash('sha256', self::OLD) . "\n",
        };
        $state = $this->directory . '/before_hash.txt';
        file_put_contents($state, $before);
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
        $older = $this->directory . '/logs/' . $today->modify('-91 days')->format('Y-m-d') . '.jsonl';
        $retained = $this->directory . '/logs/' . $today->modify('-90 days')->format('Y-m-d') . '.jsonl';
        touch($older);
        touch($retained);

        $calls = [];
        $messages = [];
        $client = new EtcCsvClient(static function (string $url, ?string $body) use (&$calls, $scenario): HttpResponse {
            $calls[] = [$url, $body];
            return match (count($calls)) {
                1 => new HttpResponse(200, '<form name="frm"><input name="risLoginId"><input name="risPassword">'
                    . '<input type="hidden" name="p" value="private-token"><input name="focusTarget" type="button"'
                    . ' onclick="submitPage(\'frm\',\'/etc/R?funccode=1013000000&nextfunc=1013000000\');"></form>', 'text/html; charset=x-euc-jp'),
                2 => new HttpResponse(200, mb_convert_encoding('<a href="/logout">ログアウト</a><form name="frm"></form>', 'EUC-JP'), 'text/html; charset=x-euc-jp'),
                3 => new HttpResponse(200, mb_convert_encoding(match ($scenario) {
                    'empty' => self::HEADER,
                    'wrong header' => str_repeat('謎,', 14) . "謎\r\n" . self::ROWS,
                    default => self::HEADER . self::ROWS,
                }, 'SJIS'), 'text/csv'),
            };
        });
        $slack = new SlackWebhook(static function (string $url, string $body) use (&$messages, $state, $before, $scenario): HttpResponse {
            self::assertSame(self::SETTINGS['SLACK_WEBHOOK_URL'], $url);
            self::assertSame($before, file_get_contents($state));
            parse_str($body, $parameters);
            $messages[] = json_decode($parameters['payload'], true, flags: JSON_THROW_ON_ERROR);
            return match ($scenario) {
                'Slack error' => new HttpResponse(500, 'private-response'),
                'Slack non-OK' => new HttpResponse(200, 'private-response'),
                'Slack uncertain' => throw new UnexpectedValueException('HTTP通信に失敗しました。cURLコード 52'),
                default => new HttpResponse(200, 'ok'),
            };
        });

        $output = fopen('php://memory', 'w+');
        $error = fopen('php://memory', 'w+');
        $settings = $scenario === 'missing config' ? ['ETC_CONFIG_ERROR' => '1'] : self::SETTINGS;
        if ($scenario === 'missing Slack config') {
            unset($settings['ERROR_CHANNEL']);
        }
        self::assertSame($exit, (new Batch($client, $slack))->run($this->directory, $check, $settings, $output, $error));
        $log = file_get_contents($this->directory . '/logs/' . $today->format('Y-m-d') . '.jsonl');
        $record = json_decode($log, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($csvResult, $record['csv']);
        self::assertSame($exit, $record['exit']);
        self::assertGreaterThanOrEqual(0, $record['elapsed_ms']);
        self::assertSame($exit === 0 ? null : true, $record['reason'] === null ? null : true);
        self::assertStringNotContainsString('private-', $log);
        self::assertStringNotContainsString('道路', $log);
        self::assertFileDoesNotExist($older);
        self::assertFileExists($retained);
        self::assertFileDoesNotExist($state . '.pending');
        self::assertSame($advances ? hash('sha256', self::NEW) . "\n" : $before, file_get_contents($state));
        self::assertSame($channel === null ? [] : [$channel], array_column($messages, 'channel'));
        if ($channel === '#new') {
            self::assertSame([
                'channel' => '#new',
                'text' => "新しい ETC の利用が確認されました！\n\n" . self::NEW . "\n\n" . self::MIDDLE,
                'icon_url' => self::SETTINGS['SUCCESS_ICON_URL'],
                'username' => 'ETC 利用明細 scraper',
            ], $messages[0]);
        } elseif ($channel === '#errors') {
            self::assertStringEndsWith($record['reason'], $messages[0]['text']);
        }
        if ($calls !== []) {
            parse_str($calls[1][1], $login);
            self::assertSame(['risLoginId' => 'private-user', 'risPassword' => 'private-password', 'p' => 'private-token'], $login);
            self::assertSame('', $calls[2][1]);
        }
        self::assertSame($check && $exit === 0 ? strlen($log) : 0, ftell($output));
        self::assertSame($exit === 0 ? 0 : strlen($log), ftell($error));
        fclose($output);
        fclose($error);
    }

    public function testCannotOpenLogBeforeAnyRequest(): void
    {
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
        mkdir($this->directory . '/logs/' . $today->format('Y-m-d') . '.jsonl');
        $calls = 0;
        $request = static function () use (&$calls): HttpResponse {
            ++$calls;
            return new HttpResponse(500, '');
        };
        $output = fopen('php://memory', 'w+');
        $error = fopen('php://memory', 'w+');
        self::assertSame(1, (new Batch(new EtcCsvClient($request), new SlackWebhook($request)))
            ->run($this->directory, false, self::SETTINGS, $output, $error));
        self::assertSame(0, $calls);
        rewind($error);
        self::assertStringContainsString('実行ログを開けません', stream_get_contents($error));
        fclose($output);
        fclose($error);
    }

    public function testOversizedSlackMessageIsNotSent(): void
    {
        $slack = new SlackWebhook(static fn () => self::fail('上限超過時はSlackへ送信しません。'));
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('4万文字');
        $slack->send(self::SETTINGS['SLACK_WEBHOOK_URL'], '#new', '', str_repeat('明', 40001));
    }

    public function testCsvRejectsIncorrectColumnCount(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('列数');
        UsageDetails::parse(mb_convert_encoding(self::HEADER . rtrim(self::ROWS, "\r\n") . ",extra\r\n", 'SJIS'));
    }

    public function testCsvRejectsReorderedHeader(): void
    {
        $columns = explode(',', self::HEADER);
        [$columns[0], $columns[1]] = [$columns[1], $columns[0]];
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('見出し');
        UsageDetails::parse(mb_convert_encoding(implode(',', $columns) . self::ROWS, 'SJIS'));
    }
}
