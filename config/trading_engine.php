<?php
/**
 * ApexTrade Pro - Core Market Simulation & Atomic Order Execution Engine
 */

declare(strict_types=1);

/**
 * Executes a filled BUY or SELL order atomically inside an active PDO transaction.
 * Updates user cash_balance, realized_pnl, holdings (weighted avg cost), orders, and transactions.
 */
function executeOrderFill(
    PDO $pdo,
    int $userId,
    int $stockId,
    string $side,
    string $orderType,
    int $quantity,
    float $fillPrice,
    ?int $existingOrderId = null,
    float $escrowedCash = 0.0
): array {
    $side = strtoupper($side);
    $orderType = strtoupper($orderType);
    $fillPrice = round($fillPrice, 2);
    $totalAmount = round($fillPrice * $quantity, 2);

    // Lock user row
    $uStmt = $pdo->prepare("SELECT id, cash_balance, realized_pnl FROM users WHERE id = :id FOR UPDATE");
    $uStmt->execute([':id' => $userId]);
    $user = $uStmt->fetch();
    if (!$user) {
        throw new RuntimeException('Trader account not found.');
    }

    $cashBalance = (float)$user['cash_balance'] + $escrowedCash;
    $realizedPnl = null;

    // Lock holding row if present
    $hStmt = $pdo->prepare("SELECT id, quantity, avg_buy_price FROM holdings WHERE user_id = :uid AND stock_id = :sid FOR UPDATE");
    $hStmt->execute([':uid' => $userId, ':sid' => $stockId]);
    $holding = $hStmt->fetch();

    if ($side === 'BUY') {
        if ($cashBalance + 0.001 < $totalAmount) {
            throw new RuntimeException(sprintf(
                'Insufficient buying power. Need $%s, available $%s.',
                number_format($totalAmount, 2),
                number_format($cashBalance, 2)
            ));
        }

        $newCash = round($cashBalance - $totalAmount, 2);
        $pdo->prepare("UPDATE users SET cash_balance = :cash WHERE id = :id")
            ->execute([':cash' => $newCash, ':id' => $userId]);

        if ($holding) {
            $oldQty = (int)$holding['quantity'];
            $oldAvg = (float)$holding['avg_buy_price'];
            $newQty = $oldQty + $quantity;
            $newAvg = round((($oldQty * $oldAvg) + $totalAmount) / $newQty, 4);

            $pdo->prepare("UPDATE holdings SET quantity = :qty, avg_buy_price = :avg WHERE id = :id")
                ->execute([':qty' => $newQty, ':avg' => $newAvg, ':id' => $holding['id']]);
        } else {
            $pdo->prepare(
                "INSERT INTO holdings (user_id, stock_id, quantity, avg_buy_price) VALUES (:uid, :sid, :qty, :avg)"
            )->execute([
                ':uid' => $userId,
                ':sid' => $stockId,
                ':qty' => $quantity,
                ':avg' => $fillPrice,
            ]);
        }
    } elseif ($side === 'SELL') {
        $ownedQty = $holding ? (int)$holding['quantity'] : 0;

        // Check shares reserved by other PENDING sell orders
        $resStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(quantity), 0) FROM orders
             WHERE user_id = :uid AND stock_id = :sid AND side = 'SELL' AND status = 'PENDING'"
            . ($existingOrderId ? " AND id != :oid" : "")
        );
        $params = [':uid' => $userId, ':sid' => $stockId];
        if ($existingOrderId) {
            $params[':oid'] = $existingOrderId;
        }
        $resStmt->execute($params);
        $reservedQty = (int)$resStmt->fetchColumn();

        $availableShares = $ownedQty - $reservedQty;
        if ($availableShares < $quantity) {
            throw new RuntimeException(sprintf(
                'Insufficient shares to sell. Available: %d, Requested: %d.',
                max(0, $availableShares),
                $quantity
            ));
        }

        $avgBuy = (float)$holding['avg_buy_price'];
        $realizedPnl = round(($fillPrice - $avgBuy) * $quantity, 2);
        $newCash = round($cashBalance + $totalAmount, 2);

        $pdo->prepare("UPDATE users SET cash_balance = :cash, realized_pnl = realized_pnl + :rpnl WHERE id = :id")
            ->execute([':cash' => $newCash, ':rpnl' => $realizedPnl, ':id' => $userId]);

        $remainingQty = $ownedQty - $quantity;
        if ($remainingQty <= 0) {
            $pdo->prepare("DELETE FROM holdings WHERE id = :id")->execute([':id' => $holding['id']]);
        } else {
            $pdo->prepare("UPDATE holdings SET quantity = :qty WHERE id = :id")
                ->execute([':qty' => $remainingQty, ':id' => $holding['id']]);
        }
    } else {
        throw new RuntimeException('Invalid order side.');
    }

    // Create or update order record
    if ($existingOrderId !== null) {
        $pdo->prepare(
            "UPDATE orders SET status = 'FILLED', executed_price = :ep, filled_at = NOW() WHERE id = :oid"
        )->execute([':ep' => $fillPrice, ':oid' => $existingOrderId]);
        $orderId = $existingOrderId;
    } else {
        $oStmt = $pdo->prepare(
            "INSERT INTO orders (user_id, stock_id, side, order_type, quantity, target_price, executed_price, status, filled_at)
             VALUES (:uid, :sid, :side, :otype, :qty, :tp, :ep, 'FILLED', NOW())"
        );
        $oStmt->execute([
            ':uid'   => $userId,
            ':sid'   => $stockId,
            ':side'  => $side,
            ':otype' => $orderType,
            ':qty'   => $quantity,
            ':tp'    => $fillPrice,
            ':ep'    => $fillPrice,
        ]);
        $orderId = (int)$pdo->lastInsertId();
    }

    // Record immutable transaction ledger entry
    $txStmt = $pdo->prepare(
        "INSERT INTO transactions (user_id, stock_id, order_id, side, order_type, quantity, price, total_amount, realized_pnl)
         VALUES (:uid, :sid, :oid, :side, :otype, :qty, :price, :total, :rpnl)"
    );
    $txStmt->execute([
        ':uid'   => $userId,
        ':sid'   => $stockId,
        ':oid'   => $orderId,
        ':side'  => $side,
        ':otype' => $orderType,
        ':qty'   => $quantity,
        ':price' => $fillPrice,
        ':total' => $totalAmount,
        ':rpnl'  => $realizedPnl,
    ]);

    return [
        'order_id'       => $orderId,
        'transaction_id' => (int)$pdo->lastInsertId(),
        'side'           => $side,
        'order_type'     => $orderType,
        'quantity'       => $quantity,
        'fill_price'     => $fillPrice,
        'total_amount'   => $totalAmount,
        'realized_pnl'   => $realizedPnl,
        'cash_balance'   => $newCash,
    ];
}

/**
 * Advances simulated market prices (throttled to >= 1500ms) and processes any triggered Limit/Stop orders.
 * Returns any pending orders filled for $currentUserId during this tick.
 */
function advanceMarketTick(PDO $pdo, ?int $currentUserId = null): array
{
    $nowMs = (int)(microtime(true) * 1000);
    $triggeredForUser = [];

    $pdo->beginTransaction();
    try {
        $state = $pdo->query("SELECT last_tick_ms, market_sentiment FROM market_state WHERE id = 1 FOR UPDATE")->fetch();
        $lastTickMs = $state ? (int)$state['last_tick_ms'] : 0;

        if (($nowMs - $lastTickMs) < 1500) {
            $pdo->commit();
            return [];
        }

        // Slight random walk for broad market sentiment
        $sentiment = (float)($state['market_sentiment'] ?? 0.0);
        $sentiment = max(-0.4, min(0.4, $sentiment * 0.92 + (mt_rand(-100, 100) / 1000.0)));

        $pdo->prepare("UPDATE market_state SET last_tick_ms = :ms, market_sentiment = :sent WHERE id = 1")
            ->execute([':ms' => $nowMs, ':sent' => round($sentiment, 3)]);

        $stocks = $pdo->query("SELECT * FROM stocks FOR UPDATE")->fetchAll();
        $minuteBucket = date('Y-m-d H:i:00');

        $updStock = $pdo->prepare(
            "UPDATE stocks SET current_price = :cp, day_high = :dh, day_low = :dl, volume = volume + :dv WHERE id = :id"
        );
        $findCandle = $pdo->prepare(
            "SELECT id, high_price, low_price FROM price_history WHERE stock_id = :sid AND recorded_at = :rec LIMIT 1"
        );
        $updCandle = $pdo->prepare(
            "UPDATE price_history SET high_price = :hp, low_price = :lp, close_price = :cp, volume = volume + :dv WHERE id = :id"
        );
        $insCandle = $pdo->prepare(
            "INSERT INTO price_history (stock_id, open_price, high_price, low_price, close_price, volume, recorded_at)
             VALUES (:sid, :op, :hp, :lp, :cp, :dv, :rec)"
        );

        $updatedPrices = [];

        foreach ($stocks as $stock) {
            $price = (float)$stock['current_price'];
            $open = (float)$stock['open_price'];
            $vol = max(0.0025, (float)$stock['volatility']);
            $drift = (float)$stock['drift'];

            // Box-Muller-like approximation using sum of uniforms for realistic bell-curve ticks
            $randUnit = ((mt_rand(0, 1000) + mt_rand(0, 1000) + mt_rand(0, 1000)) / 1500.0) - 1.0;
            // Subtle mean reversion toward open price so prices don't explode/collapse unrealistically
            $reversion = (($open - $price) / max(1.0, $open)) * 0.015;
            $pctMove = ($randUnit * $vol * 0.55) + $drift + ($sentiment * $vol * 0.25) + $reversion;

            // Occasional micro-spike (3% chance)
            if (mt_rand(1, 100) <= 3) {
                $pctMove *= 2.2;
            }

            $newPrice = round(max(1.00, $price * (1.0 + $pctMove)), 2);
            $newHigh = max((float)$stock['day_high'], $newPrice);
            $newLow = min((float)$stock['day_low'], $newPrice);
            $tickVol = mt_rand(1800, 28000);

            $updStock->execute([
                ':cp' => $newPrice,
                ':dh' => $newHigh,
                ':dl' => $newLow,
                ':dv' => $tickVol,
                ':id' => $stock['id'],
            ]);

            // Update or insert current 1-minute OHLCV bar
            $findCandle->execute([':sid' => $stock['id'], ':rec' => $minuteBucket]);
            $candle = $findCandle->fetch();
            if ($candle) {
                $updCandle->execute([
                    ':hp' => max((float)$candle['high_price'], $newPrice),
                    ':lp' => min((float)$candle['low_price'], $newPrice),
                    ':cp' => $newPrice,
                    ':dv' => $tickVol,
                    ':id' => $candle['id'],
                ]);
            } else {
                $insCandle->execute([
                    ':sid' => $stock['id'],
                    ':op'  => $price,
                    ':hp'  => max($price, $newPrice),
                    ':lp'  => min($price, $newPrice),
                    ':cp'  => $newPrice,
                    ':dv'  => $tickVol,
                    ':rec' => $minuteBucket,
                ]);
            }

            $updatedPrices[(int)$stock['id']] = [
                'symbol' => $stock['symbol'],
                'price'  => $newPrice,
            ];
        }

        // Check and auto-execute triggered PENDING LIMIT / STOP orders
        $pendingOrders = $pdo->query(
            "SELECT o.*, s.symbol FROM orders o
             JOIN stocks s ON s.id = o.stock_id
             WHERE o.status = 'PENDING' FOR UPDATE"
        )->fetchAll();

        foreach ($pendingOrders as $ord) {
            $sid = (int)$ord['stock_id'];
            if (!isset($updatedPrices[$sid])) {
                continue;
            }
            $livePrice = $updatedPrices[$sid]['price'];
            $target = (float)$ord['target_price'];
            $side = $ord['side'];
            $type = $ord['order_type'];

            $shouldTrigger = false;
            if ($type === 'LIMIT' && $side === 'BUY' && $livePrice <= $target) {
                $shouldTrigger = true;
            } elseif ($type === 'LIMIT' && $side === 'SELL' && $livePrice >= $target) {
                $shouldTrigger = true;
            } elseif ($type === 'STOP' && $side === 'BUY' && $livePrice >= $target) {
                $shouldTrigger = true;
            } elseif ($type === 'STOP' && $side === 'SELL' && $livePrice <= $target) {
                $shouldTrigger = true;
            }

            if ($shouldTrigger) {
                $escrow = ($side === 'BUY') ? round($target * (int)$ord['quantity'], 2) : 0.0;
                try {
                    $res = executeOrderFill(
                        $pdo,
                        (int)$ord['user_id'],
                        $sid,
                        $side,
                        $type,
                        (int)$ord['quantity'],
                        $livePrice,
                        (int)$ord['id'],
                        $escrow
                    );
                    if ($currentUserId !== null && (int)$ord['user_id'] === $currentUserId) {
                        $triggeredForUser[] = $res + ['symbol' => $ord['symbol']];
                    }
                } catch (Throwable $ignored) {
                    // Cancel invalid pending order and refund escrow if BUY
                    $pdo->prepare("UPDATE orders SET status = 'CANCELLED' WHERE id = :id")
                        ->execute([':id' => $ord['id']]);
                    if ($escrow > 0) {
                        $pdo->prepare("UPDATE users SET cash_balance = cash_balance + :esc WHERE id = :uid")
                            ->execute([':esc' => $escrow, ':uid' => $ord['user_id']]);
                    }
                }
            }
        }

        // Periodically generate breaking market news (~4% chance per tick)
        if (mt_rand(1, 100) <= 4 && !empty($updatedPrices)) {
            $randStockId = array_rand($updatedPrices);
            $sym = $updatedPrices[$randStockId]['symbol'];
            $templates = [
                ['BULLISH', "$sym institutional block desk prints large dark-pool accumulation"],
                ['BULLISH', "Analysts raise price target on $sym citing accelerating margin expansion"],
                ['BEARISH', "$sym faces short-term profit taking after heavy momentum rally"],
                ['NEUTRAL', "Options desk flags elevated implied volatility across $sym weekly contracts"],
            ];
            $pick = $templates[array_rand($templates)];
            $pdo->prepare("INSERT INTO market_news (symbol, headline, sentiment) VALUES (:sym, :hl, :sent)")
                ->execute([':sym' => $sym, ':hl' => $pick[1], ':sent' => $pick[0]]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    return $triggeredForUser;
}
