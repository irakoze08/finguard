<?php
// ============================================================
//  FinGuard Uganda — Shared Helpers
//  FILE: finguard/includes/helpers.php
// ============================================================

require_once __DIR__ . '/../config/db.php';

// ── CORS & JSON headers (call at top of every API file) ─────
function apiHeaders(): void {
    // Allow your frontend (same server for XAMPP)
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');   // tighten this in production
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

    // Pre-flight
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// ── Send JSON response and exit ─────────────────────────────
function respond(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function ok(array $data = []): void {
    respond(array_merge(['success' => true], $data));
}

function fail(string $message, int $code = 400): void {
    respond(['success' => false, 'error' => $message], $code);
}

// ── Parse JSON request body ──────────────────────────────────
function jsonBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// ── Generate a unique reference number ──────────────────────
function genRef(): string {
    return 'FG' . strtoupper(substr(uniqid('', true), -8));
}

// ── Generate a UUID v4 ───────────────────────────────────────
function genUUID(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

// ── Session / Auth ───────────────────────────────────────────

/** Create a new session token and store it in the DB */
function createSession(int $userId): string {
    $pdo   = getDB();
    $token = bin2hex(random_bytes(32));   // 64-char hex token
    $expires = date('Y-m-d H:i:s', time() + SESSION_DAYS * 86400);

    $ip    = $_SERVER['REMOTE_ADDR']     ?? 'unknown';
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

    $stmt = $pdo->prepare("
        INSERT INTO sessions (user_id, token, ip_address, user_agent, expires_at)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$userId, $token, $ip, $agent, $expires]);

    return $token;
}

/** Validate a session token; returns user row or null */
function getAuthUser(): ?array {
    $pdo = getDB();

    // Accept token from Authorization header OR cookie
    $token = null;
    $auth  = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (str_starts_with($auth, 'Bearer ')) {
        $token = substr($auth, 7);
    } elseif (!empty($_COOKIE['fg_token'])) {
        $token = $_COOKIE['fg_token'];
    }

    if (!$token) return null;

    $stmt = $pdo->prepare("
        SELECT u.*
        FROM sessions s
        JOIN users u ON u.id = s.user_id
        WHERE s.token = ?
          AND s.expires_at > NOW()
          AND u.is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$token]);
    return $stmt->fetch() ?: null;
}

/** Require a valid session or return 401 */
function requireAuth(): array {
    $user = getAuthUser();
    if (!$user) fail('Not authenticated. Please log in.', 401);
    return $user;
}

// ── Clean expired sessions (run occasionally) ────────────────
function cleanSessions(): void {
    getDB()->exec("DELETE FROM sessions WHERE expires_at < NOW()");
}

// ── MTN MoMo fee bands (Uganda 2024) ────────────────────────
function getMoMoFee(string $type, float $amount): float {
    $bands = [
        'deposit'  => [[5000,0],[15000,0],[30000,0],[PHP_INT_MAX,0]],
        'send'     => [[2500,250],[5000,500],[15000,900],[30000,1250],
                       [60000,1750],[125000,2250],[250000,3000],
                       [500000,5000],[1000000,8500],[PHP_INT_MAX,12000]],
        'withdraw' => [[2500,500],[5000,700],[15000,1500],[30000,2000],
                       [60000,3000],[125000,4500],[250000,6000],
                       [500000,8000],[1000000,11000],[PHP_INT_MAX,16000]],
        'bank'     => [[PHP_INT_MAX,5000]],
    ];

    $list = $bands[$type] ?? $bands['bank'];
    foreach ($list as [$max, $fee]) {
        if ($amount <= $max) return (float)$fee;
    }
    return (float)end($list)[1];
}

// ── Award points + check badges ──────────────────────────────
function awardPoints(PDO $pdo, int $userId, int $pts): void {
    $pdo->prepare("UPDATE users SET points = points + ? WHERE id = ?")
        ->execute([$pts, $userId]);
}

function checkAndUnlockBadge(PDO $pdo, int $userId, string $badgeId): void {
    $pdo->prepare("
        INSERT IGNORE INTO badges (user_id, badge_id) VALUES (?, ?)
    ")->execute([$userId, $badgeId]);
}

// ── Format phone to MTN MSISDN (256XXXXXXXXX) ────────────────
function formatMSISDN(string $phone): string {
    $phone = preg_replace('/[\s\-]/', '', $phone);
    $phone = ltrim($phone, '+');
    $phone = ltrim($phone, '0');
    if (!str_starts_with($phone, '256')) {
        $phone = '256' . $phone;
    }
    return $phone;
}
