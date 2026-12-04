<?php

declare(strict_types=1);

namespace Bvlion\Etc;

use UnexpectedValueException;

final class SlackWebhook
{
    public function __construct(private readonly \Closure $request)
    {
    }

    public function send(string $url, string $channel, string $iconUrl, string $message): void
    {
        $payload = http_build_query(['payload' => json_encode([
            'channel' => $channel,
            'text' => $message,
            'icon_url' => $iconUrl,
            'username' => 'ETC 利用明細 scraper',
        ], JSON_THROW_ON_ERROR)], '', '&');
        $response = ($this->request)($url, $payload, ['Content-Type: application/x-www-form-urlencoded']);
        if ($response->status !== 200 || trim($response->body) !== 'ok') {
            throw new UnexpectedValueException('Slack通知の成功を確認できませんでした。');
        }
    }
}
