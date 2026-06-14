<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── User + wallet ─────────────────────────────────────────────────────────
$uStmt = $db->prepare('SELECT name, wallet_balance, role FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([$userId]);
$user = $uStmt->fetch();
if (!$user) { session_destroy(); redirect(SITE_URL . '/login.php'); }

// ── Cable plans ───────────────────────────────────────────────────────────
$planStmt = $db->prepare(
    'SELECT id, provider, plan_name, plan_code, sell_price
     FROM cable_plans WHERE is_active = 1
     ORDER BY provider, sell_price ASC'
);
$planStmt->execute();
$planRows = $planStmt->fetchAll();

// Group by provider
$plans = [];
foreach ($planRows as $p) {
    $plans[$p['provider']][] = $p;
}

// ── Notification count ────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── CSRF ──────────────────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── POST handler ──────────────────────────────────────────────────────────
$errors   = [];
$formData = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    } else {
        $provider    = trim($_POST['provider']     ?? '');
        $planId      = (int)($_POST['plan_id']     ?? 0);
        $smartcard   = preg_replace('/\s+/', '', $_POST['smartcard_no'] ?? '');
        $phone       = preg_replace('/\D/', '', $_POST['phone'] ?? '');
        $formData    = compact('provider','planId','smartcard','phone');

        // Validate provider
        $allowedProviders = ['DSTV','GOTV','Startimes'];
        if (!in_array($provider, $allowedProviders, true)) {
            $errors['provider'] = 'Please select a valid provider.';
        }

        // Validate plan (must belong to chosen provider)
        $planRecord = null;
        foreach ($planRows as $pr) {
            if ($pr['id'] === $planId && $pr['provider'] === $provider) {
                $planRecord = $pr;
                break;
            }
        }
        if (!$planRecord) {
            $errors['plan_id'] = 'Please select a valid subscription plan.';
        }

        // Validate smartcard number (6–12 digits)
        if (!preg_match('/^\d{6,12}$/', $smartcard)) {
            $errors['smartcard_no'] = 'Smartcard / IUC number must be 6–12 digits.';
        }

        // Phone optional
        if ($phone !== '' && !preg_match('/^0[789]\d{9}$/', $phone)) {
            $errors['phone'] = 'Enter a valid 11-digit Nigerian phone number.';
        }

        if (empty($errors)) {
            $cost = (float)$planRecord['sell_price'];

            if ((float)$user['wallet_balance'] < $cost) {
                $errors['balance'] = sprintf(
                    'Insufficient balance. You need %s but your wallet has %s.',
                    money($cost), money((float)$user['wallet_balance'])
                );
            } else {
                $db->beginTransaction();
                try {
                    $deduct = $db->prepare(
                        'UPDATE users SET wallet_balance = wallet_balance - ?
                         WHERE id = ? AND wallet_balance >= ?'
                    );
                    $deduct->execute([$cost, $userId, $cost]);

                    if ($deduct->rowCount() !== 1) {
                        throw new RuntimeException('Insufficient wallet balance. Please refresh and try again.');
                    }

                    $balBefore = (float)$user['wallet_balance'];
                    $balAfter  = $balBefore - $cost;
                    $ref       = generate_ref('CABLE');

                    $db->prepare(
                        'INSERT INTO transactions
                         (user_id, type, category, amount, balance_before, balance_after,
                          description, reference, status, metadata)
                         VALUES (?, "debit", "cable_tv", ?, ?, ?, ?, ?, "pending", ?)'
                    )->execute([
                        $userId,
                        $cost,
                        $balBefore,
                        $balAfter,
                        "{$provider} {$planRecord['plan_name']} — Card: {$smartcard}",
                        $ref,
                        json_encode([
                            'provider'     => $provider,
                            'plan_name'    => $planRecord['plan_name'],
                            'plan_code'    => $planRecord['plan_code'],
                            'smartcard_no' => $smartcard,
                            'phone'        => $phone,
                        ]),
                    ]);
                    $txId = (int)$db->lastInsertId();

                    $apiResult = purchaseCableTvViaApi([
                        'provider'     => $provider,
                        'plan_code'    => $planRecord['plan_code'],
                        'smartcard_no' => $smartcard,
                        'amount'       => $cost,
                        'phone'        => $phone,
                        'reference'    => $ref,
                    ]);

                    $txStatus = $apiResult['success'] ? 'successful' : 'failed';
                    $db->prepare('UPDATE transactions SET status = ?, provider_ref = ? WHERE id = ?')
                       ->execute([$txStatus, $apiResult['provider_ref'] ?? null, $txId]);

                    if (!$apiResult['success']) {
                        $db->prepare('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?')
                           ->execute([$cost, $userId]);
                    }

                    $db->commit();

                    if ($apiResult['success']) {
                        $_SESSION['flash'] = [
                            'type' => 'success',
                            'msg'  => "✓ {$provider} {$planRecord['plan_name']} activated for card {$smartcard}! Ref: {$ref}",
                        ];
                        redirect(SITE_URL . '/dashboard.php');
                    } else {
                        $errors['api'] = 'Subscription failed: ' . ($apiResult['message'] ?? 'Provider error.')
                                       . ' Your wallet has been automatically refunded.';
                        $wq = $db->prepare('SELECT wallet_balance FROM users WHERE id = ?');
                        $wq->execute([$userId]);
                        $user['wallet_balance'] = $wq->fetchColumn();
                    }

                } catch (Exception $e) {
                    $db->rollBack();
                    error_log("Cable TV purchase failed — user {$userId}: " . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

// ── Peyflex cable TV purchase ─────────────────────────────────────────────
function purchaseCableTvViaApi(array $p): array
{
    if (!defined('PEYFLEX_API_TOKEN') || PEYFLEX_API_TOKEN === '') {
        error_log('purchaseCableTvViaApi: PEYFLEX_API_TOKEN not configured');
        return ['success'=>false,'provider_ref'=>null,'message'=>'VTU provider not configured.'];
    }

    $payload = json_encode([
        'service_id'   => strtolower($p['provider']),
        'plan_code'    => $p['plan_code'],
        'smartcard_no' => $p['smartcard_no'],
        'amount'       => $p['amount'],
        'phone'        => $p['phone'] ?: null,
        'request_id'   => $p['reference'],
    ]);

    $ch = curl_init(PEYFLEX_BASE_URL . '/cable/subscribe');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . PEYFLEX_API_TOKEN,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        error_log("Peyflex cable cURL error (ref={$p['reference']}): {$curlErr}");
        return ['success'=>false,'provider_ref'=>null,'message'=>'Network error contacting provider.'];
    }

    $res = json_decode($body, true);
    if (!is_array($res)) {
        error_log("Peyflex cable non-JSON HTTP {$httpCode} (ref={$p['reference']}): {$body}");
        return ['success'=>false,'provider_ref'=>null,'message'=>'Invalid response from VTU provider.'];
    }

    error_log("Peyflex cable HTTP {$httpCode} (ref={$p['reference']}): status=" . ($res['status'] ?? 'n/a'));

    $providerRef = $res['data']['id'] ?? ($res['data']['reference'] ?? ($res['reference'] ?? null));
    $isSuccess   = ($res['status'] === true || $res['status'] === 'success')
                   && $httpCode >= 200 && $httpCode < 300;

    if (!$isSuccess) {
        return ['success'=>false,'provider_ref'=>$providerRef,'message'=>$res['message'] ?? 'Cable TV subscription declined.'];
    }

    return [
        'success'      => true,
        'provider_ref' => (string)($providerRef ?? $p['reference']),
        'message'      => $res['message'] ?? 'Subscription activated.',
    ];
}

// ── Sidebar nav ───────────────────────────────────────────────────────────
$nameParts   = explode(' ', trim($user['name']));
$initials    = strtoupper(substr($nameParts[0],0,1) . (isset($nameParts[1]) ? substr($nameParts[1],0,1) : ''));
$firstName   = $nameParts[0];
$currentPage = basename($_SERVER['PHP_SELF']);
$navItems    = [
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

// Pass plans to JS (grouped, with id, name, price)
$plansJs = [];
foreach ($planRows as $pr) {
    $plansJs[] = ['id'=>$pr['id'], 'provider'=>$pr['provider'], 'name'=>$pr['plan_name'], 'price'=>(float)$pr['sell_price']];
}
$plansJson = json_encode($plansJs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);

// Provider config
$providerConfig = [
    'DSTV'      => ['color'=>'bg-blue-600',   'light'=>'bg-blue-50',   'border'=>'border-blue-200',   'text'=>'text-blue-700',   'icon'=>'📺'],
    'GOTV'      => ['color'=>'bg-red-600',    'light'=>'bg-red-50',    'border'=>'border-red-200',    'text'=>'text-red-700',    'icon'=>'📻'],
    'Startimes' => ['color'=>'bg-green-600',  'light'=>'bg-green-50',  'border'=>'border-green-200',  'text'=>'text-green-700',  'icon'=>'🛰️'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cable TV — <?= e(SITE_NAME) ?></title>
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
        .provider-tab { transition: all .18s ease; }
        .plan-card { transition: all .15s ease; cursor:pointer; }
        .plan-card.selected { box-shadow:0 0 0 3px #059669; transform:scale(1.02); }
        .plan-card:not(.selected):hover { border-color:#10b981; }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased">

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

    <header class="sticky top-0 z-20 flex items-center justify-between border-b border-gray-200 bg-white/90 backdrop-blur-md px-4 py-3.5 lg:px-6">
        <div class="flex items-center gap-3">
            <button onclick="openSidebar()" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 lg:hidden">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div>
                <p class="text-base font-semibold text-gray-900 leading-tight">Cable TV</p>
                <p class="hidden text-xs text-gray-400 sm:block">DSTV · GOTV · Startimes — instant subscription renewal</p>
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

        <!-- Errors -->
        <?php if (!empty($errors)): ?>
        <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3.5 text-sm text-red-700">
            <?php foreach ($errors as $err): ?><p>• <?= e(is_string($err) ? $err : implode(', ',(array)$err)) ?></p><?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="mx-auto max-w-xl space-y-5">

            <!-- Wallet strip -->
            <div class="flex items-center justify-between rounded-2xl bg-gradient-to-r from-purple-600 to-violet-600 px-5 py-4 text-white shadow-sm">
                <div>
                    <p class="text-xs font-medium text-purple-200">Wallet Balance</p>
                    <p class="text-2xl font-bold"><?= money((float)$user['wallet_balance']) ?></p>
                </div>
                <a href="fund-wallet.php" class="rounded-xl bg-white/20 px-4 py-2 text-sm font-semibold text-white hover:bg-white/30 transition-colors">+ Fund</a>
            </div>

            <!-- ── Form ──────────────────────────────────────────────── -->
            <form method="post" action="cable-tv.php" id="cableForm" class="space-y-6 rounded-2xl border border-gray-100 bg-white p-6 shadow-sm">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="provider" id="providerInput" value="<?= e($formData['provider'] ?? '') ?>">
                <input type="hidden" name="plan_id"  id="planIdInput"  value="<?= e($formData['planId']   ?? '') ?>">

                <!-- Provider selector -->
                <div>
                    <label class="mb-3 block text-sm font-semibold text-gray-800">Select Provider</label>
                    <?php if (isset($errors['provider'])): ?>
                    <p class="mb-2 text-xs text-red-600"><?= e($errors['provider']) ?></p>
                    <?php endif; ?>
                    <div class="flex gap-3">
                        <?php foreach (['DSTV','GOTV','Startimes'] as $prov): ?>
                        <?php $pc = $providerConfig[$prov]; ?>
                        <button type="button" onclick="selectProvider('<?= $prov ?>')"
                                data-provider="<?= $prov ?>"
                                class="provider-tab flex flex-1 flex-col items-center gap-1.5 rounded-xl border-2 py-4 transition-all
                                       <?= ($formData['provider'] ?? '') === $prov
                                           ? $pc['border'] . ' ' . $pc['light'] . ' ' . $pc['text']
                                           : 'border-gray-100 bg-gray-50 text-gray-500 hover:border-purple-200 hover:bg-purple-50' ?>">
                            <span class="text-2xl leading-none"><?= $pc['icon'] ?></span>
                            <span class="text-sm font-semibold"><?= $prov ?></span>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Plan grid (populated by JS) -->
                <div id="plansWrap" class="<?= empty($formData['provider']) ? 'hidden' : '' ?>">
                    <label class="mb-3 block text-sm font-semibold text-gray-800">Choose Plan</label>
                    <?php if (isset($errors['plan_id'])): ?>
                    <p class="mb-2 text-xs text-red-600"><?= e($errors['plan_id']) ?></p>
                    <?php endif; ?>
                    <div id="plansGrid" class="grid grid-cols-1 gap-2 sm:grid-cols-2"></div>
                </div>

                <!-- Smartcard number -->
                <div>
                    <label for="smartcard" class="mb-1.5 block text-sm font-semibold text-gray-800">
                        Smartcard / IUC Number
                    </label>
                    <input type="text" id="smartcard" name="smartcard_no"
                           value="<?= e($formData['smartcard'] ?? '') ?>"
                           placeholder="e.g. 7045236891"
                           inputmode="numeric" maxlength="12"
                           class="w-full rounded-xl border <?= isset($errors['smartcard_no']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 text-sm text-gray-900 placeholder-gray-400 focus:border-purple-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-purple-100">
                    <?php if (isset($errors['smartcard_no'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['smartcard_no']) ?></p><?php endif; ?>
                </div>

                <!-- Phone (optional) -->
                <div>
                    <label for="cablePhone" class="mb-1.5 block text-sm font-medium text-gray-700">
                        Phone Number <span class="text-gray-400 font-normal">(optional)</span>
                    </label>
                    <input type="tel" id="cablePhone" name="phone"
                           value="<?= e($formData['phone'] ?? '') ?>"
                           placeholder="08012345678" maxlength="11"
                           class="w-full rounded-xl border <?= isset($errors['phone']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 text-sm text-gray-900 placeholder-gray-400 focus:border-purple-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-purple-100">
                    <?php if (isset($errors['phone'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['phone']) ?></p><?php endif; ?>
                </div>

                <!-- Summary -->
                <div id="summary" class="hidden rounded-xl border border-purple-100 bg-purple-50 p-4 space-y-2 text-sm">
                    <p class="font-semibold text-purple-800">Order Summary</p>
                    <div class="flex justify-between text-gray-700"><span>Provider</span><span id="sProvider" class="font-medium"></span></div>
                    <div class="flex justify-between text-gray-700"><span>Plan</span><span id="sPlan" class="font-medium"></span></div>
                    <div class="flex justify-between text-purple-700 font-semibold"><span>You Pay</span><span id="sPrice"></span></div>
                    <div class="flex justify-between text-gray-400 text-xs pt-1 border-t border-purple-100"><span>Balance after</span><span id="sBalAfter"></span></div>
                </div>

                <!-- Submit -->
                <button type="button" onclick="confirmAndSubmit()"
                        class="w-full rounded-xl bg-purple-600 py-3.5 text-sm font-bold text-white hover:bg-purple-700 transition-colors shadow-sm">
                    Subscribe Now
                </button>
            </form>
        </div>
    </main>
</div>

<script>
function openSidebar() {
    document.getElementById('sidebar').classList.remove('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.remove('hidden');
}
function closeSidebar() {
    document.getElementById('sidebar').classList.add('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.add('hidden');
}

const PLANS  = <?= $plansJson ?>;
const WALLET = <?= json_encode((float)$user['wallet_balance']) ?>;

let selectedProvider = <?= json_encode($formData['provider'] ?? '') ?>;
let selectedPlanId   = <?= json_encode((int)($formData['planId'] ?? 0)) ?>;

if (selectedProvider) renderPlans(selectedProvider);

function selectProvider(pv) {
    selectedProvider = pv;
    selectedPlanId   = 0;
    document.getElementById('providerInput').value = pv;
    document.getElementById('planIdInput').value   = '';

    // Highlight tab
    document.querySelectorAll('[data-provider]').forEach(b => {
        const active = b.dataset.provider === pv;
        b.className = 'provider-tab flex flex-1 flex-col items-center gap-1.5 rounded-xl border-2 py-4 transition-all '
            + (active ? getBorderActive(pv) : 'border-gray-100 bg-gray-50 text-gray-500 hover:border-purple-200 hover:bg-purple-50');
    });

    renderPlans(pv);
    updateSummary();
}

function getBorderActive(pv) {
    const map = { DSTV:'border-blue-200 bg-blue-50 text-blue-700', GOTV:'border-red-200 bg-red-50 text-red-700', Startimes:'border-green-200 bg-green-50 text-green-700' };
    return map[pv] || 'border-brand-200 bg-brand-50 text-brand-700';
}

function renderPlans(pv) {
    const filtered = PLANS.filter(p => p.provider === pv);
    const grid     = document.getElementById('plansGrid');
    const wrap     = document.getElementById('plansWrap');
    grid.innerHTML = '';
    wrap.classList.toggle('hidden', filtered.length === 0);

    filtered.forEach(p => {
        const active = (p.id === selectedPlanId);
        const card   = document.createElement('button');
        card.type    = 'button';
        card.dataset.id    = p.id;
        card.dataset.name  = p.name;
        card.dataset.price = p.price;
        card.className = 'plan-card flex items-center justify-between rounded-xl border-2 p-3.5 text-left '
            + (active ? 'border-brand-500 bg-brand-50 selected' : 'border-gray-100 bg-gray-50');
        card.innerHTML = `<div><p class="text-sm font-semibold text-gray-800">${p.name}</p></div>
                          <span class="ml-3 shrink-0 rounded-lg bg-purple-100 px-2.5 py-1 text-xs font-bold text-purple-700">₦${p.price.toLocaleString()}</span>`;
        card.onclick = () => selectPlan(p.id, p.name, p.price);
        grid.appendChild(card);
    });
}

function selectPlan(id, name, price) {
    selectedPlanId = id;
    document.getElementById('planIdInput').value = id;

    document.querySelectorAll('.plan-card').forEach(c => {
        const active = parseInt(c.dataset.id) === id;
        c.classList.toggle('selected', active);
        c.classList.toggle('border-brand-500', active);
        c.classList.toggle('bg-brand-50', active);
        c.classList.toggle('border-gray-100', !active);
        c.classList.toggle('bg-gray-50', !active);
    });

    updateSummary(name, price);
}

function updateSummary(planName, price) {
    if (!selectedProvider || !selectedPlanId) {
        document.getElementById('summary').classList.add('hidden');
        return;
    }
    const plan = PLANS.find(p => p.id === selectedPlanId);
    if (!plan) return;

    document.getElementById('sProvider').textContent = selectedProvider;
    document.getElementById('sPlan').textContent     = plan.name;
    document.getElementById('sPrice').textContent    = '₦' + plan.price.toLocaleString();
    document.getElementById('sBalAfter').textContent = '₦' + Math.max(0, WALLET - plan.price).toFixed(2);
    document.getElementById('summary').classList.remove('hidden');
}

function confirmAndSubmit() {
    const provider  = document.getElementById('providerInput').value;
    const planId    = document.getElementById('planIdInput').value;
    const smartcard = document.getElementById('smartcard').value.trim();
    const plan      = PLANS.find(p => p.id === parseInt(planId));

    if (!provider)  { alert('Please select a provider.');    return; }
    if (!planId)    { alert('Please select a plan.');        return; }
    if (!smartcard) { alert('Please enter your smartcard / IUC number.'); return; }

    const price = plan ? plan.price : 0;
    if (!confirm(`Subscribe ${provider} — ${plan ? plan.name : ''} for ₦${price.toLocaleString()}?\n\nCard: ${smartcard}\n\nThis will deduct ₦${price.toLocaleString()} from your wallet.`)) return;
    document.getElementById('cableForm').submit();
}
</script>
</body>
</html>
