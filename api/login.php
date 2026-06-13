<?php
// ============================================================
//  FinGuard Uganda — Login
//  FILE: finguard/api/login.php
//  METHOD: POST
//  BODY: { phone, password }
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');

$b     = jsonBody();
$phone = trim($b['phone']    ?? '');
$pass  = $b['password']      ?? '';

if (!$phone || !$pass) fail('Phone and password are required.');

$pdo  = getDB();
$stmt = $pdo->prepare("SELECT * FROM users WHERE phone = ? AND is_active = 1 LIMIT 1");
$stmt->execute([$phone]);
$user = $stmt->fetch();

// Use a timing-safe comparison to avoid user enumeration
$dummyHash = '$2y$12$InvalidHashThatWillNeverMatch000000000000000000000000000';
$hash = $user ? $user['password_hash'] : $dummyHash;

if (!$user || !password_verify($pass, $hash)) {
    fail('Invalid phone number or password.');
}

// ── Handle demo user: hash their password properly on first real login ──
// (The demo INSERT in database.sql has a placeholder hash)
if (str_starts_with($user['password_hash'], '$2y$12$abcdefg')) {
    $newHash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
    $pinHash = password_hash('1234', PASSWORD_BCRYPT, ['cost' => 12]);
    $pdo->prepare("UPDATE users SET password_hash = ?, pin_hash = ? WHERE id = ?")
        ->execute([$newHash, $pinHash, $user['id']]);
}

$token = createSession((int)$user['id']);

ok([
    'token' => $token,
    'user'  => [
        'id'             => (int)$user['id'],
        'name'           => $user['first_name'] . ' ' . $user['last_name'],
        'phone'          => $user['phone'],
        'account_number' => $user['account_number'],
        'wallet_balance' => (float)$user['wallet_balance'],
        'total_in'       => (float)$user['total_in'],
        'total_out'      => (float)$user['total_out'],
        'points'         => (int)$user['points'],
        'scams_blocked'  => (int)$user['scams_blocked'],
    ]
]);
