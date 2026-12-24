<?php

/**
 * DGePay PHP SDK — Laravel Controller Example
 *
 * @developer Tamim Iqbal — IT Manager & AI Developer
 * @website   https://tamimiqbal.com
 *
 * Complete example of a Laravel payment controller integrated with DGePay.
 * Copy and adapt this to your application.
 */

namespace App\Http\Controllers;

use DgePay\DgePay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function __construct(
        protected DgePay $dgepay,
    ) {}

    /**
     * POST /payment/initiate
     *
     * Start a new DGePay payment.
     */
    public function initiate(Request $request)
    {
        // SECURITY: never accept the amount from the customer — for a
        // fixed-price product they would simply set their own price.
        // The client sends only WHICH plan/product; the price comes from
        // your server-side catalogue. (For genuinely variable amounts,
        // e.g. donations, validate min/max and still store the amount
        // server-side before redirecting.)
        $request->validate([
            'plan' => 'required|string|in:pro_monthly,pro_yearly',
        ]);

        $plans = [
            'pro_monthly' => ['amount' => 499.00, 'description' => 'Pro Plan - 1 Month'],
            'pro_yearly'  => ['amount' => 2499.00, 'description' => 'Pro Plan - 1 Year'],
        ];
        $plan = $plans[$request->input('plan')];

        // Route must be behind auth middleware; fail closed if it isn't.
        $user = $request->user();
        abort_if($user === null, 401);

        $orderId = DgePay::generateTransactionId();

        // Save pending payment to database
        DB::table('payments')->insert([
            'user_id'    => $user->id,
            'order_id'   => $orderId,
            'amount'     => $plan['amount'],
            'status'     => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Initiate DGePay payment
        $result = $this->dgepay->initiatePayment([
            'amount'                => $plan['amount'],
            'description'           => $plan['description'],
            'orderId'               => $orderId,
            'redirectUrl'           => route('payment.callback'),
            'unique_user_reference' => (string) $user->id,
            'meta_data'             => [
                'custom_field_1' => $user->email,
            ],
        ]);

        if (! $result['success']) {
            DB::table('payments')
                ->where('order_id', $orderId)
                ->update(['status' => 'failed', 'updated_at' => now()]);

            return back()->with('error', $result['message']);
        }

        return redirect()->away($result['payment_url']);
    }

    /**
     * GET /payment/callback
     *
     * DGePay redirects here after payment.
     *
     * SECURITY: The callback arrives via the customer's browser and cannot be
     * trusted on its own (plain params are forgeable; is_success is
     * unauthenticated). A payment is only marked completed after
     * verifyPayment() confirms with DGePay's API a successful status for
     * this order at the amount we stored. Only verified server data is
     * recorded.
     */
    public function callback(Request $request)
    {
        $callbackParams = $request->query();

        // Decrypt the encrypted callback data
        if (is_string($request->query('data'))) {
            // CRITICAL: Restore '+' characters that PHP converted to spaces
            $rawData   = str_replace(' ', '+', $request->query('data'));
            $decrypted = $this->dgepay->decryptCallbackData($rawData);

            if ($decrypted) {
                $callbackParams = $decrypted;
            }
        }

        // Parse the callback result
        $result = $this->dgepay->parseCallbackResult($callbackParams);

        // Log only identifiers, never the full (unauthenticated) callback.
        Log::warning('DGePay callback', [
            'unique_txn_id' => $result['unique_txn_id'],
            'is_success'    => $result['is_success'],
            'is_cancelled'  => $result['is_cancelled'],
        ]);

        if (! $result['is_success']) {
            // The callback is unverified, so it must not change the order on its own either.
            // Only close the order if DGePay confirms it was cancelled; otherwise leave it
            // pending so a genuine payment can still be credited.
            if ($result['unique_txn_id']) {
                $statusCheck = $this->dgepay->getTransactionStatus($result['unique_txn_id']);

                if (($statusCheck['success'] ?? false) === true
                    && (string) ($statusCheck['data']['unique_txn_id'] ?? '') === (string) $result['unique_txn_id']
                    && DgePay::isCancelledStatus((string) ($statusCheck['data']['status_code'] ?? ''))) {
                    DB::table('payments')
                        ->where('order_id', $result['unique_txn_id'])
                        ->where('status', 'pending')
                        ->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
            }

            $msg = $result['is_cancelled']
                ? 'You cancelled the payment.'
                : 'Payment was not completed.';

            return redirect()->route('payment.plans')->with('error', $msg);
        }

        // Find the open payment ('pending_review' orders can still be completed by a
        // later callback, since every verification check below runs again)
        $payment = DB::table('payments')
            ->where('order_id', $result['unique_txn_id'])
            ->whereIn('status', ['pending', 'pending_review'])
            ->first();

        if (! $payment) {
            return redirect()->route('payment.plans')
                ->with('error', 'Payment record not found. Contact support.');
        }

        $orderId = $payment->order_id;

        // Verify server-to-server with DGePay. Never credit based on the
        // callback alone. verifyPayment() requires a success status, a
        // matching unique_txn_id, and an amount equal to what we stored
        // (compared in paisa).
        $verification = $this->dgepay->verifyPayment($orderId, $payment->amount);

        if (! $verification['verified']) {
            // Only a confirmed cancellation is final; anything else (gateway
            // error, amount mismatch, still processing) is held for review so
            // a genuine payment can still be credited later.
            $verifiedStatus = (string) ($verification['data']['status_code'] ?? '');
            $status = DgePay::isCancelledStatus($verifiedStatus) ? 'cancelled' : 'pending_review';

            return $this->rejectUnverifiedPayment($orderId, $status, 'Verification failed: ' . $verification['reason'], [
                'status_code' => $verification['data']['status_code'] ?? null,
            ]);
        }

        $verified = $verification['data'];

        $trxId = (string) ($verified['txn_number'] ?? '');

        // Activate the payment using ONLY verified server data.
        // The status guard makes this idempotent if the callback is replayed.
        $updated = DB::table('payments')
            ->where('order_id', $orderId)
            ->whereIn('status', ['pending', 'pending_review'])
            ->update([
                'status'     => 'completed',
                'trx_id'     => $trxId,
                'gateway'    => (string) ($verified['payment_method'] ?? ''),
                // Keep the stored amount; it was already proven equal.
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            return redirect()->route('payment.plans')
                ->with('error', "Payment record not found. Contact support with your order ID: {$orderId}");
        }

        return redirect()->route('payment.success')
            ->with('success', "Payment successful! Transaction: {$trxId}");
    }

    /**
     * Mark a pending payment as not completed after verification failed,
     * log it, and send the customer to support with their order ID.
     */
    protected function rejectUnverifiedPayment(string $orderId, string $status, string $reason, array $context = [])
    {
        DB::table('payments')
            ->where('order_id', $orderId)
            ->whereIn('status', ['pending', 'pending_review'])
            ->update(['status' => $status, 'updated_at' => now()]);

        Log::error("DGePay payment verification failed: {$reason}", ['order_id' => $orderId, 'status' => $status] + $context);

        return redirect()->route('payment.plans')
            ->with('error', "We couldn't confirm your payment. Please contact support with your order ID: {$orderId}");
    }

    /**
     * GET /payment/status/{orderId}
     *
     * Manually check a payment's status with DGePay.
     */
    public function checkStatus(Request $request, string $orderId)
    {
        // SECURITY: require authentication AND ownership. Without this,
        // anyone who guesses an order id can read other customers' payment
        // details (IDOR). Route must also be behind auth middleware.
        $user = $request->user();
        abort_if($user === null, 401);

        $payment = DB::table('payments')
            ->where('order_id', $orderId)
            ->where('user_id', $user->id)
            ->first();
        abort_if($payment === null, 404);

        $result = $this->dgepay->getTransactionStatus($orderId);

        if ($result['success']) {
            return response()->json([
                'status'         => DgePay::isSuccessStatus((string) ($result['data']['status_code'] ?? '')) ? 'success' : 'other',
                'message'        => $result['data']['message'] ?? '',
                'txn_number'     => $result['data']['txn_number'] ?? '',
                'payment_method' => $result['data']['payment_method'] ?? '',
                'amount'         => $result['data']['amount'] ?? 0,
            ]);
        }

        return response()->json(['error' => $result['message']], 400);
    }
}
