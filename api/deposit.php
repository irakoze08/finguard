<?php
// ============================================================
//  FinGuard Uganda — Deposit
//  FILE: finguard/api/deposit.php
//  METHOD: POST
//  AUTH: Bearer token required
//
//  BODY: {
//    provider,        // mtn | airtel | equity | centenary | …
//    phone,           // payer's phone
//    amount,          // UGX amount
//    momo_sub_key,    // optional: MTN subscription key (real mode)
//    momo_api_user,   // optional
//    momo_api_key,    // optional
//    momo_env         // optional: sandbox | production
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

if (!$provider)       fail('Provider is required.');
if (strlen($phone) < 10) fail('Valid phone number is required.');
if ($amount < 1000)   fail('Minimum deposit is UGX 1,000.');
if ($amount > 5000000) fail('Maximum single deposit is UGX 5,000,000.');

// ── Fee calculation ───────────────────────────────────────────
$feeType = in_array($provider, ['mtn','airtel']) ? 'deposit' : 'bank';
$fee     = getMoMoFee($feeType, $amount);
$tax     = round($fee * 0.15);
$net     = $amount - $fee - $tax;

// ── Check for real MTN MoMo credentials in request ───────────
$subKey  = trim($b['momo_sub_key']   ?? '');
$apiUser = trim($b['momo_api_user']  ?? '');
$apiKey  = trim($b['momo_api_key']   ?? '');
$momoEnv = trim($b['momo_env']       ?? 'sandbox');
$isReal  = ($provider === 'mtn' && $subKey && $apiUser && $apiKey);

$ref     = genRef();
$momoRef = null;

// ── REAL MTN MoMo path ────────────────────────────────────────
if ($isReal) {
    $baseUrl = $momoEnv === 'production'
        ? 'https://proxy.momoapi.mtn.com'
        : 'https://sandbox.momodeveloper.mtn.com';

    try {
        // 1) Get access token
        $token = getMoMoToken($baseUrl, $subKey, $apiUser, $apiKey);

        // 2) Initiate STK push
        $uuid    = genUUID();
        $msisdn  = formatMSISDN($phone);
        $currency = ($momoEnv === 'production') ? 'UGX' : 'EUR';

        $payload = json_encode([
            'amount'       => (string)round($amount),
            'currency'     => $currency,
            'externalId'   => $ref,
            'payer'        => ['partyIdType' => 'MSISDN', 'partyId' => $msisdn],
            'payerMessage' => 'FinGuard deposit',
            'payeeNote'    => 'FinGuard wallet top-up',
        ]);

        $initResp = curlPost(
            "$baseUrl/collection/v1_0/requesttopay",
            $payload,
            [
                "Authorization: Bearer $token",
                "X-Reference-Id: $uuid",
                "X-Target-Environment: " . ($momoEnv === 'production' ? 'mtnuganda' : 'sandbox'),
                "Ocp-Apim-Subscription-Key: $subKey",
                "Content-Type: application/json",
            ]
        );

        if ($initResp['code'] !== 202) {
            $errMsg = $initResp['body']['message']
                   ?? $initResp['body']['error']
                   ?? "HTTP {$initResp['code']}";
            fail("MTN deposit initiation failed: $errMsg");
        }

        // 3) Poll for status (up to 60 seconds)
        $status = pollMoMoStatus(
            "$baseUrl/collection/v1_0/requesttopay/$uuid",
            $token,
            $momoEnv === 'production' ? 'mtnuganda' : 'sandbox',
            $subKey
        );

        if ($status !== 'SUCCESSFUL') {
            fail("Payment $status. Please approve the prompt on your phone.");
        }

        $momoRef = $uuid;

    } catch (\Exception $e) {
        fail($e->getMessage());
    }
}

// ── Commit transaction to DB ──────────────────────────────────
$pdo->beginTransaction();
try {
    // Insert transaction
    $pdo->prepare("
        INSERT INTO transactions
          (user_id, ref, type, provider, amount, fee, net, phone, note, momo_ref, status)
        VALUES (?, ?, 'deposit', ?, ?, ?, ?, ?, ?, ?, 'success')
    ")->execute([
        $user['id'], $ref, $provider,
        $amount, $fee + $tax, $net,
        $phone,
        'Deposit via ' . ucfirst($provider) . ($isReal ? ' (Real)' : ' (Demo)'),
        $momoRef
    ]);

    // Update wallet
    $pdo->prepare("
        UPDATE users
        SET wallet_balance = wallet_balance + ?,
            total_in       = total_in       + ?,
            updated_at     = NOW()
        WHERE id = ?
    ")->execute([$net, $amount, $user['id']]);

    awardPoints($pdo, (int)$user['id'], 15);
    checkAndUnlockBadge($pdo, (int)$user['id'], 'first_deposit');

    $pdo->commit();
} catch (\Exception $e) {
    $pdo->rollBack();
    fail('Database error: ' . $e->getMessage(), 500);
}

// ── Fetch updated balance ─────────────────────────────────────
$row = $pdo->prepare("SELECT wallet_balance, total_in, total_out FROM users WHERE id = ?");
$row->execute([$user['id']]);
$updated = $row->fetch();

ok([
    'ref'            => $ref,
    'amount'         => $amount,
    'fee'            => $fee + $tax,
    'net'            => $net,
    'provider'       => $provider,
    'phone'          => $phone,
    'mode'           => $isReal ? 'real' : 'demo',
    'wallet_balance' => (float)$updated['wallet_balance'],
    'total_in'       => (float)$updated['total_in'],
    'sms'            => ucfirst($provider) . ": You have received UGX " . number_format($net) . ". FinGuard balance: UGX " . number_format((float)$updated['wallet_balance']) . ". Ref: $ref",
]);

// ══════════════════════════════════════════════════════════════
// HELPER: cURL POST returning ['code'=>int, 'body'=>array]
// ══════════════════════════════════════════════════════════════
function curlPost(string $url, string $body, array $headers): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($resp, true) ?? []];
}

// ══════════════════════════════════════════════════════════════
// HELPER: Get MTN MoMo OAuth2 token
// ══════════════════════════════════════════════════════════════
function getMoMoToken(string $baseUrl, string $subKey, string $apiUser, string $apiKey): string {
    $cacheKey = 'momo_token_' . md5($subKey);
    // Simple in-memory cache using APCu if available
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch($cacheKey);
        if ($cached) return $cached;
    }

    $ch = curl_init("$baseUrl/collection/token/");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Basic ' . base64_encode("$apiUser:$apiKey"),
            "Ocp-Apim-Subscription-Key: $subKey",
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = json_decode($resp, true) ?? [];

    if ($code === 401) throw new \Exception('Invalid MTN API credentials. Check Settings.');
    if ($code === 403) throw new \Exception('Access forbidden. Subscribe to Collections product on momodeveloper.mtn.com.');
    if (empty($data['access_token'])) throw new \Exception("MTN auth failed (HTTP $code). Check your subscription key.");

    $token = $data['access_token'];
    if (function_exists('apcu_store')) {
        apcu_store($cacheKey, $token, ($data['expires_in'] ?? 3600) - 60);
    }
    return $token;
}

// ══════════════════════════════════════════════════════════════
// HELPER: Poll MoMo status until SUCCESSFUL/FAILED or timeout
// ══════════════════════════════════════════════════════════════
function pollMoMoStatus(string $url, string $token, string $env, string $subKey): string {
    for ($i = 0; $i < 12; $i++) {
        sleep(5);   // wait 5 seconds between polls
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer $token",
                "X-Target-Environment: $env",
                "Ocp-Apim-Subscription-Key: $subKey",
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $resp = json_decode(curl_exec($ch), true) ?? [];
        curl_close($ch);

        $status = $resp['status'] ?? 'PENDING';
        if ($status === 'SUCCESSFUL' || $status === 'FAILED' || $status === 'REJECTED') {
            return $status;
        }
    }
    return 'TIMEOUT';
}
