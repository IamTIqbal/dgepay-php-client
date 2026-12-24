<?php

/**
 * DGePay PHP SDK — verifyPayment() Tests
 *
 * The HTTP layer is faked by overriding the protected httpPost() seam, so
 * these tests run fully offline and never contact DGePay.
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 */

namespace DgePay\Tests;

use DgePay\DgePay;
use PHPUnit\Framework\TestCase;

class VerifyPaymentTest extends TestCase
{
    protected function makeClient(array $statusResponse): FakeTransportDgePay
    {
        $client = new FakeTransportDgePay([
            'client_id'      => 'test_client_id',
            'client_secret'  => 'test_secret_16ch',
            'client_api_key' => 'test_api_key',
        ]);
        // authenticate() first, then check_transaction_status.
        $client->responses = [
            ['http_code' => 200, 'body' => json_encode(['data' => ['access_token' => 'fake-token']])],
            $statusResponse,
        ];
        return $client;
    }

    protected function statusResponse(array $data, int $httpCode = 200): array
    {
        return ['http_code' => $httpCode, 'body' => json_encode(['data' => $data])];
    }

    protected function successData(array $overrides = []): array
    {
        return array_merge([
            'status_code'    => 3,
            'message'        => 'TRANSACTION SUCCESS',
            'unique_txn_id'  => 'ORDER123',
            'txn_number'     => '46629357',
            'payment_method' => 'bKash',
            'amount'         => 100.50,
        ], $overrides);
    }

    public function testVerifiedSuccess(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData()));

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertTrue($result['verified']);
        $this->assertSame('verified', $result['reason']);
        $this->assertSame('46629357', $result['data']['txn_number']);
    }

    public function testVerifiedSuccessWithStringAmounts(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData(['amount' => '100.5'])));

        $result = $client->verifyPayment('ORDER123', '100.50');

        $this->assertTrue($result['verified']);
    }

    public function testStatusNotSuccess(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData([
            'status_code' => 8,
            'message'     => 'TRANSACTION CANCELLED',
        ])));

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertFalse($result['verified']);
        $this->assertSame('status_not_success', $result['reason']);
    }

    public function testAmountMismatch(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData(['amount' => 10.00])));

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertFalse($result['verified']);
        $this->assertSame('amount_mismatch', $result['reason']);
    }

    public function testAmountMismatchByOnePaisa(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData(['amount' => '100.51'])));

        $result = $client->verifyPayment('ORDER123', '100.50');

        $this->assertFalse($result['verified']);
        $this->assertSame('amount_mismatch', $result['reason']);
    }

    public function testTxnMismatch(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData(['unique_txn_id' => 'OTHER999'])));

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertFalse($result['verified']);
        $this->assertSame('txn_mismatch', $result['reason']);
    }

    public function testGatewayHttpError(): void
    {
        $client = $this->makeClient(['http_code' => 500, 'body' => json_encode(['message' => 'Server error'])]);

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertFalse($result['verified']);
        $this->assertSame('gateway_error', $result['reason']);
        $this->assertNull($result['data']);
    }

    public function testMalformed2xxIsNotSuccess(): void
    {
        // Bare 2xx with an error-shaped body must not verify.
        $client = $this->makeClient(['http_code' => 200, 'body' => json_encode(['error' => ['not found']])]);

        $result = $client->verifyPayment('ORDER123', 100.50);

        $this->assertFalse($result['verified']);
        $this->assertSame('gateway_error', $result['reason']);
    }

    public function testCurrencyMatchAndMismatch(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData(['currency' => 'BDT'])));
        $this->assertTrue($client->verifyPayment('ORDER123', 100.50, 'BDT')['verified']);

        $client = $this->makeClient($this->statusResponse($this->successData(['currency' => 'USD'])));
        $result = $client->verifyPayment('ORDER123', 100.50, 'BDT');
        $this->assertFalse($result['verified']);
        $this->assertSame('currency_mismatch', $result['reason']);
    }

    public function testCurrencyUnverifiableFailsClosed(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData()));

        $result = $client->verifyPayment('ORDER123', 100.50, 'BDT');

        $this->assertFalse($result['verified']);
        $this->assertSame('currency_unverifiable', $result['reason']);
    }

    public function testInvalidExpectedAmountThrows(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData()));

        $this->expectException(\InvalidArgumentException::class);
        $client->verifyPayment('ORDER123', 0);
    }

    public function testEmptyTxnIdThrows(): void
    {
        $client = $this->makeClient($this->statusResponse($this->successData()));

        $this->expectException(\InvalidArgumentException::class);
        $client->verifyPayment('  ', 100.50);
    }
}
