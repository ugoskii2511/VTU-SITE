<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Fresh user data ───────────────────────────────────────────────────────
$uStmt = $db->prepare('SELECT name, wallet_balance, role FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([$userId]);
$user = $uStmt->fetch();
if (!$user) { session_destroy(); redirect(SITE_URL . '/login.php'); }

// ── Notification count ────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── Filter inputs (sanitised) ─────────────────────────────────────────────
$allowedTypes      = ['', 'credit', 'debit'];
$allowedCategories = ['', 'wallet_funding', 'airtime', 'data', 'electricity', 'cable_tv', 'commission', 'refund', 'transfer'];
$allowedStatuses   = ['', 'pending', 'successful', 'failed'];

$fType     = in_array($_GET['type']     ?? '', $allowedTypes,      true) ? ($_GET['type']     ?? '') : '';
$fCategory = in_array($_GET['category'] ?? '', $allowedCategories, true) ? ($_GET['category'] ?? '') : '';
$fStatus   = in_array($_GET['status']   ?? '', $allowedStatuses,   true) ? ($_GET['status']   ?? '') : '';
$fSearch   = trim(substr($_GET['q'] ?? '', 0, 80));

// Date range (default: all time)
$fDateFrom = '';
$fDateTo   = '';
if (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'])) {
    $fDateFrom = $_GET['from'];
}
if (!empty($_GET['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'])) {
    $fDateTo = $_GET['to'];
}

// ── Build WHERE clause ────────────────────────────────────────────────────
$where  = 'user_id = ?';
$params = [$userId];

if ($fType !== '') {
    $where .= ' AND type = ?';
    $params[] = $fType;
}
if ($fCategory !== '') {
    $where .= ' AND category = ?';
    $params[] = $fCategory;
}
if ($fStatus !== '') {
    $where .= ' AND status = ?';
    $params[] = $fStatus;
}
if ($fDateFrom !== '') {
    $where .= ' AND created_at >= ?';
    $params[] = $fDateFrom . ' 00:00:00';
}
if ($fDateTo !== '') {
    $where .= ' AND created_at <= ?';
    $params[] = $fDateTo . ' 23:59:59';
}
if ($fSearch !== '') {
    $where .= ' AND (description LIKE ? OR reference LIKE ?)';
    $params[] = '%' . $fSearch . '%';
    $params[] = '%' . $fSearch . '%';
}

// ── Pagination ────────────────────────────────────────────────────────────
$perPage = 20;
$page    = max(1, (int)($_GET['page'] ?? 1));

$countStmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE {$where}");
$countStmt->execute($params);
$totalRows  = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$txStmt = $db->prepare(
    "SELECT id, type, category, amount, balance_before, balance_after,
            description, reference, status, provider_ref, metadata, created_at
     FROM transactions WHERE {$where}
     ORDER BY created_at DESC
     LIMIT {$perPage} OFFSET {$offset}"
);
$txStmt->execute($params);
$transactions = $txStmt->fetchAll();

// ── Summary stats (unfiltered, always for the full account) ───────────────
$sumStmt = $db->prepare(
    'SELECT
        COUNT(*) AS total_count,
        COALESCE(SUM(CASE WHEN type="credit" AND status="successful" THEN amount ELSE 0 END), 0) AS total_credited,
        COALESCE(SUM(CASE WHEN type="debit"  AND status="successful" THEN amount ELSE 0 END), 0) AS total_debited
     FROM transactions WHERE user_id = ?'
);
$sumStmt->execute([$userId]);
$stats = $sumStmt->fetch();

// ── User initials / nav setup ─────────────────────────────────────────────
$nameParts = explode(' ', trim($user['name']));
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));
$firstName = $nameParts[0];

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

// ── Category display meta ─────────────────────────────────────────────────
$catMeta = [
    'wallet_funding' => ['label' => 'Wallet Funding', 'color' => 'bg-emerald-100 text-emerald-700'],
    'airtime'        => ['label' => 'Airtime',         'color' => 'bg-amber-100  text-amber-700'],
    'data'           => ['label' => 'Data',            'color' => 'bg-blue-100   text-blue-700'],
    'electricity'    => ['label' => 'Electricity',     'color' => 'bg-orange-100 text-orange-700'],
    'cable_tv'       => ['label' => 'Cable TV',        'color' => 'bg-purple-100 text-purple-700'],
    'commission'     => ['label' => 'Commission',      'color' => 'bg-teal-100   text-teal-700'],
    'refund'         => ['label' => 'Refund',          'color' => 'bg-sky-100    text-sky-700'],
    'transfer'       => ['label' => 'Transfer',        'color' => 'bg-slate-100  text-slate-700'],
];

// Build a PHP array of transaction data for the JS modal
$txJsonArr = [];
foreach ($transactions as $tx) {
    $meta = [];
    if (!empty($tx['metadata'])) {
        $meta = json_decode($tx['metadata'], true) ?? [];
    }
    $txJsonArr[$tx['id']] = [
        'id'          => $tx['id'],
        'type'        => $tx['type'],
        'category'    => $catMeta[$tx['category']]['label'] ?? ucfirst($tx['category']),
        'amount'      => number_format((float)$tx['amount'], 2),
        'balBefore'   => number_format((float)$tx['balance_before'], 2),
        'balAfter'    => number_format((float)$tx['balance_after'], 2),
        'description' => $tx['description'],
        'reference'   => $tx['reference'],
        'providerRef' => $tx['provider_ref'] ?? '—',
        'status'      => $tx['status'],
        'date'        => date('d M Y, g:i A', strtotime($tx['created_at'])),
        'meta'        => $meta,
    ];
}
$txJson = json_encode($txJsonArr, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);

// ── Pagination URL helper ─────────────────────────────────────────────────
function pageUrl(int $p, array $get): string {
    $q = array_filter($get, fn($v) => $v !== '');
    $q['page'] = $p;
    return 'transactions.php?' . http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transactions — <?= e(SITE_NAME) ?></title>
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
        #receiptModal { transition: opacity .2s ease; }
        #receiptPanel { transition: transform .25s cubic-bezier(.4,0,.2,1); }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased">

<!-- Mobile sidebar backdrop -->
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

<!-- ══ Main wrapper ════════════════════════════════════════════════════════ -->
<div class="flex min-h-screen flex-col lg:ml-64">

    <!-- Top bar -->
    <header class="sticky top-0 z-20 flex items-center justify-between border-b border-gray-200 bg-white/90 backdrop-blur-md px-4 py-3.5 lg:px-6">
        <div class="flex items-center gap-3">
            <button onclick="openSidebar()" class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 lg:hidden">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div>
                <p class="text-base font-semibold text-gray-900 leading-tight">Transactions</p>
                <p class="hidden text-xs text-gray-400 sm:block">Complete history of all wallet and service activity</p>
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

    <main class="flex-1 p-4 lg:p-6 space-y-5">

        <!-- ── Summary cards ──────────────────────────────────────────── -->
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <!-- Wallet balance -->
            <div class="rounded-2xl border border-emerald-100 bg-gradient-to-br from-emerald-600 to-teal-600 p-5 text-white shadow-sm">
                <p class="text-xs font-medium text-emerald-100">Wallet Balance</p>
                <p class="mt-1 text-2xl font-bold"><?= money((float)$user['wallet_balance']) ?></p>
                <p class="mt-1 text-xs text-emerald-200">Available to spend</p>
            </div>
            <!-- Total funded -->
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs font-medium text-gray-500">Total Funded</p>
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-emerald-100">
                        <svg class="h-4 w-4 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 10l7-7m0 0l7 7m-7-7v18"/></svg>
                    </span>
                </div>
                <p class="mt-2 text-xl font-bold text-gray-900"><?= money((float)$stats['total_credited']) ?></p>
                <p class="mt-0.5 text-xs text-gray-400"><?= number_format((int)$stats['total_count']) ?> total transactions</p>
            </div>
            <!-- Total spent -->
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs font-medium text-gray-500">Total Spent</p>
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-red-100">
                        <svg class="h-4 w-4 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 14l-7 7m0 0l-7-7m7 7V3"/></svg>
                    </span>
                </div>
                <p class="mt-2 text-xl font-bold text-gray-900"><?= money((float)$stats['total_debited']) ?></p>
                <p class="mt-0.5 text-xs text-gray-400">Across all services</p>
            </div>
        </div>

        <!-- ── Filter panel ───────────────────────────────────────────── -->
        <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
            <form method="get" action="transactions.php" class="flex flex-wrap items-end gap-3">
                <!-- Search -->
                <div class="min-w-[160px] flex-1">
                    <label class="mb-1 block text-xs font-medium text-gray-500">Search</label>
                    <div class="relative">
                        <svg class="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                        <input type="text" name="q" value="<?= e($fSearch) ?>" placeholder="Reference or description…"
                               class="w-full rounded-xl border border-gray-200 bg-gray-50 py-2.5 pl-9 pr-3 text-sm text-gray-800 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                    </div>
                </div>
                <!-- Type -->
                <div>
                    <label class="mb-1 block text-xs font-medium text-gray-500">Type</label>
                    <select name="type" class="rounded-xl border border-gray-200 bg-gray-50 py-2.5 px-3 text-sm text-gray-700 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <option value="">All types</option>
                        <option value="credit" <?= $fType==='credit'?'selected':'' ?>>Credit</option>
                        <option value="debit"  <?= $fType==='debit' ?'selected':'' ?>>Debit</option>
                    </select>
                </div>
                <!-- Category -->
                <div>
                    <label class="mb-1 block text-xs font-medium text-gray-500">Category</label>
                    <select name="category" class="rounded-xl border border-gray-200 bg-gray-50 py-2.5 px-3 text-sm text-gray-700 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <option value="">All categories</option>
                        <?php foreach ($catMeta as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= $fCategory===$k?'selected':'' ?>><?= e($v['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- Status -->
                <div>
                    <label class="mb-1 block text-xs font-medium text-gray-500">Status</label>
                    <select name="status" class="rounded-xl border border-gray-200 bg-gray-50 py-2.5 px-3 text-sm text-gray-700 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <option value="">All statuses</option>
                        <option value="pending"    <?= $fStatus==='pending'   ?'selected':'' ?>>Pending</option>
                        <option value="successful" <?= $fStatus==='successful'?'selected':'' ?>>Successful</option>
                        <option value="failed"     <?= $fStatus==='failed'    ?'selected':'' ?>>Failed</option>
                    </select>
                </div>
                <!-- Date from -->
                <div>
                    <label class="mb-1 block text-xs font-medium text-gray-500">From</label>
                    <input type="date" name="from" value="<?= e($fDateFrom) ?>"
                           class="rounded-xl border border-gray-200 bg-gray-50 py-2.5 px-3 text-sm text-gray-700 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                </div>
                <!-- Date to -->
                <div>
                    <label class="mb-1 block text-xs font-medium text-gray-500">To</label>
                    <input type="date" name="to" value="<?= e($fDateTo) ?>"
                           class="rounded-xl border border-gray-200 bg-gray-50 py-2.5 px-3 text-sm text-gray-700 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                </div>
                <!-- Actions -->
                <div class="flex gap-2">
                    <button type="submit" class="rounded-xl bg-brand-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-brand-700 transition-colors">
                        Filter
                    </button>
                    <?php if ($fType || $fCategory || $fStatus || $fSearch || $fDateFrom || $fDateTo): ?>
                    <a href="transactions.php" class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-2.5 text-sm font-medium text-gray-600 hover:bg-gray-100 transition-colors">
                        Clear
                    </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- ── Transaction table ──────────────────────────────────────── -->
        <div class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-hidden">

            <!-- Table header row -->
            <div class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
                <div>
                    <h2 class="text-sm font-semibold text-gray-900">Transaction History</h2>
                    <p class="mt-0.5 text-xs text-gray-400">
                        <?= number_format($totalRows) ?> record<?= $totalRows !== 1 ? 's' : '' ?>
                        <?php if ($totalPages > 1): ?>· Page <?= $page ?> of <?= $totalPages ?><?php endif; ?>
                    </p>
                </div>
            </div>

            <?php if (empty($transactions)): ?>
            <!-- Empty state -->
            <div class="flex flex-col items-center justify-center py-16 text-center px-6">
                <div class="flex h-16 w-16 items-center justify-center rounded-full bg-slate-100 mb-4">
                    <svg class="h-8 w-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                    </svg>
                </div>
                <h3 class="text-sm font-semibold text-gray-700">No transactions found</h3>
                <p class="mt-1 text-xs text-gray-400 max-w-xs">
                    <?= ($fType || $fCategory || $fStatus || $fSearch || $fDateFrom || $fDateTo)
                        ? 'Try adjusting your filters to see more results.'
                        : 'Your transaction history will appear here once you start using the platform.' ?>
                </p>
                <?php if ($fType || $fCategory || $fStatus || $fSearch || $fDateFrom || $fDateTo): ?>
                <a href="transactions.php" class="mt-4 rounded-xl bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 transition-colors">Clear filters</a>
                <?php else: ?>
                <a href="fund-wallet.php" class="mt-4 rounded-xl bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 transition-colors">Fund your wallet</a>
                <?php endif; ?>
            </div>

            <?php else: ?>
            <!-- Desktop table -->
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-100 bg-gray-50 text-xs font-medium text-gray-500 uppercase tracking-wide">
                            <th class="px-5 py-3 text-left">Date</th>
                            <th class="px-5 py-3 text-left">Description</th>
                            <th class="px-5 py-3 text-left hidden md:table-cell">Category</th>
                            <th class="px-5 py-3 text-left hidden sm:table-cell">Reference</th>
                            <th class="px-5 py-3 text-right">Amount</th>
                            <th class="px-5 py-3 text-center">Status</th>
                            <th class="px-5 py-3 text-center">Receipt</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        <?php foreach ($transactions as $tx):
                            $isCredit = $tx['type'] === 'credit';
                            $cm       = $catMeta[$tx['category']] ?? ['label'=>ucfirst($tx['category']), 'color'=>'bg-slate-100 text-slate-600'];
                        ?>
                        <tr class="hover:bg-slate-50 transition-colors group">
                            <td class="px-5 py-4 text-xs text-gray-500 whitespace-nowrap">
                                <?= date('d M y', strtotime($tx['created_at'])) ?><br>
                                <span class="text-gray-400"><?= date('g:i A', strtotime($tx['created_at'])) ?></span>
                            </td>
                            <td class="px-5 py-4 max-w-[200px]">
                                <p class="truncate text-sm font-medium text-gray-800" title="<?= e($tx['description']) ?>"><?= e($tx['description']) ?></p>
                            </td>
                            <td class="px-5 py-4 hidden md:table-cell">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium <?= $cm['color'] ?>">
                                    <?= e($cm['label']) ?>
                                </span>
                            </td>
                            <td class="px-5 py-4 hidden sm:table-cell">
                                <span class="font-mono text-xs text-gray-400"><?= e(substr($tx['reference'],0,18)) ?>…</span>
                            </td>
                            <td class="px-5 py-4 text-right font-semibold whitespace-nowrap <?= $isCredit ? 'text-emerald-600' : 'text-gray-900' ?>">
                                <?= $isCredit ? '+' : '-' ?><?= money((float)$tx['amount']) ?>
                            </td>
                            <td class="px-5 py-4 text-center">
                                <?php
                                $sBadge = match($tx['status']) {
                                    'successful' => 'bg-emerald-100 text-emerald-700',
                                    'failed'     => 'bg-red-100 text-red-600',
                                    default      => 'bg-amber-100 text-amber-700',
                                };
                                ?>
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium <?= $sBadge ?>">
                                    <?= ucfirst(e($tx['status'])) ?>
                                </span>
                            </td>
                            <td class="px-5 py-4 text-center">
                                <button onclick="openReceipt(<?= $tx['id'] ?>)"
                                        class="rounded-lg px-3 py-1.5 text-xs font-medium text-brand-600 border border-brand-200 hover:bg-brand-50 transition-colors">
                                    View
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <?php if ($totalPages > 1): ?>
            <div class="flex items-center justify-between border-t border-gray-100 px-5 py-3">
                <p class="text-xs text-gray-400">
                    Showing <?= number_format(($page-1)*$perPage+1) ?>–<?= number_format(min($page*$perPage, $totalRows)) ?> of <?= number_format($totalRows) ?>
                </p>
                <div class="flex items-center gap-1">
                    <?php if ($page > 1): ?>
                    <a href="<?= e(pageUrl($page-1, $_GET)) ?>" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-50 transition-colors">← Prev</a>
                    <?php endif; ?>

                    <?php
                    $startPage = max(1, $page - 2);
                    $endPage   = min($totalPages, $page + 2);
                    if ($startPage > 1):
                    ?>
                        <a href="<?= e(pageUrl(1, $_GET)) ?>" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-50">1</a>
                        <?php if ($startPage > 2): ?><span class="px-1 text-xs text-gray-400">…</span><?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                    <a href="<?= e(pageUrl($p, $_GET)) ?>"
                       class="rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors
                              <?= $p === $page ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' ?>">
                        <?= $p ?>
                    </a>
                    <?php endfor; ?>

                    <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?><span class="px-1 text-xs text-gray-400">…</span><?php endif; ?>
                        <a href="<?= e(pageUrl($totalPages, $_GET)) ?>" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-50"><?= $totalPages ?></a>
                    <?php endif; ?>

                    <?php if ($page < $totalPages): ?>
                    <a href="<?= e(pageUrl($page+1, $_GET)) ?>" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-50 transition-colors">Next →</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

    </main>
</div>

<!-- ══ Receipt Modal ══════════════════════════════════════════════════════ -->
<div id="receiptModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 backdrop-blur-sm p-4"
     onclick="if(event.target===this)closeReceipt()">
    <div id="receiptPanel" class="w-full max-w-md rounded-2xl bg-white shadow-2xl translate-y-4">

        <!-- Modal header -->
        <div class="flex items-center justify-between border-b border-gray-100 px-6 py-4">
            <h3 class="text-sm font-semibold text-gray-900">Transaction Receipt</h3>
            <button onclick="closeReceipt()" class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 transition-colors">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <!-- Status banner -->
        <div id="rStatusBanner" class="px-6 pt-4 pb-0"></div>

        <!-- Amount hero -->
        <div class="px-6 pt-3 pb-4 text-center">
            <p id="rType" class="mb-1 text-xs font-medium text-gray-500 uppercase tracking-wide"></p>
            <p id="rAmount" class="text-3xl font-bold text-gray-900"></p>
            <p id="rDate" class="mt-1 text-xs text-gray-400"></p>
        </div>

        <!-- Detail rows -->
        <div class="border-t border-gray-100 px-6 py-4 space-y-3" id="rDetails"></div>

        <!-- Extra metadata (phone, network, plan…) -->
        <div id="rMetaWrap" class="hidden border-t border-gray-100 px-6 py-4 space-y-3">
            <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Service Details</p>
            <div id="rMeta" class="space-y-2.5"></div>
        </div>

        <!-- Balance row -->
        <div class="border-t border-gray-100 px-6 py-4">
            <div class="flex justify-between items-center text-xs text-gray-500">
                <span>Balance before</span>
                <span id="rBalBefore" class="font-medium text-gray-700"></span>
            </div>
            <div class="mt-2 flex justify-between items-center text-xs text-gray-500">
                <span>Balance after</span>
                <span id="rBalAfter" class="font-medium text-gray-700"></span>
            </div>
        </div>

        <!-- Close button -->
        <div class="border-t border-gray-100 px-6 py-4">
            <button onclick="closeReceipt()" class="w-full rounded-xl bg-brand-600 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition-colors">
                Close
            </button>
        </div>
    </div>
</div>

<!-- ══ Scripts ════════════════════════════════════════════════════════════ -->
<script>
// ── Sidebar ───────────────────────────────────────────────────────────────
function openSidebar() {
    document.getElementById('sidebar').classList.remove('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.remove('hidden');
}
function closeSidebar() {
    document.getElementById('sidebar').classList.add('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.add('hidden');
}

// ── Transaction data (PHP → JS) ───────────────────────────────────────────
const TX = <?= $txJson ?>;

// ── Receipt modal ─────────────────────────────────────────────────────────
function openReceipt(id) {
    const t = TX[id];
    if (!t) return;

    // Status banner
    const bannerClr = { successful:'bg-emerald-50 text-emerald-700 border-emerald-200', failed:'bg-red-50 text-red-600 border-red-200', pending:'bg-amber-50 text-amber-700 border-amber-200' };
    const bannerIcon = {
        successful: '<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>',
        failed:     '<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>',
        pending:    '<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
    };
    document.getElementById('rStatusBanner').innerHTML =
        `<div class="flex items-center gap-2 rounded-xl border px-4 py-2.5 text-xs font-semibold ${bannerClr[t.status]||bannerClr.pending}">
            ${bannerIcon[t.status]||bannerIcon.pending}
            ${t.status.charAt(0).toUpperCase()+t.status.slice(1)}
         </div>`;

    // Amount
    const prefix = t.type === 'credit' ? '+' : '−';
    const clr    = t.type === 'credit' ? 'text-emerald-600' : 'text-gray-900';
    document.getElementById('rAmount').className = `text-3xl font-bold ${clr}`;
    document.getElementById('rAmount').textContent = prefix + '₦' + t.amount;
    document.getElementById('rType').textContent   = t.category;
    document.getElementById('rDate').textContent   = t.date;

    // Detail rows
    document.getElementById('rDetails').innerHTML = row('Description', t.description)
        + row('Reference', `<span class="font-mono text-xs break-all">${t.reference}</span>`)
        + (t.providerRef && t.providerRef !== '—' ? row('Provider Ref', `<span class="font-mono text-xs break-all">${t.providerRef}</span>`) : '');

    // Extra metadata
    const metaEl = document.getElementById('rMeta');
    metaEl.innerHTML = '';
    const metaKeys = Object.keys(t.meta||{});
    if (metaKeys.length) {
        const labels = { network:'Network', phone:'Phone', face_value:'Face Value', cost:'You Paid', discount_pct:'Discount', plan_name:'Plan', plan_id:'Plan ID', data_type:'Data Type', meter_number:'Meter No.', provider:'Provider', meter_type:'Meter Type', smartcard_no:'Smartcard No.' };
        metaKeys.forEach(k => {
            let val = t.meta[k];
            if (k === 'face_value' || k === 'cost') val = '₦' + parseFloat(val).toFixed(2);
            if (k === 'discount_pct') val = val + '%';
            metaEl.innerHTML += row(labels[k]||k, val);
        });
        document.getElementById('rMetaWrap').classList.remove('hidden');
    } else {
        document.getElementById('rMetaWrap').classList.add('hidden');
    }

    // Balances
    document.getElementById('rBalBefore').textContent = '₦' + t.balBefore;
    document.getElementById('rBalAfter').textContent  = '₦' + t.balAfter;

    // Show modal
    const modal = document.getElementById('receiptModal');
    const panel = document.getElementById('receiptPanel');
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    requestAnimationFrame(() => { panel.style.transform = 'translateY(0)'; });
}

function row(label, value) {
    return `<div class="flex items-start justify-between gap-4 text-xs">
        <span class="text-gray-500 shrink-0">${label}</span>
        <span class="text-gray-800 font-medium text-right">${value}</span>
    </div>`;
}

function closeReceipt() {
    const modal = document.getElementById('receiptModal');
    const panel = document.getElementById('receiptPanel');
    panel.style.transform = 'translateY(16px)';
    setTimeout(() => {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }, 200);
}

document.addEventListener('keydown', e => { if (e.key === 'Escape') closeReceipt(); });
</script>
</body>
</html>
