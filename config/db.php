<?php
// ============================================================
//  FinGuard Uganda — Database Configuration
//  FILE: finguard/config/db.php
//
//  ⚠️  Change these values to match YOUR XAMPP/WAMP setup.
//  Default XAMPP: host=localhost, user=root, pass=(empty)
// ============================================================

define('DB_HOST', 'localhost');
define('DB_NAME', 'finguard_ug');
define('DB_USER', 'root');        // XAMPP default
define('DB_PASS', '');            // XAMPP default is empty
define('DB_PORT', 3306);

// ── App settings ────────────────────────────────────────────
define('APP_NAME',    'FinGuard Uganda');
define('APP_URL',     'http://localhost/finguard');   // change if needed
define('SESSION_DAYS', 7);                            // stay logged in for 7 days

// ── MTN MoMo settings (sandbox by default) ──────────────────
// These are fallback defaults; real credentials are stored per-user in localStorage
// OR you can put your single set of credentials here for server-side calls
define('MOMO_ENV',         'sandbox');   // 'sandbox' or 'production'
define('MOMO_BASE_SANDBOX',  'https://sandbox.momodeveloper.mtn.com');
define('MOMO_BASE_PROD',     'https://proxy.momoapi.mtn.com');

// ── PDO Connection (used by all API files) ───────────────────
function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = "mysql:host=" . DB_HOST
         . ";port="       . DB_PORT
         . ";dbname="     . DB_NAME
         . ";charset=utf8mb4";

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // Return a clean JSON error instead of a PHP stack trace
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error'   => 'Database connection failed. Check config/db.php settings.',
            'detail'  => $e->getMessage()   // remove this line in production
        ]);
        exit;
    }

    return $pdo;
}
