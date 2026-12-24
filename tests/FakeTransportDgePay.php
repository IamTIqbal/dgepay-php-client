<?php

/**
 * DGePay PHP SDK — Fake HTTP transport for offline tests.
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 */

namespace DgePay\Tests;

use DgePay\DgePay;

/**
 * Fake transport: queues canned responses, records requested URLs.
 */
class FakeTransportDgePay extends DgePay
{
    /** @var array<int, array{http_code: int, body: string}> */
    public array $responses = [];

    /** @var string[] */
    public array $requestedUrls = [];

    protected function httpPost(string $url, string $body, array $headers): array
    {
        $this->requestedUrls[] = $url;
        if ($this->responses === []) {
            throw new \RuntimeException('FakeTransport: no queued response for ' . $url);
        }
        return array_shift($this->responses);
    }
}

