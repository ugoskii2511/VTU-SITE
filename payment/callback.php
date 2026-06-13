<?php
/**
 * payment/callback.php
 *
 * Paystack redirects the user here after checkout completes.
 * URL registered in fund-wallet.php as the `callback` option.
 *
 * Flow:
 *  1. Receive ?reference=xxx from Paystack redirect
 *  2. Re-verify with Paystack API (NEVER trust client-side data alone)
 *  3. Credit wallet (idempotent — safe even if webhook fired first)
 *  4. Flash and redirect to dashboard
 */

require_once __DIR__ . '/../config.php';
send_security_headers();
require_auth();

require_once __DIR__ . '/../includes/wallet.php';

$userId = (int)$_SESSION['user_id'];

// ── Get reference from query string ──────────────────────────────────────
$reference = trim($_GET['reference'] ?? '');

if ($reference === '') {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No payment reference provided.'];
    redirect(SITE_URL . '/fund-wallet.php');
}

// ── Basic reference sanity check (alphanumeric + underscores/dashes) ──────
if (!preg_match('/^[A-Za-z0-9_\-]{8,100}$/', $reference)) {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid payment reference.'];
    redirect(SITE_URL . '/fund-wallet.php');
}

// ── Verify with Paystack ──────────────────────────────────────────────────
$result = verifyPaystackPayment($reference);

if (
    !isset($result['status'])
    || $result['status'] !== true
    || !isset($result['data']['status'])
    || $result['data']['status'] !== 'success'
) {
    $msg = $result['data']['gateway_response']
        ?? ($result['message'] ?? 'Payment could not be verified. Please contact support.');
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Payment verification failed: ' . $msg];
    redirect(SITE_URL . '/fund-wallet.php');
}

$data     = $result['data'];
$amount   = (int)$data['amount'] / 100;   // kobo → naira
$currency = $data['currency'] ?? 'NGN';
$email    = strtolower($data['customer']['email'] ?? '');

// ── Security: ensure the payment belongs to the logged-in user ────────────
$uStmt = $db ?? null;
$db    = getDB();
$emailStmt = $db->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
$emailStmt->execute([$userId]);
$userEmail = strtolower((string)$emailStmt->fetchColumn());

if ($email && $userEmail && $email !== $userEmail) {
    // Payment email doesn't match logged-in user — reject
    error_log("Callback mismatch: session user {$userId} ({$userEmail}) claimed ref {$reference} paid by {$email}");
    $_SESSION['flash'] = [
        'type' => 'error',
        'msg'  => 'Payment email mismatch. Please contact support with reference: ' . e($reference),
    ];
    redirect(SITE_URL . '/fund-wallet.php');
}

if ($currency !== 'NGN' || $amount <= 0) {
    $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid payment currency or amount.'];
    redirect(SITE_URL . '/fund-wallet.php');
}

// ── Credit wallet (idempotent — webhook may have already done this) ────────
$credited = creditWalletFromPaystack($db, $userId, $amount, $reference, 'paystack');

if ($credited) {
    $_SESSION['flash'] = [
        'type' => 'success',
        'msg'  => '✓ ' . money($amount) . ' has been added to your wallet. Enjoy seamless services!',
    ];
} else {
    // Already credited (webhook fired first) — still show success
    $_SESSION['flash'] = [
        'type' => 'success',
        'msg'  => 'Payment of ' . money($amount) . ' confirmed. Your wallet has been credited.',
    ];
}

redirect(SITE_URL . '/dashboard.php');
