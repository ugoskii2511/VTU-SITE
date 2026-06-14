<?php
/**
 * config.php — Central configuration for VTU Site
 *
 * On cPanel: set DB_HOST to 'localhost', fill in the cPanel-generated
 * DB name, DB user, and password.  NEVER commit real credentials —
 * use a .env file or cPanel environment variables instead.
 */

// ---------------------------------------------------------------------------
// Environment detection (set APP_ENV in cPanel → Software → PHP Environment)
// ---------------------------------------------------------------------------
define('APP_ENV', getenv('APP_ENV') ?: 'production');  // 'development' | 'production'
define('DEBUG',   APP_ENV === 'development');

// ---------------------------------------------------------------------------
// Site identity (override via site_settings table after first run)
// ---------------------------------------------------------------------------
define('SITE_NAME',    getenv('SITE_NAME')    ?: 'VTU Site');
define('SITE_URL',     getenv('SITE_URL')     ?: 'https://yourdomain.com');
define('SITE_EMAIL',   getenv('SITE_EMAIL')   ?: 'support@yourdomain.com');
define('CURRENCY',     '₦');

// ---------------------------------------------------------------------------
// Paystack payment gateway
// TEST keys — swap for live keys in production via cPanel env vars.
// IMPORTANT: rotate these keys before going live; never share live keys.
// ---------------------------------------------------------------------------
define('PAYSTACK_SECRET_KEY', getenv('PAYSTACK_SECRET_KEY') ?: 'sk_test_d8cbfa9084580a9d0240f40bc8ecfc9ed32a18f5');
define('PAYSTACK_PUBLIC_KEY', getenv('PAYSTACK_PUBLIC_KEY') ?: 'pk_test_da0b5630d48f7138838850695d012fd4fe7af8ac');
define('PAYSTACK_WEBHOOK_SECRET', PAYSTACK_SECRET_KEY); // Paystack uses the same secret key for HMAC

// ---------------------------------------------------------------------------
// Peyflex VTU provider
// ---------------------------------------------------------------------------
define('PEYFLEX_API_TOKEN', getenv('PEYFLEX_API_TOKEN') ?: 'ce03f86a8dd558da05abfda164d445eac5e6cc39');
define('PEYFLEX_BASE_URL',  getenv('PEYFLEX_BASE_URL')  ?: 'https://peyflex.com/api/v1');

// ---------------------------------------------------------------------------
// Database — read from environment variables first, fall back to constants
// ---------------------------------------------------------------------------
define('DB_HOST',   getenv('DB_HOST')   ?: 'localhost');
define('DB_PORT',   (int)(getenv('DB_PORT') ?: 3306));
define('DB_NAME',   getenv('DB_NAME')   ?: 'your_db_name');       // ← change
define('DB_USER',   getenv('DB_USER')   ?: 'your_db_user');       // ← change
define('DB_PASS',   getenv('DB_PASS')   ?: 'your_db_password');   // ← change
define('DB_CHARSET','utf8mb4');

// ---------------------------------------------------------------------------
// Secure PDO connection factory
// ---------------------------------------------------------------------------
function getDB(): PDO
{
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,    // use real prepared statements
        PDO::ATTR_PERSISTENT         => false,
        PDO::MYSQL_ATTR_FOUND_ROWS   => true,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        $pdo->exec("SET time_zone = '+01:00'");    // West Africa Time
    } catch (PDOException $e) {
        if (DEBUG) {
            // Safe to show detail in development
            throw new RuntimeException('DB connection failed: ' . $e->getMessage(), 500, $e);
        }
        // Never expose credentials / stack trace to end users in production
        error_log('DB connection failed: ' . $e->getMessage());
        http_response_code(500);
        exit('A database error occurred. Please try again later.');
    }

    return $pdo;
}

// ---------------------------------------------------------------------------
// Session — hardened cookie settings
// ---------------------------------------------------------------------------
define('SESSION_NAME',     'VTUSESS');
define('SESSION_LIFETIME', 3600);          // 1 hour idle timeout

if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,                   // expire when browser closes
        'path'     => '/',
        'domain'   => '',
        'secure'   => APP_ENV === 'production', // HTTPS-only in production
        'httponly' => true,                // no JS access
        'samesite' => 'Lax',
    ]);
    session_start();

    // Rolling expiry: destroy idle sessions
    if (isset($_SESSION['_last_active'])) {
        if (time() - $_SESSION['_last_active'] > SESSION_LIFETIME) {
            session_unset();
            session_destroy();
            session_start();
        }
    }
    $_SESSION['_last_active'] = time();
}

// ---------------------------------------------------------------------------
// Security headers (call send_security_headers() in every public entry point)
// ---------------------------------------------------------------------------
function send_security_headers(): void
{
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'self'; "
         . "script-src 'self' https://cdn.tailwindcss.com https://js.paystack.co; "
         . "style-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com; "
         . "img-src 'self' data: https:; font-src 'self' https:; "
         . "frame-src https://checkout.paystack.com; "
         . "connect-src 'self' https://api.paystack.co;");
    if (APP_ENV === 'production') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Format an amount with the site currency symbol */
function money(float $amount): string
{
    return CURRENCY . number_format($amount, 2);
}

/** Generate a unique transaction reference */
function generate_ref(string $prefix = 'VTU'): string
{
    return strtoupper($prefix) . date('YmdHis') . bin2hex(random_bytes(4));
}

/** Sanitise output to prevent XSS */
function e(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Redirect and stop execution */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/** Require the user to be logged in; redirect otherwise */
function require_auth(): void
{
    if (empty($_SESSION['user_id'])) {
        redirect(SITE_URL . '/login.php');
    }
}

/** Require the user to have admin or reseller role */
function require_role(string ...$roles): void
{
    require_auth();
    if (!in_array($_SESSION['user_role'] ?? '', $roles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}

// ---------------------------------------------------------------------------
// Error display controlled by DEBUG flag
// ---------------------------------------------------------------------------
if (DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(0);
    ini_set('log_errors', '1');
    ini_set('error_log', __DIR__ . '/logs/error.log');
}
