<?php
// ============================================================
//  FinGuard Uganda — Withdraw (MTN Disbursements)
//  FILE: finguard/api/withdraw.php
//  METHOD: POST   AUTH: Bearer token + PIN
//
//  BODY: {
//    provider, phone, amount, pin,
//    disb_sub_key,   // optional real MTN Disbursements key
//    disb_api_user,
//    disb_api_key,
//    momo_env
//  }
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only');

$user = requireAuth();
$b    = jsonBody();
$pdo  = getDB();

$provider = trim($b['provider'] ?? '');
$phone    = trim($b['phone']    ?? '');
$amount   = (float)($b['amount'] ?? 0);
$pin      = (string)($b['pin']   ?? '');

$disbSubKey  = trim($b['disb_sub_key']  ?? '');
$disbApiUser = trim($b['disb_api_user'] ?? '');
$disbApiKey  = trim($b['disb_api_key']  ?? '');
$momoEnv     = trim($b['momo_env']      ?? 'sandbox');

// ── Validate ─────────────────────────────────────────────────
if (!$provider)              fail('Provider is required.');
if (strlen($phone) < 10)     fail('Valid phone number is required.');
if ($amount < 1000)          fail('Minimum withdrawal is UGX 1,000.');
if (strlen($pin) !== 4 || !ctype_digit($pin)) fail('4-digit PIN required.');
if (!password_verify($pin, $user['pin_hash'])) fail('Wrong PIN. Transaction cancelled.');

// ── Fees ─────────────────────────────────────────────────────
$feeType = in_array($provider, ['mtn','airtel']) ? 'withdraw' : 'bank';
$fee     = getMoMoFee($feeType, $amount);
$tax     = round($fee * 0.15);
$total   = $amount + $fee + $tax;

if ($total > (float)$user['wallet_balance']) {
    fail("Insufficient balance. Available: UGX " . number_format((float)$user['wallet_balance']));
}

$ref     = genRef();
$isReal  = ($provider === 'mtn' && $disbSubKey && $disbApiUser && $disbApiKey);
$momoRef = null;

// ── REAL MTN Disbursements path ───────────────────────────────
if ($isReal) {
    $baseUrl = $momoEnv === 'production'
        ? 'https://proxy.momoapi.mtn.com'
        : 'https://sandbox.momodeveloper.mtn.com';

    try {
        // 1) Token
        $ch = curl_init("$baseUrl/disbursement/token/");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . base64_encode("$disbApiUser:$disbApiKey"),
                "Ocp-Apim-Subscription-Key: $disbSubKey",
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $tResp = json_decode(curl_exec($ch), true) ?? [];
        $tCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (empty($tResp['access_token'])) {
            $msg = $tResp['message'] ?? "HTTP $tCode";
            if ($tCode === 401) fail('Invalid Disbursements credentials. Check ⚙️ Settings.');
            fail("MTN Disbursements auth failed: $msg");
        }
        $token = $tResp['access_token'];

        // 2) Transfer
        $uuid     = genUUID();
        $msisdn   = formatMSISDN($phone);
        $currency = ($momoEnv === 'production') ? 'UGX' : 'EUR';

        $payload = json_encode([
            'amount'       => (string)round($amount),
            'currency'     => $currency,
            'externalId'   => $ref,
            'payee'        => ['partyIdType' => 'MSISDN', 'partyId' => $msisdn],
            'payerMessage' => 'FinGuard withdrawal',
            'payeeNote'    => 'FinGuard cash out',
        ]);

        $tEnv = ($momoEnv === 'production') ? 'mtnuganda' : 'sandbox';

        $ch = curl_init("$baseUrl/disbursement/v1_0/transfer");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                "Authorization: Bearer $token",
                "X-Reference-Id: $uuid",
                "X-Target-Environment: $tEnv",
                "Ocp-Apim-Subscription-Key: $disbSubKey",
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $iCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($iCode !== 202) fail("Transfer initiation failed (HTTP $iCode).");

        // 3) Poll
        $finalStatus = 'PENDING';
        for ($i = 0; $i < 12; $i++) {
            sleep(5);
            $ch = curl_init("$baseUrl/disbursement/v1_0/transfer/$uuid");
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => [
                    "Authorization: Bearer $token",
                    "X-Target-Environment: $tEnv",
                    "Ocp-Apim-Subscription-Key: $disbSubKey",
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
            ]);
            $sResp = json_decode(curl_exec($ch), true) ?? [];
            curl_close($ch);

            $finalStatus = $sResp['status'] ?? 'PENDING';
            if (in_array($finalStatus, ['SUCCESSFUL','FAILED','REJECTED'])) break;
        }

        if ($finalStatus !== 'SUCCESSFUL') {
            fail("Transfer $finalStatus. Please check recipient number and try again.");
        }
        $momoRef = $uuid;

    } catch (\Exception $e) {
        fail($e->getMessage());
    }
}

// ── Commit ────────────────────────────────────────────────────
$pdo->beginTransaction();
try {
    $pdo->prepare("
        INSERT INTO transactions
          (user_id, ref, type, provider, amount, fee, net, phone, note, momo_ref, status)
        VALUES (?, ?, 'withdraw', ?, ?, ?, ?, ?, ?, ?, 'success')
    ")->execute([
        $user['id'], $ref, $provider,
        $amount, $fee + $tax, $total,
        $phone,
        'Withdrawal to ' . ucfirst($provider) . ($isReal ? ' (Real)' : ' (Demo)'),
        $momoRef
    ]);

    $pdo->prepare("
        UPDATE users
        SET wallet_balance = wallet_balance - ?,
            total_out      = total_out      + ?,
            updated_at     = NOW()
        WHERE id = ?
    ")->execute([$total, $total, $user['id']]);

    awardPoints($pdo, (int)$user['id'], 8);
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
    'recipient_gets' => $amount,
    'phone'          => $phone,
    'mode'           => $isReal ? 'real' : 'demo',
    'wallet_balance' => $newBal,
    'sms' => "FinGuard: You have sent UGX " . number_format($amount) . " to $phone. Balance: UGX " . number_format($newBal) . ". Ref: $ref",
]);
