<?php

declare(strict_types=1);

namespace Bvlion\Etc;

final readonly class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
        public string $contentType = '',
        public string $headers = '',
        public string $redirect = '',
    ) {
    }
}
