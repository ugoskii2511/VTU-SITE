<?php
require_once __DIR__ . '/config.php';
send_security_headers();

// Already logged in? Go to dashboard
if (!empty($_SESSION['user_id'])) {
    redirect(SITE_URL . '/dashboard.php');
}

// ── CSRF token ────────────────────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$old    = [];

// ── Helpers ──────────────────────────────────────────────────────────────────
function makeReferralCode(PDO $db, string $name): string
{
    $base = strtoupper(substr(preg_replace('/[^a-z]/i', '', $name), 0, 3));
    $base = str_pad($base, 3, 'X');
    do {
        $code = $base . strtoupper(bin2hex(random_bytes(3)));
        $chk  = $db->prepare('SELECT id FROM users WHERE referral_code = ?');
        $chk->execute([$code]);
    } while ($chk->fetchColumn());
    return $code;
}

// ── Handle POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please try again.';
    } else {
        $old['name']     = trim($_POST['name']     ?? '');
        $old['email']    = strtolower(trim($_POST['email']    ?? ''));
        $old['phone']    = trim($_POST['phone']    ?? '');
        $old['ref_code'] = trim($_POST['ref_code'] ?? '');
        $password        = $_POST['password']         ?? '';
        $confirm         = $_POST['confirm_password'] ?? '';

        // ── Validation ─────────────────────────────────────────────────────
        if ($old['name'] === '' || strlen($old['name']) < 2) {
            $errors['name'] = 'Full name must be at least 2 characters.';
        } elseif (strlen($old['name']) > 100) {
            $errors['name'] = 'Full name is too long.';
        }

        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }

        // Nigerian phone: 07x, 08x, 09x, 11 digits
        $cleanPhone = preg_replace('/\D/', '', $old['phone']);
        if (!preg_match('/^(0[789]\d{9})$/', $cleanPhone)) {
            $errors['phone'] = 'Enter a valid 11-digit Nigerian phone number.';
        } else {
            $old['phone'] = $cleanPhone;
        }

        if (strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters.';
        } elseif (!preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $errors['password'] = 'Password must include at least one uppercase letter and one number.';
        }

        if ($password !== $confirm) {
            $errors['confirm'] = 'Passwords do not match.';
        }

        if (empty($_POST['agree'])) {
            $errors['agree'] = 'You must accept the Terms & Conditions.';
        }

        // ── DB uniqueness check ────────────────────────────────────────────
        if (empty($errors)) {
            $db = getDB();

            $chk = $db->prepare('SELECT id FROM users WHERE email = ? OR phone = ? LIMIT 1');
            $chk->execute([$old['email'], $old['phone']]);
            if ($row = $chk->fetch()) {
                // Don't reveal which one exists (security best practice)
                $errors[] = 'An account already exists with that email or phone number.';
            }
        }

        // ── Referral lookup ────────────────────────────────────────────────
        $referredById = null;
        if (empty($errors) && $old['ref_code'] !== '') {
            $refStmt = $db->prepare('SELECT id FROM users WHERE referral_code = ?');
            $refStmt->execute([$old['ref_code']]);
            $refRow = $refStmt->fetch();
            if (!$refRow) {
                $errors['ref_code'] = 'Referral code not found.';
            } else {
                $referredById = (int)$refRow['id'];
            }
        }

        // ── Insert user ────────────────────────────────────────────────────
        if (empty($errors)) {
            $db = $db ?? getDB();

            $hash        = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $myRefCode   = makeReferralCode($db, $old['name']);

            $ins = $db->prepare(
                'INSERT INTO users (name, email, phone, password, referral_code, referred_by, role, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $old['name'],
                $old['email'],
                $old['phone'],
                $hash,
                $myRefCode,
                $referredById,
                'user',
                'active',
            ]);

            $newId = (int)$db->lastInsertId();

            // Auto-login
            session_regenerate_id(true);
            $_SESSION['user_id']   = $newId;
            $_SESSION['user_name'] = $old['name'];
            $_SESSION['user_role'] = 'user';
            $_SESSION['flash']     = ['type' => 'success', 'msg' => 'Welcome! Your account has been created.'];

            redirect(SITE_URL . '/dashboard.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account — <?= e(SITE_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { 50:'#ecfdf5',100:'#d1fae5',500:'#10b981',600:'#059669',700:'#047857',800:'#065f46',900:'#064e3b' }
                    }
                }
            }
        }
    </script>
    <style>
        .input-field {
            @apply w-full rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-900 placeholder-gray-400 transition-all duration-200
                   focus:border-brand-500 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-500/20;
        }
        .input-error { border-color: #ef4444 !important; background-color: #fff5f5 !important; }
    </style>
</head>
<body class="h-full bg-gray-50 font-sans antialiased">

<div class="flex min-h-screen">

    <!-- ── Left Panel ─────────────────────────────────────────────────────── -->
    <div class="hidden lg:flex lg:w-[45%] flex-col justify-between bg-gradient-to-br from-brand-700 via-brand-600 to-teal-500 p-12 text-white relative overflow-hidden">

        <!-- Decorative circles -->
        <div class="absolute -top-20 -left-20 h-72 w-72 rounded-full bg-white/5"></div>
        <div class="absolute top-1/3 -right-16 h-56 w-56 rounded-full bg-white/5"></div>
        <div class="absolute -bottom-16 left-1/4 h-64 w-64 rounded-full bg-white/5"></div>

        <!-- Logo -->
        <div class="relative z-10">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-white/20 backdrop-blur-sm">
                    <svg class="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                </div>
                <span class="text-2xl font-bold tracking-tight"><?= e(SITE_NAME) ?></span>
            </div>
        </div>

        <!-- Main copy -->
        <div class="relative z-10 space-y-8">
            <div>
                <h1 class="text-4xl font-extrabold leading-tight">
                    Nigeria's Fastest<br>VTU Platform
                </h1>
                <p class="mt-4 text-lg text-brand-100/90">
                    Buy airtime, data, pay bills and earn commissions — all in seconds.
                </p>
            </div>

            <ul class="space-y-4">
                <?php foreach ([
                    ['icon'=>'M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z', 'text'=>'Instant airtime for all networks'],
                    ['icon'=>'M8.111 16.404a5.5 5.5 0 017.778 0M12 20h.01m-7.08-7.071c3.904-3.905 10.236-3.905 14.141 0M1.394 9.393c5.857-5.857 15.355-5.857 21.213 0', 'text'=>'Cheapest SME & corporate data plans'],
                    ['icon'=>'M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z', 'text'=>'Electricity & cable TV payments'],
                    ['icon'=>'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z', 'text'=>'Earn commissions as a reseller'],
                ] as $f): ?>
                <li class="flex items-center gap-3">
                    <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white/15">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="<?= $f['icon'] ?>"/>
                        </svg>
                    </div>
                    <span class="text-brand-50"><?= $f['text'] ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <!-- Testimonial -->
        <div class="relative z-10 rounded-2xl bg-white/10 backdrop-blur-sm p-5">
            <p class="text-sm italic text-brand-50">"I fund my wallet and resell data to hundreds of customers. Best investment I ever made!"</p>
            <div class="mt-3 flex items-center gap-2">
                <div class="h-8 w-8 rounded-full bg-white/20 flex items-center justify-center text-xs font-bold">AO</div>
                <div>
                    <p class="text-sm font-semibold">Adewale Okafor</p>
                    <p class="text-xs text-brand-200">Reseller, Lagos</p>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Right Panel (Form) ───────────────────────────────────────────────── -->
    <div class="flex flex-1 flex-col justify-center px-6 py-12 lg:px-16 xl:px-24 overflow-y-auto">

        <!-- Mobile logo -->
        <div class="mb-8 flex items-center gap-2 lg:hidden">
            <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-600">
                <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                </svg>
            </div>
            <span class="text-xl font-bold text-gray-900"><?= e(SITE_NAME) ?></span>
        </div>

        <div class="w-full max-w-lg mx-auto">

            <div class="mb-8">
                <h2 class="text-3xl font-extrabold text-gray-900">Create your account</h2>
                <p class="mt-2 text-sm text-gray-500">
                    Already have an account?
                    <a href="login.php" class="font-semibold text-brand-600 hover:text-brand-700 transition-colors">Sign in here</a>
                </p>
            </div>

            <!-- Global error banner -->
            <?php if (!empty($errors) && isset($errors[0])): ?>
            <div class="mb-6 flex items-start gap-3 rounded-xl bg-red-50 border border-red-200 p-4 text-sm text-red-700">
                <svg class="mt-0.5 h-5 w-5 shrink-0 text-red-500" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                </svg>
                <p><?= e($errors[0]) ?></p>
            </div>
            <?php endif; ?>

            <form method="POST" action="register.php" novalidate class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                <!-- Name + Phone -->
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Full Name</label>
                        <input
                            type="text" name="name"
                            value="<?= e($old['name'] ?? '') ?>"
                            placeholder="John Doe"
                            class="input-field <?= isset($errors['name']) ? 'input-error' : '' ?>"
                            autocomplete="name"
                        >
                        <?php if (isset($errors['name'])): ?>
                        <p class="mt-1.5 text-xs text-red-600"><?= e($errors['name']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Phone Number</label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-0 flex items-center pl-3.5 text-sm text-gray-400 select-none">🇳🇬</span>
                            <input
                                type="tel" name="phone"
                                value="<?= e($old['phone'] ?? '') ?>"
                                placeholder="08012345678"
                                class="input-field pl-10 <?= isset($errors['phone']) ? 'input-error' : '' ?>"
                                autocomplete="tel"
                            >
                        </div>
                        <?php if (isset($errors['phone'])): ?>
                        <p class="mt-1.5 text-xs text-red-600"><?= e($errors['phone']) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Email -->
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-gray-700">Email Address</label>
                    <div class="relative">
                        <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                        </svg>
                        <input
                            type="email" name="email"
                            value="<?= e($old['email'] ?? '') ?>"
                            placeholder="you@example.com"
                            class="input-field pl-10 <?= isset($errors['email']) ? 'input-error' : '' ?>"
                            autocomplete="email"
                        >
                    </div>
                    <?php if (isset($errors['email'])): ?>
                    <p class="mt-1.5 text-xs text-red-600"><?= e($errors['email']) ?></p>
                    <?php endif; ?>
                </div>

                <!-- Password + Confirm -->
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Password</label>
                        <div class="relative">
                            <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                            </svg>
                            <input
                                id="password" type="password" name="password"
                                placeholder="Min 8 chars, 1 uppercase, 1 number"
                                class="input-field pl-10 pr-10 <?= isset($errors['password']) ? 'input-error' : '' ?>"
                                autocomplete="new-password"
                            >
                            <button type="button" onclick="togglePass('password','eye1')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                <svg id="eye1" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                </svg>
                            </button>
                        </div>
                        <!-- Strength bar -->
                        <div class="mt-1.5 flex gap-1" id="strengthBars">
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="s1"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="s2"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="s3"></div>
                            <div class="h-1 flex-1 rounded-full bg-gray-200" id="s4"></div>
                        </div>
                        <?php if (isset($errors['password'])): ?>
                        <p class="mt-1 text-xs text-red-600"><?= e($errors['password']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label class="mb-1.5 block text-sm font-medium text-gray-700">Confirm Password</label>
                        <div class="relative">
                            <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                            </svg>
                            <input
                                id="confirm_password" type="password" name="confirm_password"
                                placeholder="Re-enter password"
                                class="input-field pl-10 pr-10 <?= isset($errors['confirm']) ? 'input-error' : '' ?>"
                                autocomplete="new-password"
                            >
                            <button type="button" onclick="togglePass('confirm_password','eye2')" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600">
                                <svg id="eye2" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                </svg>
                            </button>
                        </div>
                        <?php if (isset($errors['confirm'])): ?>
                        <p class="mt-1.5 text-xs text-red-600"><?= e($errors['confirm']) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Referral Code (optional) -->
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-gray-700">
                        Referral Code
                        <span class="ml-1 text-xs font-normal text-gray-400">(optional)</span>
                    </label>
                    <div class="relative">
                        <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/>
                        </svg>
                        <input
                            type="text" name="ref_code"
                            value="<?= e($old['ref_code'] ?? '') ?>"
                            placeholder="Enter a referral code"
                            class="input-field pl-10 uppercase tracking-widest <?= isset($errors['ref_code']) ? 'input-error' : '' ?>"
                            maxlength="20"
                        >
                    </div>
                    <?php if (isset($errors['ref_code'])): ?>
                    <p class="mt-1.5 text-xs text-red-600"><?= e($errors['ref_code']) ?></p>
                    <?php endif; ?>
                </div>

                <!-- Terms -->
                <div class="flex items-start gap-3">
                    <div class="flex h-5 items-center">
                        <input
                            id="agree" type="checkbox" name="agree" value="1"
                            <?= !empty($_POST['agree']) ? 'checked' : '' ?>
                            class="h-4 w-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500"
                        >
                    </div>
                    <label for="agree" class="text-sm text-gray-600">
                        I agree to the
                        <a href="#" class="font-medium text-brand-600 hover:text-brand-700">Terms of Service</a>
                        and
                        <a href="#" class="font-medium text-brand-600 hover:text-brand-700">Privacy Policy</a>
                    </label>
                </div>
                <?php if (isset($errors['agree'])): ?>
                <p class="-mt-3 text-xs text-red-600"><?= e($errors['agree']) ?></p>
                <?php endif; ?>

                <!-- Submit -->
                <button
                    type="submit"
                    class="group relative w-full overflow-hidden rounded-xl bg-brand-600 px-6 py-3.5 text-sm font-semibold text-white shadow-lg shadow-brand-600/30 transition-all duration-200 hover:bg-brand-700 hover:shadow-brand-700/40 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 active:scale-[.98]"
                >
                    <span class="relative flex items-center justify-center gap-2">
                        Create My Account
                        <svg class="h-4 w-4 transition-transform duration-200 group-hover:translate-x-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                        </svg>
                    </span>
                </button>
            </form>

            <p class="mt-6 text-center text-xs text-gray-400">
                Protected by 256-bit SSL encryption &amp; bcrypt password hashing
            </p>
        </div>
    </div>
</div>

<script>
    // ── Toggle password visibility ──────────────────────────────────────────
    function togglePass(inputId, iconId) {
        const input = document.getElementById(inputId);
        const icon  = document.getElementById(iconId);
        const show  = input.type === 'password';
        input.type  = show ? 'text' : 'password';
        icon.innerHTML = show
            ? `<path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>`
            : `<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>`;
    }

    // ── Password strength meter ─────────────────────────────────────────────
    const bars   = ['s1','s2','s3','s4'];
    const colors = ['bg-red-400','bg-orange-400','bg-yellow-400','bg-brand-500'];

    document.getElementById('password').addEventListener('input', function () {
        const val = this.value;
        let score = 0;
        if (val.length >= 8)              score++;
        if (/[A-Z]/.test(val))            score++;
        if (/[0-9]/.test(val))            score++;
        if (/[^A-Za-z0-9]/.test(val))    score++;

        bars.forEach((id, i) => {
            const el = document.getElementById(id);
            el.className = 'h-1 flex-1 rounded-full ' + (i < score ? colors[score - 1] : 'bg-gray-200');
        });
    });
</script>

</body>
</html>
