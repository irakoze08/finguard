<?php
// ============================================================
//  FinGuard Uganda — Send Money
//  FILE: finguard/api/send.php
//  METHOD: POST   AUTH: Bearer token + PIN verification
//
//  BODY: { recipient_phone, provider, amount, note, pin }
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');

$user = requireAuth();
$b    = jsonBody();
$pdo  = getDB();

$toPhone  = trim($b['recipient_phone'] ?? '');
$provider = trim($b['provider']         ?? '');
$amount   = (float)($b['amount']        ?? 0);
$note     = trim($b['note']             ?? '');
$pin      = (string)($b['pin']          ?? '');

// ── Validate ─────────────────────────────────────────────────
if (strlen($toPhone) < 10)  fail('Recipient phone number is required.');
if (!$provider)              fail('Provider is required.');
if ($amount < 500)           fail('Minimum send amount is UGX 500.');
if (strlen($pin) !== 4 || !ctype_digit($pin)) fail('A 4-digit PIN is required to authorize.');

// ── Verify PIN ────────────────────────────────────────────────
if (!password_verify($pin, $user['pin_hash'])) {
    fail('Wrong PIN. Transaction cancelled.');
}

// ── Fee calculation ───────────────────────────────────────────
$feeType = in_array($provider, ['mtn','airtel']) ? 'send' : 'bank';
$fee     = getMoMoFee($feeType, $amount);
$tax     = round($fee * 0.15);
$total   = $amount + $fee + $tax;   // deducted from sender

// ── Check balance ─────────────────────────────────────────────
if ($total > (float)$user['wallet_balance']) {
    fail("Insufficient balance. Available: UGX " . number_format((float)$user['wallet_balance']) . ". Required: UGX " . number_format($total));
}

// ── Lookup recipient name from contacts ──────────────────────
// (In real deployment you'd look up registered users or a contacts table)
$recStmt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE phone = ? LIMIT 1");
$recStmt->execute([$toPhone]);
$rec = $recStmt->fetch();
$recipientName = $rec ? $rec['first_name'] . ' ' . $rec['last_name'] : 'Verified Account';

// ── Commit ───────────────────────────────────────────────────
$ref = genRef();

$pdo->beginTransaction();
try {
    $pdo->prepare("
        INSERT INTO transactions
          (user_id, ref, type, provider, amount, fee, net, recipient, phone, note, status)
        VALUES (?, ?, 'send', ?, ?, ?, ?, ?, ?, ?, 'success')
    ")->execute([
        $user['id'], $ref, $provider,
        $amount, $fee + $tax, $total,
        $recipientName, $toPhone,
        $note ?: 'Money transfer'
    ]);

    $pdo->prepare("
        UPDATE users
        SET wallet_balance = wallet_balance - ?,
            total_out      = total_out      + ?,
            updated_at     = NOW()
        WHERE id = ?
    ")->execute([$total, $total, $user['id']]);

    awardPoints($pdo, (int)$user['id'], 10);
    checkAndUnlockBadge($pdo, (int)$user['id'], 'first_send');

    $pdo->commit();
} catch (\Exception $e) {
    $pdo->rollBack();
    fail('Database error: ' . $e->getMessage(), 500);
}

$newBal = (float)$user['wallet_balance'] - $total;

ok([
    'ref'            => $ref,
    'amount'         => $amount,
    'fee'            => $fee + $tax,
    'total_deducted' => $total,
    'recipient'      => $recipientName,
    'phone'          => $toPhone,
    'wallet_balance' => $newBal,
    'sms' => ucfirst($provider) . ": You have sent UGX " . number_format($amount) . " to $recipientName. Balance: UGX " . number_format($newBal) . ". Ref: $ref",
]);
