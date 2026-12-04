<?php

declare(strict_types=1);

namespace Bvlion\Etc;

use CurlHandle;
use UnexpectedValueException;

final class CurlSession
{
    private CurlHandle $handle;

    public function __construct(bool $useCookies = false, int $timeout = 75)
    {
        $this->handle = curl_init();
        curl_setopt_array($this->handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'etc-use-service-scraping-php',
        ]);
        if ($useCookies) {
            curl_setopt($this->handle, CURLOPT_COOKIEFILE, '');
        }
    }

    /** @param list<string> $headers */
    public function __invoke(string $url, ?string $body = null, array $headers = [], string $referer = '', ?string $method = null): HttpResponse
    {
        curl_setopt_array($this->handle, [
            CURLOPT_URL => $url,
            CURLOPT_REFERER => $referer,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($body === null) {
            curl_setopt($this->handle, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($this->handle, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($this->handle);
        if ($response === false) {
            throw new UnexpectedValueException('HTTP通信に失敗しました。cURLコード ' . curl_errno($this->handle));
        }

        $headerSize = curl_getinfo($this->handle, CURLINFO_HEADER_SIZE);
        return new HttpResponse(
            curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE),
            substr($response, $headerSize),
            (string) curl_getinfo($this->handle, CURLINFO_CONTENT_TYPE),
            substr($response, 0, $headerSize),
            (string) curl_getinfo($this->handle, CURLINFO_REDIRECT_URL),
        );
    }
}
