<?php
/**
 * webhook/paystack.php
 *
 * Receives server-to-server POST events from Paystack.
 * Set this URL in your Paystack Dashboard → Settings → API Keys & Webhooks:
 *   https://yourdomain.com/webhook/paystack.php
 *
 * This endpoint must NOT require user auth — Paystack calls it directly.
 * It must reply HTTP 200 quickly; any heavy work runs before the response.
 */

// ── No session / auth needed — this is server-to-server ──────────────────
define('WEBHOOK_MODE', true);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/wallet.php';

// ── Only accept POST ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

// ── Read raw body before any output ──────────────────────────────────────
$rawBody   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';

// ── Verify HMAC-SHA512 signature ──────────────────────────────────────────
// Paystack signs every webhook payload with your secret key.
// hash_equals prevents timing attacks.
$computed = hash_hmac('sha512', $rawBody, PAYSTACK_WEBHOOK_SECRET);

if (!hash_equals($computed, $signature)) {
    http_response_code(401);
    exit('Invalid signature');
}

// ── Parse JSON payload ────────────────────────────────────────────────────
$event = json_decode($rawBody, true);

if (!is_array($event) || !isset($event['event'], $event['data'])) {
    http_response_code(400);
    exit('Bad payload');
}

// ── Optional: write to log for debugging (disable in production) ──────────
if (defined('DEBUG') && DEBUG) {
    $logLine = date('[Y-m-d H:i:s] ') . $event['event'] . ' — ' . $rawBody . "\n";
    @file_put_contents(__DIR__ . '/../logs/webhook.log', $logLine, FILE_APPEND | LOCK_EX);
}

// ── Handle events ─────────────────────────────────────────────────────────
if ($event['event'] === 'charge.success') {

    $data      = $event['data'];
    $reference = $data['reference']         ?? '';
    $status    = $data['status']            ?? '';
    $amountKobo= (int)($data['amount']      ?? 0);
    $currency  = $data['currency']          ?? 'NGN';
    $email     = $data['customer']['email'] ?? '';

    // Only process NGN, successful charges
    if ($status !== 'success' || $currency !== 'NGN' || $amountKobo <= 0 || !$reference) {
        http_response_code(200);
        exit('Skipped — not actionable');
    }

    $amount = $amountKobo / 100;   // kobo → naira

    $db = getDB();

    // ── Resolve user — prefer metadata.user_id, fall back to email ────────
    $userId = null;

    // Paystack passes metadata as either object or array depending on SDK version
    $meta = $data['metadata'] ?? [];
    if (is_string($meta)) {
        $meta = json_decode($meta, true) ?? [];
    }

    $metaUserId = $meta['user_id'] ?? ($meta['custom_fields'][0]['value'] ?? null);
    if ($metaUserId && is_numeric($metaUserId)) {
        // Verify the user exists and is active
        $chkStmt = $db->prepare('SELECT id FROM users WHERE id = ? AND status = "active" LIMIT 1');
        $chkStmt->execute([(int)$metaUserId]);
        $row = $chkStmt->fetch();
        if ($row) {
            $userId = (int)$row['id'];
        }
    }

    // Fallback: look up by email
    if (!$userId && $email) {
        $userId = getUserIdByEmail($db, $email);
    }

    if (!$userId) {
        error_log("Paystack webhook charge.success — user not found (email={$email}, ref={$reference})");
        http_response_code(200);   // Still 200 so Paystack doesn't retry forever
        exit('User not found — logged');
    }

    // ── Credit wallet (idempotent) ────────────────────────────────────────
    $credited = creditWalletFromPaystack($db, $userId, $amount, $reference, 'paystack');

    if ($credited) {
        error_log("Paystack webhook: credited ₦{$amount} to user {$userId} (ref={$reference})");
    } else {
        error_log("Paystack webhook: ref={$reference} already processed or failed — skipped");
    }
}

// ── Always respond 200 so Paystack stops retrying ─────────────────────────
http_response_code(200);
echo json_encode(['received' => true]);
