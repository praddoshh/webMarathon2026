<?php
/**
 * ApexTrade Pro - Order Execution (Market, Limit, Stop) & Order Management API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/trading_engine.php';

$pdo = getDB();
$action = $_GET['action'] ?? 'execute';

switch ($action) {
    case 'execute':
        $uid = requireAuth();
        $input = readJsonInput();

        $symbol = strtoupper(trim((string)($input['symbol'] ?? '')));
        $side = strtoupper(trim((string)($input['side'] ?? '')));
        $orderType = strtoupper(trim((string)($input['order_type'] ?? 'MARKET')));
        $quantity = (int)($input['quantity'] ?? 0);
        $targetPrice = isset($input['target_price']) && $input['target_price'] !== ''
            ? round((float)$input['target_price'], 2)
            : null;

        if ($symbol === '' || !in_array($side, ['BUY', 'SELL'], true)) {
            jsonError('Invalid symbol or order side.');
        }
        if (!in_array($orderType, ['MARKET', 'LIMIT', 'STOP'], true)) {
            jsonError('Order type must be MARKET, LIMIT, or STOP.');
        }
        if ($quantity <= 0 || $quantity > 100000) {
            jsonError('Quantity must be between 1 and 100,000 shares.');
        }
        if ($orderType !== 'MARKET' && ($targetPrice === null || $targetPrice <= 0)) {
            jsonError('Please enter a valid target price for Limit/Stop orders.');
        }

        $pdo->beginTransaction();
        try {
            $sStmt = $pdo->prepare("SELECT id, symbol, current_price FROM stocks WHERE symbol = :sym LIMIT 1 FOR UPDATE");
            $sStmt->execute([':sym' => $symbol]);
            $stock = $sStmt->fetch();
            if (!$stock) {
                throw new RuntimeException('Stock symbol not found.');
            }

            $livePrice = (float)$stock['current_price'];
            $stockId = (int)$stock['id'];

            // Check if a LIMIT or STOP order is immediately marketable at the current live tick
            $instantFill = ($orderType === 'MARKET');
            if ($orderType === 'LIMIT' && $side === 'BUY' && $livePrice <= $targetPrice) {
                $instantFill = true;
            } elseif ($orderType === 'LIMIT' && $side === 'SELL' && $livePrice >= $targetPrice) {
                $instantFill = true;
            } elseif ($orderType === 'STOP' && $side === 'BUY' && $livePrice >= $targetPrice) {
                $instantFill = true;
            } elseif ($orderType === 'STOP' && $side === 'SELL' && $livePrice <= $targetPrice) {
                $instantFill = true;
            }

            if ($instantFill) {
                $result = executeOrderFill($pdo, $uid, $stockId, $side, $orderType, $quantity, $livePrice);
                $pdo->commit();
                jsonSuccess([
                    'status' => 'FILLED',
                    'symbol' => $stock['symbol'],
                    'order'  => $result,
                    'message' => sprintf(
                        '%s %d %s filled @ $%s',
                        $side,
                        $quantity,
                        $stock['symbol'],
                        number_format($livePrice, 2)
                    ),
                ]);
            }

            // Place resting PENDING Limit / Stop order with proper cash or share reservation
            if ($side === 'BUY') {
                $escrow = round($targetPrice * $quantity, 2);
                $uStmt = $pdo->prepare("SELECT cash_balance FROM users WHERE id = :uid FOR UPDATE");
                $uStmt->execute([':uid' => $uid]);
                $cash = (float)$uStmt->fetchColumn();
                if ($cash + 0.001 < $escrow) {
                    throw new RuntimeException(sprintf(
                        'Insufficient buying power to reserve $%s for pending order (available: $%s).',
                        number_format($escrow, 2),
                        number_format($cash, 2)
                    ));
                }
                $pdo->prepare("UPDATE users SET cash_balance = cash_balance - :esc WHERE id = :uid")
                    ->execute([':esc' => $escrow, ':uid' => $uid]);
            } else {
                $hStmt = $pdo->prepare("SELECT quantity FROM holdings WHERE user_id = :uid AND stock_id = :sid FOR UPDATE");
                $hStmt->execute([':uid' => $uid, ':sid' => $stockId]);
                $owned = (int)($hStmt->fetchColumn() ?: 0);

                $rStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(quantity), 0) FROM orders
                     WHERE user_id = :uid AND stock_id = :sid AND side = 'SELL' AND status = 'PENDING'"
                );
                $rStmt->execute([':uid' => $uid, ':sid' => $stockId]);
                $reserved = (int)$rStmt->fetchColumn();

                if (($owned - $reserved) < $quantity) {
                    throw new RuntimeException(sprintf(
                        'Insufficient available shares for pending sell order (available: %d).',
                        max(0, $owned - $reserved)
                    ));
                }
            }

            $ins = $pdo->prepare(
                "INSERT INTO orders (user_id, stock_id, side, order_type, quantity, target_price, status)
                 VALUES (:uid, :sid, :side, :otype, :qty, :tp, 'PENDING')"
            );
            $ins->execute([
                ':uid'   => $uid,
                ':sid'   => $stockId,
                ':side'  => $side,
                ':otype' => $orderType,
                ':qty'   => $quantity,
                ':tp'    => $targetPrice,
            ]);

            $pdo->commit();
            jsonSuccess([
                'status'   => 'PENDING',
                'order_id' => (int)$pdo->lastInsertId(),
                'symbol'   => $stock['symbol'],
                'message'  => sprintf(
                    '%s %s order placed: %d %s @ $%s',
                    $orderType,
                    $side,
                    $quantity,
                    $stock['symbol'],
                    number_format($targetPrice, 2)
                ),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    case 'cancel':
        $uid = requireAuth();
        $input = readJsonInput();
        $orderId = (int)($input['order_id'] ?? 0);
        if ($orderId <= 0) {
            jsonError('Invalid order ID.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT id, side, quantity, target_price, status FROM orders
                 WHERE id = :oid AND user_id = :uid FOR UPDATE"
            );
            $stmt->execute([':oid' => $orderId, ':uid' => $uid]);
            $ord = $stmt->fetch();

            if (!$ord || $ord['status'] !== 'PENDING') {
                throw new RuntimeException('Pending order not found.');
            }

            $pdo->prepare("UPDATE orders SET status = 'CANCELLED' WHERE id = :oid")
                ->execute([':oid' => $orderId]);

            if ($ord['side'] === 'BUY') {
                $refund = round((float)$ord['target_price'] * (int)$ord['quantity'], 2);
                $pdo->prepare("UPDATE users SET cash_balance = cash_balance + :ref WHERE id = :uid")
                    ->execute([':ref' => $refund, ':uid' => $uid]);
            }

            $pdo->commit();
            jsonSuccess(['message' => 'Pending order cancelled.']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonError($e->getMessage(), 400);
        }

    case 'orders':
        $uid = requireAuth();
        $stmt = $pdo->prepare(
            "SELECT o.id, s.symbol, s.company_name, s.current_price, o.side, o.order_type,
                    o.quantity, o.target_price, o.executed_price, o.status, o.created_at, o.filled_at
             FROM orders o
             JOIN stocks s ON s.id = o.stock_id
             WHERE o.user_id = :uid
             ORDER BY (o.status = 'PENDING') DESC, o.created_at DESC
             LIMIT 40"
        );
        $stmt->execute([':uid' => $uid]);
        $orders = $stmt->fetchAll();
        foreach ($orders as &$o) {
            $o['id'] = (int)$o['id'];
            $o['quantity'] = (int)$o['quantity'];
            $o['current_price'] = (float)$o['current_price'];
            $o['target_price'] = $o['target_price'] !== null ? (float)$o['target_price'] : null;
            $o['executed_price'] = $o['executed_price'] !== null ? (float)$o['executed_price'] : null;
        }
        unset($o);
        jsonSuccess(['orders' => $orders]);

    default:
        jsonError('Unknown trade action.', 404);
}
