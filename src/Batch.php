<?php

declare(strict_types=1);

namespace Bvlion\Etc;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use UnexpectedValueException;

final class Batch
{
    public function __construct(
        private readonly EtcCsvClient $client,
        private readonly SlackWebhook $slack,
    ) {
    }

    /**
     * @param array<string, string> $settings
     * @param resource $output
     * @param resource $errorOutput
     */
    public function run(string $dataDirectory, bool $shouldCheck, array $settings, $output, $errorOutput): int
    {
        $startedAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
        $startedNanoseconds = hrtime(true);
        $logDirectory = $dataDirectory . '/logs';
        if (!is_dir($logDirectory) && !@mkdir($logDirectory) && !is_dir($logDirectory)) {
            fwrite($errorOutput, "ログディレクトリを作成できませんでした。\n");
            return 1;
        }
        $logPath = $logDirectory . '/' . $startedAt->format('Y-m-d') . '.jsonl';
        $logFile = @fopen($logPath, 'ab');
        if ($logFile === false) {
            fwrite($errorOutput, "実行ログを開けませんでした。\n");
            return 1;
        }

        $stage = 'setup';
        $csvResult = 'failure';
        $failure = null;
        $notificationFailure = null;
        $message = '';
        $webhookUrl = $settings['SLACK_WEBHOOK_URL'] ?? false;
        $hasWebhookUrl = $webhookUrl !== false && filter_var($webhookUrl, FILTER_VALIDATE_URL)
            && parse_url($webhookUrl, PHP_URL_SCHEME) === 'https';
        $statePath = $dataDirectory . '/before_hash.txt';
        $pendingPath = $statePath . '.pending';
        try {
            if (($settings['ETC_CONFIG_ERROR'] ?? false) === '1') {
                throw new UnexpectedValueException('check.env を読み込めませんでした。');
            }

            $stage = 'difference';
            $beforeHash = trim((string) @file_get_contents($statePath));
            if (!preg_match('/\A[0-9a-f]{64}\z/', $beforeHash)) {
                throw new UnexpectedValueException('既存の before_hash.txt を読み取れませんでした。');
            }

            $userId = $settings['USER_ID'] ?? false;
            $password = $settings['PASSWORD'] ?? false;
            if ($userId === false || $userId === '' || $password === false || $password === '') {
                $stage = 'login_page';
                throw new UnexpectedValueException('認証設定が見つかりません。');
            }

            $stage = 'ETC';
            $csv = $this->client->download($userId, $password);
            $stage = 'csv_parse';
            $rows = UsageDetails::parse($csv);
            $csvResult = 'success';

            $stage = 'difference';
            ['latestDigest' => $latestDigest, 'hasStateMatch' => $hasStateMatch, 'message' => $newMessage]
                = UsageDetails::difference($rows, $beforeHash);

            if ($shouldCheck && !$hasStateMatch) {
                throw new UnexpectedValueException('取得範囲に before_hash.txt と一致する明細がありません。');
            }
            if ($shouldCheck && (!$hasWebhookUrl || !isset(
                $settings['SUCCESS_CHANNEL'], $settings['SUCCESS_ICON_URL'],
                $settings['ERROR_CHANNEL'], $settings['ERROR_ICON_URL'],
            ))) {
                $stage = 'slack';
                throw new UnexpectedValueException('Slack通知の設定を確認できませんでした。');
            }
            if (!$shouldCheck && $latestDigest !== null) {
                if (@file_put_contents($pendingPath, $latestDigest . "\n") !== 65) {
                    throw new UnexpectedValueException('次回の差分判定に使う状態を書き込めませんでした。');
                }
                $message = $newMessage;
            }
        } catch (UnexpectedValueException $error) {
            $failure = $stage . ' ' . $error->getMessage();
        } catch (Throwable) {
            $failure = $stage . ' 予期しないエラーが発生しました。';
        }

        if (!$shouldCheck && ($message !== '' || ($failure !== null && $stage !== 'setup'))) {
            try {
                $channel = $settings[$failure === null ? 'SUCCESS_CHANNEL' : 'ERROR_CHANNEL'] ?? false;
                $iconUrl = $settings[$failure === null ? 'SUCCESS_ICON_URL' : 'ERROR_ICON_URL'] ?? false;
                if (!$hasWebhookUrl || $channel === false || $iconUrl === false) {
                    throw new UnexpectedValueException('Slack通知の設定を確認できませんでした。');
                }
                if ($failure !== null) {
                    $message = "取得できなかったためエラーメッセージの確認をお願いいたします(´･ω･`)\n\n" . $failure;
                }

                $this->slack->send($webhookUrl, $channel, $iconUrl, $message);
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
            fwrite($errorOutput, "実行ログを書き込めませんでした。\n");
            return 1;
        }
        if ($exitCode !== 0) {
            fwrite($errorOutput, $record);
        } elseif ($shouldCheck) {
            fwrite($output, $record);
        }
        return $exitCode;
    }
}
