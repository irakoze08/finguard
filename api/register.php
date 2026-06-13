<?php
// ============================================================
//  FinGuard Uganda — Register
//  FILE: finguard/api/register.php
//  METHOD: POST
//  BODY: { first_name, last_name, phone, nin, password }
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');

$b = jsonBody();

// ── Validate ─────────────────────────────────────────────────
$first = trim($b['first_name'] ?? '');
$last  = trim($b['last_name']  ?? '');
$phone = trim($b['phone']      ?? '');
$nin   = strtoupper(trim($b['nin'] ?? ''));
$pass  = $b['password'] ?? '';

if (!$first || !$last)      fail('First and last name are required.');
if (strlen($phone) < 10)    fail('Enter a valid phone number (10+ digits).');
if (strlen($nin)   < 14)    fail('NIN must be 14 characters.');
if (strlen($pass)  < 6)     fail('Password must be at least 6 characters.');

$pdo = getDB();

// ── Check duplicates ─────────────────────────────────────────
$dup = $pdo->prepare("SELECT id FROM users WHERE phone = ? OR nin = ?");
$dup->execute([$phone, $nin]);
if ($dup->fetch()) fail('An account with this phone number or NIN already exists.');

// ── Create account ───────────────────────────────────────────
$passHash   = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
$pinHash    = password_hash('1234', PASSWORD_BCRYPT, ['cost' => 12]); // default PIN
$accountNum = 'FG' . strtoupper(substr(uniqid('', true), -7));

$stmt = $pdo->prepare("
    INSERT INTO users
      (first_name, last_name, phone, nin, password_hash, pin_hash, account_number)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");
$stmt->execute([$first, $last, $phone, $nin, $passHash, $pinHash, $accountNum]);
$userId = (int)$pdo->lastInsertId();

// ── Award first-time points and create session ───────────────
awardPoints($pdo, $userId, 10);
$token = createSession($userId);

ok([
    'token'          => $token,
    'account_number' => $accountNum,
    'user' => [
        'id'         => $userId,
        'name'       => "$first $last",
        'phone'      => $phone,
        'account_number' => $accountNum,
        'wallet_balance' => 0,
        'points'     => 10,
    ],
    'message' => 'Account created! Default PIN is 1234 — please change it.'
]);
