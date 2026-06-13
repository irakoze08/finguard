<?php
// ============================================================
//  FinGuard Uganda — User Data APIs
//  FILE: finguard/api/user.php
//
//  GET  ?action=profile      — full user profile + stats
//  GET  ?action=transactions — paginated transaction list
//  GET  ?action=goals        — savings goals
//  POST ?action=add_goal     — create a savings goal
//  POST ?action=deposit_goal — add funds to a goal
//  GET  ?action=expenses     — all expenses
//  POST ?action=add_expense  — record an expense
//  POST ?action=scam_report  — log a scam detection / BoU report
//  GET  ?action=badges       — earned badges + lessons
// ============================================================

require_once __DIR__ . '/../includes/helpers.php';
apiHeaders();

$user   = requireAuth();
$pdo    = getDB();
$action = $_GET['action'] ?? '';
$userId = (int)$user['id'];

// ── GET PROFILE ──────────────────────────────────────────────
if ($action === 'profile') {
    ok([
        'user' => [
            'id'             => $userId,
            'name'           => $user['first_name'] . ' ' . $user['last_name'],
            'phone'          => $user['phone'],
            'account_number' => $user['account_number'],
            'wallet_balance' => (float)$user['wallet_balance'],
            'total_in'       => (float)$user['total_in'],
            'total_out'      => (float)$user['total_out'],
            'points'         => (int)$user['points'],
            'scams_blocked'  => (int)$user['scams_blocked'],
            'created_at'     => $user['created_at'],
        ]
    ]);
}

// ── TRANSACTIONS ─────────────────────────────────────────────
if ($action === 'transactions') {
    $limit  = min((int)($_GET['limit']  ?? 50), 200);
    $offset = max((int)($_GET['offset'] ?? 0),  0);

    $stmt = $pdo->prepare("
        SELECT ref, type, provider, amount, fee, net,
               recipient, phone, note, momo_ref, status,
               DATE_FORMAT(created_at, '%d %b %Y, %h:%i %p') AS time
        FROM transactions
        WHERE user_id = ?
        ORDER BY created_at DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([$userId, $limit, $offset]);
    $txns = $stmt->fetchAll();

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM transactions WHERE user_id = ?");
    $countStmt->execute([$userId]);
    $total = (int)$countStmt->fetchColumn();

    ok(['transactions' => $txns, 'total' => $total, 'limit' => $limit, 'offset' => $offset]);
}

// ── SAVINGS GOALS ─────────────────────────────────────────────
if ($action === 'goals') {
    $stmt = $pdo->prepare("
        SELECT id, name, emoji, target, saved, deadline,
               DATE_FORMAT(created_at, '%d %b %Y') AS created
        FROM savings_goals WHERE user_id = ? ORDER BY created_at DESC
    ");
    $stmt->execute([$userId]);
    ok(['goals' => $stmt->fetchAll()]);
}

if ($action === 'add_goal' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = jsonBody();
    $name   = trim($b['name']     ?? '');
    $target = (float)($b['target'] ?? 0);
    $date   = $b['deadline'] ?? null;

    if (!$name)       fail('Goal name is required.');
    if ($target < 0)  fail('Target must be greater than 0.');

    $emojis = ['🏠','🎓','📱','🚗','✈️','💊','👗','🏦','🎁','🌍'];
    $emoji  = $emojis[array_rand($emojis)];

    $pdo->prepare("
        INSERT INTO savings_goals (user_id, name, emoji, target, deadline)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$userId, $name, $emoji, $target, $date ?: null]);

    $id = (int)$pdo->lastInsertId();
    awardPoints($pdo, $userId, 15);
    checkAndUnlockBadge($pdo, $userId, 'goal_setter');

    ok(['id' => $id, 'name' => $name, 'emoji' => $emoji, 'target' => $target, 'saved' => 0]);
}

if ($action === 'deposit_goal' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b      = jsonBody();
    $goalId = (int)($b['goal_id'] ?? 0);
    $amount = (float)($b['amount'] ?? 0);
    $pin    = (string)($b['pin'] ?? '');

    if (!$goalId || $amount <= 0) fail('Goal ID and amount are required.');
    if (strlen($pin) !== 4 || !ctype_digit($pin)) fail('4-digit PIN required.');
    if (!password_verify($pin, $user['pin_hash'])) fail('Wrong PIN.');
    if ($amount > (float)$user['wallet_balance']) fail('Insufficient balance.');

    // Verify goal belongs to user
    $g = $pdo->prepare("SELECT * FROM savings_goals WHERE id = ? AND user_id = ?");
    $g->execute([$goalId, $userId]);
    $goal = $g->fetch();
    if (!$goal) fail('Goal not found.');

    $ref = genRef();

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE savings_goals SET saved = saved + ? WHERE id = ?")
            ->execute([$amount, $goalId]);

        $pdo->prepare("
            INSERT INTO transactions
              (user_id, ref, type, provider, amount, fee, net, note, status)
            VALUES (?, ?, 'save', 'finguard', ?, 0, ?, ?, 'success')
        ")->execute([$userId, $ref, $amount, $amount, 'Savings: ' . $goal['name']]);

        $pdo->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?")
            ->execute([$amount, $userId]);

        // Badge check
        $newSaved = (float)$goal['saved'] + $amount;
        if ($newSaved >= 100000) checkAndUnlockBadge($pdo, $userId, 'saver_100k');

        $pdo->commit();
    } catch (\Exception $e) {
        $pdo->rollBack();
        fail('Database error: ' . $e->getMessage(), 500);
    }

    $newBal = (float)$user['wallet_balance'] - $amount;
    ok(['ref' => $ref, 'goal_id' => $goalId, 'deposited' => $amount, 'wallet_balance' => $newBal]);
}

// ── EXPENSES ──────────────────────────────────────────────────
if ($action === 'expenses') {
    $stmt = $pdo->prepare("
        SELECT id, description, amount, category,
               DATE_FORMAT(created_at, '%d %b %Y, %h:%i %p') AS time
        FROM expenses WHERE user_id = ? ORDER BY created_at DESC LIMIT 100
    ");
    $stmt->execute([$userId]);
    ok(['expenses' => $stmt->fetchAll()]);
}

if ($action === 'add_expense' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b    = jsonBody();
    $desc = trim($b['description'] ?? '');
    $amt  = (float)($b['amount']  ?? 0);
    $cat  = trim($b['category']   ?? 'Other');

    if (!$desc || $amt <= 0) fail('Description and amount are required.');

    $pdo->prepare("INSERT INTO expenses (user_id, description, amount, category) VALUES (?,?,?,?)")
        ->execute([$userId, $desc, $amt, $cat]);

    awardPoints($pdo, $userId, 5);
    ok(['id' => (int)$pdo->lastInsertId(), 'message' => 'Expense recorded.']);
}

// ── SCAM REPORT ───────────────────────────────────────────────
if ($action === 'scam_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Increment scam counter + award points
    $pdo->prepare("UPDATE users SET scams_blocked = scams_blocked + 1 WHERE id = ?")
        ->execute([$userId]);
    awardPoints($pdo, $userId, 20);

    // Check badge
    $cnt = (int)$pdo->query("SELECT scams_blocked FROM users WHERE id = $userId")->fetchColumn();
    if ($cnt >= 3) checkAndUnlockBadge($pdo, $userId, 'scam_slayer');

    ok(['scams_blocked' => $cnt, 'message' => 'Scam reported successfully.']);
}

// ── BADGES ────────────────────────────────────────────────────
if ($action === 'badges') {
    $stmt = $pdo->prepare("SELECT badge_id FROM badges WHERE user_id = ?");
    $stmt->execute([$userId]);
    $badges = array_column($stmt->fetchAll(), 'badge_id');

    $lStmt = $pdo->prepare("SELECT lesson_index FROM lessons_read WHERE user_id = ?");
    $lStmt->execute([$userId]);
    $lessons = array_column($lStmt->fetchAll(), 'lesson_index');

    ok(['badges' => $badges, 'lessons_read' => $lessons]);
}

// ── COMPLETE LESSON ───────────────────────────────────────────
if ($action === 'complete_lesson' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b     = jsonBody();
    $index = (int)($b['lesson_index'] ?? -1);
    $pts   = (int)($b['points']       ?? 20);

    if ($index < 0) fail('Lesson index required.');

    $pdo->prepare("INSERT IGNORE INTO lessons_read (user_id, lesson_index) VALUES (?,?)")
        ->execute([$userId, $index]);

    // Only award if new
    if ($pdo->rowCount() > 0) {
        awardPoints($pdo, $userId, $pts);
    }

    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM lessons_read WHERE user_id = $userId")->fetchColumn();
    if ($cnt >= 3) checkAndUnlockBadge($pdo, $userId, 'scholar');

    // Check legend
    $newPts = (int)$pdo->query("SELECT points FROM users WHERE id = $userId")->fetchColumn();
    if ($newPts >= 500) checkAndUnlockBadge($pdo, $userId, 'legend');

    ok(['points' => $newPts, 'lessons_completed' => $cnt]);
}

fail("Unknown action '$action'.");
