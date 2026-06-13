<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Fresh user data ────────────────────────────────────────────────────────
$uStmt = $db->prepare('SELECT name, email, wallet_balance, role FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([$userId]);
$user = $uStmt->fetch();
if (!$user) { session_destroy(); redirect(SITE_URL . '/login.php'); }

// ── Recent 6 funding transactions ─────────────────────────────────────────
$histStmt = $db->prepare(
    'SELECT t.amount, t.status, t.reference, t.provider_ref, t.created_at,
            f.gateway
     FROM transactions t
     LEFT JOIN wallet_funding_requests f ON f.gateway_ref = t.provider_ref
     WHERE t.user_id = ? AND t.category = "wallet_funding"
     ORDER BY t.created_at DESC LIMIT 6'
);
$histStmt->execute([$userId]);
$history = $histStmt->fetchAll();

// ── Notification count ─────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── Amounts config ─────────────────────────────────────────────────────────
$presetAmounts = [500, 1000, 2000, 5000, 10000, 20000];
$minAmount     = 100;
$maxAmount     = 500000;

// ── Flash ─────────────────────────────────────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── User initials ─────────────────────────────────────────────────────────
$nameParts = explode(' ', trim($user['name']));
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));
$firstName = $nameParts[0];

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fund Wallet — <?= e(SITE_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://js.paystack.co/v1/inline.js"></script>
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

        .preset-chip {
            transition: all .15s ease;
            cursor: pointer;
        }
        .preset-chip.selected {
            background: #059669;
            color: white;
            border-color: #059669;
            box-shadow: 0 4px 14px rgb(5 150 105 / .25);
            transform: scale(1.04);
        }
        .preset-chip:not(.selected):hover {
            border-color: #10b981;
            color: #059669;
            background: #ecfdf5;
        }

        @keyframes fade-up { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }
        .fade-up { animation: fade-up .3s ease-out both; }

        /* Paystack branded button pulse */
        @keyframes pay-pulse {
            0%, 100% { box-shadow: 0 0 0 0 rgb(5 150 105 / .4); }
            50%       { box-shadow: 0 0 0 8px rgb(5 150 105 / 0); }
        }
        #payBtn:not(:disabled) { animation: pay-pulse 2.5s ease-in-out infinite; }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased">

<!-- Backdrop -->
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
        <p class="mt-0.5 text-xs text-brand-200">Earn commissions on every sale.</p>
        <a href="profile.php#upgrade" class="mt-2 inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-medium text-white hover:bg-white/25 transition-colors">Upgrade now <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg></a>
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
                <p class="text-base font-semibold text-gray-900 leading-tight">Fund Wallet</p>
                <p class="hidden text-xs text-gray-400 sm:block">Add money via Paystack — instant credit</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="notifications.php" class="relative rounded-lg p-2 text-gray-500 hover:bg-gray-100">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                <?php if ($unreadNotifs > 0): ?>
                <span class="absolute right-1 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-500 text-[10px] font-bold text-white"><?= min($unreadNotifs,9) ?><?= $unreadNotifs>9?'+':'' ?></span>
                <?php endif; ?>
            </a>
            <a href="profile.php" class="flex items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-1.5 hover:bg-gray-100 transition-colors">
                <div class="flex h-7 w-7 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white"><?= e($initials) ?></div>
                <span class="hidden text-sm font-medium text-gray-700 sm:block"><?= e($firstName) ?></span>
            </a>
        </div>
    </header>

    <main class="flex-1 p-4 lg:p-6">

        <!-- Flash -->
        <?php if ($flash): ?>
        <div id="flashBanner" class="mb-5 flex items-start gap-3 rounded-xl p-4 text-sm fade-up
            <?= $flash['type']==='success' ? 'bg-green-50 border border-green-200 text-green-700' : 'bg-red-50 border border-red-200 text-red-700' ?>">
            <svg class="mt-0.5 h-5 w-5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <?php if ($flash['type']==='success'): ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                <?php else: ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                <?php endif; ?>
            </svg>
            <p class="flex-1"><?= e($flash['msg']) ?></p>
            <button onclick="this.closest('#flashBanner').remove()" class="opacity-60 hover:opacity-100">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <?php endif; ?>

        <div class="flex flex-col gap-6 xl:flex-row xl:items-start xl:gap-8">

            <!-- ── LEFT: Amount selector ──────────────────────────────── -->
            <div class="flex-1 space-y-5">

                <!-- Current balance pill -->
                <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-brand-700 via-brand-600 to-teal-500 p-6 text-white shadow-xl shadow-brand-600/25">
                    <div class="absolute -right-8 -top-8 h-36 w-36 rounded-full bg-white/10"></div>
                    <div class="absolute -bottom-6 right-20 h-24 w-24 rounded-full bg-white/5"></div>
                    <div class="relative flex items-start justify-between">
                        <div>
                            <p class="text-sm font-medium text-brand-100">Current Balance</p>
                            <p id="currentBalDisplay" class="mt-1.5 text-4xl font-extrabold tracking-tight">
                                <?= money((float)$user['wallet_balance']) ?>
                            </p>
                            <p class="mt-2 text-xs text-brand-200">After funding: <span id="afterFundDisplay" class="font-semibold text-white">—</span></p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-white/15 backdrop-blur-sm">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                        </div>
                    </div>
                </div>

                <!-- Amount selection card -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <h3 class="mb-4 text-sm font-semibold text-gray-900">Select or Enter Amount</h3>

                    <!-- Preset chips grid -->
                    <div class="grid grid-cols-3 gap-3">
                        <?php foreach ($presetAmounts as $amt): ?>
                        <button
                            type="button"
                            onclick="selectPreset(<?= $amt ?>)"
                            id="chip-<?= $amt ?>"
                            class="preset-chip rounded-xl border-2 border-gray-200 bg-gray-50 py-3 text-sm font-bold text-gray-700"
                        >
                            <?= money($amt) ?>
                        </button>
                        <?php endforeach; ?>
                    </div>

                    <!-- Custom amount -->
                    <div class="mt-4">
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">
                            Custom Amount
                            <span class="text-xs font-normal text-gray-400">(min <?= money($minAmount) ?> · max <?= money($maxAmount) ?>)</span>
                        </label>
                        <div class="flex items-center overflow-hidden rounded-xl border-2 border-gray-200 bg-gray-50 focus-within:border-brand-500 focus-within:bg-white focus-within:ring-2 focus-within:ring-brand-500/20 transition-all">
                            <span class="shrink-0 border-r border-gray-200 px-4 py-3 text-sm font-bold text-gray-500">₦</span>
                            <input
                                type="number"
                                id="customInput"
                                placeholder="e.g. 3500"
                                min="<?= $minAmount ?>"
                                max="<?= $maxAmount ?>"
                                step="50"
                                oninput="handleCustomInput(this.value)"
                                class="flex-1 bg-transparent px-3 py-3 text-sm font-semibold text-gray-900 placeholder-gray-400 focus:outline-none"
                            >
                            <button
                                type="button"
                                onclick="clearCustom()"
                                id="clearCustomBtn"
                                class="hidden shrink-0 px-3 py-3 text-gray-400 hover:text-gray-600 transition-colors"
                            >
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>
                        </div>
                        <p id="amountError" class="mt-1.5 hidden text-xs text-red-600"></p>
                    </div>

                    <!-- Pay button -->
                    <button
                        id="payBtn"
                        type="button"
                        onclick="initiatePaystack()"
                        disabled
                        class="mt-5 flex w-full items-center justify-center gap-3 rounded-xl bg-brand-600 py-4 text-sm font-bold text-white
                               shadow-lg shadow-brand-600/30 transition-all duration-200
                               hover:bg-brand-700 hover:shadow-brand-700/40
                               focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2
                               active:scale-[.98] disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <!-- Paystack lock icon -->
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                        <span id="payBtnText">Select an amount to continue</span>
                        <svg class="h-4 w-4 opacity-60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    </button>

                    <!-- Security note -->
                    <div class="mt-4 flex items-center justify-center gap-4 text-xs text-gray-400">
                        <span class="flex items-center gap-1">
                            <svg class="h-3.5 w-3.5 text-green-500" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M2.166 4.999A11.954 11.954 0 0010 1.944 11.954 11.954 0 0017.834 5c.11.65.166 1.32.166 2.001 0 5.225-3.34 9.67-8 11.317C5.34 16.67 2 12.225 2 7c0-.682.057-1.35.166-2.001zm11.541 3.708a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                            SSL Encrypted
                        </span>
                        <span>·</span>
                        <span class="flex items-center gap-1">
                            <svg class="h-3.5 w-3.5 text-brand-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                            Powered by Paystack
                        </span>
                        <span>·</span>
                        <span>Instant credit</span>
                    </div>
                </div>

                <!-- How it works -->
                <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <h3 class="mb-4 text-sm font-semibold text-gray-900">How it works</h3>
                    <ol class="space-y-4">
                        <?php foreach ([
                            ['step'=>'1','title'=>'Select Amount','desc'=>'Choose from the preset options or type a custom amount above.','color'=>'bg-blue-100 text-blue-700'],
                            ['step'=>'2','title'=>'Pay Securely','desc'=>'Click "Fund Wallet" and complete checkout on Paystack\'s secure page — card, bank transfer, or USSD.','color'=>'bg-brand-100 text-brand-700'],
                            ['step'=>'3','title'=>'Instant Credit','desc'=>'Your wallet is credited automatically the moment payment is confirmed. No delays.','color'=>'bg-amber-100 text-amber-700'],
                        ] as $step): ?>
                        <li class="flex items-start gap-4">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full <?= $step['color'] ?> text-sm font-extrabold"><?= $step['step'] ?></span>
                            <div>
                                <p class="text-sm font-semibold text-gray-900"><?= $step['title'] ?></p>
                                <p class="mt-0.5 text-xs text-gray-500 leading-relaxed"><?= $step['desc'] ?></p>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </div>

            </div><!-- /left -->

            <!-- ── RIGHT: summary + history ───────────────────────────── -->
            <div class="w-full xl:w-72 xl:shrink-0 space-y-4">

                <!-- Summary card -->
                <div class="sticky top-20 space-y-4">
                    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                        <h3 class="mb-4 text-sm font-semibold text-gray-900">Payment Summary</h3>
                        <div class="space-y-3 text-sm">
                            <div class="flex justify-between">
                                <span class="text-gray-500">Amount to fund</span>
                                <span id="sumAmount" class="font-semibold text-gray-900">—</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-gray-500">Paystack fee</span>
                                <span class="font-medium text-gray-400 text-xs">Absorbed by us</span>
                            </div>
                            <div class="border-t border-gray-100 pt-3 flex justify-between">
                                <span class="text-gray-700 font-medium">You pay</span>
                                <span id="sumTotal" class="text-lg font-extrabold text-gray-900">—</span>
                            </div>
                            <div class="rounded-xl bg-brand-50 px-4 py-3">
                                <div class="flex justify-between text-xs">
                                    <span class="text-brand-700">Current balance</span>
                                    <span class="font-semibold text-brand-800"><?= money((float)$user['wallet_balance']) ?></span>
                                </div>
                                <div class="mt-1.5 flex justify-between text-xs">
                                    <span class="text-brand-700">After funding</span>
                                    <span id="sumAfter" class="font-bold text-brand-900">—</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Security badges -->
                    <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                        <p class="mb-3 text-xs font-semibold text-gray-500 uppercase tracking-wide">Security</p>
                        <div class="space-y-2">
                            <?php foreach ([
                                ['icon'=>'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z', 'text'=>'HMAC-SHA512 webhook verification', 'color'=>'text-green-500'],
                                ['icon'=>'M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z',           'text'=>'256-bit SSL/TLS encryption',         'color'=>'text-brand-500'],
                                ['icon'=>'M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15',     'text'=>'Auto-refund if payment fails',       'color'=>'text-blue-500'],
                            ] as $b): ?>
                            <div class="flex items-center gap-2 text-xs text-gray-600">
                                <svg class="h-4 w-4 shrink-0 <?= $b['color'] ?>" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $b['icon'] ?>"/></svg>
                                <?= $b['text'] ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div><!-- /right -->

        </div><!-- /two-panel -->

        <!-- ── Funding history ───────────────────────────────────────── -->
        <?php if (!empty($history)): ?>
        <div class="mt-6">
            <div class="mb-3 flex items-center justify-between">
                <h3 class="text-sm font-semibold text-gray-900">Recent Funding History</h3>
                <a href="transactions.php" class="text-xs font-medium text-brand-600 hover:text-brand-700">View all →</a>
            </div>
            <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-gray-100">
                <ul class="divide-y divide-gray-50">
                    <?php foreach ($history as $h): ?>
                    <?php
                        $sc = match($h['status']) {
                            'successful' => 'bg-green-50 text-green-700',
                            'failed'     => 'bg-red-50 text-red-700',
                            default      => 'bg-yellow-50 text-yellow-700',
                        };
                    ?>
                    <li class="flex items-center gap-4 px-5 py-4 hover:bg-gray-50 transition-colors">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-100">
                            <svg class="h-5 w-5 text-brand-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-gray-900">Wallet Top-up</p>
                            <p class="text-xs text-gray-400"><?= date('M j, Y · g:ia', strtotime($h['created_at'])) ?></p>
                        </div>
                        <div class="shrink-0 text-right">
                            <p class="text-sm font-bold text-green-600">+<?= money((float)$h['amount']) ?></p>
                            <span class="mt-1 inline-block rounded-full px-2 py-0.5 text-[11px] font-medium <?= $sc ?>"><?= ucfirst($h['status']) ?></span>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <?php endif; ?>

    </main>

    <footer class="border-t border-gray-100 bg-white px-6 py-4 mt-6">
        <div class="flex flex-col items-center justify-between gap-2 sm:flex-row">
            <p class="text-xs text-gray-400">&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. Payments secured by Paystack.</p>
            <div class="flex gap-4">
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600">Support</a>
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600">Terms</a>
            </div>
        </div>
    </footer>
</div>

<script>
// ── Config (PHP → JS) ────────────────────────────────────────────────────
const PAYSTACK_PK   = <?= json_encode(PAYSTACK_PUBLIC_KEY) ?>;
const USER_EMAIL    = <?= json_encode($user['email']) ?>;
const USER_ID       = <?= json_encode($userId) ?>;
const WALLET_BAL    = <?= json_encode((float)$user['wallet_balance']) ?>;
const MIN_AMOUNT    = <?= $minAmount ?>;
const MAX_AMOUNT    = <?= $maxAmount ?>;
const CALLBACK_URL  = <?= json_encode(SITE_URL . '/payment/callback.php') ?>;

let selectedAmount = 0;

// ── Sidebar ──────────────────────────────────────────────────────────────
const sidebar  = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebarBackdrop');
function openSidebar()  { sidebar.classList.remove('-translate-x-full'); backdrop.classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeSidebar() { sidebar.classList.add('-translate-x-full');    backdrop.classList.add('hidden');    document.body.style.overflow=''; }
document.addEventListener('keydown', e => { if(e.key==='Escape') closeSidebar(); });

// ── Format money ─────────────────────────────────────────────────────────
function fmt(n) {
    return '₦' + Number(n).toLocaleString('en-NG', {minimumFractionDigits:2, maximumFractionDigits:2});
}

// ── Select preset chip ───────────────────────────────────────────────────
function selectPreset(amount) {
    selectedAmount = amount;

    // Clear custom input
    const ci = document.getElementById('customInput');
    ci.value = '';
    document.getElementById('clearCustomBtn').classList.add('hidden');

    // Update chip styles
    document.querySelectorAll('.preset-chip').forEach(c => c.classList.remove('selected'));
    document.getElementById('chip-' + amount)?.classList.add('selected');

    updateUI();
}

// ── Custom amount input ───────────────────────────────────────────────────
function handleCustomInput(val) {
    // Deselect all chips
    document.querySelectorAll('.preset-chip').forEach(c => c.classList.remove('selected'));

    const n = parseFloat(val) || 0;
    selectedAmount = n > 0 ? n : 0;

    const clearBtn = document.getElementById('clearCustomBtn');
    clearBtn.classList.toggle('hidden', val === '');

    updateUI();
}

function clearCustom() {
    document.getElementById('customInput').value = '';
    document.getElementById('clearCustomBtn').classList.add('hidden');
    selectedAmount = 0;
    updateUI();
}

// ── Update UI (preview + button) ─────────────────────────────────────────
function updateUI() {
    const errEl  = document.getElementById('amountError');
    const payBtn = document.getElementById('payBtn');
    const btnTxt = document.getElementById('payBtnText');

    let valid = true;
    let errMsg = '';

    if (selectedAmount <= 0) {
        valid = false;
    } else if (selectedAmount < MIN_AMOUNT) {
        valid  = false;
        errMsg = `Minimum funding amount is ${fmt(MIN_AMOUNT)}`;
    } else if (selectedAmount > MAX_AMOUNT) {
        valid  = false;
        errMsg = `Maximum funding amount is ${fmt(MAX_AMOUNT)}`;
    }

    // Error message
    errEl.textContent = errMsg;
    errEl.classList.toggle('hidden', errMsg === '');

    // After-funding preview
    if (selectedAmount > 0) {
        const after = WALLET_BAL + selectedAmount;
        document.getElementById('afterFundDisplay').textContent = fmt(after);
        document.getElementById('sumAmount').textContent = fmt(selectedAmount);
        document.getElementById('sumTotal').textContent  = fmt(selectedAmount);
        document.getElementById('sumAfter').textContent  = fmt(after);
    } else {
        document.getElementById('afterFundDisplay').textContent = '—';
        document.getElementById('sumAmount').textContent = '—';
        document.getElementById('sumTotal').textContent  = '—';
        document.getElementById('sumAfter').textContent  = '—';
    }

    // Button state
    payBtn.disabled = !valid;
    if (valid && selectedAmount > 0) {
        btnTxt.textContent = `Pay ${fmt(selectedAmount)} securely`;
    } else if (selectedAmount > 0) {
        btnTxt.textContent = errMsg || 'Invalid amount';
    } else {
        btnTxt.textContent = 'Select an amount to continue';
    }
}

// ── Generate unique reference ─────────────────────────────────────────────
function genRef() {
    const ts  = Date.now().toString(36).toUpperCase();
    const rnd = Math.random().toString(36).slice(2, 8).toUpperCase();
    return 'VTU_' + ts + '_' + rnd;
}

// ── Open Paystack checkout ────────────────────────────────────────────────
function initiatePaystack() {
    if (!selectedAmount || selectedAmount < MIN_AMOUNT || selectedAmount > MAX_AMOUNT) return;

    const reference = genRef();

    const handler = PaystackPop.setup({
        key       : PAYSTACK_PK,
        email     : USER_EMAIL,
        amount    : Math.round(selectedAmount * 100),   // naira → kobo
        currency  : 'NGN',
        ref       : reference,
        label     : 'Wallet Funding',
        metadata  : {
            user_id      : USER_ID,
            custom_fields: [
                { display_name: 'User ID',   variable_name: 'user_id',   value: String(USER_ID)    },
                { display_name: 'Platform',  variable_name: 'platform',  value: 'VTU Site Wallet'  },
            ],
        },
        callback  : function(response) {
            // Redirect to server-side verification
            window.location.href = CALLBACK_URL + '?reference=' + encodeURIComponent(response.reference);
        },
        onClose   : function() {
            showCancelToast();
        },
    });

    handler.openIframe();
}

// ── Cancel toast ─────────────────────────────────────────────────────────
function showCancelToast() {
    const toast = document.createElement('div');
    toast.className = 'fixed bottom-6 left-1/2 -translate-x-1/2 flex items-center gap-2 rounded-xl bg-gray-800 px-5 py-3 text-sm text-white shadow-xl z-50 fade-up';
    toast.innerHTML = '<svg class="h-4 w-4 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> Payment cancelled — your wallet was not charged.';
    document.body.appendChild(toast);
    setTimeout(() => toast.remove(), 4000);
}

// ── Auto-dismiss flash after 6s ──────────────────────────────────────────
const flash = document.getElementById('flashBanner');
if (flash) setTimeout(() => flash.remove(), 6000);
</script>

</body>
</html>
