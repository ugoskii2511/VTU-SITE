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

$error = '';
$old   = [];

// ── Consume flash message (from register redirect) ────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── Handle POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $error = 'Invalid form submission. Please try again.';
    } else {
        $old['email'] = strtolower(trim($_POST['email'] ?? ''));
        $password     = $_POST['password'] ?? '';

        // Basic field checks (avoid unnecessary DB hit)
        if ($old['email'] === '' || $password === '') {
            $error = 'Please enter your email and password.';
        } elseif (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $db   = getDB();
            $stmt = $db->prepare('SELECT id, name, email, password, role, status FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$old['email']]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password'])) {
                // Generic message — don't reveal whether email exists
                $error = 'Incorrect email or password. Please try again.';

                // Small delay to slow brute-force without sleep()
                usleep(random_int(200000, 500000));
            } elseif ($user['status'] === 'suspended') {
                $error = 'Your account has been suspended. Please contact support.';
            } elseif ($user['status'] === 'pending') {
                $error = 'Your account is pending verification. Please check your email.';
            } else {
                // ── Rehash if bcrypt cost has changed ──────────────────────
                if (password_needs_rehash($user['password'], PASSWORD_BCRYPT, ['cost' => 12])) {
                    $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                    $db->prepare('UPDATE users SET password = ? WHERE id = ?')
                       ->execute([$newHash, $user['id']]);
                }

                // ── Remember Me ────────────────────────────────────────────
                if (!empty($_POST['remember'])) {
                    $token   = bin2hex(random_bytes(32));
                    $expires = time() + (30 * 24 * 3600);       // 30 days
                    // Store token hash in session; a full "remember me" DB table
                    // can be added later — for now extend session cookie lifetime
                    session_set_cookie_params(['lifetime' => 30 * 24 * 3600]);
                }

                // ── Finalise session ───────────────────────────────────────
                session_regenerate_id(true);
                $_SESSION['user_id']   = (int)$user['id'];
                $_SESSION['user_name'] = $user['name'];
                $_SESSION['user_email']= $user['email'];
                $_SESSION['user_role'] = $user['role'];
                $_SESSION['flash']     = ['type' => 'success', 'msg' => 'Welcome back, ' . $user['name'] . '!'];

                // Honour ?redirect= for protected page bouncebacks
                $next = filter_input(INPUT_GET, 'redirect', FILTER_SANITIZE_URL);
                $safe = ($next && str_starts_with($next, '/')) ? SITE_URL . $next : SITE_URL . '/dashboard.php';
                redirect($safe);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — <?= e(SITE_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { 50:'#ecfdf5',100:'#d1fae5',500:'#10b981',600:'#059669',700:'#047857',800:'#065f46',900:'#064e3b' }
                    },
                    keyframes: {
                        'fade-in': { '0%': { opacity: '0', transform: 'translateY(8px)' }, '100%': { opacity: '1', transform: 'translateY(0)' } }
                    },
                    animation: { 'fade-in': 'fade-in .35s ease-out both' }
                }
            }
        }
    </script>
    <style>
        .input-field {
            width: 100%;
            border-radius: 0.75rem;
            border: 1px solid #e5e7eb;
            background-color: #f9fafb;
            padding: 0.75rem 1rem;
            font-size: 0.875rem;
            color: #111827;
            transition: all 0.2s;
        }
        .input-field:focus { outline: none; border-color: #10b981; background: #fff; box-shadow: 0 0 0 3px rgb(16 185 129 / .15); }
        .input-error { border-color: #ef4444 !important; background-color: #fff5f5 !important; }
    </style>
</head>
<body class="h-full bg-gray-50 font-sans antialiased">

<div class="flex min-h-screen">

    <!-- ── Left Panel ──────────────────────────────────────────────────────── -->
    <div class="hidden lg:flex lg:w-[45%] flex-col justify-between bg-gradient-to-br from-brand-700 via-brand-600 to-teal-500 p-12 text-white relative overflow-hidden">

        <!-- Decorative shapes -->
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

        <!-- Stats -->
        <div class="relative z-10 space-y-8">
            <div>
                <h1 class="text-4xl font-extrabold leading-tight">Welcome back!<br>Great to see you.</h1>
                <p class="mt-4 text-lg text-brand-100/90">Your wallet is ready. Top up in seconds.</p>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <?php foreach ([
                    ['value'=>'50K+', 'label'=>'Registered users'],
                    ['value'=>'₦1B+', 'label'=>'Transactions processed'],
                    ['value'=>'99.9%', 'label'=>'Uptime guaranteed'],
                    ['value'=>'<5s',  'label'=>'Average delivery time'],
                ] as $stat): ?>
                <div class="rounded-2xl bg-white/10 backdrop-blur-sm p-4 text-center">
                    <p class="text-2xl font-bold"><?= $stat['value'] ?></p>
                    <p class="mt-0.5 text-xs text-brand-200"><?= $stat['label'] ?></p>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Security badges -->
            <div class="flex flex-wrap gap-3">
                <?php foreach (['256-bit SSL','NDPC Compliant','PCI Secure'] as $badge): ?>
                <span class="flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1.5 text-xs font-medium">
                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                    </svg>
                    <?= $badge ?>
                </span>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Decorative card -->
        <div class="relative z-10">
            <div class="rounded-2xl bg-white/10 backdrop-blur-sm p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-xs text-brand-200">Wallet Balance</p>
                        <p class="mt-1 text-2xl font-bold tracking-tight">₦24,500.00</p>
                    </div>
                    <div class="h-10 w-10 rounded-full bg-white/20 flex items-center justify-center">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                        </svg>
                    </div>
                </div>
                <div class="mt-4 flex gap-2">
                    <span class="rounded-full bg-brand-500/30 px-2.5 py-0.5 text-xs text-brand-100">Data ↑</span>
                    <span class="rounded-full bg-white/15 px-2.5 py-0.5 text-xs text-brand-100">Airtime ↑</span>
                    <span class="rounded-full bg-white/15 px-2.5 py-0.5 text-xs text-brand-100">Bills ↑</span>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Right Panel (Form) ──────────────────────────────────────────────── -->
    <div class="flex flex-1 flex-col justify-center px-6 py-12 lg:px-16 xl:px-24">

        <!-- Mobile logo -->
        <div class="mb-8 flex items-center gap-2 lg:hidden">
            <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-brand-600">
                <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                </svg>
            </div>
            <span class="text-xl font-bold text-gray-900"><?= e(SITE_NAME) ?></span>
        </div>

        <div class="w-full max-w-md mx-auto animate-fade-in">

            <div class="mb-8">
                <h2 class="text-3xl font-extrabold text-gray-900">Sign in to your account</h2>
                <p class="mt-2 text-sm text-gray-500">
                    Don't have an account?
                    <a href="register.php" class="font-semibold text-brand-600 hover:text-brand-700 transition-colors">Create one free</a>
                </p>
            </div>

            <!-- Flash success (from registration) -->
            <?php if ($flash && $flash['type'] === 'success'): ?>
            <div class="mb-6 flex items-center gap-3 rounded-xl bg-green-50 border border-green-200 p-4 text-sm text-green-700">
                <svg class="h-5 w-5 shrink-0 text-green-500" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                </svg>
                <p><?= e($flash['msg']) ?></p>
            </div>
            <?php endif; ?>

            <!-- Error banner -->
            <?php if ($error): ?>
            <div id="errorBanner" class="mb-6 flex items-start gap-3 rounded-xl bg-red-50 border border-red-200 p-4 text-sm text-red-700 animate-fade-in">
                <svg class="mt-0.5 h-5 w-5 shrink-0 text-red-500" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                </svg>
                <p><?= e($error) ?></p>
            </div>
            <?php endif; ?>

            <form method="POST" action="login.php" novalidate class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

                <!-- Email -->
                <div>
                    <label for="email" class="mb-1.5 block text-sm font-medium text-gray-700">Email Address</label>
                    <div class="relative">
                        <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                        </svg>
                        <input
                            id="email" type="email" name="email"
                            value="<?= e($old['email'] ?? '') ?>"
                            placeholder="you@example.com"
                            class="input-field pl-10 <?= $error ? 'input-error' : '' ?>"
                            autocomplete="email"
                            autofocus
                        >
                    </div>
                </div>

                <!-- Password -->
                <div>
                    <div class="mb-1.5 flex items-center justify-between">
                        <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                        <a href="forgot-password.php" class="text-xs font-medium text-brand-600 hover:text-brand-700 transition-colors">
                            Forgot password?
                        </a>
                    </div>
                    <div class="relative">
                        <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                        </svg>
                        <input
                            id="password" type="password" name="password"
                            placeholder="Enter your password"
                            class="input-field pl-10 pr-10 <?= $error ? 'input-error' : '' ?>"
                            autocomplete="current-password"
                        >
                        <button type="button" onclick="togglePass()" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 transition-colors" aria-label="Toggle password visibility">
                            <svg id="eyeIcon" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- Remember me -->
                <div class="flex items-center">
                    <input
                        id="remember" type="checkbox" name="remember" value="1"
                        class="h-4 w-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500"
                    >
                    <label for="remember" class="ml-2 block text-sm text-gray-600">
                        Keep me signed in for 30 days
                    </label>
                </div>

                <!-- Submit -->
                <button
                    type="submit" id="submitBtn"
                    class="group relative w-full overflow-hidden rounded-xl bg-brand-600 px-6 py-3.5 text-sm font-semibold text-white shadow-lg shadow-brand-600/30 transition-all duration-200 hover:bg-brand-700 hover:shadow-brand-700/40 focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 active:scale-[.98]"
                >
                    <span id="btnLabel" class="relative flex items-center justify-center gap-2">
                        Sign In to Dashboard
                        <svg class="h-4 w-4 transition-transform duration-200 group-hover:translate-x-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                        </svg>
                    </span>
                    <!-- Loading spinner (shown on submit) -->
                    <span id="btnSpinner" class="absolute inset-0 hidden items-center justify-center">
                        <svg class="h-5 w-5 animate-spin text-white" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                        </svg>
                    </span>
                </button>
            </form>

            <!-- Divider -->
            <div class="mt-8 flex items-center gap-3">
                <div class="h-px flex-1 bg-gray-200"></div>
                <span class="text-xs text-gray-400">Need help?</span>
                <div class="h-px flex-1 bg-gray-200"></div>
            </div>

            <div class="mt-6 flex flex-col items-center gap-3 sm:flex-row sm:justify-center">
                <a href="mailto:<?= e(SITE_EMAIL) ?>" class="flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm text-gray-600 hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 transition-all duration-200">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                    </svg>
                    Email Support
                </a>
                <a href="https://wa.me/" class="flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm text-gray-600 hover:border-green-300 hover:bg-green-50 hover:text-green-700 transition-all duration-200">
                    <svg class="h-4 w-4 fill-current" viewBox="0 0 24 24">
                        <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347z"/>
                        <path d="M12 0C5.373 0 0 5.373 0 12c0 2.127.558 4.121 1.533 5.849L.057 23.714a.5.5 0 00.614.649l6.04-1.586A11.945 11.945 0 0012 24c6.627 0 12-5.373 12-12S18.627 0 12 0zm0 22c-1.853 0-3.585-.5-5.078-1.373l-.362-.214-3.748.984.998-3.647-.235-.374A9.946 9.946 0 012 12C2 6.477 6.477 2 12 2s10 4.477 10 10-4.477 10-10 10z"/>
                    </svg>
                    WhatsApp
                </a>
            </div>

            <p class="mt-8 text-center text-xs text-gray-400">
                &copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. All rights reserved.
            </p>
        </div>
    </div>
</div>

<script>
    // ── Toggle password visibility ──────────────────────────────────────────
    function togglePass() {
        const input = document.getElementById('password');
        const icon  = document.getElementById('eyeIcon');
        const show  = input.type === 'password';
        input.type  = show ? 'text' : 'password';
        icon.innerHTML = show
            ? `<path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>`
            : `<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>`;
    }

    // ── Loading state on submit ─────────────────────────────────────────────
    document.querySelector('form').addEventListener('submit', function () {
        const btn     = document.getElementById('submitBtn');
        const label   = document.getElementById('btnLabel');
        const spinner = document.getElementById('btnSpinner');
        btn.disabled  = true;
        label.classList.add('invisible');
        spinner.classList.remove('hidden');
        spinner.classList.add('flex');
    });
</script>

</body>
</html>
