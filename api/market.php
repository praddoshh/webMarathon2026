<?php
/**
 * ApexTrade Pro - Live Market Quotes, Tick Simulator, OHLCV Candles & Watchlist API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/trading_engine.php';

$pdo = getDB();
$action = $_GET['action'] ?? 'list';
$uid = getCurrentUserId();

switch ($action) {
    case 'list':
        $shouldTick = ($_GET['tick'] ?? '1') !== '0';
        $triggeredOrders = $shouldTick ? advanceMarketTick($pdo, $uid) : [];

        $watchIds = [];
        if ($uid) {
            $wStmt = $pdo->prepare("SELECT stock_id FROM watchlist WHERE user_id = :uid");
            $wStmt->execute([':uid' => $uid]);
            $watchIds = array_flip($wStmt->fetchAll(PDO::FETCH_COLUMN));
        }

        $stocks = $pdo->query(
            "SELECT id, symbol, company_name, sector, current_price, open_price, prev_close,
                    day_high, day_low, volume, market_cap_b
             FROM stocks ORDER BY market_cap_b DESC"
        )->fetchAll();

        foreach ($stocks as &$s) {
            $cp = (float)$s['current_price'];
            $pc = (float)$s['prev_close'];
            $change = round($cp - $pc, 2);
            $changePct = $pc > 0 ? round(($change / $pc) * 100, 2) : 0.0;

            $s['id'] = (int)$s['id'];
            $s['current_price'] = $cp;
            $s['open_price'] = (float)$s['open_price'];
            $s['prev_close'] = $pc;
            $s['day_high'] = (float)$s['day_high'];
            $s['day_low'] = (float)$s['day_low'];
            $s['volume'] = (int)$s['volume'];
            $s['market_cap_b'] = (float)$s['market_cap_b'];
            $s['change'] = $change;
            $s['change_pct'] = $changePct;
            $s['in_watchlist'] = isset($watchIds[$s['id']]);
        }
        unset($s);

        $news = $pdo->query(
            "SELECT id, symbol, headline, sentiment, created_at FROM market_news ORDER BY id DESC LIMIT 10"
        )->fetchAll();

        // Include quick user cash snapshot if logged in
        $cashBalance = null;
        if ($uid) {
            $cStmt = $pdo->prepare("SELECT cash_balance FROM users WHERE id = :uid");
            $cStmt->execute([':uid' => $uid]);
            $cashVal = $cStmt->fetchColumn();
            $cashBalance = $cashVal !== false ? (float)$cashVal : null;
        }

        jsonSuccess([
            'stocks'           => $stocks,
            'news'             => $news,
            'triggered_orders' => $triggeredOrders,
            'cash_balance'     => $cashBalance,
            'server_time'      => date('H:i:s'),
        ]);

    case 'candles':
        $symbol = strtoupper(trim((string)($_GET['symbol'] ?? 'AAPL')));
        $tf = strtolower(trim((string)($_GET['tf'] ?? '1m')));

        $sStmt = $pdo->prepare("SELECT id, symbol, current_price FROM stocks WHERE symbol = :sym LIMIT 1");
        $sStmt->execute([':sym' => $symbol]);
        $stock = $sStmt->fetch();
        if (!$stock) {
            jsonError('Symbol not found.', 404);
        }

        $raw = $pdo->prepare(
            "SELECT open_price, high_price, low_price, close_price, volume, recorded_at
             FROM price_history WHERE stock_id = :sid ORDER BY recorded_at ASC LIMIT 240"
        );
        $raw->execute([':sid' => $stock['id']]);
        $rows = $raw->fetchAll();

        $bucketSize = match ($tf) {
            '5m'  => 3,
            '15m' => 5,
            '1h'  => 8,
            default => 1,
        };

        $candles = [];
        if ($bucketSize === 1) {
            foreach ($rows as $r) {
                $candles[] = [
                    'time'   => substr($r['recorded_at'], 11, 5),
                    'open'   => (float)$r['open_price'],
                    'high'   => (float)$r['high_price'],
                    'low'    => (float)$r['low_price'],
                    'close'  => (float)$r['close_price'],
                    'volume' => (int)$r['volume'],
                ];
            }
        } else {
            $chunks = array_chunk($rows, $bucketSize);
            foreach ($chunks as $chunk) {
                $highs = array_map(fn($x) => (float)$x['high_price'], $chunk);
                $lows = array_map(fn($x) => (float)$x['low_price'], $chunk);
                $vols = array_map(fn($x) => (int)$x['volume'], $chunk);
                $candles[] = [
                    'time'   => substr($chunk[0]['recorded_at'], 11, 5),
                    'open'   => (float)$chunk[0]['open_price'],
                    'high'   => max($highs),
                    'low'    => min($lows),
                    'close'  => (float)end($chunk)['close_price'],
                    'volume' => array_sum($vols),
                ];
            }
        }

        jsonSuccess([
            'symbol'  => $stock['symbol'],
            'tf'      => $tf,
            'candles' => $candles,
        ]);

    case 'watchlist':
        $uid = requireAuth();
        $input = readJsonInput();
        $symbol = strtoupper(trim((string)($input['symbol'] ?? '')));

        $sStmt = $pdo->prepare("SELECT id FROM stocks WHERE symbol = :sym LIMIT 1");
        $sStmt->execute([':sym' => $symbol]);
        $stockId = $sStmt->fetchColumn();
        if (!$stockId) {
            jsonError('Stock not found.', 404);
        }

        $exists = $pdo->prepare("SELECT 1 FROM watchlist WHERE user_id = :uid AND stock_id = :sid");
        $exists->execute([':uid' => $uid, ':sid' => $stockId]);

        if ($exists->fetch()) {
            $pdo->prepare("DELETE FROM watchlist WHERE user_id = :uid AND stock_id = :sid")
                ->execute([':uid' => $uid, ':sid' => $stockId]);
            jsonSuccess(['in_watchlist' => false, 'symbol' => $symbol]);
        } else {
            $pdo->prepare("INSERT INTO watchlist (user_id, stock_id) VALUES (:uid, :sid)")
                ->execute([':uid' => $uid, ':sid' => $stockId]);
            jsonSuccess(['in_watchlist' => true, 'symbol' => $symbol]);
        }

    default:
        jsonError('Unknown market action.', 404);
}
