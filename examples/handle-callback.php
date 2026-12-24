<?php

/**
 * DGePay PHP SDK — Callback Handler Example
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 *
 * After payment, DGePay redirects the user to your redirect_url with
 * encrypted callback data in the query string: ?data=<AES-encrypted-base64>
 *
 * CRITICAL: PHP's query string parsing converts '+' to spaces.
 * You must restore '+' before decryption.
 *
 * SECURITY: The callback arrives through the customer's browser and is
 * UNAUTHENTICATED — `is_success` from parseCallbackResult() proves nothing,
 * and plain (non-encrypted) query params can be forged by anyone. Never
 * credit an order from callback parameters. Always confirm with
 * verifyPayment() (server-to-server status + txn id + amount) first, as
 * shown below. The plain-$_GET fallback is only used to LOCATE the
 * transaction id; verification is what authorizes crediting.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use DgePay\DgePay;

$dgepay = new DgePay([
    'client_id'      => 'your_client_id_here',
    'client_secret'  => 'your_client_secret_here',
    'client_api_key' => 'your_api_key_here',
]);

// ─────────────────────────────────────────────────
// Handle the Callback
// ─────────────────────────────────────────────────

$callbackParams = $_GET;

if (isset($_GET['data']) && is_string($_GET['data'])) {
    // CRITICAL: Restore '+' characters that PHP converted to spaces
    $rawData = str_replace(' ', '+', $_GET['data']);

    $decrypted = $dgepay->decryptCallbackData($rawData);

    if ($decrypted !== null) {
        $callbackParams = $decrypted;
    }
    // If decryption fails we fall back to plain params ONLY to find the
    // transaction id. Nothing below trusts them: verifyPayment() decides.
}

// Parse the result (unauthenticated — see warning above)
$result = $dgepay->parseCallbackResult($callbackParams);

if ($result['is_success']) {
    // The callback CLAIMS success. It is not trusted until DGePay's API confirms it.
    $orderId = $result['unique_txn_id']; // Your original order ID

    // Load the amount YOU stored for this order when initiating the payment:
    //   SELECT amount FROM payments WHERE order_id = ? AND status = 'pending'
    // This placeholder fails closed on purpose: replace it with your lookup
    // before using this example. Never take the amount from the callback.
    $storedAmount = null; // TODO: replace with your DB lookup
    if ($storedAmount === null) {
        throw new RuntimeException('Replace $storedAmount with the amount stored for this order.');
    }

    // REQUIRED: verify server-to-server with DGePay before crediting anything.
    // Checks success status + unique_txn_id + amount (in paisa) for you.
    $verification = $dgepay->verifyPayment($orderId, $storedAmount);

    if ($verification['verified']) {
        // Use ONLY the verified server data, never the callback params
        $verified  = $verification['data'];
        $txnNumber = (string) ($verified['txn_number'] ?? '');     // DGePay transaction number
        $method    = (string) ($verified['payment_method'] ?? ''); // "bKash", "Nagad", etc.

        //   UPDATE payments SET status = 'completed', trx_id = ?, gateway = ?
        //   WHERE order_id = ? AND status = 'pending'
        echo 'Payment successful! Transaction: ' . htmlspecialchars($txnNumber, ENT_QUOTES)
            . ', Method: ' . htmlspecialchars($method, ENT_QUOTES);
    } else {
        // Never mark completed here. Hold for review and log the reason:
        //   UPDATE payments SET status = 'pending_review' WHERE order_id = ? AND status = 'pending'
        error_log('DGePay verification failed for order ' . $orderId . ': ' . $verification['reason']);
        echo "We couldn't confirm your payment. Please contact support with your order ID: "
            . htmlspecialchars($orderId, ENT_QUOTES);
    }

} elseif ($result['is_cancelled']) {
    // The callback says cancelled, but it is unverified too. Only close the order if
    // getTransactionStatus() confirms DgePay::isCancelledStatus() for this txn id;
    // otherwise leave it pending.
    //   UPDATE payments SET status = 'cancelled' WHERE order_id = ? AND status = 'pending'
    echo "Payment was cancelled.";

} else {
    // Payment not completed. Don't change the order based on this unverified callback;
    // leave it pending and reconcile later with getTransactionStatus().
    echo 'Payment failed: ' . htmlspecialchars($result['message'] ?: 'Unknown error', ENT_QUOTES);
}
