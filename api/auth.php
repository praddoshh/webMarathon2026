<?php
/**
 * ApexTrade Pro - Authentication & Trader Session API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$pdo = getDB();
$action = $_GET['action'] ?? '';

function fetchUserProfile(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, username, display_name, email, avatar_color, cash_balance, starting_cash, realized_pnl, created_at
         FROM users WHERE id = :id LIMIT 1"
    );
    $stmt->execute([':id' => $userId]);
    $u = $stmt->fetch();
    if (!$u) {
        return null;
    }
    $u['id'] = (int)$u['id'];
    $u['cash_balance'] = (float)$u['cash_balance'];
    $u['starting_cash'] = (float)$u['starting_cash'];
    $u['realized_pnl'] = (float)$u['realized_pnl'];
    return $u;
}

switch ($action) {
    case 'me':
        $uid = getCurrentUserId();
        // Auto-attach Demo Trader on very first visit unless user explicitly signed out
        if ($uid === null && empty($_SESSION['logged_out'])) {
            $demo = $pdo->query("SELECT id FROM users WHERE username = 'alex_trader' LIMIT 1")->fetch();
            if ($demo) {
                $uid = (int)$demo['id'];
                $_SESSION['user_id'] = $uid;
            }
        }
        $user = $uid ? fetchUserProfile($pdo, $uid) : null;
        jsonSuccess(['user' => $user]);

    case 'demo_login':
        $demo = $pdo->query("SELECT id FROM users WHERE username = 'alex_trader' LIMIT 1")->fetch();
        if (!$demo) {
            jsonError('Demo account not found.', 404);
        }
        unset($_SESSION['logged_out']);
        $_SESSION['user_id'] = (int)$demo['id'];
        jsonSuccess(['user' => fetchUserProfile($pdo, (int)$demo['id'])]);

    case 'login':
        $input = readJsonInput();
        $identity = trim((string)($input['identity'] ?? ''));
        $password = (string)($input['password'] ?? '');

        if ($identity === '' || $password === '') {
            jsonError('Username/email and password are required.');
        }

        $stmt = $pdo->prepare(
            "SELECT id, password_hash FROM users WHERE username = :u OR email = :e LIMIT 1"
        );
        $stmt->execute([':u' => $identity, ':e' => $identity]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, $row['password_hash'])) {
            jsonError('Invalid credentials. Tip: Demo password is "demo1234".', 401);
        }

        unset($_SESSION['logged_out']);
        $_SESSION['user_id'] = (int)$row['id'];
        jsonSuccess(['user' => fetchUserProfile($pdo, (int)$row['id'])]);

    case 'register':
        $input = readJsonInput();
        $username = preg_replace('/[^a-zA-Z0-9_]/', '', trim((string)($input['username'] ?? '')));
        $displayName = trim((string)($input['display_name'] ?? ''));
        $email = trim((string)($input['email'] ?? ''));
        $password = (string)($input['password'] ?? '');

        if (strlen($username) < 3 || strlen($username) > 30) {
            jsonError('Username must be 3-30 alphanumeric/underscore characters.');
        }
        if ($displayName === '') {
            $displayName = $username;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonError('Please provide a valid email address.');
        }
        if (strlen($password) < 4) {
            jsonError('Password must be at least 4 characters.');
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE username = :u OR email = :e LIMIT 1");
        $check->execute([':u' => $username, ':e' => $email]);
        if ($check->fetch()) {
            jsonError('Username or email is already registered.', 409);
        }

        $colors = ['#2563eb', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ef4444'];
        $color = $colors[array_rand($colors)];
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $ins = $pdo->prepare(
            "INSERT INTO users (username, display_name, email, password_hash, avatar_color, cash_balance, starting_cash)
             VALUES (:u, :dn, :em, :ph, :ac, 100000.00, 100000.00)"
        );
        $ins->execute([
            ':u'  => $username,
            ':dn' => $displayName,
            ':em' => $email,
            ':ph' => $hash,
            ':ac' => $color,
        ]);

        $newId = (int)$pdo->lastInsertId();
        // Default starter watchlist
        $pdo->prepare("INSERT IGNORE INTO watchlist (user_id, stock_id) SELECT :uid, id FROM stocks LIMIT 4")
            ->execute([':uid' => $newId]);

        unset($_SESSION['logged_out']);
        $_SESSION['user_id'] = $newId;
        jsonSuccess(['user' => fetchUserProfile($pdo, $newId)], 201);

    case 'logout':
        unset($_SESSION['user_id']);
        $_SESSION['logged_out'] = true;
        jsonSuccess(['message' => 'Signed out.']);

    case 'reset_account':
        $uid = requireAuth();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM holdings WHERE user_id = :uid")->execute([':uid' => $uid]);
            $pdo->prepare("DELETE FROM orders WHERE user_id = :uid")->execute([':uid' => $uid]);
            $pdo->prepare("DELETE FROM transactions WHERE user_id = :uid")->execute([':uid' => $uid]);
            $pdo->prepare(
                "UPDATE users SET cash_balance = 100000.00, starting_cash = 100000.00, realized_pnl = 0.00 WHERE id = :uid"
            )->execute([':uid' => $uid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError('Failed to reset account: ' . $e->getMessage(), 500);
        }
        jsonSuccess(['user' => fetchUserProfile($pdo, $uid), 'message' => 'Paper account reset to $100,000.00']);

    default:
        jsonError('Unknown auth action.', 404);
}
