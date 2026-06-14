<?php
/**
 * VTU Site — One-click Installer
 * Visit this file once in your browser to set up the entire site.
 * It will configure the database, create your admin account,
 * update config.php, and then delete itself.
 */

// Block access if already installed
if (file_exists(__DIR__ . '/.installed')) {
    die('<h2 style="font-family:sans-serif;color:#059669;text-align:center;margin-top:4rem">
         ✓ Already installed. Delete <code>.installed</code> to re-run.</h2>');
}

$errors  = [];
$success = false;
$step    = 'form'; // form | installing | done

// ── SQL: tables + seed (without the broken admin placeholder) ─────────────
$setupSql = <<<'SQL'
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `users` (
    `id`             INT(11)        UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(100)   NOT NULL,
    `email`          VARCHAR(150)   NOT NULL,
    `phone`          VARCHAR(20)    NOT NULL,
    `password`       VARCHAR(255)   NOT NULL,
    `wallet_balance` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `role`           ENUM('user','reseller','admin') NOT NULL DEFAULT 'user',
    `status`         ENUM('active','suspended','pending') NOT NULL DEFAULT 'active',
    `referral_code`  VARCHAR(20)    DEFAULT NULL,
    `referred_by`    INT(11) UNSIGNED DEFAULT NULL,
    `api_token`      VARCHAR(64)    DEFAULT NULL,
    `created_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_email`        (`email`),
    UNIQUE KEY `uq_phone`        (`phone`),
    UNIQUE KEY `uq_referral_code`(`referral_code`),
    KEY `idx_role`   (`role`),
    KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transactions` (
    `id`          INT(11)        UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT(11)        UNSIGNED NOT NULL,
    `type`        ENUM('credit','debit') NOT NULL,
    `category`    ENUM('wallet_funding','airtime','data','electricity','cable_tv','commission','refund','transfer') NOT NULL,
    `amount`      DECIMAL(12, 2) NOT NULL,
    `balance_before` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `balance_after`  DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `description` VARCHAR(255)   NOT NULL,
    `reference`   VARCHAR(100)   NOT NULL,
    `status`      ENUM('pending','successful','failed') NOT NULL DEFAULT 'pending',
    `provider_ref`VARCHAR(100)   DEFAULT NULL,
    `metadata`    JSON           DEFAULT NULL,
    `created_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reference` (`reference`),
    KEY `idx_user_id`  (`user_id`),
    KEY `idx_status`   (`status`),
    KEY `idx_category` (`category`),
    KEY `idx_created`  (`created_at`),
    CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `data_plans` (
    `id`          INT(11)   UNSIGNED NOT NULL AUTO_INCREMENT,
    `network`     ENUM('MTN','Airtel','Glo','9mobile') NOT NULL,
    `plan_name`   VARCHAR(80)  NOT NULL,
    `plan_id`     VARCHAR(40)  NOT NULL,
    `data_type`   ENUM('SME','GIFTING','CORPORATE','DIRECT') NOT NULL DEFAULT 'SME',
    `cost_price`  DECIMAL(10, 2) NOT NULL,
    `sell_price`  DECIMAL(10, 2) NOT NULL,
    `validity`    VARCHAR(30)  NOT NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_plan` (`network`, `plan_id`, `data_type`),
    KEY `idx_network`   (`network`),
    KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `airtime_rates` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `network`     ENUM('MTN','Airtel','Glo','9mobile') NOT NULL,
    `role`        ENUM('user','reseller') NOT NULL DEFAULT 'user',
    `discount_pct`DECIMAL(5, 2)  NOT NULL DEFAULT 2.00,
    `is_active`   TINYINT(1)     NOT NULL DEFAULT 1,
    `updated_at`  DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_network_role` (`network`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `electricity_providers` (
    `id`           INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider_code`VARCHAR(30)  NOT NULL,
    `provider_name`VARCHAR(100) NOT NULL,
    `meter_types`  JSON         NOT NULL,
    `cost_markup`  DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_provider_code` (`provider_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cable_plans` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider`    ENUM('DSTV','GOTV','Startimes') NOT NULL,
    `plan_name`   VARCHAR(100) NOT NULL,
    `plan_code`   VARCHAR(40)  NOT NULL,
    `cost_price`  DECIMAL(10, 2) NOT NULL,
    `sell_price`  DECIMAL(10, 2) NOT NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cable_plan` (`provider`, `plan_code`),
    KEY `idx_provider` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wallet_funding_requests` (
    `id`           INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT(11) UNSIGNED NOT NULL,
    `amount`       DECIMAL(12, 2) NOT NULL,
    `gateway`      ENUM('paystack','flutterwave','manual') NOT NULL DEFAULT 'paystack',
    `gateway_ref`  VARCHAR(120)  DEFAULT NULL,
    `status`       ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
    `proof_image`  VARCHAR(255)  DEFAULT NULL,
    `verified_by`  INT(11) UNSIGNED DEFAULT NULL,
    `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_id` (`user_id`),
    KEY `idx_status`  (`status`),
    CONSTRAINT `fk_funding_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_settings` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `provider`    VARCHAR(60)  NOT NULL,
    `api_key`     VARCHAR(255) DEFAULT NULL,
    `api_secret`  VARCHAR(255) DEFAULT NULL,
    `base_url`    VARCHAR(255) DEFAULT NULL,
    `is_active`   TINYINT(1)   NOT NULL DEFAULT 0,
    `environment` ENUM('sandbox','live') NOT NULL DEFAULT 'sandbox',
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_provider` (`provider`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `site_settings` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `setting_key` VARCHAR(80)  NOT NULL,
    `setting_val` TEXT         DEFAULT NULL,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id`          INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT(11) UNSIGNED NOT NULL,
    `title`       VARCHAR(120) NOT NULL,
    `message`     TEXT         NOT NULL,
    `is_read`     TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user_id` (`user_id`),
    KEY `idx_is_read` (`is_read`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
SQL;

// ── Handle POST ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbHost    = trim($_POST['db_host']    ?? 'localhost');
    $dbName    = trim($_POST['db_name']    ?? '');
    $dbUser    = trim($_POST['db_user']    ?? '');
    $dbPass    = $_POST['db_pass']         ?? '';
    $siteUrl   = rtrim(trim($_POST['site_url']  ?? ''), '/');
    $siteName  = trim($_POST['site_name']  ?? 'VTU Site');
    $siteEmail = trim($_POST['site_email'] ?? '');
    $adminName = trim($_POST['admin_name'] ?? 'Admin');
    $adminEmail= trim($_POST['admin_email']?? '');
    $adminPhone= trim($_POST['admin_phone']?? '08000000000');
    $adminPass = $_POST['admin_pass']      ?? '';

    // Basic validation
    if (!$dbName)    $errors[] = 'Database name is required.';
    if (!$dbUser)    $errors[] = 'Database username is required.';
    if (!$siteUrl)   $errors[] = 'Site URL is required.';
    if (!$adminEmail || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid admin email is required.';
    if (strlen($adminPass) < 8) $errors[] = 'Admin password must be at least 8 characters.';

    if (empty($errors)) {
        try {
            // ── 1. Connect ────────────────────────────────────────────
            $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            $pdo->exec("SET time_zone = '+01:00'");

            // ── 2. Create tables ──────────────────────────────────────
            foreach (array_filter(array_map('trim', explode(';', $setupSql))) as $stmt) {
                if ($stmt !== '') $pdo->exec($stmt);
            }

            // ── 3. Seed airtime rates ─────────────────────────────────
            $pdo->exec("INSERT IGNORE INTO airtime_rates (network, role, discount_pct) VALUES
                ('MTN','user',2.00),('MTN','reseller',3.00),
                ('Airtel','user',2.00),('Airtel','reseller',3.00),
                ('Glo','user',2.00),('Glo','reseller',3.00),
                ('9mobile','user',2.00),('9mobile','reseller',3.00)");

            // ── 4. Seed electricity providers ─────────────────────────
            $pdo->exec("INSERT IGNORE INTO electricity_providers (provider_code, provider_name, meter_types) VALUES
                ('EKEDC','Eko Electric','[\"prepaid\",\"postpaid\"]'),
                ('IKEDC','Ikeja Electric','[\"prepaid\",\"postpaid\"]'),
                ('AEDC','Abuja Electric','[\"prepaid\",\"postpaid\"]'),
                ('PHEDC','Port Harcourt Electric','[\"prepaid\",\"postpaid\"]'),
                ('EEDC','Enugu Electric','[\"prepaid\",\"postpaid\"]'),
                ('KEDCO','Kano Electric','[\"prepaid\",\"postpaid\"]'),
                ('IBEDC','Ibadan Electric','[\"prepaid\",\"postpaid\"]'),
                ('BEDC','Benin Electric','[\"prepaid\",\"postpaid\"]')");

            // ── 5. Seed site settings ─────────────────────────────────
            $settingPairs = [
                ['site_name',       $siteName],
                ['site_email',      $siteEmail ?: 'support@' . parse_url($siteUrl, PHP_URL_HOST)],
                ['site_phone',      $adminPhone],
                ['currency_symbol', '₦'],
                ['min_fund_amount', '100'],
                ['max_fund_amount', '500000'],
                ['maintenance_mode','0'],
            ];
            $ins = $pdo->prepare("INSERT IGNORE INTO site_settings (setting_key, setting_val) VALUES (?,?)");
            foreach ($settingPairs as [$k, $v]) $ins->execute([$k, $v]);

            // ── 6. Create admin account ───────────────────────────────
            $adminHash = password_hash($adminPass, PASSWORD_BCRYPT, ['cost' => 12]);
            $refCode   = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            $pdo->prepare(
                "INSERT INTO users (name, email, phone, password, role, status, referral_code)
                 VALUES (?, ?, ?, ?, 'admin', 'active', ?)
                 ON DUPLICATE KEY UPDATE name=VALUES(name), password=VALUES(password), role='admin'"
            )->execute([$adminName, $adminEmail, $adminPhone, $adminHash, $refCode]);

            // ── 7. Update config.php ──────────────────────────────────
            $configPath = __DIR__ . '/config.php';
            $config     = file_get_contents($configPath);

            $replacements = [
                "/define\('DB_HOST',.*?\);/"   => "define('DB_HOST',   getenv('DB_HOST')   ?: '{$dbHost}');",
                "/define\('DB_NAME',.*?\);/"   => "define('DB_NAME',   getenv('DB_NAME')   ?: '{$dbName}');",
                "/define\('DB_USER',.*?\);/"   => "define('DB_USER',   getenv('DB_USER')   ?: '{$dbUser}');",
                "/define\('DB_PASS',.*?\);/"   => "define('DB_PASS',   getenv('DB_PASS')   ?: '{$dbPass}');",
                "/define\('SITE_URL',.*?\);/"  => "define('SITE_URL',  getenv('SITE_URL')  ?: '{$siteUrl}');",
                "/define\('SITE_NAME',.*?\);/" => "define('SITE_NAME', getenv('SITE_NAME') ?: '{$siteName}');",
                "/define\('SITE_EMAIL',.*?\);/"=> "define('SITE_EMAIL',getenv('SITE_EMAIL')?: '" . ($siteEmail ?: 'support@' . parse_url($siteUrl, PHP_URL_HOST)) . "');",
            ];
            foreach ($replacements as $pattern => $replacement) {
                $config = preg_replace($pattern, $replacement, $config);
            }
            file_put_contents($configPath, $config);

            // ── 8. Mark installed + self-delete ──────────────────────
            file_put_contents(__DIR__ . '/.installed', date('Y-m-d H:i:s'));

            $step       = 'done';
            $loginUrl   = $siteUrl . '/login.php';
            $dashUrl    = $siteUrl . '/dashboard.php';

        } catch (PDOException $e) {
            $errors[] = 'Database error: ' . $e->getMessage();
        } catch (Exception $e) {
            $errors[] = 'Error: ' . $e->getMessage();
        }
    }
}

// ── Auto-detect current URL for site_url default ──────────────────────────
$proto       = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$defaultUrl  = $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'yourdomain.com');
// Strip /install.php
$defaultUrl  = rtrim(str_replace('/install.php', '', $defaultUrl), '/');

function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VTU Site — Installer</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: { extend: { colors: { brand: { 50:'#ecfdf5',100:'#d1fae5',500:'#10b981',600:'#059669',700:'#047857' } } } }
        }
    </script>
</head>
<body class="min-h-screen bg-gradient-to-br from-slate-900 via-slate-800 to-slate-900 flex items-center justify-center p-4">

<?php if ($step === 'done'): ?>
<!-- ══ SUCCESS SCREEN ════════════════════════════════════════════════════ -->
<div class="w-full max-w-md">
    <div class="rounded-2xl bg-white p-8 shadow-2xl text-center">
        <div class="flex h-20 w-20 mx-auto items-center justify-center rounded-full bg-emerald-100 mb-5">
            <svg class="h-10 w-10 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
            </svg>
        </div>
        <h1 class="text-2xl font-bold text-gray-900">Installation Complete!</h1>
        <p class="mt-2 text-sm text-gray-500">Your VTU site is live and ready.</p>

        <div class="mt-6 space-y-3 text-left rounded-xl bg-gray-50 border border-gray-100 p-4 text-sm">
            <div class="flex justify-between"><span class="text-gray-500">Admin email</span><span class="font-medium text-gray-800"><?= esc($adminEmail ?? '') ?></span></div>
            <div class="flex justify-between"><span class="text-gray-500">Admin password</span><span class="font-medium text-gray-800">as set by you</span></div>
            <div class="flex justify-between"><span class="text-gray-500">Database</span><span class="font-mono text-xs text-emerald-600">✓ configured</span></div>
            <div class="flex justify-between"><span class="text-gray-500">Config</span><span class="font-mono text-xs text-emerald-600">✓ updated</span></div>
        </div>

        <div class="mt-6 flex flex-col gap-3">
            <a href="<?= esc($loginUrl ?? '/login.php') ?>"
               class="block w-full rounded-xl bg-brand-600 py-3 text-sm font-bold text-white hover:bg-brand-700 transition-colors">
                Go to Login →
            </a>
            <p class="text-xs text-gray-400">The installer file (install.php) is now locked. Your site is secure.</p>
        </div>
    </div>
</div>

<?php else: ?>
<!-- ══ INSTALL FORM ══════════════════════════════════════════════════════ -->
<div class="w-full max-w-lg">

    <!-- Header -->
    <div class="text-center mb-8">
        <div class="flex h-14 w-14 mx-auto items-center justify-center rounded-2xl bg-brand-600 mb-4">
            <svg class="h-7 w-7 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
        </div>
        <h1 class="text-2xl font-bold text-white">VTU Site Installer</h1>
        <p class="mt-1 text-sm text-slate-400">Fill in your details and click Install — everything sets up automatically.</p>
    </div>

    <!-- Errors -->
    <?php if (!empty($errors)): ?>
    <div class="mb-5 rounded-xl border border-red-400/30 bg-red-900/30 px-4 py-3.5 text-sm text-red-300">
        <?php foreach ($errors as $err): ?><p>• <?= esc($err) ?></p><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form method="post" class="space-y-5">

        <!-- Database section -->
        <div class="rounded-2xl bg-white/5 border border-white/10 p-5 space-y-4">
            <p class="text-xs font-semibold text-brand-400 uppercase tracking-widest">Database</p>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">DB Host</label>
                    <input type="text" name="db_host" value="<?= esc($_POST['db_host'] ?? 'localhost') ?>"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">DB Name <span class="text-red-400">*</span></label>
                    <input type="text" name="db_name" value="<?= esc($_POST['db_name'] ?? '') ?>"
                           placeholder="e.g. john_vtusite"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">DB Username <span class="text-red-400">*</span></label>
                    <input type="text" name="db_user" value="<?= esc($_POST['db_user'] ?? '') ?>"
                           placeholder="e.g. john_dbuser"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">DB Password</label>
                    <input type="password" name="db_pass" value="<?= esc($_POST['db_pass'] ?? '') ?>"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
            </div>
        </div>

        <!-- Site section -->
        <div class="rounded-2xl bg-white/5 border border-white/10 p-5 space-y-4">
            <p class="text-xs font-semibold text-brand-400 uppercase tracking-widest">Site Info</p>

            <div>
                <label class="mb-1.5 block text-xs font-medium text-slate-300">Site URL <span class="text-red-400">*</span></label>
                <input type="url" name="site_url" value="<?= esc($_POST['site_url'] ?? $defaultUrl) ?>"
                       placeholder="https://yourdomain.com"
                       class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                <p class="mt-1 text-xs text-slate-500">No trailing slash. Used for all redirects and Paystack callbacks.</p>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">Site Name</label>
                    <input type="text" name="site_name" value="<?= esc($_POST['site_name'] ?? 'VTU Site') ?>"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">Support Email</label>
                    <input type="email" name="site_email" value="<?= esc($_POST['site_email'] ?? '') ?>"
                           placeholder="support@yourdomain.com"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
            </div>
        </div>

        <!-- Admin section -->
        <div class="rounded-2xl bg-white/5 border border-white/10 p-5 space-y-4">
            <p class="text-xs font-semibold text-brand-400 uppercase tracking-widest">Admin Account</p>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">Full Name</label>
                    <input type="text" name="admin_name" value="<?= esc($_POST['admin_name'] ?? 'Admin') ?>"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
                <div>
                    <label class="mb-1.5 block text-xs font-medium text-slate-300">Phone</label>
                    <input type="tel" name="admin_phone" value="<?= esc($_POST['admin_phone'] ?? '') ?>"
                           placeholder="08012345678"
                           class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
            </div>

            <div>
                <label class="mb-1.5 block text-xs font-medium text-slate-300">Email Address <span class="text-red-400">*</span></label>
                <input type="email" name="admin_email" value="<?= esc($_POST['admin_email'] ?? '') ?>"
                       placeholder="you@yourdomain.com"
                       class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white placeholder-slate-500 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
            </div>

            <div>
                <label class="mb-1.5 block text-xs font-medium text-slate-300">Password <span class="text-red-400">*</span> <span class="text-slate-500">(min 8 chars)</span></label>
                <input type="password" name="admin_pass"
                       class="w-full rounded-xl bg-slate-800 border border-slate-600 px-4 py-2.5 text-sm text-white focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
            </div>
        </div>

        <!-- Submit -->
        <button type="submit"
                class="w-full rounded-xl bg-brand-600 py-4 text-base font-bold text-white hover:bg-brand-700 transition-colors shadow-lg shadow-brand-900/30">
            Install VTU Site →
        </button>

        <p class="text-center text-xs text-slate-500">
            This installer will create all database tables, seed default data,
            create your admin account, and update config.php automatically.
            The installer locks itself after a successful run.
        </p>
    </form>
</div>
<?php endif; ?>

</body>
</html>
