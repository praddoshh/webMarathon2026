<?php
/**
 * ApexTrade Pro - Trader Wallet API (Deposits & Withdrawals)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$pdo = getDB();
$action = $_GET['action'] ?? 'list';
$uid = requireAuth();

switch ($action) {
    case 'list':
        $stmt = $pdo->prepare(
            "SELECT id, type, method, amount, balance_after, status, note, created_at, processed_at
             FROM wallet_transactions
             WHERE user_id = :uid
             ORDER BY created_at DESC, id DESC
             LIMIT 50"
        );
        $stmt->execute([':uid' => $uid]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['amount'] = (float)$r['amount'];
            $r['balance_after'] = $r['balance_after'] !== null ? (float)$r['balance_after'] : null;
        }
        unset($r);
        jsonSuccess(['wallet_transactions' => $rows]);

    case 'submit':
        $input = readJsonInput();
        $type = strtoupper(trim((string)($input['type'] ?? 'DEPOSIT')));
        $method = trim((string)($input['method'] ?? 'Virtual Wire'));
        $amount = round((float)($input['amount'] ?? 0), 2);
        $note = trim((string)($input['note'] ?? ''));
        $mode = strtoupper(trim((string)($input['mode'] ?? 'INSTANT'))); // INSTANT or APPROVAL

        if (!in_array($type, ['DEPOSIT', 'WITHDRAWAL'], true)) {
            jsonError('Invalid wallet transaction type.');
        }
        if ($amount <= 0 || $amount > 1000000) {
            jsonError('Amount must be between $0.01 and $1,000,000.00.');
        }
        if ($method === '') {
            $method = 'Virtual Wire';
        }

        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare("SELECT cash_balance FROM users WHERE id = :uid FOR UPDATE");
            $uStmt->execute([':uid' => $uid]);
            $cash = (float)$uStmt->fetchColumn();

            if ($type === 'WITHDRAWAL' && $amount > $cash + 0.001) {
                throw new RuntimeException(sprintf(
                    'Insufficient cash balance for withdrawal. Available: $%s.',
                    number_format($cash, 2)
                ));
            }

            if ($mode === 'APPROVAL') {
                // Pending admin approval (reserve withdrawal funds or record pending deposit)
                $ins = $pdo->prepare(
                    "INSERT INTO wallet_transactions (user_id, type, method, amount, balance_after, status, note)
                     VALUES (:uid, :type, :method, :amt, NULL, 'PENDING', :note)"
                );
                $ins->execute([
                    ':uid'    => $uid,
                    ':type'   => $type,
                    ':method' => $method,
                    ':amt'    => $amount,
                    ':note'   => $note ?: ($type === 'DEPOSIT' ? 'Deposit request' : 'Withdrawal request'),
                ]);
                $pdo->commit();
                jsonSuccess([
                    'status'       => 'PENDING',
                    'cash_balance' => $cash,
                    'message'      => sprintf('%s of $%s submitted for Admin approval.', $type, number_format($amount, 2)),
                ]);
            }

            // Instant paper deposit / withdrawal
            $newCash = $type === 'DEPOSIT'
                ? round($cash + $amount, 2)
                : round($cash - $amount, 2);

            $pdo->prepare("UPDATE users SET cash_balance = :cash WHERE id = :uid")
                ->execute([':cash' => $newCash, ':uid' => $uid]);

            if ($type === 'DEPOSIT') {
                $pdo->prepare("UPDATE users SET starting_cash = starting_cash + :amt WHERE id = :uid")
                    ->execute([':amt' => $amount, ':uid' => $uid]);
            } else {
                $pdo->prepare("UPDATE users SET starting_cash = GREATEST(0, starting_cash - :amt) WHERE id = :uid")
                    ->execute([':amt' => $amount, ':uid' => $uid]);
            }

            $ins = $pdo->prepare(
                "INSERT INTO wallet_transactions (user_id, type, method, amount, balance_after, status, note, processed_at)
                 VALUES (:uid, :type, :method, :amt, :bal, 'COMPLETED', :note, NOW())"
            );
            $ins->execute([
                ':uid'    => $uid,
                ':type'   => $type,
                ':method' => $method,
                ':amt'    => $amount,
                ':bal'    => $newCash,
                ':note'   => $note ?: ($type === 'DEPOSIT' ? 'Instant paper deposit' : 'Instant paper withdrawal'),
            ]);

            $pdo->commit();
            jsonSuccess([
                'status'       => 'COMPLETED',
                'cash_balance' => $newCash,
                'message'      => sprintf('%s of $%s completed!', ucfirst(strtolower($type)), number_format($amount, 2)),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    default:
        jsonError('Unknown wallet action.', 404);
}
