<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Fresh user data ────────────────────────────────────────────────────────
$uStmt = $db->prepare(
    'SELECT name, email, wallet_balance, role, referral_code, created_at
     FROM users WHERE id = ? LIMIT 1'
);
$uStmt->execute([$userId]);
$user = $uStmt->fetch();

if (!$user) {
    session_destroy();
    redirect(SITE_URL . '/login.php');
}

$_SESSION['user_name'] = $user['name'];
$_SESSION['user_role'] = $user['role'];

// ── Recent 5 transactions ─────────────────────────────────────────────────
$txStmt = $db->prepare(
    'SELECT type, category, amount, description, reference, status, created_at
     FROM transactions WHERE user_id = ? ORDER BY created_at DESC LIMIT 5'
);
$txStmt->execute([$userId]);
$transactions = $txStmt->fetchAll();

// ── Unread notifications ──────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── Monthly spend (successful debits) ────────────────────────────────────
$spentStmt = $db->prepare(
    'SELECT COALESCE(SUM(amount),0) FROM transactions
     WHERE user_id = ? AND type = "debit" AND status = "successful" AND created_at >= ?'
);
$spentStmt->execute([$userId, date('Y-m-01 00:00:00')]);
$monthlySpent = (float)$spentStmt->fetchColumn();

// ── Total transaction count ───────────────────────────────────────────────
$cntStmt = $db->prepare('SELECT COUNT(*) FROM transactions WHERE user_id = ?');
$cntStmt->execute([$userId]);
$totalTx = (int)$cntStmt->fetchColumn();

// ── Greeting ──────────────────────────────────────────────────────────────
$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$firstName= explode(' ', trim($user['name']))[0];

// ── Flash message ─────────────────────────────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── Current page for nav active state ────────────────────────────────────
$currentPage = basename($_SERVER['PHP_SELF']);

// ── User initials ─────────────────────────────────────────────────────────
$nameParts = explode(' ', trim($user['name']));
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));

// ── Nav items ─────────────────────────────────────────────────────────────
$navItems = [
    [
        'href'  => 'dashboard.php',
        'label' => 'Dashboard',
        'page'  => 'dashboard.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>',
    ],
    [
        'href'  => 'buy-airtime.php',
        'label' => 'Buy Airtime',
        'page'  => 'buy-airtime.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>',
    ],
    [
        'href'  => 'buy-data.php',
        'label' => 'Buy Data',
        'page'  => 'buy-data.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0"/>',
    ],
    [
        'href'  => 'fund-wallet.php',
        'label' => 'Fund Wallet',
        'page'  => 'fund-wallet.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>',
    ],
    [
        'href'  => 'pay-electricity.php',
        'label' => 'Pay Electricity',
        'page'  => 'pay-electricity.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>',
    ],
    [
        'href'  => 'cable-tv.php',
        'label' => 'Cable TV',
        'page'  => 'cable-tv.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>',
    ],
    [
        'href'  => 'transactions.php',
        'label' => 'Transactions',
        'page'  => 'transactions.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/>',
    ],
    [
        'href'  => 'profile.php',
        'label' => 'Profile',
        'page'  => 'profile.php',
        'icon'  => '<path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>',
    ],
];

if (in_array($user['role'], ['admin'], true)) {
    $navItems[] = [
        'href'    => 'admin/index.php',
        'label'   => 'Admin Panel',
        'page'    => 'admin',
        'divider' => true,
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>',
    ];
}

// ── Quick action cards ────────────────────────────────────────────────────
$quickActions = [
    [
        'label'   => 'Buy Airtime',
        'desc'    => 'All networks — instant',
        'href'    => 'buy-airtime.php',
        'bg'      => 'bg-amber-50 hover:bg-amber-100',
        'iconBg'  => 'bg-amber-100',
        'iconClr' => 'text-amber-600',
        'border'  => 'border-amber-100',
        'shadow'  => 'hover:shadow-amber-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>',
    ],
    [
        'label'   => 'Buy Data',
        'desc'    => 'SME, gifting & corporate',
        'href'    => 'buy-data.php',
        'bg'      => 'bg-blue-50 hover:bg-blue-100',
        'iconBg'  => 'bg-blue-100',
        'iconClr' => 'text-blue-600',
        'border'  => 'border-blue-100',
        'shadow'  => 'hover:shadow-blue-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0"/>',
    ],
    [
        'label'   => 'Fund Wallet',
        'desc'    => 'Paystack &amp; bank transfer',
        'href'    => 'fund-wallet.php',
        'bg'      => 'bg-emerald-50 hover:bg-emerald-100',
        'iconBg'  => 'bg-emerald-100',
        'iconClr' => 'text-emerald-600',
        'border'  => 'border-emerald-100',
        'shadow'  => 'hover:shadow-emerald-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>',
    ],
    [
        'label'   => 'Pay Electricity',
        'desc'    => 'All DisCos — prepaid &amp; postpaid',
        'href'    => 'pay-electricity.php',
        'bg'      => 'bg-orange-50 hover:bg-orange-100',
        'iconBg'  => 'bg-orange-100',
        'iconClr' => 'text-orange-600',
        'border'  => 'border-orange-100',
        'shadow'  => 'hover:shadow-orange-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>',
    ],
    [
        'label'   => 'Cable TV',
        'desc'    => 'DSTV, GOTV, Startimes',
        'href'    => 'cable-tv.php',
        'bg'      => 'bg-purple-50 hover:bg-purple-100',
        'iconBg'  => 'bg-purple-100',
        'iconClr' => 'text-purple-600',
        'border'  => 'border-purple-100',
        'shadow'  => 'hover:shadow-purple-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>',
    ],
    [
        'label'   => 'Transactions',
        'desc'    => 'View full history &amp; receipts',
        'href'    => 'transactions.php',
        'bg'      => 'bg-slate-50 hover:bg-slate-100',
        'iconBg'  => 'bg-slate-200',
        'iconClr' => 'text-slate-600',
        'border'  => 'border-slate-100',
        'shadow'  => 'hover:shadow-slate-100',
        'icon'    => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>',
    ],
];

// ── Transaction category meta ─────────────────────────────────────────────
$catMeta = [
    'wallet_funding' => ['label'=>'Wallet Top-up',   'dot'=>'bg-emerald-500'],
    'airtime'        => ['label'=>'Airtime',          'dot'=>'bg-amber-500'],
    'data'           => ['label'=>'Data Bundle',      'dot'=>'bg-blue-500'],
    'electricity'    => ['label'=>'Electricity',      'dot'=>'bg-orange-500'],
    'cable_tv'       => ['label'=>'Cable TV',         'dot'=>'bg-purple-500'],
    'commission'     => ['label'=>'Commission',       'dot'=>'bg-teal-500'],
    'refund'         => ['label'=>'Refund',           'dot'=>'bg-indigo-500'],
    'transfer'       => ['label'=>'Transfer',         'dot'=>'bg-gray-500'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — <?= e(SITE_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: {
                            50:'#ecfdf5',100:'#d1fae5',200:'#a7f3d0',
                            400:'#34d399',500:'#10b981',600:'#059669',
                            700:'#047857',800:'#065f46',900:'#064e3b'
                        }
                    }
                }
            }
        }
    </script>
    <style>
        /* Sidebar transition */
        #sidebar { transition: transform 0.28s cubic-bezier(.4,0,.2,1); }

        /* Scrollbar in sidebar */
        #sidebarNav::-webkit-scrollbar { width: 4px; }
        #sidebarNav::-webkit-scrollbar-track { background: transparent; }
        #sidebarNav::-webkit-scrollbar-thumb { background: #334155; border-radius: 4px; }

        /* Pulse dot for notification */
        @keyframes pulse-dot { 0%,100%{opacity:1} 50%{opacity:.5} }
        .pulse-dot { animation: pulse-dot 2s ease-in-out infinite; }

        /* Smooth card hover */
        .action-card { transition: all 0.2s ease; }
        .action-card:hover { transform: translateY(-2px); }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased">

<!-- ══ Mobile sidebar backdrop ══════════════════════════════════════════════ -->
<div
    id="sidebarBackdrop"
    class="fixed inset-0 z-30 bg-black/60 backdrop-blur-sm hidden lg:hidden"
    onclick="closeSidebar()"
></div>

<!-- ══ Sidebar ═══════════════════════════════════════════════════════════════ -->
<aside
    id="sidebar"
    class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col bg-slate-900 -translate-x-full lg:translate-x-0"
>
    <!-- Logo -->
    <div class="flex items-center gap-3 px-5 py-5 border-b border-slate-800">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-600">
            <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
            </svg>
        </div>
        <div>
            <p class="text-base font-bold text-white leading-tight"><?= e(SITE_NAME) ?></p>
            <p class="text-xs text-slate-400">VTU Platform</p>
        </div>
    </div>

    <!-- Navigation -->
    <nav id="sidebarNav" class="flex-1 overflow-y-auto px-3 py-4 space-y-0.5">
        <?php foreach ($navItems as $item): ?>
            <?php if (!empty($item['divider'])): ?>
            <div class="my-3 border-t border-slate-800"></div>
            <?php endif; ?>
            <?php $isActive = ($currentPage === $item['page'] || (isset($item['page']) && str_contains($currentPage, $item['page']))); ?>
            <a
                href="<?= e($item['href']) ?>"
                class="group flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition-all duration-150
                    <?= $isActive
                        ? 'bg-brand-600/15 text-brand-400 border-l-2 border-brand-500 pl-[10px]'
                        : 'text-slate-400 hover:bg-slate-800/60 hover:text-white border-l-2 border-transparent' ?>"
            >
                <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                    <?= $item['icon'] ?>
                </svg>
                <?= e($item['label']) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- Reseller upgrade banner (only for regular users) -->
    <?php if ($user['role'] === 'user'): ?>
    <div class="mx-3 mb-3 rounded-xl bg-gradient-to-br from-brand-700 to-teal-700 p-4">
        <p class="text-xs font-semibold text-white">Become a Reseller</p>
        <p class="mt-0.5 text-xs text-brand-200">Earn commissions on every sale.</p>
        <a href="profile.php#upgrade" class="mt-2 inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-medium text-white hover:bg-white/25 transition-colors">
            Upgrade now
            <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
            </svg>
        </a>
    </div>
    <?php endif; ?>

    <!-- User footer -->
    <div class="border-t border-slate-800 p-4">
        <div class="flex items-center gap-3">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">
                <?= e($initials) ?>
            </div>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-white"><?= e($user['name']) ?></p>
                <p class="text-xs text-slate-400 capitalize"><?= e($user['role']) ?></p>
            </div>
            <a
                href="logout.php"
                title="Sign out"
                class="shrink-0 rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white transition-colors"
            >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                </svg>
            </a>
        </div>
    </div>
</aside>

<!-- ══ Main content ═══════════════════════════════════════════════════════════ -->
<div class="flex min-h-screen flex-col lg:ml-64">

    <!-- ── Top header bar ─────────────────────────────────────────────────── -->
    <header class="sticky top-0 z-20 flex items-center justify-between border-b border-gray-200 bg-white/90 backdrop-blur-md px-4 py-3.5 lg:px-6">

        <!-- Left: hamburger (mobile) + page title -->
        <div class="flex items-center gap-3">
            <button
                onclick="openSidebar()"
                class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-700 transition-colors lg:hidden"
                aria-label="Open menu"
            >
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
                </svg>
            </button>
            <div>
                <p class="text-base font-semibold text-gray-900 leading-tight">Dashboard</p>
                <p class="hidden text-xs text-gray-400 sm:block"><?= date('l, F j, Y') ?></p>
            </div>
        </div>

        <!-- Right: notification bell + avatar dropdown -->
        <div class="flex items-center gap-2">

            <!-- Notification bell -->
            <a href="notifications.php" class="relative rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700 transition-colors">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
                </svg>
                <?php if ($unreadNotifs > 0): ?>
                <span class="pulse-dot absolute right-1 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-500 text-[10px] font-bold text-white">
                    <?= $unreadNotifs > 9 ? '9+' : $unreadNotifs ?>
                </span>
                <?php endif; ?>
            </a>

            <!-- Avatar / profile link -->
            <a href="profile.php" class="flex items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-1.5 hover:bg-gray-100 transition-colors">
                <div class="flex h-7 w-7 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white">
                    <?= e($initials) ?>
                </div>
                <span class="hidden text-sm font-medium text-gray-700 sm:block">
                    <?= e($firstName) ?>
                </span>
                <svg class="hidden h-4 w-4 text-gray-400 sm:block" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
                </svg>
            </a>
        </div>
    </header>

    <!-- ── Page content ───────────────────────────────────────────────────── -->
    <main class="flex-1 p-4 lg:p-6 space-y-6">

        <!-- Flash message -->
        <?php if ($flash): ?>
        <div id="flashMsg" class="flex items-start gap-3 rounded-xl p-4 text-sm
            <?= $flash['type'] === 'success' ? 'bg-green-50 border border-green-200 text-green-700' : 'bg-red-50 border border-red-200 text-red-700' ?>">
            <svg class="mt-0.5 h-5 w-5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <?php if ($flash['type'] === 'success'): ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                <?php else: ?>
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                <?php endif; ?>
            </svg>
            <p class="flex-1"><?= e($flash['msg']) ?></p>
            <button onclick="document.getElementById('flashMsg').remove()" class="shrink-0 opacity-60 hover:opacity-100">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
        <?php endif; ?>

        <!-- Greeting row -->
        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-2xl font-extrabold text-gray-900">
                    <?= e($greeting) ?>, <?= e($firstName) ?>!
                </h2>
                <p class="mt-0.5 text-sm text-gray-500">Here's what's happening with your account today.</p>
            </div>
            <a
                href="fund-wallet.php"
                class="mt-2 sm:mt-0 inline-flex items-center gap-2 self-start sm:self-auto rounded-xl bg-brand-600 px-4 py-2.5 text-sm font-semibold text-white shadow-md shadow-brand-600/20 hover:bg-brand-700 transition-all duration-200 active:scale-95"
            >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>
                </svg>
                Fund Wallet
            </a>
        </div>

        <!-- ── Wallet card + stat cards ─────────────────────────────────── -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">

            <!-- Wallet balance card -->
            <div class="relative col-span-1 overflow-hidden rounded-2xl bg-gradient-to-br from-brand-700 via-brand-600 to-teal-500 p-6 text-white shadow-xl shadow-brand-600/25 lg:col-span-2">
                <!-- Decorative circles -->
                <div class="absolute -right-10 -top-10 h-44 w-44 rounded-full bg-white/10"></div>
                <div class="absolute bottom-0 right-24 h-28 w-28 rounded-full bg-white/5"></div>
                <div class="absolute -left-6 -bottom-8 h-36 w-36 rounded-full bg-white/5"></div>

                <div class="relative">
                    <div class="flex items-start justify-between">
                        <div>
                            <p class="text-sm font-medium text-brand-100">Available Balance</p>
                            <p class="mt-2 text-4xl font-extrabold tracking-tight">
                                <?= money((float)$user['wallet_balance']) ?>
                            </p>
                        </div>
                        <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-white/15 backdrop-blur-sm">
                            <svg class="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                            </svg>
                        </div>
                    </div>

                    <!-- Referral code -->
                    <?php if ($user['referral_code']): ?>
                    <div class="mt-4 inline-flex items-center gap-2 rounded-lg bg-white/10 px-3 py-1.5">
                        <span class="text-xs text-brand-100">Ref:</span>
                        <span id="refCode" class="font-mono text-sm font-semibold text-white tracking-widest">
                            <?= e($user['referral_code']) ?>
                        </span>
                        <button onclick="copyRef()" class="text-brand-200 hover:text-white transition-colors" title="Copy referral code">
                            <svg id="copyIcon" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                            </svg>
                        </button>
                    </div>
                    <?php endif; ?>

                    <div class="mt-5 flex flex-wrap gap-3">
                        <a
                            href="fund-wallet.php"
                            class="flex items-center gap-2 rounded-xl bg-white px-5 py-2.5 text-sm font-semibold text-brand-700 shadow-lg hover:bg-brand-50 transition-all duration-200 active:scale-95"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>
                            </svg>
                            Fund Wallet
                        </a>
                        <a
                            href="transactions.php"
                            class="flex items-center gap-2 rounded-xl bg-white/15 px-5 py-2.5 text-sm font-semibold text-white hover:bg-white/25 transition-all duration-200 active:scale-95"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                            </svg>
                            History
                        </a>
                    </div>
                </div>
            </div>

            <!-- Stat cards (stacked on lg right column) -->
            <div class="flex flex-col gap-4">

                <!-- Monthly spend -->
                <div class="flex-1 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-medium text-gray-500">Spent This Month</p>
                        <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-red-50">
                            <svg class="h-5 w-5 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6"/>
                            </svg>
                        </div>
                    </div>
                    <p class="mt-3 text-2xl font-bold text-gray-900"><?= money($monthlySpent) ?></p>
                    <p class="mt-1 text-xs text-gray-400"><?= date('F Y') ?></p>
                </div>

                <!-- Total transactions -->
                <div class="flex-1 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-100">
                    <div class="flex items-center justify-between">
                        <p class="text-sm font-medium text-gray-500">Total Transactions</p>
                        <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-blue-50">
                            <svg class="h-5 w-5 text-blue-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"/>
                            </svg>
                        </div>
                    </div>
                    <p class="mt-3 text-2xl font-bold text-gray-900"><?= number_format($totalTx) ?></p>
                    <p class="mt-1 text-xs text-gray-400">All time</p>
                </div>
            </div>
        </div>

        <!-- ── Quick actions grid ────────────────────────────────────────── -->
        <div>
            <div class="mb-4 flex items-center justify-between">
                <h3 class="text-base font-semibold text-gray-900">Quick Actions</h3>
                <span class="text-xs text-gray-400">Tap any service to get started</span>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:gap-4">
                <?php foreach ($quickActions as $action): ?>
                <a
                    href="<?= e($action['href']) ?>"
                    class="action-card group flex flex-col gap-3 rounded-2xl border p-4 shadow-sm hover:shadow-md
                        <?= $action['bg'] ?> <?= $action['border'] ?> <?= $action['shadow'] ?>"
                >
                    <div class="flex items-center justify-between">
                        <div class="flex h-11 w-11 items-center justify-center rounded-xl <?= $action['iconBg'] ?>">
                            <svg class="h-5 w-5 <?= $action['iconClr'] ?>" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                <?= $action['icon'] ?>
                            </svg>
                        </div>
                        <svg class="h-4 w-4 text-gray-300 transition-transform duration-150 group-hover:translate-x-0.5 group-hover:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                        </svg>
                    </div>
                    <div>
                        <p class="font-semibold text-gray-900 text-sm leading-tight"><?= e($action['label']) ?></p>
                        <p class="mt-0.5 text-xs text-gray-500 leading-snug"><?= $action['desc'] ?></p>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- ── Recent transactions ───────────────────────────────────────── -->
        <div>
            <div class="mb-4 flex items-center justify-between">
                <h3 class="text-base font-semibold text-gray-900">Recent Transactions</h3>
                <a href="transactions.php" class="flex items-center gap-1 text-sm font-medium text-brand-600 hover:text-brand-700 transition-colors">
                    View all
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/>
                    </svg>
                </a>
            </div>

            <div class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-gray-100">
                <?php if (empty($transactions)): ?>
                <!-- Empty state -->
                <div class="flex flex-col items-center justify-center px-6 py-16 text-center">
                    <div class="flex h-16 w-16 items-center justify-center rounded-full bg-gray-100">
                        <svg class="h-8 w-8 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                        </svg>
                    </div>
                    <p class="mt-4 text-sm font-semibold text-gray-900">No transactions yet</p>
                    <p class="mt-1 text-sm text-gray-500">Your transactions will appear here once you make a purchase.</p>
                    <a href="fund-wallet.php" class="mt-5 inline-flex items-center gap-2 rounded-xl bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition-colors">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>
                        </svg>
                        Fund your wallet
                    </a>
                </div>

                <?php else: ?>

                <!-- Transaction list -->
                <ul class="divide-y divide-gray-50">
                    <?php foreach ($transactions as $tx): ?>
                    <?php
                        $meta    = $catMeta[$tx['category']] ?? ['label'=>ucfirst($tx['category']),'dot'=>'bg-gray-400'];
                        $isCredit= $tx['type'] === 'credit';
                        $statusClasses = match($tx['status']) {
                            'successful' => 'bg-green-50 text-green-700',
                            'failed'     => 'bg-red-50 text-red-700',
                            default      => 'bg-yellow-50 text-yellow-700',
                        };
                    ?>
                    <li class="flex items-center gap-4 px-5 py-4 hover:bg-gray-50 transition-colors">

                        <!-- Category dot + icon -->
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl <?= $meta['dot'] ?>/15">
                            <div class="h-3 w-3 rounded-full <?= $meta['dot'] ?>"></div>
                        </div>

                        <!-- Description + category -->
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-900"><?= e($tx['description']) ?></p>
                            <div class="mt-0.5 flex items-center gap-2">
                                <span class="text-xs text-gray-400"><?= e($meta['label']) ?></span>
                                <span class="text-gray-200">·</span>
                                <span class="text-xs text-gray-400"><?= date('M j, g:ia', strtotime($tx['created_at'])) ?></span>
                            </div>
                        </div>

                        <!-- Amount + status -->
                        <div class="shrink-0 text-right">
                            <p class="text-sm font-bold <?= $isCredit ? 'text-green-600' : 'text-red-500' ?>">
                                <?= $isCredit ? '+' : '-' ?><?= money((float)$tx['amount']) ?>
                            </p>
                            <span class="mt-1 inline-block rounded-full px-2 py-0.5 text-[11px] font-medium <?= $statusClasses ?>">
                                <?= ucfirst($tx['status']) ?>
                            </span>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>

                <!-- Footer link -->
                <div class="border-t border-gray-50 px-5 py-3 text-center">
                    <a href="transactions.php" class="text-sm font-medium text-brand-600 hover:text-brand-700 transition-colors">
                        View all transactions →
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Bottom padding for mobile -->
        <div class="h-4 lg:hidden"></div>

    </main><!-- /main -->

    <!-- ── Footer ─────────────────────────────────────────────────────────── -->
    <footer class="border-t border-gray-100 bg-white px-6 py-4">
        <div class="flex flex-col items-center justify-between gap-2 sm:flex-row">
            <p class="text-xs text-gray-400">&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. All rights reserved.</p>
            <div class="flex gap-4">
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600 transition-colors">Support</a>
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600 transition-colors">Privacy</a>
                <a href="#" class="text-xs text-gray-400 hover:text-brand-600 transition-colors">Terms</a>
            </div>
        </div>
    </footer>

</div><!-- /main content -->

<script>
    // ── Sidebar toggle ──────────────────────────────────────────────────────
    const sidebar  = document.getElementById('sidebar');
    const backdrop = document.getElementById('sidebarBackdrop');

    function openSidebar() {
        sidebar.classList.remove('-translate-x-full');
        backdrop.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
    }

    function closeSidebar() {
        sidebar.classList.add('-translate-x-full');
        backdrop.classList.add('hidden');
        document.body.style.overflow = '';
    }

    // Close on Escape key
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSidebar(); });

    // ── Copy referral code ──────────────────────────────────────────────────
    function copyRef() {
        const code = document.getElementById('refCode')?.textContent?.trim();
        if (!code) return;

        navigator.clipboard.writeText(code).then(() => {
            const icon = document.getElementById('copyIcon');
            icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>';
            icon.classList.add('text-green-300');
            setTimeout(() => {
                icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/>';
                icon.classList.remove('text-green-300');
            }, 2000);
        });
    }

    // ── Auto-dismiss flash after 5 s ────────────────────────────────────────
    const flashEl = document.getElementById('flashMsg');
    if (flashEl) setTimeout(() => flashEl.remove(), 5000);
</script>

</body>
</html>
