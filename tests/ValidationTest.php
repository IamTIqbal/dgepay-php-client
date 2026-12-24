<?php

/**
 * DGePay PHP SDK — Input Validation Tests
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 */

namespace DgePay\Tests;

use DgePay\DgePay;
use PHPUnit\Framework\TestCase;

class ValidationTest extends TestCase
{
    protected function validConfig(array $overrides = []): array
    {
        return array_merge([
            'client_id'      => 'test_client_id',
            'client_secret'  => 'test_secret_16ch',
            'client_api_key' => 'test_api_key',
        ], $overrides);
    }

    public function testNullConfigValuesThrowInvalidArgumentNotTypeError(): void
    {
        // The Laravel unset-env path: env() returns null.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/client_id/');
        new DgePay(['client_id' => null, 'client_secret' => null, 'client_api_key' => null, 'base_url' => null]);
    }

    public function testWhitespaceOnlyCredentialsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DgePay($this->validConfig(['client_secret' => '   ']));
    }

    public function testHttpBaseUrlRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/https/');
        new DgePay($this->validConfig(['base_url' => 'http://apiv2.dgepay.net/dipon/v3']));
    }

    public function testEmptyBaseUrlRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DgePay($this->validConfig(['base_url' => '']));
    }

    public function testInitiateRejectsNonPositiveAmountWithoutHttp(): void
    {
        $client = new FakeTransportDgePay($this->validConfig());

        foreach ([0, -5, 'abc', null] as $amount) {
            $result = $client->initiatePayment([
                'amount'      => $amount,
                'orderId'     => 'ORDER123',
                'redirectUrl' => 'https://example.com/callback',
            ]);
            $this->assertFalse($result['success'], 'amount ' . var_export($amount, true));
        }
        $this->assertSame([], $client->requestedUrls, 'validation must happen before any HTTP call');
    }

    public function testInitiateRejectsMissingOrUnsafeRedirectUrl(): void
    {
        $client = new FakeTransportDgePay($this->validConfig());

        foreach ([null, '', 'not-a-url', 'http://example.com/callback', 'javascript:alert(1)'] as $url) {
            $result = $client->initiatePayment([
                'amount'      => 100,
                'orderId'     => 'ORDER123',
                'redirectUrl' => $url,
            ]);
            $this->assertFalse($result['success'], 'redirectUrl ' . var_export($url, true));
        }
        $this->assertSame([], $client->requestedUrls);
    }

    public function testInitiateRejectsMissingOrderId(): void
    {
        $client = new FakeTransportDgePay($this->validConfig());

        $result = $client->initiatePayment([
            'amount'      => 100,
            'redirectUrl' => 'https://example.com/callback',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame([], $client->requestedUrls);
    }

    public function testGetTransactionStatusRejectsEmptyIdWithoutHttp(): void
    {
        $client = new FakeTransportDgePay($this->validConfig());

        $result = $client->getTransactionStatus('  ');

        $this->assertFalse($result['success']);
        $this->assertSame([], $client->requestedUrls);
    }

    public function testParseCallbackResultIsRobustToArrayInput(): void
    {
        $client = new DgePay($this->validConfig());

        $result = $client->parseCallbackResult([
            'status_code'   => ['3'],
            'unique_txn_id' => ['ORDER123'],
            'message'       => ['cancel'],
            'metadata'      => 'not-an-array',
        ]);

        $this->assertFalse($result['is_success']);
        $this->assertSame('', $result['unique_txn_id']);
        $this->assertSame([], $result['metadata']);
    }

    public function testParseCallbackResultSuccessAndCancelledAreExclusive(): void
    {
        $client = new DgePay($this->validConfig());

        $result = $client->parseCallbackResult([
            'status_code'   => '3',
            'unique_txn_id' => 'ORDER123',
            'message'       => 'cancel',
        ]);

        $this->assertTrue($result['is_success']);
        $this->assertFalse($result['is_cancelled']);
    }
}
