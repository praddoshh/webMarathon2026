<?php
/**
 * ApexTrade Pro - Live Mark-to-Market Leaderboard API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

$pdo = getDB();
$currentUid = getCurrentUserId();

$sql = "
    SELECT
        u.id,
        u.username,
        u.display_name,
        u.avatar_color,
        u.cash_balance,
        u.starting_cash,
        u.realized_pnl,
        u.is_bot,
        COALESCE(h_agg.holdings_value, 0) AS holdings_value,
        COALESCE(h_agg.positions_count, 0) AS positions_count,
        COALESCE(o_agg.reserved_cash, 0) AS reserved_cash,
        COALESCE(t_agg.trade_count, 0) AS trade_count,
        (
            SELECT s2.symbol
            FROM holdings h2
            JOIN stocks s2 ON s2.id = h2.stock_id
            WHERE h2.user_id = u.id AND h2.quantity > 0
            ORDER BY (h2.quantity * s2.current_price) DESC
            LIMIT 1
        ) AS top_symbol
    FROM users u
    LEFT JOIN (
        SELECT h.user_id,
               SUM(h.quantity * s.current_price) AS holdings_value,
               COUNT(*) AS positions_count
        FROM holdings h
        JOIN stocks s ON s.id = h.stock_id
        WHERE h.quantity > 0
        GROUP BY h.user_id
    ) h_agg ON h_agg.user_id = u.id
    LEFT JOIN (
        SELECT user_id,
               SUM(quantity * target_price) AS reserved_cash
        FROM orders
        WHERE side = 'BUY' AND status = 'PENDING'
        GROUP BY user_id
    ) o_agg ON o_agg.user_id = u.id
    LEFT JOIN (
        SELECT user_id, COUNT(*) AS trade_count
        FROM transactions
        GROUP BY user_id
    ) t_agg ON t_agg.user_id = u.id
";

$rows = $pdo->query($sql)->fetchAll();

$entries = [];
foreach ($rows as $r) {
    $cash = (float)$r['cash_balance'];
    $reserved = (float)$r['reserved_cash'];
    $holdingsVal = (float)$r['holdings_value'];
    $starting = max(1.0, (float)$r['starting_cash']);
    $netWorth = round($cash + $reserved + $holdingsVal, 2);
    $totalReturn = round($netWorth - $starting, 2);
    $returnPct = round(($totalReturn / $starting) * 100, 2);

    $entries[] = [
        'user_id'         => (int)$r['id'],
        'username'        => $r['username'],
        'display_name'    => $r['display_name'],
        'avatar_color'    => $r['avatar_color'],
        'net_worth'       => $netWorth,
        'cash_balance'    => round($cash, 2),
        'holdings_value'  => round($holdingsVal, 2),
        'realized_pnl'    => round((float)$r['realized_pnl'], 2),
        'total_return'    => $totalReturn,
        'return_pct'      => $returnPct,
        'positions_count' => (int)$r['positions_count'],
        'trade_count'     => (int)$r['trade_count'],
        'top_symbol'      => $r['top_symbol'] ?: 'CASH',
        'is_current_user' => ($currentUid !== null && (int)$r['id'] === $currentUid),
    ];
}

usort($entries, fn($a, $b) => $b['net_worth'] <=> $a['net_worth']);

foreach ($entries as $idx => &$entry) {
    $entry['rank'] = $idx + 1;
}
unset($entry);

jsonSuccess(['leaderboard' => $entries]);
