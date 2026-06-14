<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Fresh user data ────────────────────────────────────────────────────────
$uStmt = $db->prepare('SELECT name, wallet_balance, role FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([$userId]);
$user = $uStmt->fetch();
if (!$user) { session_destroy(); redirect(SITE_URL . '/login.php'); }

// ── Load all active data plans grouped by network → data_type ─────────────
$pStmt = $db->query(
    'SELECT id, network, plan_name, plan_id, data_type, sell_price, validity
     FROM data_plans WHERE is_active = 1
     ORDER BY network, data_type, sell_price ASC'
);
$allPlans       = $pStmt->fetchAll();
$plansByNetwork = [];
foreach ($allPlans as $p) {
    $plansByNetwork[$p['network']][$p['data_type']][] = $p;
}

// ── Notification count ────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── CSRF token ────────────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── User initials ─────────────────────────────────────────────────────────
$nameParts = explode(' ', trim($user['name']));
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));
$firstName = $nameParts[0];

// ── Flash (from previous action) ─────────────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── Network UI config ─────────────────────────────────────────────────────
$networks = [
    'MTN'     => ['abbr'=>'MTN',     'full'=>'MTN Nigeria',     'bg'=>'bg-yellow-400', 'text'=>'text-gray-900', 'selBg'=>'bg-yellow-50', 'selBorder'=>'border-yellow-400', 'ring'=>'ring-yellow-300', 'dot'=>'bg-yellow-400', 'popular'=>true],
    'Airtel'  => ['abbr'=>'Airtel',  'full'=>'Airtel Nigeria',  'bg'=>'bg-red-500',    'text'=>'text-white',     'selBg'=>'bg-red-50',    'selBorder'=>'border-red-400',    'ring'=>'ring-red-300',    'dot'=>'bg-red-500'],
    'Glo'     => ['abbr'=>'Glo',     'full'=>'Glo Mobile',      'bg'=>'bg-green-500',  'text'=>'text-white',     'selBg'=>'bg-green-50',  'selBorder'=>'border-green-400',  'ring'=>'ring-green-300',  'dot'=>'bg-green-500'],
    '9mobile' => ['abbr'=>'9mobile', 'full'=>'9mobile Nigeria',  'bg'=>'bg-teal-700',   'text'=>'text-white',     'selBg'=>'bg-teal-50',   'selBorder'=>'border-teal-500',   'ring'=>'ring-teal-300',   'dot'=>'bg-teal-700'],
];

$dataTypes = ['SME'=>'SME Data','GIFTING'=>'Gifting','CORPORATE'=>'Corporate','DIRECT'=>'Direct'];

// ── POST — purchase handler ───────────────────────────────────────────────
$errors   = [];
$formData = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    } else {
        $network  = trim($_POST['network']   ?? '');
        $phone    = preg_replace('/\D/', '', $_POST['phone'] ?? '');
        $planDbId = (int)($_POST['plan_db_id'] ?? 0);

        $formData = ['network' => $network, 'phone' => $phone, 'plan_db_id' => $planDbId];

        // Validate network
        if (!array_key_exists($network, $networks)) {
            $errors['network'] = 'Please select a valid network.';
        }

        // Validate phone (11-digit Nigerian)
        if (!preg_match('/^0[789]\d{9}$/', $phone)) {
            $errors['phone'] = 'Enter a valid 11-digit Nigerian phone number (e.g. 08012345678).';
        }

        // Validate plan selected
        if ($planDbId <= 0) {
            $errors['plan'] = 'Please select a data plan.';
        }

        if (empty($errors)) {
            // Verify plan exists and belongs to selected network
            $planChk = $db->prepare(
                'SELECT * FROM data_plans WHERE id = ? AND network = ? AND is_active = 1 LIMIT 1'
            );
            $planChk->execute([$planDbId, $network]);
            $plan = $planChk->fetch();

            if (!$plan) {
                $errors['plan'] = 'The selected plan is no longer available. Please choose another.';
            } elseif ((float)$user['wallet_balance'] < (float)$plan['sell_price']) {
                $errors['balance'] = sprintf(
                    'Insufficient balance. You need %s but your wallet has %s.',
                    money((float)$plan['sell_price']),
                    money((float)$user['wallet_balance'])
                );
            } else {
                // ── Atomic purchase in DB transaction ─────────────────────
                $db->beginTransaction();
                try {
                    // Deduct with optimistic lock — WHERE balance >= cost
                    // prevents overdraft even under concurrent requests
                    $deduct = $db->prepare(
                        'UPDATE users SET wallet_balance = wallet_balance - ?
                         WHERE id = ? AND wallet_balance >= ?'
                    );
                    $deduct->execute([$plan['sell_price'], $userId, $plan['sell_price']]);

                    if ($deduct->rowCount() !== 1) {
                        throw new RuntimeException('Insufficient wallet balance. Please refresh and try again.');
                    }

                    $balBefore = (float)$user['wallet_balance'];
                    $balAfter  = $balBefore - (float)$plan['sell_price'];
                    $ref       = generate_ref('DATA');

                    // Insert as pending (API not yet called)
                    $insTx = $db->prepare(
                        'INSERT INTO transactions
                         (user_id, type, category, amount, balance_before, balance_after,
                          description, reference, status, metadata)
                         VALUES (?, "debit", "data", ?, ?, ?, ?, ?, "pending", ?)'
                    );
                    $insTx->execute([
                        $userId,
                        $plan['sell_price'],
                        $balBefore,
                        $balAfter,
                        $plan['plan_name'] . ' (' . $plan['data_type'] . ') → ' . $phone,
                        $ref,
                        json_encode([
                            'network'   => $network,
                            'phone'     => $phone,
                            'plan_id'   => $plan['plan_id'],
                            'plan_name' => $plan['plan_name'],
                            'data_type' => $plan['data_type'],
                            'validity'  => $plan['validity'],
                        ]),
                    ]);
                    $txId = (int)$db->lastInsertId();

                    // ── Call VTU provider ─────────────────────────────────
                    $apiResult = purchaseDataViaApi([
                        'network'   => $network,
                        'phone'     => $phone,
                        'plan_id'   => $plan['plan_id'],
                        'data_type' => $plan['data_type'],
                        'reference' => $ref,
                        'amount'    => $plan['sell_price'],
                    ]);

                    $txStatus = $apiResult['success'] ? 'successful' : 'failed';

                    // Update transaction record
                    $db->prepare(
                        'UPDATE transactions SET status = ?, provider_ref = ? WHERE id = ?'
                    )->execute([$txStatus, $apiResult['provider_ref'] ?? null, $txId]);

                    // Auto-refund on API failure
                    if (!$apiResult['success']) {
                        $db->prepare(
                            'UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?'
                        )->execute([$plan['sell_price'], $userId]);
                    }

                    $db->commit();

                    if ($apiResult['success']) {
                        $_SESSION['flash'] = [
                            'type' => 'success',
                            'msg'  => "✓ {$plan['plan_name']} delivered to {$phone} successfully! Ref: {$ref}",
                        ];
                        redirect(SITE_URL . '/dashboard.php');
                    } else {
                        // Refund note visible on this page
                        $errors['api'] = 'Purchase failed: ' . ($apiResult['message'] ?? 'Provider error.')
                                       . ' Your wallet has been automatically refunded.';
                        // Refresh wallet balance
                        $wRefresh = $db->prepare('SELECT wallet_balance FROM users WHERE id = ?');
                        $wRefresh->execute([$userId]);
                        $user['wallet_balance'] = $wRefresh->fetchColumn();
                    }

                } catch (Exception $e) {
                    $db->rollBack();
                    error_log("Data purchase failed — user {$userId}: " . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

// ── Peyflex network ID map ────────────────────────────────────────────────
const PEYFLEX_NETWORKS = [
    'MTN'     => 1,
    'Airtel'  => 2,
    'Glo'     => 3,
    '9mobile' => 4,
];

/**
 * purchaseDataViaApi — sends a real data-purchase request to Peyflex.
 *
 * @param array $p {
 *   network:   string  (MTN|Airtel|Glo|9mobile)
 *   phone:     string  (11-digit Nigerian number)
 *   plan_id:   string  (plan_id stored in data_plans.plan_id)
 *   data_type: string  (SME|GIFTING|CORPORATE|DIRECT)
 *   reference: string  (unique tx reference)
 *   amount:    float   (sell price in naira)
 * }
 * @return array { success: bool, provider_ref: string|null, message: string }
 */
function purchaseDataViaApi(array $p): array
{
    if (!defined('PEYFLEX_API_TOKEN') || PEYFLEX_API_TOKEN === '') {
        error_log('purchaseDataViaApi: PEYFLEX_API_TOKEN not configured');
        return ['success' => false, 'provider_ref' => null, 'message' => 'VTU provider not configured.'];
    }

    $networkId = PEYFLEX_NETWORKS[$p['network']] ?? null;
    if ($networkId === null) {
        return ['success' => false, 'provider_ref' => null, 'message' => 'Unknown network: ' . $p['network']];
    }

    $payload = json_encode([
        'network'    => $networkId,
        'phone'      => $p['phone'],
        'plan_id'    => $p['plan_id'],
        'amount'     => $p['amount'],
        'request_id' => $p['reference'],
    ]);

    $ch = curl_init(PEYFLEX_BASE_URL . '/data/purchase');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . PEYFLEX_API_TOKEN,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    // Network-level failure
    if ($curlErr) {
        error_log("Peyflex cURL error (ref={$p['reference']}): {$curlErr}");
        return ['success' => false, 'provider_ref' => null, 'message' => 'Network error contacting VTU provider. Please try again.'];
    }

    $res = json_decode($body, true);

    if (!is_array($res)) {
        error_log("Peyflex non-JSON response HTTP {$httpCode} (ref={$p['reference']}): {$body}");
        return ['success' => false, 'provider_ref' => null, 'message' => 'Invalid response from VTU provider.'];
    }

    // Log all responses for debugging (token never logged)
    error_log("Peyflex response HTTP {$httpCode} (ref={$p['reference']}): status=" . ($res['status'] ?? 'n/a') . " msg=" . ($res['message'] ?? ''));

    // Peyflex returns { status: true|false|"success", data: { id, status, ... }, message: "..." }
    $providerRef = $res['data']['id']         ?? ($res['data']['reference'] ?? ($res['reference'] ?? null));
    $isSuccess   = ($res['status'] === true || $res['status'] === 'success' || ($res['status'] ?? '') === '200')
                   && $httpCode >= 200 && $httpCode < 300;

    if (!$isSuccess) {
        $errMsg = $res['message'] ?? ($res['error'] ?? 'Data purchase declined by provider.');
        return ['success' => false, 'provider_ref' => $providerRef, 'message' => $errMsg];
    }

    return [
        'success'      => true,
        'provider_ref' => (string)($providerRef ?? $p['reference']),
        'message'      => $res['message'] ?? 'Data delivered successfully.',
    ];
}

// ── Sidebar nav ───────────────────────────────────────────────────────────
$currentPage = basename($_SERVER['PHP_SELF']);
$navItems = [
    ['href'=>'dashboard.php',       'label'=>'Dashboard',      'page'=>'dashboard.php',       'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>'],
    ['href'=>'buy-airtime.php',     'label'=>'Buy Airtime',    'page'=>'buy-airtime.php',     'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>'],
    ['href'=>'buy-data.php',        'label'=>'Buy Data',       'page'=>'buy-data.php',        'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0"/>'],
    ['href'=>'fund-wallet.php',     'label'=>'Fund Wallet',    'page'=>'fund-wallet.php',     'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>'],
    ['href'=>'pay-electricity.php', 'label'=>'Pay Electricity','page'=>'pay-electricity.php', 'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>'],
    ['href'=>'cable-tv.php',        'label'=>'Cable TV',       'page'=>'cable-tv.php',        'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>'],
    ['href'=>'transactions.php',    'label'=>'Transactions',   'page'=>'transactions.php',    'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/>'],
    ['href'=>'profile.php',         'label'=>'Profile',        'page'=>'profile.php',         'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>'],
];
if ($user['role'] === 'admin') {
    $navItems[] = ['href'=>'admin/index.php','label'=>'Admin Panel','page'=>'admin','divider'=>true,'icon'=>'<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>'];
}

// Pass plans to JS as JSON
$plansJson = json_encode($plansByNetwork, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buy Data — <?= e(SITE_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { 50:'#ecfdf5',100:'#d1fae5',200:'#a7f3d0',400:'#34d399',500:'#10b981',600:'#059669',700:'#047857',800:'#065f46',900:'#064e3b' }
                    }
                }
            }
        }
    </script>
    <style>
        #sidebar { transition: transform .28s cubic-bezier(.4,0,.2,1); }
        #sidebarNav::-webkit-scrollbar { width:4px; }
        #sidebarNav::-webkit-scrollbar-thumb { background:#334155; border-radius:4px; }

        .plan-card  { transition: all .15s ease; cursor:pointer; }
        .plan-card:hover { transform: translateY(-2px); }
        .plan-card.selected { border-color:#059669; background:#ecfdf5; box-shadow:0 0 0 3px rgb(5 150 105/.15); }

        .net-card   { transition: all .15s ease; cursor:pointer; }
        .net-card.selected { transform:scale(1.03); }

        input[type="tel"]:focus { outline:none; }
        .phone-valid   { border-color:#10b981; background:#f0fdf4; }
        .phone-invalid { border-color:#ef4444; background:#fff5f5; }

        @keyframes slide-up { from{opacity:0;transform:translateY(12px)} to{opacity:1;transform:translateY(0)} }
        .slide-up { animation: slide-up .25s ease-out both; }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased">

<!-- Mobile backdrop -->
<div id="sidebarBackdrop" class="fixed inset-0 z-30 bg-black/60 backdrop-blur-sm hidden lg:hidden" onclick="closeSidebar()"></div>

<!-- ══ Sidebar ════════════════════════════════════════════════════════════ -->
<aside id="sidebar" class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col bg-slate-900 -translate-x-full lg:translate-x-0">
    <div class="flex items-center gap-3 px-5 py-5 border-b border-slate-800">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-600">
            <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
        </div>
        <div>
            <p class="text-base font-bold text-white leading-tight"><?= e(SITE_NAME) ?></p>
            <p class="text-xs text-slate-400">VTU Platform</p>
        </div>
    </div>
    <nav id="sidebarNav" class="flex-1 overflow-y-auto px-3 py-4 space-y-0.5">
        <?php foreach ($navItems as $item): ?>
            <?php if (!empty($item['divider'])): ?><div class="my-3 border-t border-slate-800"></div><?php endif; ?>
            <?php $isActive = ($currentPage === $item['page']); ?>
            <a href="<?= e($item['href']) ?>" class="group flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-all
                <?= $isActive ? 'bg-brand-600/15 text-brand-400 border-l-2 border-brand-500 pl-[10px]' : 'text-slate-400 hover:bg-slate-800/60 hover:text-white border-l-2 border-transparent' ?>">
                <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><?= $item['icon'] ?></svg>
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php if ($user['role'] === 'user'): ?>
    <div class="mx-3 mb-3 rounded-xl bg-gradient-to-br from-brand-700 to-teal-700 p-4">
        <p class="text-xs font-semibold text-white">Become a Reseller</p>
        <p class="mt-0.5 text-xs text-brand-200">Earn commissions on every sale.</p>
        <a href="profile.php#upgrade" class="mt-2 inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-medium text-white hover:bg-white/25 transition-colors">
            Upgrade now
            <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
        </a>
    </div>
    <?php endif; ?>
    <div class="border-t border-slate-800 p-4">
        <div class="flex items-center gap-3">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white"><?= e($initials) ?></div>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-white"><?= e($user['name']) ?></p>
                <p class="text-xs text-slate-400 capitalize"><?= e($user['role']) ?></p>
            </div>
            <a href="logout.php" title="Sign out" class="shrink-0 rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white transition-colors">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            </a>
        </div>
    </div>
</aside>

<!-- ══ Main content ═══════════════════════════════════════════════════════ -->
<div class="flex min-h-screen flex-col lg:ml-64">

    <!-- Top bar -->
    <header class="sticky top-0 z-20 flex items-center justify-between border-b border-gray-200 bg-white/90 backdrop-blur-md px-4 py-3.5 lg:px-6">
        <div class="flex items-center gap-3">
            <button onclick="openSidebar()" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 lg:hidden">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div>
                <p class="text-base font-semibold text-gray-900 leading-tight">Buy Data</p>
                <p class="hidden text-xs text-gray-400 sm:block">SME, Gifting &amp; Corporate bundles</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="notifications.php" class="relative rounded-lg p-2 text-gray-500 hover:bg-gray-100">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                <?php if ($unreadNotifs > 0): ?>
                <span class="absolute right-1 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-500 text-[10px] font-bold text-white"><?= min($unreadNotifs,9) ?><?= $unreadNotifs>9?'+':'' ?></span>
                <?php endif; ?>
            </a>
            <a href="profile.php" class="flex items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-1.5 hover:bg-gray-100">
                <div class="flex h-7 w-7 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white"><?= e($initials) ?></div>
                <span class="hidden text-sm font-medium text-gray-700 sm:block"><?= e($firstName) ?></span>
            </a>
        </div>
    </header>

    <main class="flex-1 p-4 lg:p-6">

        <!-- Flash / error banner -->
        <?php if ($flash || !empty($errors)): ?>
        <div id="alertBanner" class="mb-5 flex items-start gap-3 rounded-xl p-4 text-sm
            <?= ($flash && $flash['type']==='success') ? 'bg-green-50 border border-green-200 text-green-700' : 'bg-red-50 border border-red-200 text-red-700' ?>">
            <svg class="mt-0.5 h-5 w-5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <?php if ($flash && $flash['type']==='success'): ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                <?php else: ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                <?php endif; ?>
            </svg>
            <div class="flex-1">
                <?php if ($flash): ?>
                    <p><?= e($flash['msg']) ?></p>
                <?php else: ?>
                    <p class="font-medium">Please fix the following:</p>
                    <ul class="mt-1 list-disc pl-4 space-y-0.5">
                        <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <button onclick="document.getElementById('alertBanner').remove()" class="shrink-0 opacity-60 hover:opacity-100">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <?php endif; ?>

        <!-- ── Two-panel layout ──────────────────────────────────────────── -->
        <div class="flex flex-col gap-6 xl:flex-row xl:items-start xl:gap-8">

            <!-- ── LEFT: steps ──────────────────────────────────────────── -->
            <div class="flex-1 space-y-6">

                <!-- ── Step 1: Select Network ─────────────────────────── -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">1</span>
                        <h3 class="text-sm font-semibold text-gray-900">Select Network</h3>
                    </div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <?php foreach ($networks as $netKey => $net): ?>
                        <button
                            type="button"
                            onclick="selectNetwork('<?= $netKey ?>')"
                            id="net-<?= $netKey ?>"
                            class="net-card relative flex flex-col items-center gap-2.5 rounded-xl border-2 border-gray-200 bg-gray-50 p-4 hover:border-gray-300 hover:bg-gray-100 transition-all"
                        >
                            <?php if (!empty($net['popular'])): ?>
                            <span class="absolute -top-2 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-brand-600 px-2 py-0.5 text-[10px] font-bold text-white">Popular</span>
                            <?php endif; ?>

                            <!-- Network badge -->
                            <div class="flex h-12 w-12 items-center justify-center rounded-xl <?= $net['bg'] ?>">
                                <span class="text-sm font-extrabold <?= $net['text'] ?> leading-none text-center"><?= $net['abbr'] ?></span>
                            </div>

                            <div class="text-center">
                                <p class="text-xs font-semibold text-gray-900"><?= e($net['abbr']) ?></p>
                                <p class="text-[10px] text-gray-400">Nigeria</p>
                            </div>

                            <!-- Selected checkmark overlay -->
                            <div id="check-<?= $netKey ?>" class="absolute right-2 top-2 hidden">
                                <div class="flex h-5 w-5 items-center justify-center rounded-full bg-brand-600">
                                    <svg class="h-3 w-3 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                </div>
                            </div>
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <?php if (isset($errors['network'])): ?>
                    <p class="mt-2 text-xs text-red-600"><?= e($errors['network']) ?></p>
                    <?php endif; ?>
                </div>

                <!-- ── Step 2: Phone Number ────────────────────────────── -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">2</span>
                        <h3 class="text-sm font-semibold text-gray-900">Enter Phone Number</h3>
                    </div>
                    <div class="flex items-center gap-2">
                        <!-- Country flag + code -->
                        <div class="flex items-center gap-1.5 shrink-0 rounded-xl border border-gray-200 bg-gray-50 px-3 py-3 text-sm text-gray-600">
                            <span>🇳🇬</span>
                            <span class="font-medium">+234</span>
                        </div>
                        <!-- Phone input -->
                        <div class="relative flex-1">
                            <input
                                type="tel"
                                id="phoneInput"
                                name="phone"
                                maxlength="11"
                                placeholder="08012345678"
                                value="<?= e($formData['phone'] ?? '') ?>"
                                oninput="validatePhone(this)"
                                class="w-full rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm font-medium tracking-wider text-gray-900 placeholder-gray-400 transition-all duration-200 focus:border-brand-500 focus:bg-white focus:ring-2 focus:ring-brand-500/20 <?= isset($errors['phone']) ? 'phone-invalid' : '' ?>"
                                autocomplete="tel"
                            >
                            <!-- Validation icon -->
                            <div id="phoneIcon" class="absolute right-3 top-1/2 -translate-y-1/2 hidden">
                                <svg id="phoneCheck" class="hidden h-5 w-5 text-green-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <svg id="phoneCross" class="hidden h-5 w-5 text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            </div>
                        </div>
                    </div>
                    <p id="phoneHint" class="mt-2 text-xs text-gray-400">Enter the 11-digit number to receive data (e.g. 0801 234 5678)</p>
                    <?php if (isset($errors['phone'])): ?>
                    <p class="mt-1 text-xs text-red-600"><?= e($errors['phone']) ?></p>
                    <?php endif; ?>
                </div>

                <!-- ── Step 3: Data Type + Plan Grid ──────────────────── -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">3</span>
                        <h3 class="text-sm font-semibold text-gray-900">Choose Data Plan</h3>
                    </div>

                    <!-- Data type tabs -->
                    <div class="mb-4 flex gap-2 overflow-x-auto pb-1" id="dataTypeTabs">
                        <?php foreach ($dataTypes as $typeKey => $typeLabel): ?>
                        <button
                            type="button"
                            id="tab-<?= $typeKey ?>"
                            onclick="selectDataType('<?= $typeKey ?>')"
                            class="type-tab shrink-0 rounded-lg px-3 py-1.5 text-xs font-semibold transition-all
                                <?= $typeKey === 'SME' ? 'bg-brand-600 text-white shadow-sm' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' ?>"
                        ><?= $typeLabel ?></button>
                        <?php endforeach; ?>
                    </div>

                    <!-- Plans grid -->
                    <div id="plansGrid" class="min-h-32">

                        <!-- No network selected placeholder -->
                        <div id="noNetworkMsg" class="flex flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed border-gray-200 py-12 text-center">
                            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-gray-100">
                                <svg class="h-6 w-6 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0"/></svg>
                            </div>
                            <div>
                                <p class="text-sm font-medium text-gray-600">Select a network first</p>
                                <p class="text-xs text-gray-400 mt-0.5">Available data plans will appear here</p>
                            </div>
                        </div>

                        <!-- Plans rendered here by JS -->
                        <div id="planCards" class="hidden grid grid-cols-2 gap-3 sm:grid-cols-3 slide-up"></div>

                        <!-- No plans for this type -->
                        <div id="noPlansMsg" class="hidden flex flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed border-gray-200 py-10 text-center">
                            <p class="text-sm font-medium text-gray-500">No plans available</p>
                            <p class="text-xs text-gray-400">No <?= '' ?>plans found for this network and type.<br>Please try another option or contact support.</p>
                        </div>
                    </div>

                    <?php if (isset($errors['plan'])): ?>
                    <p class="mt-3 text-xs text-red-600"><?= e($errors['plan']) ?></p>
                    <?php endif; ?>
                </div>

            </div><!-- /left panel -->

            <!-- ── RIGHT: Order summary (sticky) ─────────────────────── -->
            <div class="w-full xl:w-80 xl:shrink-0">
                <div class="sticky top-20 space-y-4">

                    <!-- Wallet balance pill -->
                    <div class="flex items-center justify-between rounded-2xl bg-gradient-to-r from-brand-600 to-teal-500 px-5 py-4 text-white">
                        <div>
                            <p class="text-xs font-medium text-brand-100">Wallet Balance</p>
                            <p id="walletDisplay" class="mt-1 text-2xl font-extrabold tracking-tight">
                                <?= money((float)$user['wallet_balance']) ?>
                            </p>
                        </div>
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-white/20">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                        </div>
                    </div>

                    <!-- Order summary card -->
                    <form method="POST" action="buy-data.php" id="purchaseForm" novalidate>
                        <input type="hidden" name="csrf_token"  value="<?= e($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="network"     id="hiddenNetwork"  value="<?= e($formData['network'] ?? '') ?>">
                        <input type="hidden" name="phone"       id="hiddenPhone"    value="<?= e($formData['phone'] ?? '') ?>">
                        <input type="hidden" name="plan_db_id"  id="hiddenPlanId"   value="<?= e($formData['plan_db_id'] ?? '') ?>">

                        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                            <h3 class="mb-4 text-sm font-semibold text-gray-900">Order Summary</h3>

                            <div class="space-y-3 text-sm">
                                <!-- Network row -->
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Network</span>
                                    <span id="sumNetwork" class="font-medium text-gray-900">—</span>
                                </div>

                                <!-- Plan row -->
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Plan</span>
                                    <span id="sumPlan" class="font-medium text-gray-900 text-right max-w-[140px]">—</span>
                                </div>

                                <!-- Validity row -->
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Validity</span>
                                    <span id="sumValidity" class="font-medium text-gray-900">—</span>
                                </div>

                                <!-- Phone row -->
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Phone</span>
                                    <span id="sumPhone" class="font-medium text-gray-900">—</span>
                                </div>

                                <div class="my-1 border-t border-gray-100"></div>

                                <!-- Cost row -->
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Cost</span>
                                    <span id="sumCost" class="font-semibold text-gray-900">—</span>
                                </div>

                                <!-- Balance after -->
                                <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2">
                                    <span class="text-xs text-gray-500">Balance after</span>
                                    <span id="sumBalance" class="text-xs font-bold text-gray-900">—</span>
                                </div>

                                <!-- Insufficient warning -->
                                <div id="insufficientWarn" class="hidden flex items-start gap-2 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">
                                    <svg class="mt-0.5 h-4 w-4 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                    <span>Insufficient balance. <a href="fund-wallet.php" class="underline font-semibold">Fund wallet</a> to continue.</span>
                                </div>
                            </div>

                            <!-- Buy button -->
                            <button
                                type="submit"
                                id="buyBtn"
                                disabled
                                class="mt-5 w-full rounded-xl bg-brand-600 py-3 text-sm font-bold text-white shadow-lg shadow-brand-600/25 transition-all duration-200
                                       hover:bg-brand-700 hover:shadow-brand-700/30 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2
                                       active:scale-[.98] disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                <span id="buyBtnLabel" class="flex items-center justify-center gap-2">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    Complete Purchase
                                </span>
                                <span id="buyBtnSpinner" class="hidden items-center justify-center">
                                    <svg class="h-5 w-5 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                                    Processing…
                                </span>
                            </button>

                            <p class="mt-3 text-center text-[11px] text-gray-400">
                                Your wallet will be debited instantly. Funds are refunded automatically if delivery fails.
                            </p>
                        </div>
                    </form>

                    <!-- Quick fund link -->
                    <a href="fund-wallet.php" class="flex items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50 py-3 text-sm font-medium text-brand-700 hover:bg-brand-100 transition-colors">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                        Top Up Wallet
                    </a>
                </div>
            </div><!-- /right panel -->

        </div><!-- /two-panel -->
    </main>

    <footer class="border-t border-gray-100 bg-white px-6 py-4 mt-6">
        <div class="flex flex-col items-center justify-between gap-2 sm:flex-row">
            <p class="text-xs text-gray-400">&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. All rights reserved.</p>
            <div class="flex gap-4">
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600">Support</a>
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600">Terms</a>
            </div>
        </div>
    </footer>
</div>

<!-- All available plans as JSON for JS consumption -->
<script>
const PLANS_JSON   = <?= $plansJson ?>;
const WALLET_BAL   = <?= json_encode((float)$user['wallet_balance']) ?>;
const CURRENCY_SYM = '&#8358;';

// ── State ────────────────────────────────────────────────────────────────
let selectedNetwork  = '<?= e($formData['network'] ?? '') ?>';
let selectedDataType = 'SME';
let selectedPlanId   = <?= (int)($formData['plan_db_id'] ?? 0) ?>;
let selectedPlan     = null;

// ── Sidebar ──────────────────────────────────────────────────────────────
const sidebar  = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebarBackdrop');
function openSidebar()  { sidebar.classList.remove('-translate-x-full'); backdrop.classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeSidebar() { sidebar.classList.add('-translate-x-full');    backdrop.classList.add('hidden');    document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if (e.key==='Escape') closeSidebar(); });

// ── Format currency ───────────────────────────────────────────────────────
function formatMoney(n) {
    return '₦' + Number(n).toLocaleString('en-NG', {minimumFractionDigits:2, maximumFractionDigits:2});
}

// ── Select network ────────────────────────────────────────────────────────
function selectNetwork(net) {
    selectedNetwork = net;
    selectedPlanId  = 0;
    selectedPlan    = null;

    // Reset card styles
    document.querySelectorAll('.net-card').forEach(c => {
        c.classList.remove('ring-2','border-brand-500','border-2');
        c.classList.add('border-gray-200');
    });
    document.querySelectorAll('[id^="check-"]').forEach(c => c.classList.add('hidden'));

    // Highlight selected
    const card = document.getElementById('net-' + net);
    if (card) {
        card.classList.remove('border-gray-200');
        card.classList.add('border-2','border-brand-500','ring-2','ring-brand-500/20');
    }
    const check = document.getElementById('check-' + net);
    if (check) check.classList.remove('hidden');

    // Update hidden form field
    document.getElementById('hiddenNetwork').value = net;

    // Render plans for this network + current type
    renderPlans();
    updateSummary();
}

// ── Select data type tab ─────────────────────────────────────────────────
function selectDataType(type) {
    selectedDataType = type;
    selectedPlanId   = 0;
    selectedPlan     = null;

    // Update tab styles
    document.querySelectorAll('.type-tab').forEach(t => {
        t.classList.remove('bg-brand-600','text-white','shadow-sm');
        t.classList.add('bg-gray-100','text-gray-600');
    });
    const tab = document.getElementById('tab-' + type);
    if (tab) {
        tab.classList.remove('bg-gray-100','text-gray-600');
        tab.classList.add('bg-brand-600','text-white','shadow-sm');
    }

    renderPlans();
    updateSummary();
}

// ── Render plan cards for selected network + type ─────────────────────────
function renderPlans() {
    const noNet   = document.getElementById('noNetworkMsg');
    const cards   = document.getElementById('planCards');
    const noPlans = document.getElementById('noPlansMsg');

    if (!selectedNetwork) {
        noNet.classList.remove('hidden');
        cards.classList.add('hidden');
        noPlans.classList.add('hidden');
        return;
    }

    noNet.classList.add('hidden');

    const plans = PLANS_JSON?.[selectedNetwork]?.[selectedDataType] || [];

    if (!plans.length) {
        cards.classList.add('hidden');
        noPlans.classList.remove('hidden');
        return;
    }

    noPlans.classList.add('hidden');
    cards.classList.remove('hidden');

    cards.innerHTML = plans.map(p => {
        const isSelected = p.id == selectedPlanId;
        return `
        <div
            class="plan-card flex flex-col gap-2 rounded-xl border-2 p-4 ${isSelected ? 'selected border-brand-500 bg-brand-50' : 'border-gray-200 bg-gray-50 hover:border-gray-300 hover:bg-gray-100'}"
            onclick="selectPlan(${p.id}, '${esc(p.plan_name)}', ${p.sell_price}, '${esc(p.validity)}')"
        >
            <div class="flex items-start justify-between gap-1">
                <p class="text-base font-extrabold text-gray-900 leading-tight">${esc(p.plan_name)}</p>
                <span class="shrink-0 rounded-full bg-brand-100 px-1.5 py-0.5 text-[10px] font-semibold text-brand-700">${esc(selectedDataType)}</span>
            </div>
            <div class="flex items-center gap-1 text-xs text-gray-500">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                ${esc(p.validity)}
            </div>
            <p class="mt-1 text-lg font-bold text-brand-600">${formatMoney(p.sell_price)}</p>
            ${isSelected ? '<div class="flex items-center gap-1 text-xs font-semibold text-brand-600"><svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg> Selected</div>' : ''}
        </div>`;
    }).join('');
}

function esc(str) {
    const d = document.createElement('div');
    d.textContent = String(str ?? '');
    return d.innerHTML;
}

// ── Select a plan ─────────────────────────────────────────────────────────
function selectPlan(id, name, price, validity) {
    selectedPlanId = id;
    selectedPlan   = { id, name, price, validity };
    document.getElementById('hiddenPlanId').value = id;
    renderPlans();   // re-render to show selected state
    updateSummary();
}

// ── Phone validation ──────────────────────────────────────────────────────
function validatePhone(input) {
    const val      = input.value.replace(/\D/g,'');
    input.value    = val.slice(0, 11);   // cap at 11 digits
    const valid    = /^0[789]\d{9}$/.test(val);
    const iconWrap = document.getElementById('phoneIcon');
    const check    = document.getElementById('phoneCheck');
    const cross    = document.getElementById('phoneCross');
    const hint     = document.getElementById('phoneHint');

    iconWrap.classList.toggle('hidden', val.length === 0);
    check.classList.toggle('hidden', !valid);
    cross.classList.toggle('hidden', valid || val.length === 0);

    input.classList.toggle('phone-valid',   valid);
    input.classList.toggle('phone-invalid', !valid && val.length > 0);

    if (valid) {
        hint.textContent    = '✓ Valid phone number';
        hint.className      = 'mt-2 text-xs text-green-600 font-medium';
    } else if (val.length > 0) {
        hint.textContent    = 'Must be 11 digits starting with 070, 080, 081, 090, 091 etc.';
        hint.className      = 'mt-2 text-xs text-red-500';
    } else {
        hint.textContent    = 'Enter the 11-digit number to receive data (e.g. 0801 234 5678)';
        hint.className      = 'mt-2 text-xs text-gray-400';
    }

    document.getElementById('hiddenPhone').value = val;
    updateSummary();
}

// ── Update order summary card ─────────────────────────────────────────────
function updateSummary() {
    const phone   = document.getElementById('phoneInput').value.replace(/\D/,'').slice(0,11);
    const hasAll  = selectedNetwork && selectedPlan && /^0[789]\d{9}$/.test(phone);

    document.getElementById('sumNetwork').textContent  = selectedNetwork  || '—';
    document.getElementById('sumPlan').textContent     = selectedPlan     ? selectedPlan.name     : '—';
    document.getElementById('sumValidity').textContent = selectedPlan     ? selectedPlan.validity  : '—';
    document.getElementById('sumPhone').textContent    = phone.length===11 ? phone : '—';
    document.getElementById('sumCost').textContent     = selectedPlan     ? formatMoney(selectedPlan.price) : '—';

    const insufficient  = document.getElementById('insufficientWarn');
    const buyBtn        = document.getElementById('buyBtn');
    const sumBalEl      = document.getElementById('sumBalance');

    if (selectedPlan) {
        const balAfter = WALLET_BAL - selectedPlan.price;
        sumBalEl.textContent = formatMoney(Math.max(0, balAfter));
        sumBalEl.className   = 'text-xs font-bold ' + (balAfter < 0 ? 'text-red-600' : 'text-gray-900');

        if (balAfter < 0) {
            insufficient.classList.remove('hidden');
            buyBtn.disabled = true;
        } else {
            insufficient.classList.add('hidden');
            buyBtn.disabled = !hasAll;
        }
    } else {
        sumBalEl.textContent = '—';
        sumBalEl.className   = 'text-xs font-bold text-gray-900';
        insufficient.classList.add('hidden');
        buyBtn.disabled      = true;
    }
}

// ── Form submit — show spinner ────────────────────────────────────────────
document.getElementById('purchaseForm').addEventListener('submit', function(e) {
    const phone   = document.getElementById('phoneInput').value.replace(/\D/g,'');
    const network = document.getElementById('hiddenNetwork').value;
    const planId  = document.getElementById('hiddenPlanId').value;

    if (!network) { e.preventDefault(); alert('Please select a network.'); return; }
    if (!/^0[789]\d{9}$/.test(phone)) { e.preventDefault(); alert('Please enter a valid 11-digit phone number.'); return; }
    if (!planId) { e.preventDefault(); alert('Please select a data plan.'); return; }

    // Sync hidden phone field
    document.getElementById('hiddenPhone').value = phone;

    // Spinner
    document.getElementById('buyBtnLabel').classList.add('hidden');
    document.getElementById('buyBtnSpinner').classList.remove('hidden');
    document.getElementById('buyBtnSpinner').classList.add('flex');
    document.getElementById('buyBtn').disabled = true;
});

// ── Init: restore state if POST failed ───────────────────────────────────
(function init() {
    if (selectedNetwork) selectNetwork(selectedNetwork);
    if (document.getElementById('phoneInput').value) {
        validatePhone(document.getElementById('phoneInput'));
    }

    // If plan was POSTed but had errors, try to re-select it
    <?php if (!empty($formData['plan_db_id']) && !empty($formData['network']) && !empty($allPlans)): ?>
    const prevPlanId = <?= (int)$formData['plan_db_id'] ?>;
    const prevNet    = '<?= e($formData['network']) ?>';
    const plans      = PLANS_JSON?.[prevNet] ?? {};
    Object.values(plans).flat().forEach(p => {
        if (p.id == prevPlanId) {
            selectPlan(p.id, p.plan_name, p.sell_price, p.validity);
        }
    });
    <?php endif; ?>
})();

// Auto-dismiss flash after 5s
const alertEl = document.getElementById('alertBanner');
if (alertEl) setTimeout(() => alertEl.remove(), 6000);
</script>

</body>
</html>
