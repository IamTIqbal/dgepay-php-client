<?php

/**
 * DGePay PHP SDK
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 * @license   MIT
 */

namespace DgePay;

/**
 * DgePay Payment Gateway SDK for PHP
 *
 * Handles authentication, payment initiation, transaction status checks,
 * signature generation, AES-128-ECB payload encryption, and callback decryption
 * for the DGePay Payment Gateway API v3.
 *
 * @see https://apiv2.dgepay.net/dipon/v3
 */
class DgePay
{
    protected string $clientId;
    protected string $clientSecret;
    protected string $apiKey;
    protected string $baseUrl;

    /** @var callable|null Custom logger callback: function(string $level, string $message, array $context) */
    protected $logger = null;

    /**
     * @param array $config {
     *     @type string $client_id      Your DGePay client ID
     *     @type string $client_secret  Your DGePay client secret (also used as AES key)
     *     @type string $client_api_key Your DGePay API key (used for HMAC signature)
     *     @type string $base_url       API base URL (default: https://apiv2.dgepay.net/dipon/v3)
     * }
     */
    public function __construct(array $config)
    {
        // Config values may be null (e.g. unset Laravel env vars). Validate
        // types explicitly so callers get a clear InvalidArgumentException
        // instead of a TypeError from the typed properties.
        $required = ['client_id', 'client_secret', 'client_api_key'];
        $missing  = [];
        foreach ($required as $key) {
            if (! isset($config[$key]) || ! is_string($config[$key]) || trim($config[$key]) === '') {
                $missing[] = $key;
            }
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException(
                'DGePay: missing or empty required config value(s): ' . implode(', ', $missing) . '.'
            );
        }

        $this->clientId     = trim($config['client_id']);
        $this->clientSecret = $config['client_secret'];
        $this->apiKey       = $config['client_api_key'];

        $baseUrl = $config['base_url'] ?? 'https://apiv2.dgepay.net/dipon/v3';
        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            throw new \InvalidArgumentException('DGePay: base_url must be a non-empty https URL.');
        }
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts   = parse_url($baseUrl);
        // Credentials are sent to this URL, so plain http is never acceptable.
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new \InvalidArgumentException('DGePay: base_url must be a valid https URL.');
        }
        $this->baseUrl = $baseUrl;
    }

    /**
     * Set a custom logger callback.
     *
     * @param callable $logger function(string $level, string $message, array $context): void
     */
    public function setLogger(callable $logger): self
    {
        $this->logger = $logger;
        return $this;
    }

    // ─────────────────────────────────────────────────────────────
    // Authentication
    // POST /payment_gateway/authenticate
    // ─────────────────────────────────────────────────────────────

    /**
     * Authenticate with DGePay and obtain a JWT access token.
     *
     * Uses HTTP Basic Auth (base64 of client_id:client_secret) and sends
     * client_id + client_secret in the POST body.
     *
     * @return array{success: bool, access_token?: string, message?: string}
     */
    public function authenticate(): array
    {
        try {
            $basicAuth = base64_encode($this->clientId . ':' . $this->clientSecret);

            $response = $this->httpPost(
                $this->baseUrl . '/payment_gateway/authenticate',
                json_encode([
                    'client_id'     => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ]),
                [
                    'Authorization: Basic ' . $basicAuth,
                    'Content-Type: application/json',
                ]
            );

            $data = json_decode($response['body'], true) ?? [];

            $token = $data['data']['access_token'] ?? null;
            if ($response['http_code'] < 200 || $response['http_code'] >= 300 || ! is_string($token) || $token === '') {
                $this->log('warning', 'Authentication failed', ['status' => $response['http_code']]);
                return ['success' => false, 'message' => $this->extractErrorMessage($data, 'DGePay authentication failed.')];
            }

            return [
                'success'      => true,
                'access_token' => $token,
            ];
        } catch (\Throwable $e) {
            $this->log('error', 'Authentication exception', ['error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'Could not connect to DGePay.'];
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Initiate Payment
    // POST /payment_gateway/initiate_payment
    // ─────────────────────────────────────────────────────────────

    /**
     * Initiate a payment with DGePay.
     *
     * Authenticates, builds payload, generates HMAC signature, encrypts body
     * with AES-128-ECB, and sends the request.
     *
     * @param array $paymentData {
     *     @type float  $amount                Required. Payment amount.
     *     @type string $redirectUrl           Required. URL to redirect after payment.
     *     @type string $orderId               Required. Your unique transaction/order ID.
     *     @type string $description           Optional. Payment note/description.
     *     @type string $payment_method        Optional. Force a specific method (bKash, Nagad, etc.).
     *     @type string $customer_token        Optional. Returning customer token.
     *     @type string $payee_information     Optional. Payee info.
     *     @type string $unique_user_reference Optional. Unique user identifier.
     *     @type array  $meta_data             Optional. Custom fields (custom_field_1..3).
     * }
     *
     * @return array{success: bool, payment_url?: string, transaction_id?: string, message?: string}
     */
    public function initiatePayment(array $paymentData): array
    {
        $validationError = $this->validateInitiateData($paymentData);
        if ($validationError !== null) {
            return ['success' => false, 'message' => $validationError];
        }

        try {
            $auth = $this->authenticate();
            if (! $auth['success']) {
                return $auth;
            }

            $payload = [
                'amount'                => (float) $paymentData['amount'],
                'customer_token'        => $paymentData['customer_token'] ?? null,
                'note'                  => $paymentData['description'] ?? 'Payment',
                'payee_information'     => $paymentData['payee_information'] ?? null,
                'payment_method'        => $paymentData['payment_method'] ?? null,
                'redirect_url'          => trim((string) $paymentData['redirectUrl']),
                'unique_txn_id'         => trim((string) $paymentData['orderId']),
                'meta_data'             => $paymentData['meta_data'] ?? null,
                'unique_user_reference' => $paymentData['unique_user_reference'] ?? null,
            ];

            $signature     = $this->generateSignature($payload);
            $encryptedBody = $this->encryptPayload($payload);

            $response = $this->httpPost(
                $this->baseUrl . '/payment_gateway/initiate_payment',
                $encryptedBody,
                [
                    'Authorization: Bearer ' . $auth['access_token'],
                    'Signature: ' . $signature,
                    'Content-Type: application/json',
                ]
            );

            $data = json_decode($response['body'], true) ?? [];

            $webviewUrl = $data['data']['webview_url'] ?? null;
            if ($response['http_code'] < 200 || $response['http_code'] >= 300 || ! is_string($webviewUrl) || $webviewUrl === '') {
                $this->log('warning', 'Initiate payment failed', ['status' => $response['http_code']]);
                return [
                    'success' => false,
                    'message' => $this->extractErrorMessage($data, 'Failed to initiate DGePay payment.'),
                ];
            }

            return [
                'success'        => true,
                'payment_url'    => $webviewUrl,
                'transaction_id' => $data['data']['unique_txn_id'] ?? trim((string) $paymentData['orderId']),
            ];
        } catch (\Throwable $e) {
            $this->log('error', 'Initiate payment exception', ['error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'Could not connect to DGePay.'];
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Check Transaction Status
    // POST /payment_gateway/check_transaction_status
    // ─────────────────────────────────────────────────────────────

    /**
     * Check the status of a transaction.
     *
     * @param string $uniqueTxnId The unique_txn_id used when initiating payment.
     *
     * @return array{success: bool, data?: array, message?: string}
     *
     * Response data on success:
     *   - status_code: 3 = success, 8 = cancelled
     *   - message: "TRANSACTION SUCCESS" or "TRANSACTION CANCELLED"
     *   - txn_number: Gateway transaction number
     *   - payment_method: "bKash", "Nagad", etc.
     *   - amount: Payment amount
     *   - unique_txn_id: Your original order ID
     *   - third_party_txn_number: MFS provider transaction ID
     *   - metadata: Your custom fields
     */
    public function getTransactionStatus(string $uniqueTxnId): array
    {
        if (trim($uniqueTxnId) === '') {
            return ['success' => false, 'message' => 'DGePay: unique_txn_id is required.'];
        }
        $uniqueTxnId = trim($uniqueTxnId);

        try {
            $auth = $this->authenticate();
            if (! $auth['success']) {
                return $auth;
            }

            $payload       = ['unique_txn_id' => $uniqueTxnId];
            $signature     = $this->generateSignature($payload);
            $encryptedBody = $this->encryptPayload($payload);

            $response = $this->httpPost(
                $this->baseUrl . '/payment_gateway/check_transaction_status',
                $encryptedBody,
                [
                    'Authorization: Bearer ' . $auth['access_token'],
                    'Signature: ' . $signature,
                    'Content-Type: application/json',
                ]
            );

            $data = json_decode($response['body'], true) ?? [];

            if ($response['http_code'] < 200 || $response['http_code'] >= 300) {
                $this->log('warning', 'Status check failed', ['unique_txn_id' => $uniqueTxnId, 'status' => $response['http_code']]);
                return [
                    'success' => false,
                    'message' => $this->extractErrorMessage($data, 'Failed to check payment status.'),
                ];
            }

            // A bare 2xx is not proof of anything: only report success when
            // the payload actually carries a transaction status.
            $payload = is_array($data['data'] ?? null) ? $data['data'] : $data;
            if (! is_array($payload) || ! isset($payload['status_code']) || ! is_scalar($payload['status_code'])) {
                $this->log('warning', 'Status check returned unexpected payload', [
                    'unique_txn_id' => $uniqueTxnId,
                    'status'        => $response['http_code'],
                ]);
                return [
                    'success' => false,
                    'message' => $this->extractErrorMessage($data, 'DGePay returned an unexpected status response.'),
                ];
            }

            return ['success' => true, 'data' => $payload];
        } catch (\Throwable $e) {
            $this->log('error', 'Status check exception', ['error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'Could not connect to DGePay.'];
        }
    }

    /**
     * Verify a payment server-to-server before crediting an order.
     *
     * This encapsulates the checks every callback handler must run: the
     * browser callback (encrypted or plain) is unauthenticated, so success
     * may only be credited when DGePay's API confirms it. A payment is
     * verified only when ALL of the following hold:
     *   - getTransactionStatus() succeeds,
     *   - the verified status_code is a success status,
     *   - the verified unique_txn_id matches $uniqueTxnId, and
     *   - the verified amount equals $expectedAmount (compared in minor
     *     units / paisa, so float representation cannot cause a mismatch).
     *
     * If $expectedCurrency is given, the verified payload must also carry a
     * matching currency; if the gateway response has no currency field the
     * payment is reported unverified (reason "currency_unverifiable")
     * rather than silently skipping the check.
     *
     * Only branch on 'verified' === true to credit an order, and record
     * only the verified 'data' (txn_number, payment_method, amount) — never
     * callback parameters.
     *
     * @param string          $uniqueTxnId      The unique_txn_id you stored for the order.
     * @param float|int|string $expectedAmount  The amount YOU stored for that order.
     * @param string|null     $expectedCurrency Optional currency code (e.g. "BDT").
     *
     * @return array{verified: bool, reason: string, message: string, data: array|null}
     *         reason is one of: verified, gateway_error, status_not_success,
     *         txn_mismatch, amount_mismatch, currency_mismatch,
     *         currency_unverifiable.
     *
     * @throws \InvalidArgumentException On empty txn id or non-positive expected amount
     *                                   (programmer error; fails closed).
     */
    public function verifyPayment(string $uniqueTxnId, float|int|string $expectedAmount, ?string $expectedCurrency = null): array
    {
        if (trim($uniqueTxnId) === '') {
            throw new \InvalidArgumentException('DGePay: unique_txn_id is required to verify a payment.');
        }
        $expectedMinor = self::toMinorUnits($expectedAmount);
        if ($expectedMinor === null || $expectedMinor <= 0) {
            throw new \InvalidArgumentException('DGePay: expected amount must be a positive number.');
        }
        $uniqueTxnId = trim($uniqueTxnId);

        $status = $this->getTransactionStatus($uniqueTxnId);
        if (($status['success'] ?? false) !== true || ! is_array($status['data'] ?? null)) {
            return [
                'verified' => false,
                'reason'   => 'gateway_error',
                'message'  => is_string($status['message'] ?? null) ? $status['message'] : 'Could not verify payment with DGePay.',
                'data'     => null,
            ];
        }

        $verified = $status['data'];

        if (! self::isSuccessStatus((string) ($verified['status_code'] ?? ''))) {
            return [
                'verified' => false,
                'reason'   => 'status_not_success',
                'message'  => 'DGePay did not confirm a successful payment.',
                'data'     => $verified,
            ];
        }

        if ((string) ($verified['unique_txn_id'] ?? '') !== $uniqueTxnId) {
            return [
                'verified' => false,
                'reason'   => 'txn_mismatch',
                'message'  => 'Verified unique_txn_id does not match the order.',
                'data'     => $verified,
            ];
        }

        $verifiedMinor = self::toMinorUnits($verified['amount'] ?? null);
        if ($verifiedMinor === null || $verifiedMinor !== $expectedMinor) {
            return [
                'verified' => false,
                'reason'   => 'amount_mismatch',
                'message'  => 'Verified amount does not match the stored order amount.',
                'data'     => $verified,
            ];
        }

        if ($expectedCurrency !== null && trim($expectedCurrency) !== '') {
            $verifiedCurrency = $verified['currency'] ?? null;
            if (! is_string($verifiedCurrency) || $verifiedCurrency === '') {
                return [
                    'verified' => false,
                    'reason'   => 'currency_unverifiable',
                    'message'  => 'DGePay status response carries no currency to verify against.',
                    'data'     => $verified,
                ];
            }
            if (strcasecmp($verifiedCurrency, trim($expectedCurrency)) !== 0) {
                return [
                    'verified' => false,
                    'reason'   => 'currency_mismatch',
                    'message'  => 'Verified currency does not match the expected currency.',
                    'data'     => $verified,
                ];
            }
        }

        return [
            'verified' => true,
            'reason'   => 'verified',
            'message'  => 'Payment verified with DGePay.',
            'data'     => $verified,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Callback Handling
    // ─────────────────────────────────────────────────────────────

    /**
     * Decrypt the encrypted callback data from DGePay.
     *
     * DGePay redirects to your redirect_url with ?data=<AES-encrypted-base64>.
     *
     * IMPORTANT: PHP's query string parsing converts '+' to spaces.
     * You MUST restore '+' characters before calling this method:
     *
     *     $rawData = str_replace(' ', '+', $_GET['data']);
     *     $result  = $dgepay->decryptCallbackData($rawData);
     *
     * @param string $encryptedData The base64-encoded AES-encrypted callback data.
     *
     * @return array|null Decoded callback data or null on failure.
     *
     * Callback data structure:
     *   - status_code:  3 = success, 8 = cancelled
     *   - message:      "TRANSACTION SUCCESS" or "TRANSACTION CANCELLED"
     *   - unique_txn_id: Your original order ID
     *   - txn_number:   Gateway transaction number
     *   - txn_id:       DGePay internal transaction ID
     *   - payment_method: "bKash", "Nagad", etc.
     *   - amount:       Payment amount
     *   - created_date: Unix timestamp
     *   - third_party_txn_number: MFS provider transaction ID
     *   - customer_token: Returning customer token (if applicable)
     *   - metadata:     Your custom fields {custom_field_1, custom_field_2, custom_field_3}
     */
    public function decryptCallbackData(string $encryptedData): ?array
    {
        try {
            // Try 1: input is base64 — let openssl_decrypt handle base64 decoding
            $decrypted = openssl_decrypt($encryptedData, 'AES-128-ECB', $this->clientSecret, 0);

            // Try 2: manually base64-decode first, then decrypt raw
            if ($decrypted === false) {
                $decoded = base64_decode($encryptedData, true);
                if ($decoded !== false) {
                    $decrypted = openssl_decrypt($decoded, 'AES-128-ECB', $this->clientSecret, OPENSSL_RAW_DATA);
                }
            }

            if ($decrypted === false || $decrypted === null) {
                $this->log('warning', 'Callback decryption failed', [
                    'data_length' => strlen($encryptedData),
                ]);
                return null;
            }

            $parsed = json_decode($decrypted, true);
            return is_array($parsed) ? $parsed : null;
        } catch (\Throwable $e) {
            $this->log('warning', 'Callback decryption exception', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Parse callback data and determine the payment outcome.
     *
     * Handles both encrypted (?data=...) and plain query-param callbacks.
     *
     * SECURITY WARNING: This result must NEVER be trusted on its own.
     * This method only reads the parameters it is given. It does not
     * authenticate them. The callback reaches your server through the
     * customer's browser, and a plain (non-encrypted) query-param callback
     * is not signed, so anyone can construct one that reports success.
     *
     * In particular 'is_success' is UNAUTHENTICATED: anyone can construct a
     * plain callback that sets it. Before crediting an order, marking it
     * paid, or granting access, you MUST confirm the payment
     * server-to-server with verifyPayment($uniqueTxnId, $storedAmount),
     * which checks the status, unique_txn_id, and amount for you, and only
     * proceed when it returns 'verified' === true. Record only the verified
     * response data (txn_number, payment_method, amount), not the values
     * returned here.
     *
     * Use 'is_success' only to decide whether to run that verification.
     *
     * @param array $params The callback parameters (decrypted or raw query params).
     *
     * @return array{
     *     is_success: bool,
     *     is_cancelled: bool,
     *     unique_txn_id: string,
     *     txn_number: string,
     *     message: string,
     *     status_code: string,
     *     payment_method: string,
     *     amount: mixed,
     *     metadata: array
     * }
     */
    public function parseCallbackResult(array $params): array
    {
        $statusCode = self::scalarToString($params['status_code'] ?? '');
        $status     = self::scalarToString($params['status'] ?? '');
        $message    = self::scalarToString($params['message'] ?? '');

        $isSuccess = self::scalarToString($params['unique_txn_id'] ?? '') !== '' && (
            $statusCode === '3'
            || in_array($status, ['1', 'success', 'completed', 'COMPLETED'], true)
        );

        // Success and cancelled are mutually exclusive; a claimed success
        // still has to pass verifyPayment() before it means anything.
        $isCancelled = ! $isSuccess && (
            $statusCode === '8'
            || in_array($status, ['cancel', 'cancelled'], true)
            || stripos($message, 'cancel') !== false
        );

        return [
            'is_success'     => $isSuccess,
            'is_cancelled'   => $isCancelled,
            'unique_txn_id'  => self::scalarToString($params['unique_txn_id'] ?? ''),
            'txn_number'     => self::scalarToString($params['txn_number'] ?? ''),
            'txn_id'         => self::scalarToString($params['txn_id'] ?? ''),
            'message'        => $message,
            'status_code'    => $statusCode,
            'payment_method' => self::scalarToString($params['payment_method'] ?? ''),
            'amount'         => $params['amount'] ?? null,
            'metadata'       => is_array($params['metadata'] ?? null) ? $params['metadata'] : [],
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Signature Generation (DGePay API Doc v1.9)
    // ─────────────────────────────────────────────────────────────

    /**
     * Generate HMAC-SHA256 signature for API requests.
     *
     * Algorithm:
     * 1. Sort all parameters alphabetically by key
     * 2. Flatten nested objects (parent key printed once, then children recurse)
     * 3. Concatenate all key+value pairs into a single string
     * 4. Strip characters: { } " : spaces commas
     * 5. HMAC-SHA256 with the API key
     * 6. Base64-encode the result
     *
     * Number handling:
     * - Integers and floats are formatted as "X.0" (one decimal place)
     * - String values that look like numbers ("+88...", phone numbers) are NOT converted
     *
     * KNOWN LIMITATION (gateway-mandated, do not "fix" unilaterally): the
     * one-decimal number formatting means amounts differing below 0.1
     * (e.g. 100.51 vs 100.54) sign identically, and delimiter-free
     * concatenation can collide across fields. This follows the DGePay API
     * documentation as implemented; changing it would break gateway
     * verification. It is one more reason crediting must rely on
     * verifyPayment()'s amount check, not on the signature alone.
     *
     * @param array $data The payload parameters.
     * @return string Base64-encoded HMAC-SHA256 signature.
     */
    public function generateSignature(array $data): string
    {
        $flatString = $this->flattenParams($data);
        $flatString = str_replace(['{', '}', '"', ':', ' ', ','], '', $flatString);

        $hmac = hash_hmac('sha256', $flatString, $this->apiKey, true);
        return base64_encode($hmac);
    }

    /**
     * Recursively flatten params into a concatenated string for signature.
     */
    protected function flattenParams(array $data): string
    {
        ksort($data);

        $result = '';
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $result .= $key . $this->flattenParams($value);
            } else {
                if (is_null($value)) {
                    $strValue = 'null';
                } elseif (is_bool($value)) {
                    $strValue = $value ? 'true' : 'false';
                } elseif (is_int($value) || is_float($value)) {
                    $strValue = number_format((float) $value, 1, '.', '');
                } else {
                    $strValue = (string) $value;
                }
                $result .= $key . $strValue;
            }
        }

        return $result;
    }

    // ─────────────────────────────────────────────────────────────
    // AES-128-ECB Encryption
    // ─────────────────────────────────────────────────────────────

    /**
     * Encrypt a payload with AES-128-ECB using the client secret.
     *
     * The DGePay API requires all request bodies to be encrypted.
     * The encrypted output is base64-encoded.
     *
     * @param array $data The payload to encrypt.
     * @return string Base64-encoded encrypted payload.
     */
    public function encryptPayload(array $data): string
    {
        $json = json_encode($data);
        if ($json === false) {
            throw new \RuntimeException('DGePay: failed to JSON-encode payload: ' . json_last_error_msg());
        }
        $encrypted = openssl_encrypt($json, 'AES-128-ECB', $this->clientSecret, 0);
        if ($encrypted === false) {
            throw new \RuntimeException('DGePay: failed to encrypt payload.');
        }
        return $encrypted;
    }

    /**
     * Decrypt an AES-128-ECB encrypted string using the client secret.
     *
     * @param string $encrypted Base64-encoded encrypted data.
     * @return string|false Decrypted string or false on failure.
     */
    public function decryptPayload(string $encrypted): string|false
    {
        return openssl_decrypt($encrypted, 'AES-128-ECB', $this->clientSecret, 0);
    }

    // ─────────────────────────────────────────────────────────────
    // Utility
    // ─────────────────────────────────────────────────────────────

    /**
     * Generate a unique transaction/invoice ID.
     *
     * Format: DG + YmdHis + 16 hex chars (64 bits of randomness)
     * Example: DG20260317112339a1b2c3d4e5f60718
     *
     * The random suffix is deliberately large: transaction IDs appear in
     * browser callbacks, so they must not be guessable or collide under
     * concurrent checkout. (Assumes the gateway accepts alphanumeric IDs
     * of this length; pass a shorter prefix if yours constrains length.)
     *
     * @param string $prefix Custom prefix (default: "DG")
     * @return string
     */
    public static function generateTransactionId(string $prefix = 'DG'): string
    {
        return $prefix . date('YmdHis') . bin2hex(random_bytes(8));
    }

    /**
     * DGePay status code constants.
     */
    public const STATUS_SUCCESS   = '3';
    public const STATUS_CANCELLED = '8';

    /**
     * Check if a status code indicates a successful transaction.
     */
    public static function isSuccessStatus(string $statusCode): bool
    {
        return $statusCode === self::STATUS_SUCCESS;
    }

    /**
     * Check if a status code indicates a cancelled transaction.
     */
    public static function isCancelledStatus(string $statusCode): bool
    {
        return $statusCode === self::STATUS_CANCELLED;
    }

    // ─────────────────────────────────────────────────────────────
    // Internal HTTP & Logging
    // ─────────────────────────────────────────────────────────────

    /**
     * Send an HTTP POST request using cURL.
     *
     * @param string   $url     Full URL.
     * @param string   $body    Request body (JSON or encrypted string).
     * @param string[] $headers Array of header strings.
     *
     * @return array{http_code: int, body: string}
     */
    protected function httpPost(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('cURL error: ' . $error);
        }

        curl_close($ch);

        return ['http_code' => $httpCode, 'body' => $response];
    }

    /**
     * Validate initiatePayment() input. Returns an error message or null.
     */
    protected function validateInitiateData(array $paymentData): ?string
    {
        $amount = $paymentData['amount'] ?? null;
        if (! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount <= 0) {
            return 'DGePay: a positive numeric amount is required.';
        }

        $orderId = $paymentData['orderId'] ?? null;
        if ((! is_string($orderId) && ! is_int($orderId)) || trim((string) $orderId) === ''
            || preg_match('/\s/', (string) $orderId) === 1) {
            return 'DGePay: a non-empty orderId without whitespace is required.';
        }

        $redirectUrl = $paymentData['redirectUrl'] ?? null;
        if (! is_string($redirectUrl) || trim($redirectUrl) === '') {
            return 'DGePay: redirectUrl is required.';
        }
        $parts = parse_url(trim($redirectUrl));
        $scheme = $parts['scheme'] ?? '';
        $host   = $parts['host'] ?? '';
        $isLocalhost = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
        if ($parts === false || $host === '' || ($scheme !== 'https' && ! ($scheme === 'http' && $isLocalhost))) {
            return 'DGePay: redirectUrl must be a valid https URL (http allowed only for localhost).';
        }

        if (isset($paymentData['meta_data']) && ! is_array($paymentData['meta_data'])) {
            return 'DGePay: meta_data must be an array when provided.';
        }

        return null;
    }

    /**
     * Convert an amount to integer minor units (paisa), or null if not numeric.
     * String amounts are parsed decimally to avoid float representation error.
     */
    protected static function toMinorUnits(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_float($amount)) {
            return is_finite($amount) ? (int) round($amount * 100) : null;
        }
        if (is_string($amount) && is_numeric(trim($amount))) {
            $amount = trim($amount);
            if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $amount, $m) === 1) {
                $fraction = str_pad(substr($m[3] ?? '', 0, 3), 3, '0');
                $minor    = (int) $m[2] * 100 + (int) substr($fraction, 0, 2);
                if ((int) $fraction[2] >= 5) {
                    $minor++;
                }
                return $m[1] === '-' ? -$minor : $minor;
            }
            return (int) round(((float) $amount) * 100);
        }
        return null;
    }

    protected static function scalarToString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Normalize a gateway error payload to a string message.
     * Handles error as string, error as list, and message as string.
     */
    protected function extractErrorMessage(array $data, string $fallback): string
    {
        $error = $data['error'] ?? null;
        if (is_string($error) && $error !== '') {
            return $error;
        }
        if (is_array($error) && isset($error[0]) && is_string($error[0]) && $error[0] !== '') {
            return $error[0];
        }
        $message = $data['message'] ?? null;
        if (is_string($message) && $message !== '') {
            return $message;
        }
        return $fallback;
    }

    /**
     * Log a message via the custom logger if set.
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger) {
            call_user_func($this->logger, $level, 'DGePay: ' . $message, $context);
        }
    }
}
