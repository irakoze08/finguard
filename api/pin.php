<?php
// ============================================================
//  FinGuard Uganda — PIN & Session management
//  FILE: finguard/api/pin.php
//
//  POST /api/pin.php?action=verify  — check PIN (returns ok/fail)
//  POST /api/pin.php?action=set     — change PIN (requires old PIN)
//  POST /api/pin.php?action=logout  — destroy session
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');

$action = $_GET['action'] ?? '';
$b      = jsonBody();
$pdo    = getDB();

// ── VERIFY PIN ───────────────────────────────────────────────
if ($action === 'verify') {
    $user = requireAuth();
    $pin  = (string)($b['pin'] ?? '');

    if (strlen($pin) !== 4 || !ctype_digit($pin)) fail('PIN must be 4 digits.');

    if (!password_verify($pin, $user['pin_hash'])) {
        fail('Wrong PIN. Please try again.');
    }

    ok(['message' => 'PIN verified.', 'user_id' => $user['id']]);
}

// ── SET / CHANGE PIN ─────────────────────────────────────────
if ($action === 'set') {
    $user    = requireAuth();
    $oldPin  = (string)($b['old_pin'] ?? '');
    $newPin  = (string)($b['new_pin'] ?? '');

    if (strlen($newPin) !== 4 || !ctype_digit($newPin)) fail('New PIN must be exactly 4 digits.');

    // First-time setup: old_pin not required if pin_hash is empty / placeholder
    $isFirstSetup = empty($user['pin_hash']) || str_starts_with($user['pin_hash'], '$2y$12$abcdefg');

    if (!$isFirstSetup) {
        if (strlen($oldPin) !== 4) fail('Current PIN is required.');
        if (!password_verify($oldPin, $user['pin_hash'])) fail('Current PIN is incorrect.');
    }

    $newHash = password_hash($newPin, PASSWORD_BCRYPT, ['cost' => 12]);
    $pdo->prepare("UPDATE users SET pin_hash = ? WHERE id = ?")
        ->execute([$newHash, $user['id']]);

    ok(['message' => 'PIN updated successfully.']);
}

// ── LOGOUT ───────────────────────────────────────────────────
if ($action === 'logout') {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (str_starts_with($auth, 'Bearer ')) {
        $token = substr($auth, 7);
        $pdo->prepare("DELETE FROM sessions WHERE token = ?")
            ->execute([$token]);
    }
    // Also clean stale sessions
    cleanSessions();
    ok(['message' => 'Logged out successfully.']);
}

fail('Unknown action. Use ?action=verify|set|logout');
