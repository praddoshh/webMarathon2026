<?php
/**
 * ApexTrade Pro - Portfolio Holdings, Mark-to-Market P&L & Transaction History API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$pdo = getDB();
$action = $_GET['action'] ?? 'summary';
$uid = requireAuth();

switch ($action) {
    case 'summary':
        $uStmt = $pdo->prepare("SELECT cash_balance, starting_cash, realized_pnl FROM users WHERE id = :uid");
        $uStmt->execute([':uid' => $uid]);
        $user = $uStmt->fetch();
        if (!$user) {
            jsonError('User not found.', 404);
        }

        $hStmt = $pdo->prepare(
            "SELECT h.stock_id, s.symbol, s.company_name, s.sector, s.current_price, s.prev_close,
                    h.quantity, h.avg_buy_price
             FROM holdings h
             JOIN stocks s ON s.id = h.stock_id
             WHERE h.user_id = :uid AND h.quantity > 0
             ORDER BY (h.quantity * s.current_price) DESC"
        );
        $hStmt->execute([':uid' => $uid]);
        $rows = $hStmt->fetchAll();

        // Also compute cash reserved in pending BUY orders
        $escStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(quantity * target_price), 0) FROM orders
             WHERE user_id = :uid AND side = 'BUY' AND status = 'PENDING'"
        );
        $escStmt->execute([':uid' => $uid]);
        $reservedCash = round((float)$escStmt->fetchColumn(), 2);

        $holdings = [];
        $totalMarketValue = 0.0;
        $totalCostBasis = 0.0;
        $totalDayChange = 0.0;

        foreach ($rows as $r) {
            $qty = (int)$r['quantity'];
            $avg = (float)$r['avg_buy_price'];
            $live = (float)$r['current_price'];
            $prevClose = (float)$r['prev_close'];

            $costBasis = round($qty * $avg, 2);
            $marketVal = round($qty * $live, 2);
            $unrealized = round($marketVal - $costBasis, 2);
            $unrealizedPct = $costBasis > 0 ? round(($unrealized / $costBasis) * 100, 2) : 0.0;
            $dayPnl = round(($live - $prevClose) * $qty, 2);

            $totalMarketValue += $marketVal;
            $totalCostBasis += $costBasis;
            $totalDayChange += $dayPnl;

            $holdings[] = [
                'stock_id'       => (int)$r['stock_id'],
                'symbol'         => $r['symbol'],
                'company_name'   => $r['company_name'],
                'sector'         => $r['sector'],
                'quantity'       => $qty,
                'avg_buy_price'  => round($avg, 2),
                'current_price'  => $live,
                'market_value'   => $marketVal,
                'cost_basis'     => $costBasis,
                'unrealized_pnl' => $unrealized,
                'unrealized_pct' => $unrealizedPct,
                'day_pnl'        => $dayPnl,
            ];
        }

        $cash = round((float)$user['cash_balance'], 2);
        $startingCash = round((float)$user['starting_cash'], 2);
        $realizedPnl = round((float)$user['realized_pnl'], 2);
        $unrealizedTotal = round($totalMarketValue - $totalCostBasis, 2);
        $netWorth = round($cash + $reservedCash + $totalMarketValue, 2);
        $totalReturn = round($netWorth - $startingCash, 2);
        $totalReturnPct = $startingCash > 0 ? round(($totalReturn / $startingCash) * 100, 2) : 0.0;

        // Add allocation weight to each holding
        foreach ($holdings as &$h) {
            $h['weight_pct'] = $netWorth > 0 ? round(($h['market_value'] / $netWorth) * 100, 1) : 0.0;
        }
        unset($h);

        jsonSuccess([
            'summary' => [
                'cash_balance'    => $cash,
                'reserved_cash'   => $reservedCash,
                'market_value'    => round($totalMarketValue, 2),
                'net_worth'       => $netWorth,
                'starting_cash'   => $startingCash,
                'unrealized_pnl'  => $unrealizedTotal,
                'realized_pnl'    => $realizedPnl,
                'day_pnl'         => round($totalDayChange, 2),
                'total_return'    => $totalReturn,
                'total_return_pct'=> $totalReturnPct,
            ],
            'holdings' => $holdings,
        ]);

    case 'transactions':
        $symbol = strtoupper(trim((string)($_GET['symbol'] ?? '')));
        $side = strtoupper(trim((string)($_GET['side'] ?? '')));
        $limit = min(200, max(10, (int)($_GET['limit'] ?? 80)));

        $sql = "SELECT t.id, s.symbol, s.company_name, t.side, t.order_type, t.quantity,
                       t.price, t.total_amount, t.realized_pnl, t.executed_at
                FROM transactions t
                JOIN stocks s ON s.id = t.stock_id
                WHERE t.user_id = :uid";
        $params = [':uid' => $uid];

        if ($symbol !== '') {
            $sql .= " AND s.symbol = :sym";
            $params[':sym'] = $symbol;
        }
        if (in_array($side, ['BUY', 'SELL'], true)) {
            $sql .= " AND t.side = :side";
            $params[':side'] = $side;
        }

        $sql .= " ORDER BY t.executed_at DESC, t.id DESC LIMIT " . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['quantity'] = (int)$r['quantity'];
            $r['price'] = (float)$r['price'];
            $r['total_amount'] = (float)$r['total_amount'];
            $r['realized_pnl'] = $r['realized_pnl'] !== null ? (float)$r['realized_pnl'] : null;
        }
        unset($r);

        jsonSuccess(['transactions' => $rows]);

    default:
        jsonError('Unknown portfolio action.', 404);
}
