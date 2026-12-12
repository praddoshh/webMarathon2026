<?php
/**
 * ApexTrade Pro - Admin & Database Operations Console API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/trading_engine.php';

$pdo = getDB();
$action = $_GET['action'] ?? 'dashboard';

switch ($action) {
    case 'dashboard':
        // Aggregate KPI metrics
        $usersRows = $pdo->query(
            "SELECT u.id, u.username, u.display_name, u.email, u.avatar_color,
                    u.cash_balance, u.starting_cash, u.realized_pnl, u.is_bot, u.created_at,
                    COALESCE(h_agg.holdings_value, 0) AS holdings_value,
                    COALESCE(h_agg.positions_count, 0) AS positions_count,
                    COALESCE(t_agg.trade_count, 0) AS trade_count
             FROM users u
             LEFT JOIN (
                 SELECT h.user_id, SUM(h.quantity * s.current_price) AS holdings_value, COUNT(*) AS positions_count
                 FROM holdings h JOIN stocks s ON s.id = h.stock_id
                 WHERE h.quantity > 0 GROUP BY h.user_id
             ) h_agg ON h_agg.user_id = u.id
             LEFT JOIN (
                 SELECT user_id, COUNT(*) AS trade_count FROM transactions GROUP BY user_id
             ) t_agg ON t_agg.user_id = u.id
             ORDER BY (u.cash_balance + COALESCE(h_agg.holdings_value, 0)) DESC"
        )->fetchAll();

        $totalCash = 0.0;
        $totalEquity = 0.0;
        foreach ($usersRows as &$u) {
            $u['id'] = (int)$u['id'];
            $u['cash_balance'] = (float)$u['cash_balance'];
            $u['starting_cash'] = (float)$u['starting_cash'];
            $u['realized_pnl'] = (float)$u['realized_pnl'];
            $u['holdings_value'] = (float)$u['holdings_value'];
            $u['net_worth'] = round($u['cash_balance'] + $u['holdings_value'], 2);
            $u['positions_count'] = (int)$u['positions_count'];
            $u['trade_count'] = (int)$u['trade_count'];
            $u['is_bot'] = (int)$u['is_bot'];
            $totalCash += $u['cash_balance'];
            $totalEquity += $u['net_worth'];
        }
        unset($u);

        // Executed transactions across ALL users
        $txRows = $pdo->query(
            "SELECT t.id, u.username, u.display_name, s.symbol, t.side, t.order_type,
                    t.quantity, t.price, t.total_amount, t.realized_pnl, t.executed_at
             FROM transactions t
             JOIN users u ON u.id = t.user_id
             JOIN stocks s ON s.id = t.stock_id
             ORDER BY t.executed_at DESC, t.id DESC
             LIMIT 150"
        )->fetchAll();

        $totalTradeVolume = 0.0;
        foreach ($txRows as &$tx) {
            $tx['id'] = (int)$tx['id'];
            $tx['quantity'] = (int)$tx['quantity'];
            $tx['price'] = (float)$tx['price'];
            $tx['total_amount'] = (float)$tx['total_amount'];
            $tx['realized_pnl'] = $tx['realized_pnl'] !== null ? (float)$tx['realized_pnl'] : null;
            $totalTradeVolume += $tx['total_amount'];
        }
        unset($tx);

        // All orders (Pending, Filled, Cancelled) across ALL users
        $orderRows = $pdo->query(
            "SELECT o.id, u.username, u.display_name, s.symbol, s.current_price,
                    o.side, o.order_type, o.quantity, o.target_price, o.executed_price,
                    o.status, o.created_at, o.filled_at
             FROM orders o
             JOIN users u ON u.id = o.user_id
             JOIN stocks s ON s.id = o.stock_id
             ORDER BY (o.status = 'PENDING') DESC, o.created_at DESC, o.id DESC
             LIMIT 150"
        )->fetchAll();
        foreach ($orderRows as &$o) {
            $o['id'] = (int)$o['id'];
            $o['quantity'] = (int)$o['quantity'];
            $o['current_price'] = (float)$o['current_price'];
            $o['target_price'] = $o['target_price'] !== null ? (float)$o['target_price'] : null;
            $o['executed_price'] = $o['executed_price'] !== null ? (float)$o['executed_price'] : null;
        }
        unset($o);

        // All wallet deposits & withdrawals across ALL users
        $walletRows = $pdo->query(
            "SELECT w.id, w.user_id, u.username, u.display_name, w.type, w.method,
                    w.amount, w.balance_after, w.status, w.note, w.created_at, w.processed_at
             FROM wallet_transactions w
             JOIN users u ON u.id = w.user_id
             ORDER BY (w.status = 'PENDING') DESC, w.created_at DESC, w.id DESC
             LIMIT 150"
        )->fetchAll();

        $totalDeposits = 0.0;
        $totalWithdrawals = 0.0;
        $pendingWalletCount = 0;
        foreach ($walletRows as &$w) {
            $w['id'] = (int)$w['id'];
            $w['user_id'] = (int)$w['user_id'];
            $w['amount'] = (float)$w['amount'];
            $w['balance_after'] = $w['balance_after'] !== null ? (float)$w['balance_after'] : null;
            if ($w['status'] === 'COMPLETED') {
                if ($w['type'] === 'DEPOSIT') $totalDeposits += $w['amount'];
                if ($w['type'] === 'WITHDRAWAL') $totalWithdrawals += $w['amount'];
            } elseif ($w['status'] === 'PENDING') {
                $pendingWalletCount++;
            }
        }
        unset($w);

        // Holdings across ALL users (DB inspector)
        $holdingRows = $pdo->query(
            "SELECT h.id, u.username, u.display_name, s.symbol, h.quantity,
                    h.avg_buy_price, s.current_price,
                    ROUND(h.quantity * s.current_price, 2) AS market_value,
                    ROUND((s.current_price - h.avg_buy_price) * h.quantity, 2) AS unrealized_pnl
             FROM holdings h
             JOIN users u ON u.id = h.user_id
             JOIN stocks s ON s.id = h.stock_id
             WHERE h.quantity > 0
             ORDER BY market_value DESC"
        )->fetchAll();

        // Stocks list for market control
        $stocks = $pdo->query(
            "SELECT id, symbol, company_name, sector, current_price, prev_close, volume
             FROM stocks ORDER BY symbol ASC"
        )->fetchAll();

        jsonSuccess([
            'kpis' => [
                'total_users'           => count($usersRows),
                'total_aum'             => round($totalEquity, 2),
                'total_cash'            => round($totalCash, 2),
                'executed_trades_count' => count($txRows),
                'trade_volume'          => round($totalTradeVolume, 2),
                'total_deposits'        => round($totalDeposits, 2),
                'total_withdrawals'     => round($totalWithdrawals, 2),
                'pending_wallet_count'  => $pendingWalletCount,
                'pending_orders_count'  => count(array_filter($orderRows, fn($x) => $x['status'] === 'PENDING')),
            ],
            'users'               => $usersRows,
            'transactions'        => $txRows,
            'orders'              => $orderRows,
            'wallet_transactions' => $walletRows,
            'holdings'            => $holdingRows,
            'stocks'              => $stocks,
        ]);

    case 'process_wallet':
        $input = readJsonInput();
        $id = (int)($input['id'] ?? 0);
        $decision = strtoupper(trim((string)($input['decision'] ?? ''))); // APPROVE | REJECT

        if ($id <= 0 || !in_array($decision, ['APPROVE', 'REJECT'], true)) {
            jsonError('Invalid wallet request ID or decision.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM wallet_transactions WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $wt = $stmt->fetch();
            if (!$wt || $wt['status'] !== 'PENDING') {
                throw new RuntimeException('Pending wallet transaction not found.');
            }

            if ($decision === 'REJECT') {
                $pdo->prepare("UPDATE wallet_transactions SET status = 'REJECTED', processed_at = NOW() WHERE id = :id")
                    ->execute([':id' => $id]);
                $pdo->commit();
                jsonSuccess(['message' => "Wallet request #$id rejected."]);
            }

            $uStmt = $pdo->prepare("SELECT cash_balance FROM users WHERE id = :uid FOR UPDATE");
            $uStmt->execute([':uid' => $wt['user_id']]);
            $cash = (float)$uStmt->fetchColumn();
            $amt = (float)$wt['amount'];

            if ($wt['type'] === 'WITHDRAWAL' && $amt > $cash + 0.001) {
                throw new RuntimeException('User has insufficient cash balance to approve withdrawal.');
            }

            $newCash = $wt['type'] === 'DEPOSIT' ? round($cash + $amt, 2) : round($cash - $amt, 2);
            $pdo->prepare("UPDATE users SET cash_balance = :c WHERE id = :uid")
                ->execute([':c' => $newCash, ':uid' => $wt['user_id']]);

            if ($wt['type'] === 'DEPOSIT') {
                $pdo->prepare("UPDATE users SET starting_cash = starting_cash + :a WHERE id = :uid")
                    ->execute([':a' => $amt, ':uid' => $wt['user_id']]);
            } else {
                $pdo->prepare("UPDATE users SET starting_cash = GREATEST(0, starting_cash - :a) WHERE id = :uid")
                    ->execute([':a' => $amt, ':uid' => $wt['user_id']]);
            }

            $pdo->prepare(
                "UPDATE wallet_transactions SET status = 'COMPLETED', balance_after = :bal, processed_at = NOW() WHERE id = :id"
            )->execute([':bal' => $newCash, ':id' => $id]);

            $pdo->commit();
            jsonSuccess(['message' => "Wallet request #$id approved ($" . number_format($amt, 2) . ")."]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    case 'admin_wallet_adjust':
        $input = readJsonInput();
        $userId = (int)($input['user_id'] ?? 0);
        $type = strtoupper(trim((string)($input['type'] ?? 'DEPOSIT')));
        $amount = round((float)($input['amount'] ?? 0), 2);
        $method = trim((string)($input['method'] ?? 'Admin Console'));
        $note = trim((string)($input['note'] ?? 'Admin balance operation'));

        if ($userId <= 0 || !in_array($type, ['DEPOSIT', 'WITHDRAWAL'], true) || $amount <= 0) {
            jsonError('Valid trader, operation type, and positive amount are required.');
        }

        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare("SELECT cash_balance, username FROM users WHERE id = :uid FOR UPDATE");
            $uStmt->execute([':uid' => $userId]);
            $u = $uStmt->fetch();
            if (!$u) {
                throw new RuntimeException('Trader not found.');
            }
            $cash = (float)$u['cash_balance'];
            if ($type === 'WITHDRAWAL' && $amount > $cash + 0.001) {
                throw new RuntimeException('Withdrawal exceeds trader cash balance.');
            }

            $newCash = $type === 'DEPOSIT' ? round($cash + $amount, 2) : round($cash - $amount, 2);
            $pdo->prepare("UPDATE users SET cash_balance = :c WHERE id = :uid")
                ->execute([':c' => $newCash, ':uid' => $userId]);

            $pdo->prepare(
                "INSERT INTO wallet_transactions (user_id, type, method, amount, balance_after, status, note, processed_at)
                 VALUES (:uid, :type, :method, :amt, :bal, 'COMPLETED', :note, NOW())"
            )->execute([
                ':uid'    => $userId,
                ':type'   => $type,
                ':method' => $method ?: 'Admin Console',
                ':amt'    => $amount,
                ':bal'    => $newCash,
                ':note'   => $note ?: 'Admin console operation',
            ]);

            $pdo->commit();
            jsonSuccess(['message' => sprintf('%s $%s for @%s completed.', $type, number_format($amount, 2), $u['username'])]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    case 'admin_order_action':
        $input = readJsonInput();
        $orderId = (int)($input['order_id'] ?? 0);
        $op = strtoupper(trim((string)($input['op'] ?? ''))); // FORCE_FILL | CANCEL

        if ($orderId <= 0 || !in_array($op, ['FORCE_FILL', 'CANCEL'], true)) {
            jsonError('Invalid order ID or operation.');
        }

        $pdo->beginTransaction();
        try {
            $oStmt = $pdo->prepare(
                "SELECT o.*, s.current_price, s.symbol FROM orders o
                 JOIN stocks s ON s.id = o.stock_id
                 WHERE o.id = :oid FOR UPDATE"
            );
            $oStmt->execute([':oid' => $orderId]);
            $ord = $oStmt->fetch();
            if (!$ord || $ord['status'] !== 'PENDING') {
                throw new RuntimeException('Pending order not found.');
            }

            $escrow = ($ord['side'] === 'BUY') ? round((float)$ord['target_price'] * (int)$ord['quantity'], 2) : 0.0;

            if ($op === 'CANCEL') {
                $pdo->prepare("UPDATE orders SET status = 'CANCELLED' WHERE id = :oid")
                    ->execute([':oid' => $orderId]);
                if ($escrow > 0) {
                    $pdo->prepare("UPDATE users SET cash_balance = cash_balance + :esc WHERE id = :uid")
                        ->execute([':esc' => $escrow, ':uid' => $ord['user_id']]);
                }
                $pdo->commit();
                jsonSuccess(['message' => "Pending order #$orderId cancelled."]);
            }

            executeOrderFill(
                $pdo,
                (int)$ord['user_id'],
                (int)$ord['stock_id'],
                $ord['side'],
                $ord['order_type'],
                (int)$ord['quantity'],
                (float)$ord['current_price'],
                (int)$ord['id'],
                $escrow
            );
            $pdo->commit();
            jsonSuccess(['message' => "Order #$orderId force-filled at $" . number_format((float)$ord['current_price'], 2)]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    case 'adjust_stock':
        $input = readJsonInput();
        $symbol = strtoupper(trim((string)($input['symbol'] ?? '')));
        $newPrice = round((float)($input['price'] ?? 0), 2);
        $headline = trim((string)($input['headline'] ?? ''));
        $sentiment = strtoupper(trim((string)($input['sentiment'] ?? 'NEUTRAL')));

        if ($symbol === '' || $newPrice <= 0) {
            jsonError('Valid symbol and price are required.');
        }

        $pdo->beginTransaction();
        try {
            $sStmt = $pdo->prepare("SELECT id, day_high, day_low FROM stocks WHERE symbol = :sym FOR UPDATE");
            $sStmt->execute([':sym' => $symbol]);
            $stock = $sStmt->fetch();
            if (!$stock) {
                throw new RuntimeException('Stock not found.');
            }

            $pdo->prepare(
                "UPDATE stocks SET current_price = :p, day_high = GREATEST(day_high, :p2), day_low = LEAST(day_low, :p3) WHERE id = :id"
            )->execute([':p' => $newPrice, ':p2' => $newPrice, ':p3' => $newPrice, ':id' => $stock['id']]);

            if ($headline !== '') {
                if (!in_array($sentiment, ['BULLISH', 'BEARISH', 'NEUTRAL'], true)) {
                    $sentiment = 'NEUTRAL';
                }
                $pdo->prepare("INSERT INTO market_news (symbol, headline, sentiment) VALUES (:sym, :hl, :sent)")
                    ->execute([':sym' => $symbol, ':hl' => $headline, ':sent' => $sentiment]);
            }

            $pdo->commit();
            jsonSuccess(['message' => "$symbol updated to $" . number_format($newPrice, 2)]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    default:
        jsonError('Unknown admin action.', 404);
}
