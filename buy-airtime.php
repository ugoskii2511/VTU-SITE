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

// ── Load per-network discount rates for this user's role ──────────────────
$rStmt = $db->prepare(
    'SELECT network, discount_pct FROM airtime_rates WHERE role = ? AND is_active = 1'
);
$rStmt->execute([$user['role'] === 'reseller' ? 'reseller' : 'user']);
$rates = [];
foreach ($rStmt->fetchAll() as $r) {
    $rates[$r['network']] = (float)$r['discount_pct'];
}

// ── Notification count ─────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── CSRF ──────────────────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── User initials ─────────────────────────────────────────────────────────
$nameParts = explode(' ', trim($user['name']));
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));
$firstName = $nameParts[0];

// ── Flash ─────────────────────────────────────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── Airtime limits ────────────────────────────────────────────────────────
$minAmount = 50;
$maxAmount = 50000;

// ── Network UI config ─────────────────────────────────────────────────────
$networks = [
    'MTN'     => ['bg'=>'bg-yellow-400', 'text'=>'text-gray-900', 'selBorder'=>'border-yellow-400', 'ring'=>'ring-yellow-300', 'popular'=>true],
    'Airtel'  => ['bg'=>'bg-red-500',    'text'=>'text-white',    'selBorder'=>'border-red-400',    'ring'=>'ring-red-300'],
    'Glo'     => ['bg'=>'bg-green-500',  'text'=>'text-white',    'selBorder'=>'border-green-400',  'ring'=>'ring-green-300'],
    '9mobile' => ['bg'=>'bg-teal-700',   'text'=>'text-white',    'selBorder'=>'border-teal-500',   'ring'=>'ring-teal-300'],
];

// Preset face-value amounts
$presetAmounts = [100, 200, 500, 1000, 2000, 5000];

// ── POST handler ──────────────────────────────────────────────────────────
$errors   = [];
$formData = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    } else {
        $network    = trim($_POST['network'] ?? '');
        $phone      = preg_replace('/\D/', '', $_POST['phone'] ?? '');
        $faceValue  = (float)($_POST['amount'] ?? 0);
        $formData   = ['network' => $network, 'phone' => $phone, 'amount' => $faceValue];

        // Validate network
        if (!array_key_exists($network, $networks)) {
            $errors['network'] = 'Please select a valid network.';
        }

        // Validate phone (11-digit Nigerian)
        if (!preg_match('/^0[789]\d{9}$/', $phone)) {
            $errors['phone'] = 'Enter a valid 11-digit Nigerian phone number (e.g. 08012345678).';
        }

        // Validate amount
        if ($faceValue < $minAmount || $faceValue > $maxAmount) {
            $errors['amount'] = sprintf(
                'Amount must be between %s and %s.',
                money($minAmount), money($maxAmount)
            );
        }

        if (empty($errors)) {
            $discountPct = $rates[$network] ?? 0.0;
            $cost        = round($faceValue * (1 - $discountPct / 100), 2);

            if ((float)$user['wallet_balance'] < $cost) {
                $errors['balance'] = sprintf(
                    'Insufficient balance. You need %s but your wallet has %s.',
                    money($cost),
                    money((float)$user['wallet_balance'])
                );
            } else {
                $db->beginTransaction();
                try {
                    // Atomic deduction — prevents overdraft under concurrent requests
                    $deduct = $db->prepare(
                        'UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ? AND wallet_balance >= ?'
                    );
                    $deduct->execute([$cost, $userId, $cost]);

                    if ($deduct->rowCount() !== 1) {
                        throw new RuntimeException('Insufficient wallet balance. Please refresh and try again.');
                    }

                    $balBefore = (float)$user['wallet_balance'];
                    $balAfter  = $balBefore - $cost;
                    $ref       = generate_ref('AIR');

                    $db->prepare(
                        'INSERT INTO transactions
                         (user_id, type, category, amount, balance_before, balance_after,
                          description, reference, status, metadata)
                         VALUES (?, "debit", "airtime", ?, ?, ?, ?, ?, "pending", ?)'
                    )->execute([
                        $userId,
                        $cost,
                        $balBefore,
                        $balAfter,
                        $network . ' ₦' . number_format($faceValue, 2) . ' airtime → ' . $phone,
                        $ref,
                        json_encode([
                            'network'      => $network,
                            'phone'        => $phone,
                            'face_value'   => $faceValue,
                            'cost'         => $cost,
                            'discount_pct' => $discountPct,
                        ]),
                    ]);
                    $txId = (int)$db->lastInsertId();

                    // ── Call Peyflex ──────────────────────────────────────
                    $apiResult = purchaseAirtimeViaApi([
                        'network'   => $network,
                        'phone'     => $phone,
                        'amount'    => $faceValue,   // send face value to provider
                        'reference' => $ref,
                    ]);

                    $txStatus = $apiResult['success'] ? 'successful' : 'failed';
                    $db->prepare('UPDATE transactions SET status = ?, provider_ref = ? WHERE id = ?')
                       ->execute([$txStatus, $apiResult['provider_ref'] ?? null, $txId]);

                    // Auto-refund on failure
                    if (!$apiResult['success']) {
                        $db->prepare('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?')
                           ->execute([$cost, $userId]);
                    }

                    $db->commit();

                    if ($apiResult['success']) {
                        $_SESSION['flash'] = [
                            'type' => 'success',
                            'msg'  => "✓ ₦" . number_format($faceValue, 2) . " {$network} airtime sent to {$phone}! Ref: {$ref}",
                        ];
                        redirect(SITE_URL . '/dashboard.php');
                    } else {
                        $errors['api'] = 'Purchase failed: ' . ($apiResult['message'] ?? 'Provider error.')
                                       . ' Your wallet has been automatically refunded.';
                        // Refresh balance
                        $user['wallet_balance'] = $db->prepare('SELECT wallet_balance FROM users WHERE id = ?')
                            ->execute([$userId]) ? null : null;
                        $wq = $db->prepare('SELECT wallet_balance FROM users WHERE id = ?');
                        $wq->execute([$userId]);
                        $user['wallet_balance'] = $wq->fetchColumn();
                    }

                } catch (Exception $e) {
                    $db->rollBack();
                    error_log("Airtime purchase failed — user {$userId}: " . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

// ── Peyflex airtime purchase ──────────────────────────────────────────────
function purchaseAirtimeViaApi(array $p): array
{
    static $networkIds = ['MTN' => 1, 'Airtel' => 2, 'Glo' => 3, '9mobile' => 4];

    if (!defined('PEYFLEX_API_TOKEN') || PEYFLEX_API_TOKEN === '') {
        error_log('purchaseAirtimeViaApi: PEYFLEX_API_TOKEN not configured');
        return ['success' => false, 'provider_ref' => null, 'message' => 'VTU provider not configured.'];
    }

    $networkId = $networkIds[$p['network']] ?? null;
    if ($networkId === null) {
        return ['success' => false, 'provider_ref' => null, 'message' => 'Unknown network: ' . $p['network']];
    }

    $payload = json_encode([
        'network'    => $networkId,
        'phone'      => $p['phone'],
        'amount'     => $p['amount'],
        'request_id' => $p['reference'],
    ]);

    $ch = curl_init(PEYFLEX_BASE_URL . '/airtime/purchase');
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

    if ($curlErr) {
        error_log("Peyflex airtime cURL error (ref={$p['reference']}): {$curlErr}");
        return ['success' => false, 'provider_ref' => null, 'message' => 'Network error contacting provider. Please try again.'];
    }

    $res = json_decode($body, true);
    if (!is_array($res)) {
        error_log("Peyflex airtime non-JSON HTTP {$httpCode} (ref={$p['reference']}): {$body}");
        return ['success' => false, 'provider_ref' => null, 'message' => 'Invalid response from VTU provider.'];
    }

    error_log("Peyflex airtime HTTP {$httpCode} (ref={$p['reference']}): status=" . ($res['status'] ?? 'n/a'));

    $providerRef = $res['data']['id'] ?? ($res['data']['reference'] ?? ($res['reference'] ?? null));
    $isSuccess   = ($res['status'] === true || $res['status'] === 'success')
                   && $httpCode >= 200 && $httpCode < 300;

    if (!$isSuccess) {
        return ['success' => false, 'provider_ref' => $providerRef, 'message' => $res['message'] ?? 'Airtime purchase declined by provider.'];
    }

    return [
        'success'      => true,
        'provider_ref' => (string)($providerRef ?? $p['reference']),
        'message'      => $res['message'] ?? 'Airtime delivered successfully.',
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

// Pass rates + config to JS
$ratesJson  = json_encode($rates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
$presetsJson = json_encode($presetAmounts);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Buy Airtime — <?= e(SITE_NAME) ?></title>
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

        .net-card  { transition: all .15s ease; cursor:pointer; }
        .net-card.selected { transform:scale(1.04); }

        .preset-chip { transition: all .15s ease; cursor:pointer; }
        .preset-chip.selected { background:#059669; color:#fff; border-color:#059669; box-shadow:0 4px 14px rgb(5 150 105/.25); transform:scale(1.04); }
        .preset-chip:not(.selected):hover { border-color:#10b981; color:#059669; background:#ecfdf5; }

        .phone-valid   { border-color:#10b981 !important; background:#f0fdf4 !important; }
        .phone-invalid { border-color:#ef4444 !important; background:#fff5f5 !important; }

        @keyframes slide-up { from{opacity:0;transform:translateY(10px)} to{opacity:1;transform:translateY(0)} }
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
            <?php $active = ($currentPage === $item['page']); ?>
            <a href="<?= e($item['href']) ?>" class="group flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-all
                <?= $active ? 'bg-brand-600/15 text-brand-400 border-l-2 border-brand-500 pl-[10px]' : 'text-slate-400 hover:bg-slate-800/60 hover:text-white border-l-2 border-transparent' ?>">
                <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><?= $item['icon'] ?></svg>
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($user['role'] === 'user'): ?>
    <div class="mx-3 mb-3 rounded-xl bg-gradient-to-br from-brand-700 to-teal-700 p-4">
        <p class="text-xs font-semibold text-white">Become a Reseller</p>
        <p class="mt-0.5 text-xs text-brand-200">Earn bigger discounts on every sale.</p>
        <a href="profile.php#upgrade" class="mt-2 inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-medium text-white hover:bg-white/25 transition-colors">
            Upgrade now <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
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

<!-- ══ Main ═══════════════════════════════════════════════════════════════ -->
<div class="flex min-h-screen flex-col lg:ml-64">

    <!-- Top bar -->
    <header class="sticky top-0 z-20 flex items-center justify-between border-b border-gray-200 bg-white/90 backdrop-blur-md px-4 py-3.5 lg:px-6">
        <div class="flex items-center gap-3">
            <button onclick="openSidebar()" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 lg:hidden">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div>
                <p class="text-base font-semibold text-gray-900 leading-tight">Buy Airtime</p>
                <p class="hidden text-xs text-gray-400 sm:block">All networks · instant delivery · discounted rates</p>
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

        <!-- Error / success flash -->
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
                        <?php foreach ($errors as $err): ?><li><?= e((string)$err) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <button onclick="document.getElementById('alertBanner').remove()" class="shrink-0 opacity-60 hover:opacity-100">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <?php endif; ?>

        <!-- Two-panel layout -->
        <div class="flex flex-col gap-6 xl:flex-row xl:items-start xl:gap-8">

            <!-- ── LEFT: Steps ──────────────────────────────────────────── -->
            <div class="flex-1 space-y-5">

                <!-- Step 1: Network -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">1</span>
                        <h3 class="text-sm font-semibold text-gray-900">Select Network</h3>
                    </div>

                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <?php foreach ($networks as $netKey => $net): ?>
                        <?php $disc = $rates[$netKey] ?? 0; ?>
                        <button
                            type="button"
                            onclick="selectNetwork('<?= $netKey ?>', <?= (float)$disc ?>)"
                            id="net-<?= $netKey ?>"
                            class="net-card relative flex flex-col items-center gap-2.5 rounded-xl border-2 border-gray-200 bg-gray-50 p-4 hover:border-gray-300 hover:bg-gray-100 transition-all"
                        >
                            <?php if (!empty($net['popular'])): ?>
                            <span class="absolute -top-2 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-brand-600 px-2 py-0.5 text-[10px] font-bold text-white">Popular</span>
                            <?php endif; ?>

                            <div class="flex h-12 w-12 items-center justify-center rounded-xl <?= $net['bg'] ?>">
                                <span class="text-sm font-extrabold <?= $net['text'] ?> leading-none"><?= $netKey ?></span>
                            </div>

                            <div class="text-center">
                                <p class="text-xs font-semibold text-gray-900"><?= e($netKey) ?></p>
                                <?php if ($disc > 0): ?>
                                <p class="text-[10px] font-semibold text-brand-600"><?= $disc ?>% off</p>
                                <?php else: ?>
                                <p class="text-[10px] text-gray-400">No discount</p>
                                <?php endif; ?>
                            </div>

                            <!-- Checkmark overlay -->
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

                <!-- Step 2: Phone Number -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">2</span>
                        <h3 class="text-sm font-semibold text-gray-900">Enter Phone Number</h3>
                    </div>

                    <div class="flex items-center gap-2">
                        <div class="flex items-center gap-1.5 shrink-0 rounded-xl border border-gray-200 bg-gray-50 px-3 py-3 text-sm text-gray-600">
                            <span>🇳🇬</span>
                            <span class="font-medium">+234</span>
                        </div>
                        <div class="relative flex-1">
                            <input
                                type="tel"
                                id="phoneInput"
                                placeholder="08012345678"
                                maxlength="11"
                                value="<?= e($formData['phone'] ?? '') ?>"
                                oninput="validatePhone(this)"
                                class="w-full rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm font-medium tracking-wider text-gray-900 placeholder-gray-400 transition-all duration-200 focus:border-brand-500 focus:bg-white focus:ring-2 focus:ring-brand-500/20 <?= isset($errors['phone']) ? 'phone-invalid' : '' ?>"
                                autocomplete="tel"
                            >
                            <div id="phoneIcon" class="absolute right-3 top-1/2 -translate-y-1/2 hidden">
                                <svg id="phoneCheck" class="hidden h-5 w-5 text-green-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <svg id="phoneCross" class="hidden h-5 w-5 text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            </div>
                        </div>
                    </div>
                    <p id="phoneHint" class="mt-2 text-xs text-gray-400">Enter the 11-digit number to receive airtime (e.g. 0801 234 5678)</p>
                    <?php if (isset($errors['phone'])): ?>
                    <p class="mt-1 text-xs text-red-600"><?= e($errors['phone']) ?></p>
                    <?php endif; ?>
                </div>

                <!-- Step 3: Amount -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="mb-4 flex items-center gap-2">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">3</span>
                        <h3 class="text-sm font-semibold text-gray-900">Enter Airtime Amount</h3>
                        <!-- Active network discount badge -->
                        <span id="discountBadge" class="hidden ml-auto rounded-full bg-brand-100 px-2.5 py-0.5 text-xs font-semibold text-brand-700"></span>
                    </div>

                    <!-- Preset chips -->
                    <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                        <?php foreach ($presetAmounts as $pa): ?>
                        <button
                            type="button"
                            onclick="selectPreset(<?= $pa ?>)"
                            id="preset-<?= $pa ?>"
                            class="preset-chip rounded-xl border-2 border-gray-200 bg-gray-50 py-2.5 text-sm font-bold text-gray-700"
                        ><?= money($pa) ?></button>
                        <?php endforeach; ?>
                    </div>

                    <!-- Custom amount input -->
                    <div class="mt-4">
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">
                            Custom Amount
                            <span class="text-xs font-normal text-gray-400">(min <?= money($minAmount) ?> · max <?= money($maxAmount) ?>)</span>
                        </label>
                        <div class="flex items-center overflow-hidden rounded-xl border-2 border-gray-200 bg-gray-50 focus-within:border-brand-500 focus-within:bg-white focus-within:ring-2 focus-within:ring-brand-500/20 transition-all">
                            <span class="shrink-0 border-r border-gray-200 px-4 py-3 text-sm font-bold text-gray-500">₦</span>
                            <input
                                type="number"
                                id="customAmount"
                                placeholder="e.g. 1500"
                                min="<?= $minAmount ?>"
                                max="<?= $maxAmount ?>"
                                step="50"
                                value="<?= isset($formData['amount']) && !in_array((int)$formData['amount'], $presetAmounts) ? e($formData['amount']) : '' ?>"
                                oninput="handleCustomAmount(this.value)"
                                class="flex-1 bg-transparent px-3 py-3 text-sm font-semibold text-gray-900 placeholder-gray-400 focus:outline-none"
                            >
                            <button type="button" onclick="clearAmount()" id="clearBtn" class="hidden shrink-0 px-3 py-3 text-gray-400 hover:text-gray-600">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>
                        </div>
                        <p id="amountError" class="mt-1.5 hidden text-xs text-red-600"></p>
                    </div>

                    <!-- Discount breakdown -->
                    <div id="discountBox" class="mt-4 hidden rounded-xl bg-brand-50 border border-brand-100 p-4 slide-up">
                        <p class="mb-2.5 text-xs font-semibold text-brand-800 uppercase tracking-wide">Discount Breakdown</p>
                        <div class="space-y-1.5 text-sm">
                            <div class="flex justify-between">
                                <span class="text-gray-600">Face value</span>
                                <span id="dFaceVal" class="font-medium text-gray-900">—</span>
                            </div>
                            <div class="flex justify-between">
                                <span id="dDiscLabel" class="text-brand-600">Discount (0%)</span>
                                <span id="dDiscAmt" class="font-medium text-brand-600">— 0.00</span>
                            </div>
                            <div class="border-t border-brand-200 pt-1.5 flex justify-between">
                                <span class="font-semibold text-gray-800">You pay</span>
                                <span id="dCost" class="text-lg font-extrabold text-brand-700">—</span>
                            </div>
                        </div>
                    </div>
                </div>

            </div><!-- /left -->

            <!-- ── RIGHT: Order summary (sticky) ──────────────────────── -->
            <div class="w-full xl:w-80 xl:shrink-0">
                <div class="sticky top-20 space-y-4">

                    <!-- Wallet balance -->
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

                    <!-- Summary form -->
                    <form method="POST" action="buy-airtime.php" id="purchaseForm" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="network" id="hiddenNetwork" value="<?= e($formData['network'] ?? '') ?>">
                        <input type="hidden" name="phone"   id="hiddenPhone"   value="<?= e($formData['phone'] ?? '') ?>">
                        <input type="hidden" name="amount"  id="hiddenAmount"  value="<?= e($formData['amount'] ?? '') ?>">

                        <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                            <h3 class="mb-4 text-sm font-semibold text-gray-900">Order Summary</h3>
                            <div class="space-y-3 text-sm">
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Network</span>
                                    <span id="sumNetwork" class="font-medium text-gray-900">—</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Phone</span>
                                    <span id="sumPhone" class="font-medium text-gray-900">—</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Face value</span>
                                    <span id="sumFace" class="font-medium text-gray-900">—</span>
                                </div>
                                <div class="flex justify-between">
                                    <span id="sumDiscLabel" class="text-brand-600">Discount (0%)</span>
                                    <span id="sumDisc" class="font-medium text-brand-600">—</span>
                                </div>
                                <div class="border-t border-gray-100 pt-3 flex justify-between">
                                    <span class="font-semibold text-gray-800">You pay</span>
                                    <span id="sumCost" class="text-lg font-extrabold text-gray-900">—</span>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-2.5">
                                    <div class="flex justify-between text-xs">
                                        <span class="text-gray-500">Balance after</span>
                                        <span id="sumAfter" class="font-bold text-gray-900">—</span>
                                    </div>
                                </div>
                                <!-- Insufficient warning -->
                                <div id="insufficientWarn" class="hidden flex items-start gap-2 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-600">
                                    <svg class="mt-0.5 h-4 w-4 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                    <span>Insufficient balance. <a href="fund-wallet.php" class="underline font-semibold">Fund wallet</a> to continue.</span>
                                </div>
                            </div>

                            <button
                                type="submit"
                                id="buyBtn"
                                disabled
                                class="mt-5 w-full rounded-xl bg-brand-600 py-3.5 text-sm font-bold text-white shadow-lg shadow-brand-600/25 transition-all duration-200
                                       hover:bg-brand-700 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2
                                       active:scale-[.98] disabled:cursor-not-allowed disabled:opacity-40"
                            >
                                <span id="buyBtnLabel" class="flex items-center justify-center gap-2">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>
                                    </svg>
                                    Send Airtime
                                </span>
                                <span id="buyBtnSpinner" class="hidden items-center justify-center gap-2">
                                    <svg class="h-5 w-5 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                                    Sending…
                                </span>
                            </button>

                            <p class="mt-3 text-center text-[11px] text-gray-400">
                                Wallet debited instantly. Auto-refund if delivery fails.
                            </p>
                        </div>
                    </form>

                    <!-- Quick fund link -->
                    <a href="fund-wallet.php" class="flex items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50 py-3 text-sm font-medium text-brand-700 hover:bg-brand-100 transition-colors">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                        Top Up Wallet
                    </a>

                </div>
            </div><!-- /right -->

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

<script>
// ── PHP → JS ─────────────────────────────────────────────────────────────
const RATES      = <?= $ratesJson ?>;
const WALLET_BAL = <?= json_encode((float)$user['wallet_balance']) ?>;
const MIN_AMT    = <?= $minAmount ?>;
const MAX_AMT    = <?= $maxAmount ?>;

// ── State ─────────────────────────────────────────────────────────────────
let selectedNetwork  = '<?= e($formData['network'] ?? '') ?>';
let selectedDiscount = selectedNetwork ? (RATES[selectedNetwork] || 0) : 0;
let selectedAmount   = <?= isset($formData['amount']) ? (float)$formData['amount'] : 0 ?>;

// ── Sidebar ───────────────────────────────────────────────────────────────
const sidebar  = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebarBackdrop');
function openSidebar()  { sidebar.classList.remove('-translate-x-full'); backdrop.classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeSidebar() { sidebar.classList.add('-translate-x-full');    backdrop.classList.add('hidden');    document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if(e.key==='Escape') closeSidebar(); });

// ── Format ────────────────────────────────────────────────────────────────
function fmt(n) {
    return '₦' + Number(n).toLocaleString('en-NG', {minimumFractionDigits:2, maximumFractionDigits:2});
}

// ── Select network ────────────────────────────────────────────────────────
function selectNetwork(net, discount) {
    selectedNetwork  = net;
    selectedDiscount = discount;

    // Reset all chips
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
    document.getElementById('check-' + net)?.classList.remove('hidden');
    document.getElementById('hiddenNetwork').value = net;

    // Update discount badge
    const badge = document.getElementById('discountBadge');
    if (discount > 0) {
        badge.textContent = discount + '% discount applied';
        badge.classList.remove('hidden');
    } else {
        badge.classList.add('hidden');
    }

    updateSummary();
}

// ── Select preset amount chip ─────────────────────────────────────────────
function selectPreset(amount) {
    selectedAmount = amount;

    document.querySelectorAll('.preset-chip').forEach(c => c.classList.remove('selected'));
    document.getElementById('preset-' + amount)?.classList.add('selected');

    document.getElementById('customAmount').value = '';
    document.getElementById('clearBtn').classList.add('hidden');
    document.getElementById('amountError').classList.add('hidden');

    document.getElementById('hiddenAmount').value = amount;
    updateSummary();
}

// ── Custom amount input ───────────────────────────────────────────────────
function handleCustomAmount(val) {
    document.querySelectorAll('.preset-chip').forEach(c => c.classList.remove('selected'));

    const n = parseFloat(val) || 0;
    selectedAmount = n > 0 ? n : 0;

    document.getElementById('clearBtn').classList.toggle('hidden', val === '');
    document.getElementById('hiddenAmount').value = selectedAmount || '';

    const errEl = document.getElementById('amountError');
    if (n > 0 && (n < MIN_AMT || n > MAX_AMT)) {
        errEl.textContent = `Amount must be between ${fmt(MIN_AMT)} and ${fmt(MAX_AMT)}`;
        errEl.classList.remove('hidden');
    } else {
        errEl.classList.add('hidden');
    }

    updateSummary();
}

function clearAmount() {
    selectedAmount = 0;
    document.getElementById('customAmount').value = '';
    document.getElementById('clearBtn').classList.add('hidden');
    document.getElementById('hiddenAmount').value = '';
    document.getElementById('amountError').classList.add('hidden');
    updateSummary();
}

// ── Phone validation ──────────────────────────────────────────────────────
function validatePhone(input) {
    const val   = input.value.replace(/\D/g,'');
    input.value = val.slice(0,11);
    const valid = /^0[789]\d{9}$/.test(val);

    const wrap  = document.getElementById('phoneIcon');
    const check = document.getElementById('phoneCheck');
    const cross = document.getElementById('phoneCross');
    const hint  = document.getElementById('phoneHint');

    wrap.classList.toggle('hidden', val.length === 0);
    check.classList.toggle('hidden', !valid);
    cross.classList.toggle('hidden', valid || val.length === 0);

    input.classList.toggle('phone-valid',   valid);
    input.classList.toggle('phone-invalid', !valid && val.length > 0);

    if (valid) {
        hint.textContent = '✓ Valid phone number';
        hint.className   = 'mt-2 text-xs text-green-600 font-medium';
    } else if (val.length > 0) {
        hint.textContent = 'Must start with 070, 080, 081, 090, 091…';
        hint.className   = 'mt-2 text-xs text-red-500';
    } else {
        hint.textContent = 'Enter the 11-digit number to receive airtime (e.g. 0801 234 5678)';
        hint.className   = 'mt-2 text-xs text-gray-400';
    }

    document.getElementById('hiddenPhone').value = val;
    updateSummary();
}

// ── Update order summary ──────────────────────────────────────────────────
function updateSummary() {
    const phone = document.getElementById('phoneInput').value.replace(/\D/g,'').slice(0,11);
    const validPhone  = /^0[789]\d{9}$/.test(phone);
    const validAmount = selectedAmount >= MIN_AMT && selectedAmount <= MAX_AMT;
    const hasAll      = selectedNetwork && validPhone && validAmount;

    const disc     = selectedDiscount;
    const savings  = selectedAmount > 0 ? +(selectedAmount * disc / 100).toFixed(2) : 0;
    const cost     = selectedAmount > 0 ? +(selectedAmount - savings).toFixed(2) : 0;
    const balAfter = WALLET_BAL - cost;

    // Discount breakdown panel
    const discBox = document.getElementById('discountBox');
    if (selectedAmount > 0 && selectedNetwork) {
        discBox.classList.remove('hidden');
        document.getElementById('dFaceVal').textContent   = fmt(selectedAmount);
        document.getElementById('dDiscLabel').textContent = `Discount (${disc}%)`;
        document.getElementById('dDiscAmt').textContent   = '- ' + fmt(savings);
        document.getElementById('dCost').textContent      = fmt(cost);
    } else {
        discBox.classList.add('hidden');
    }

    // Summary card
    document.getElementById('sumNetwork').textContent    = selectedNetwork || '—';
    document.getElementById('sumPhone').textContent      = phone.length === 11 ? phone : '—';
    document.getElementById('sumFace').textContent       = selectedAmount > 0 ? fmt(selectedAmount) : '—';
    document.getElementById('sumDiscLabel').textContent  = `Discount (${disc}%)`;
    document.getElementById('sumDisc').textContent       = savings > 0 ? '- ' + fmt(savings) : (disc === 0 ? 'None' : '—');
    document.getElementById('sumCost').textContent       = cost > 0 ? fmt(cost) : '—';
    document.getElementById('sumAfter').textContent      = cost > 0 ? fmt(Math.max(0, balAfter)) : '—';

    const insufficient = document.getElementById('insufficientWarn');
    const buyBtn       = document.getElementById('buyBtn');
    const btnLabel     = document.getElementById('buyBtnLabel');

    if (cost > 0 && balAfter < 0) {
        insufficient.classList.remove('hidden');
        buyBtn.disabled = true;
    } else {
        insufficient.classList.add('hidden');
        buyBtn.disabled = !hasAll;
    }

    // Button label
    const span = btnLabel.querySelector('span') || btnLabel;
    if (hasAll && cost > 0) {
        btnLabel.lastChild.textContent = ' Send ' + fmt(selectedAmount) + ' Airtime';
    }
}

// ── Form submit — spinner ─────────────────────────────────────────────────
document.getElementById('purchaseForm').addEventListener('submit', function(e) {
    const phone   = document.getElementById('hiddenPhone').value;
    const network = document.getElementById('hiddenNetwork').value;
    const amount  = document.getElementById('hiddenAmount').value;

    if (!network)                         { e.preventDefault(); alert('Please select a network.'); return; }
    if (!/^0[789]\d{9}$/.test(phone))    { e.preventDefault(); alert('Please enter a valid 11-digit phone number.'); return; }
    if (!amount || parseFloat(amount)<MIN_AMT) { e.preventDefault(); alert('Please enter a valid amount.'); return; }

    document.getElementById('buyBtnLabel').classList.add('hidden');
    const sp = document.getElementById('buyBtnSpinner');
    sp.classList.remove('hidden');
    sp.classList.add('flex');
    document.getElementById('buyBtn').disabled = true;
});

// ── Restore state on POST failure ─────────────────────────────────────────
(function init() {
    if (selectedNetwork) selectNetwork(selectedNetwork, RATES[selectedNetwork] || 0);
    if (document.getElementById('phoneInput').value) validatePhone(document.getElementById('phoneInput'));
    if (selectedAmount > 0) {
        const presets = <?= $presetsJson ?>;
        if (presets.includes(selectedAmount)) {
            selectPreset(selectedAmount);
        } else {
            document.getElementById('customAmount').value = selectedAmount;
            handleCustomAmount(String(selectedAmount));
        }
    }
})();

// Auto-dismiss flash
const alertEl = document.getElementById('alertBanner');
if (alertEl) setTimeout(() => alertEl.remove(), 6000);
</script>

</body>
</html>
