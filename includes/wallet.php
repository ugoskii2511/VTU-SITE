<?php
/**
 * includes/wallet.php
 * Shared wallet-crediting helpers used by both the Paystack callback
 * (user-facing redirect) and the webhook (server-to-server POST).
 *
 * require_once __DIR__ . '/../config.php';   // must be loaded first
 */

// ---------------------------------------------------------------------------
// Credit a user's wallet — fully idempotent via gateway_ref unique check
// ---------------------------------------------------------------------------
function creditWalletFromPaystack(
    PDO    $db,
    int    $userId,
    float  $amount,
    string $gatewayRef,          // Paystack transaction reference
    string $gateway = 'paystack'
): bool {

    // ── Idempotency guard ─────────────────────────────────────────────────
    // If this reference was already processed, skip silently.
    $chk = $db->prepare(
        'SELECT id, status FROM wallet_funding_requests WHERE gateway_ref = ? LIMIT 1'
    );
    $chk->execute([$gatewayRef]);
    $existing = $chk->fetch();

    if ($existing && $existing['status'] === 'paid') {
        return false;   // already credited — do nothing
    }

    $db->beginTransaction();
    try {
        // ── Snapshot current balance ──────────────────────────────────────
        $balStmt = $db->prepare('SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE');
        $balStmt->execute([$userId]);
        $balBefore = (float)$balStmt->fetchColumn();
        $balAfter  = $balBefore + $amount;

        // ── Credit wallet ─────────────────────────────────────────────────
        $db->prepare('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?')
           ->execute([$amount, $userId]);

        // ── Upsert funding request ────────────────────────────────────────
        if ($existing) {
            $db->prepare(
                "UPDATE wallet_funding_requests
                 SET status = 'paid', updated_at = NOW() WHERE gateway_ref = ?"
            )->execute([$gatewayRef]);
            $fundingId = (int)$existing['id'];
        } else {
            $ins = $db->prepare(
                "INSERT INTO wallet_funding_requests
                 (user_id, amount, gateway, gateway_ref, status)
                 VALUES (?, ?, ?, ?, 'paid')"
            );
            $ins->execute([$userId, $amount, $gateway, $gatewayRef]);
            $fundingId = (int)$db->lastInsertId();
        }

        // ── Insert credit transaction ─────────────────────────────────────
        $txRef = generate_ref('FUND');
        $db->prepare(
            'INSERT INTO transactions
             (user_id, type, category, amount, balance_before, balance_after,
              description, reference, status, provider_ref, metadata)
             VALUES (?, "credit", "wallet_funding", ?, ?, ?, ?, ?, "successful", ?, ?)'
        )->execute([
            $userId,
            $amount,
            $balBefore,
            $balAfter,
            'Wallet funded via ' . ucfirst($gateway),
            $txRef,
            $gatewayRef,
            json_encode([
                'gateway'            => $gateway,
                'gateway_ref'        => $gatewayRef,
                'funding_request_id' => $fundingId,
            ]),
        ]);

        // ── In-app notification ───────────────────────────────────────────
        $db->prepare(
            "INSERT INTO notifications (user_id, title, message)
             VALUES (?, 'Wallet Funded ✓', ?)"
        )->execute([
            $userId,
            CURRENCY . number_format($amount, 2) . ' has been credited to your wallet. '
            . 'New balance: ' . CURRENCY . number_format($balAfter, 2) . '.',
        ]);

        $db->commit();
        return true;

    } catch (Exception $e) {
        $db->rollBack();
        error_log("creditWalletFromPaystack failed (user={$userId}, ref={$gatewayRef}): " . $e->getMessage());
        return false;
    }
}

// ---------------------------------------------------------------------------
// Verify a Paystack transaction reference via the REST API
// Returns the decoded JSON array from Paystack, or ['status'=>false] on error.
// ---------------------------------------------------------------------------
function verifyPaystackPayment(string $reference): array
{
    if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
        error_log('verifyPaystackPayment: PAYSTACK_SECRET_KEY not configured');
        return ['status' => false, 'message' => 'Payment gateway not configured'];
    }

    $ch = curl_init(
        'https://api.paystack.co/transaction/verify/' . rawurlencode($reference)
    );
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . PAYSTACK_SECRET_KEY,
            'Cache-Control: no-cache',
            'Accept: application/json',
        ],
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        error_log("verifyPaystackPayment cURL error (ref={$reference}): {$curlErr}");
        return ['status' => false, 'message' => 'Network error during verification'];
    }

    $decoded = json_decode($body, true);

    if ($httpCode !== 200 || !is_array($decoded)) {
        error_log("verifyPaystackPayment HTTP {$httpCode} (ref={$reference}): {$body}");
        return ['status' => false, 'message' => 'Verification request failed'];
    }

    return $decoded;
}

// ---------------------------------------------------------------------------
// Look up a user ID by email address (used by webhook — no session available)
// ---------------------------------------------------------------------------
function getUserIdByEmail(PDO $db, string $email): ?int
{
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ? AND status = "active" LIMIT 1');
    $stmt->execute([strtolower(trim($email))]);
    $row = $stmt->fetch();
    return $row ? (int)$row['id'] : null;
}
