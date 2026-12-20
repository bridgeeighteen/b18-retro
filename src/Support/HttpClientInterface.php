<?php

declare(strict_types=1);

namespace B18Retro\Support;

interface HttpClientInterface
{
    /**
     * @param array<string, string> $headers
     * @throws HttpTransportException On network errors or timeouts.
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): HttpResponse;
}
