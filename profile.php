<?php
require_once __DIR__ . '/config.php';
send_security_headers();
require_auth();

$db     = getDB();
$userId = (int)$_SESSION['user_id'];

// ── Fresh user data ───────────────────────────────────────────────────────
$uStmt = $db->prepare(
    'SELECT name, email, phone, wallet_balance, role, referral_code, created_at
     FROM users WHERE id = ? LIMIT 1'
);
$uStmt->execute([$userId]);
$user = $uStmt->fetch();
if (!$user) { session_destroy(); redirect(SITE_URL . '/login.php'); }

// ── Notification count ────────────────────────────────────────────────────
$nStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
$nStmt->execute([$userId]);
$unreadNotifs = (int)$nStmt->fetchColumn();

// ── CSRF ──────────────────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Flash ─────────────────────────────────────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── POST handlers ─────────────────────────────────────────────────────────
$errors = [];
$activeTab = $_POST['tab'] ?? 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    } elseif ($activeTab === 'info') {

        // — Update profile info —
        $newName  = trim($_POST['name']  ?? '');
        $newPhone = preg_replace('/\D/', '', $_POST['phone'] ?? '');

        if (strlen($newName) < 2 || strlen($newName) > 100) {
            $errors['name'] = 'Name must be between 2 and 100 characters.';
        }
        if (!preg_match('/^0[789]\d{9}$/', $newPhone)) {
            $errors['phone'] = 'Enter a valid 11-digit Nigerian phone number.';
        }

        if (empty($errors)) {
            // Check phone uniqueness (exclude self)
            $phkStmt = $db->prepare('SELECT id FROM users WHERE phone = ? AND id != ? LIMIT 1');
            $phkStmt->execute([$newPhone, $userId]);
            if ($phkStmt->fetch()) {
                $errors['phone'] = 'That phone number is already registered to another account.';
            } else {
                $db->prepare('UPDATE users SET name = ?, phone = ? WHERE id = ?')
                   ->execute([$newName, $newPhone, $userId]);
                $_SESSION['user_name'] = $newName;
                // Reload user
                $uStmt->execute([$userId]);
                $user = $uStmt->fetch();
                $_SESSION['flash'] = ['type'=>'success', 'msg'=>'Profile updated successfully.'];
                redirect(SITE_URL . '/profile.php');
            }
        }

    } elseif ($activeTab === 'password') {

        // — Change password —
        $currentPwd = $_POST['current_password'] ?? '';
        $newPwd     = $_POST['new_password']     ?? '';
        $confirmPwd = $_POST['confirm_password'] ?? '';

        // Re-fetch hash from DB
        $pwStmt = $db->prepare('SELECT password FROM users WHERE id = ? LIMIT 1');
        $pwStmt->execute([$userId]);
        $hash = $pwStmt->fetchColumn();

        if (!password_verify($currentPwd, $hash)) {
            $errors['current_password'] = 'Current password is incorrect.';
        }
        if (strlen($newPwd) < 8) {
            $errors['new_password'] = 'New password must be at least 8 characters.';
        }
        if ($newPwd !== $confirmPwd) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }

        if (empty($errors)) {
            $newHash = password_hash($newPwd, PASSWORD_BCRYPT, ['cost' => 12]);
            $db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$newHash, $userId]);
            $_SESSION['flash'] = ['type'=>'success', 'msg'=>'Password changed successfully. Please log in again.'];
            session_unset();
            session_destroy();
            redirect(SITE_URL . '/login.php');
        }
    }
}

// ── User initials / nav ───────────────────────────────────────────────────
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

// ── Role badge config ─────────────────────────────────────────────────────
$roleBadge = [
    'user'     => ['label'=>'Standard User',    'color'=>'bg-slate-100  text-slate-700'],
    'reseller' => ['label'=>'Reseller',         'color'=>'bg-violet-100 text-violet-700'],
    'admin'    => ['label'=>'Administrator',    'color'=>'bg-red-100    text-red-700'],
];
$rb = $roleBadge[$user['role']] ?? $roleBadge['user'];

// Determine which tab to show (after validation failure, stay on that tab)
$showTab = in_array($activeTab, ['info','password'], true) && !empty($errors) ? $activeTab : 'info';
if (isset($_GET['tab']) && in_array($_GET['tab'], ['info','password'], true)) {
    $showTab = $_GET['tab'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($errors)) {
    $showTab = $activeTab;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile — <?= e(SITE_NAME) ?></title>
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
        .tab-btn { transition: all .15s ease; }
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
    <div class="mx-3 mb-3 rounded-xl bg-gradient-to-br from-brand-700 to-teal-700 p-4" id="upgrade">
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
                <p class="text-base font-semibold text-gray-900 leading-tight">My Profile</p>
                <p class="hidden text-xs text-gray-400 sm:block">Manage your account details and security</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="notifications.php" class="relative rounded-lg p-2 text-gray-500 hover:bg-gray-100">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                <?php if ($unreadNotifs > 0): ?>
                <span class="absolute right-1 top-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-500 text-[10px] font-bold text-white"><?= min($unreadNotifs,9) ?><?= $unreadNotifs>9?'+':'' ?></span>
                <?php endif; ?>
            </a>
            <div class="flex items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-1.5">
                <div class="flex h-7 w-7 items-center justify-center rounded-full bg-brand-600 text-xs font-bold text-white"><?= e($initials) ?></div>
                <span class="hidden text-sm font-medium text-gray-700 sm:block"><?= e($firstName) ?></span>
            </div>
        </div>
    </header>

    <main class="flex-1 p-4 lg:p-6 space-y-5">

        <!-- Flash -->
        <?php if ($flash): ?>
        <div class="flex items-start gap-3 rounded-xl border px-4 py-3.5 text-sm
            <?= $flash['type']==='success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-800' ?>">
            <svg class="mt-0.5 h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                <?= $flash['type']==='success'
                    ? '<path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>'
                    : '<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>' ?>
            </svg>
            <span><?= e($flash['msg']) ?></span>
        </div>
        <?php endif; ?>

        <!-- ── Account overview card ──────────────────────────────────── -->
        <div class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm">
            <div class="flex flex-col sm:flex-row sm:items-center gap-5">
                <!-- Avatar -->
                <div class="flex h-20 w-20 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-brand-500 to-teal-500 text-2xl font-bold text-white shadow-md">
                    <?= e($initials) ?>
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-lg font-bold text-gray-900"><?= e($user['name']) ?></h2>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold <?= $rb['color'] ?>"><?= e($rb['label']) ?></span>
                    </div>
                    <p class="mt-0.5 text-sm text-gray-500"><?= e($user['email']) ?></p>
                    <p class="mt-0.5 text-xs text-gray-400">Member since <?= date('F Y', strtotime($user['created_at'])) ?></p>
                </div>
                <!-- Wallet snapshot -->
                <div class="shrink-0 rounded-xl bg-gradient-to-br from-brand-600 to-teal-600 px-5 py-4 text-white text-center min-w-[140px]">
                    <p class="text-xs font-medium text-brand-100">Wallet Balance</p>
                    <p class="mt-1 text-xl font-bold"><?= money((float)$user['wallet_balance']) ?></p>
                    <a href="fund-wallet.php" class="mt-2 inline-block rounded-lg bg-white/20 px-3 py-1 text-xs font-medium text-white hover:bg-white/30 transition-colors">+ Fund</a>
                </div>
            </div>

            <!-- Referral code -->
            <?php if ($user['referral_code']): ?>
            <div class="mt-5 flex flex-wrap items-center gap-3 rounded-xl bg-slate-50 border border-slate-100 px-4 py-3">
                <svg class="h-4 w-4 text-slate-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z"/></svg>
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-slate-500">Your referral code — share to earn commissions</p>
                    <p class="font-mono text-sm font-bold text-slate-800"><?= e($user['referral_code']) ?></p>
                </div>
                <button onclick="copyCode()" id="copyBtn"
                        class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 transition-colors">
                    Copy
                </button>
            </div>
            <?php endif; ?>
        </div>

        <!-- ── Tabs ───────────────────────────────────────────────────── -->
        <div class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-hidden">

            <!-- Tab nav -->
            <div class="flex border-b border-gray-100">
                <button type="button" onclick="switchTab('info')" id="tab-info"
                        class="tab-btn flex-1 py-3.5 text-sm font-medium border-b-2 transition-all
                               <?= $showTab==='info' ? 'border-brand-500 text-brand-600 bg-brand-50/50' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-200' ?>">
                    Personal Info
                </button>
                <button type="button" onclick="switchTab('password')" id="tab-password"
                        class="tab-btn flex-1 py-3.5 text-sm font-medium border-b-2 transition-all
                               <?= $showTab==='password' ? 'border-brand-500 text-brand-600 bg-brand-50/50' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-200' ?>">
                    Change Password
                </button>
            </div>

            <!-- TAB: Personal Info -->
            <div id="panel-info" class="<?= $showTab==='info' ? '' : 'hidden' ?> p-6">
                <?php if (!empty($errors) && $activeTab==='info'): ?>
                <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    <?php foreach ($errors as $e): ?><p><?= htmlspecialchars($e, ENT_QUOTES) ?></p><?php endforeach; ?>
                </div>
                <?php endif; ?>

                <form method="post" action="profile.php" class="space-y-5 max-w-lg">
                    <input type="hidden" name="tab" value="info">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                    <!-- Name -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Full Name</label>
                        <input type="text" name="name"
                               value="<?= e($_POST['name'] ?? $user['name']) ?>"
                               class="w-full rounded-xl border <?= isset($errors['name']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <?php if (isset($errors['name'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['name']) ?></p><?php endif; ?>
                    </div>

                    <!-- Email (read-only) -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Email Address</label>
                        <input type="email" value="<?= e($user['email']) ?>" disabled
                               class="w-full rounded-xl border border-gray-200 bg-gray-100 px-4 py-3 text-sm text-gray-500 cursor-not-allowed">
                        <p class="mt-1 text-xs text-gray-400">Email cannot be changed. Contact support if needed.</p>
                    </div>

                    <!-- Phone -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Phone Number</label>
                        <input type="tel" name="phone"
                               value="<?= e($_POST['phone'] ?? $user['phone']) ?>"
                               placeholder="08012345678"
                               maxlength="11"
                               class="w-full rounded-xl border <?= isset($errors['phone']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <?php if (isset($errors['phone'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['phone']) ?></p><?php endif; ?>
                    </div>

                    <button type="submit" class="rounded-xl bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition-colors shadow-sm">
                        Save Changes
                    </button>
                </form>
            </div>

            <!-- TAB: Change Password -->
            <div id="panel-password" class="<?= $showTab==='password' ? '' : 'hidden' ?> p-6">
                <?php if (!empty($errors) && $activeTab==='password'): ?>
                <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    <?php foreach ($errors as $err): ?><p><?= htmlspecialchars($err, ENT_QUOTES) ?></p><?php endforeach; ?>
                </div>
                <?php endif; ?>

                <form method="post" action="profile.php" class="space-y-5 max-w-lg">
                    <input type="hidden" name="tab" value="password">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                    <!-- Current password -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Current Password</label>
                        <div class="relative">
                            <input type="password" name="current_password" id="curPwd" autocomplete="current-password"
                                   class="w-full rounded-xl border <?= isset($errors['current_password']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 pr-11 text-sm text-gray-900 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                            <button type="button" onclick="togglePwd('curPwd',this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                        <?php if (isset($errors['current_password'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['current_password']) ?></p><?php endif; ?>
                    </div>

                    <!-- New password -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">New Password</label>
                        <div class="relative">
                            <input type="password" name="new_password" id="newPwd" autocomplete="new-password"
                                   class="w-full rounded-xl border <?= isset($errors['new_password']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 pr-11 text-sm text-gray-900 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200"
                                   oninput="checkStrength(this.value)">
                            <button type="button" onclick="togglePwd('newPwd',this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                        <!-- Strength bar -->
                        <div class="mt-2 flex gap-1" id="strengthBars">
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="sb1"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="sb2"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="sb3"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="sb4"></div>
                        </div>
                        <p id="strengthLabel" class="mt-1 text-xs text-gray-400">At least 8 characters</p>
                        <?php if (isset($errors['new_password'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['new_password']) ?></p><?php endif; ?>
                    </div>

                    <!-- Confirm password -->
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Confirm New Password</label>
                        <div class="relative">
                            <input type="password" name="confirm_password" id="confPwd" autocomplete="new-password"
                                   class="w-full rounded-xl border <?= isset($errors['confirm_password']) ? 'border-red-400 bg-red-50' : 'border-gray-200 bg-gray-50' ?> px-4 py-3 pr-11 text-sm text-gray-900 focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                            <button type="button" onclick="togglePwd('confPwd',this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                        <?php if (isset($errors['confirm_password'])): ?><p class="mt-1 text-xs text-red-600"><?= e($errors['confirm_password']) ?></p><?php endif; ?>
                    </div>

                    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-700">
                        You will be signed out immediately after changing your password.
                    </div>

                    <button type="submit" class="rounded-xl bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700 transition-colors shadow-sm">
                        Update Password
                    </button>
                </form>
            </div>
        </div>

        <!-- ── Reseller upgrade CTA (for regular users only) ──────────── -->
        <?php if ($user['role'] === 'user'): ?>
        <div id="upgrade" class="rounded-2xl border border-violet-100 bg-gradient-to-br from-violet-600 to-purple-600 p-6 text-white shadow-sm">
            <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-white/20">
                    <svg class="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                </div>
                <div class="flex-1">
                    <h3 class="text-base font-bold">Upgrade to Reseller</h3>
                    <p class="mt-0.5 text-sm text-violet-200">Get higher discounts on airtime and data, unlock bulk purchase tools, and build your own customer base.</p>
                </div>
                <a href="mailto:<?= e(SITE_EMAIL) ?>?subject=Reseller%20Upgrade%20Request"
                   class="shrink-0 rounded-xl bg-white px-5 py-2.5 text-sm font-semibold text-violet-700 hover:bg-violet-50 transition-colors shadow-sm">
                    Apply Now
                </a>
            </div>
        </div>
        <?php endif; ?>

    </main>
</div>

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

// ── Tab switching ─────────────────────────────────────────────────────────
function switchTab(tab) {
    ['info','password'].forEach(t => {
        const btn   = document.getElementById('tab-' + t);
        const panel = document.getElementById('panel-' + t);
        const active = (t === tab);
        panel.classList.toggle('hidden', !active);
        btn.classList.toggle('border-brand-500',  active);
        btn.classList.toggle('text-brand-600',     active);
        btn.classList.toggle('bg-brand-50/50',     active);
        btn.classList.toggle('border-transparent', !active);
        btn.classList.toggle('text-gray-500',      !active);
    });
}

// ── Password visibility toggle ────────────────────────────────────────────
function togglePwd(inputId, btn) {
    const inp = document.getElementById(inputId);
    inp.type = inp.type === 'password' ? 'text' : 'password';
}

// ── Password strength meter ───────────────────────────────────────────────
function checkStrength(v) {
    let score = 0;
    if (v.length >= 8)                 score++;
    if (/[A-Z]/.test(v))              score++;
    if (/[0-9]/.test(v))              score++;
    if (/[^A-Za-z0-9]/.test(v))       score++;

    const bars  = [document.getElementById('sb1'),document.getElementById('sb2'),document.getElementById('sb3'),document.getElementById('sb4')];
    const labels = ['Too short','Weak','Fair','Strong','Very strong'];
    const clrs   = ['','bg-red-400','bg-amber-400','bg-blue-400','bg-emerald-500'];
    bars.forEach((b,i) => { b.className = 'h-1 flex-1 rounded-full ' + (i < score ? (clrs[score]||'bg-emerald-500') : 'bg-gray-200'); });
    document.getElementById('strengthLabel').textContent = labels[score] || 'At least 8 characters';
}

// ── Copy referral code ────────────────────────────────────────────────────
function copyCode() {
    const code = <?= json_encode($user['referral_code'] ?? '') ?>;
    navigator.clipboard.writeText(code).then(() => {
        const btn = document.getElementById('copyBtn');
        btn.textContent = 'Copied!';
        btn.classList.add('text-brand-600','border-brand-300');
        setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('text-brand-600','border-brand-300'); }, 2000);
    });
}
</script>
</body>
</html>
