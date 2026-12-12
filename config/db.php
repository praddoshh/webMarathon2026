<?php
/**
 * ApexTrade Pro - Database Configuration, Auto-Bootstrap & Helpers
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (file_exists(__DIR__ . '/db.local.php')) {
    require_once __DIR__ . '/db.local.php';
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ?: '3306');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'paper_trade_pro');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');

/**
 * Returns a shared PDO instance connected to paper_trade_pro.
 * Automatically creates & seeds the database on first run if missing.
 */
function getDB(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        ensureInitialized($pdo);
        return $pdo;
    } catch (PDOException $e) {
        // Error code 1049 = Unknown database; bootstrap automatically
        if ((int)($e->errorInfo[1] ?? 0) === 1049 || str_contains($e->getMessage(), 'Unknown database')) {
            $serverDsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT);
            $serverPdo = new PDO($serverDsn, DB_USER, DB_PASS, $options);
            bootstrapSchema($serverPdo);
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            seedCandleHistory($pdo);
            return $pdo;
        }
        jsonError('Database connection failed: ' . $e->getMessage(), 500);
    }
}

/**
 * Checks if tables exist and seeds initial price candles if empty.
 */
function ensureInitialized(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $stmt = $pdo->query("SHOW TABLES LIKE 'stocks'");
    if (!$stmt->fetch()) {
        bootstrapSchema($pdo);
    }

    // Ensure wallet_transactions table exists for databases initialized before this upgrade
    $wtCheck = $pdo->query("SHOW TABLES LIKE 'wallet_transactions'");
    if (!$wtCheck->fetch()) {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS wallet_transactions (
              id BIGINT AUTO_INCREMENT PRIMARY KEY,
              user_id INT NOT NULL,
              type ENUM('DEPOSIT', 'WITHDRAWAL', 'ADMIN_ADJUST') NOT NULL,
              method VARCHAR(40) NOT NULL DEFAULT 'Virtual Wire',
              amount DECIMAL(15,2) NOT NULL,
              balance_after DECIMAL(15,2) NULL,
              status ENUM('PENDING', 'COMPLETED', 'REJECTED') NOT NULL DEFAULT 'COMPLETED',
              note VARCHAR(220) NULL,
              created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              processed_at TIMESTAMP NULL,
              INDEX idx_wt_user (user_id, created_at DESC),
              INDEX idx_wt_status (status, created_at DESC),
              CONSTRAINT fk_wt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "INSERT IGNORE INTO wallet_transactions (id, user_id, type, method, amount, balance_after, status, note, created_at, processed_at) VALUES
            (1, 1, 'DEPOSIT',    'Virtual Wire',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY)),
            (2, 2, 'DEPOSIT',    'ACH Transfer',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY)),
            (3, 3, 'DEPOSIT',    'Virtual Wire',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY)),
            (4, 1, 'DEPOSIT',    'Instant Card',     5000.00,  53520.50, 'COMPLETED', 'Margin top-up for tech rally',  DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (5, 4, 'WITHDRAWAL', 'Bank Payout',      2500.00,  44100.00, 'COMPLETED', 'Realized profit payout',        DATE_SUB(NOW(), INTERVAL 10 HOUR), DATE_SUB(NOW(), INTERVAL 9 HOUR)),
            (6, 5, 'WITHDRAWAL', 'Virtual Wire',     4000.00,       NULL, 'PENDING',   'Withdrawal awaiting admin review', DATE_SUB(NOW(), INTERVAL 2 HOUR), NULL),
            (7, 6, 'DEPOSIT',    'ACH Transfer',    10000.00,       NULL, 'PENDING',   'ACH deposit awaiting clearance',   DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL)"
        );
    }

    $count = (int)$pdo->query("SELECT COUNT(*) FROM price_history")->fetchColumn();
    if ($count === 0) {
        seedCandleHistory($pdo);
    }
}

/**
 * Executes sql/schema.sql statements safely.
 */
function bootstrapSchema(PDO $pdo): void
{
    $schemaFile = __DIR__ . '/../sql/schema.sql';
    if (!file_exists($schemaFile)) {
        throw new RuntimeException('Missing sql/schema.sql');
    }
    $sql = file_get_contents($schemaFile);
    // Remove single-line SQL comments and split by semicolon
    $lines = preg_split('/\R/', $sql);
    $clean = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $clean[] = $line;
    }
    $statements = array_filter(array_map('trim', explode(';', implode("\n", $clean))));
    foreach ($statements as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}

/**
 * Generates 65 realistic historical OHLCV candles per stock for instant charting.
 */
function seedCandleHistory(PDO $pdo): void
{
    $stocks = $pdo->query("SELECT id, symbol, current_price, volatility FROM stocks")->fetchAll();
    if (!$stocks) {
        return;
    }

    $insert = $pdo->prepare(
        "INSERT INTO price_history (stock_id, open_price, high_price, low_price, close_price, volume, recorded_at)
         VALUES (:stock_id, :open_p, :high_p, :low_p, :close_p, :vol, :rec_at)"
    );

    $now = time();
    $candlesCount = 65;

    $pdo->beginTransaction();
    try {
        foreach ($stocks as $stock) {
            $targetEnd = (float)$stock['current_price'];
            $vol = max(0.003, (float)$stock['volatility']);
            $seedBase = crc32($stock['symbol']);

            // Build a realistic random walk backwards/forwards ending near current_price
            $closes = [];
            $p = $targetEnd * (1 - (($seedBase % 7) - 3) * 0.008);
            for ($i = 0; $i < $candlesCount; $i++) {
                $noise = (sin($seedBase + $i * 1.7) * 0.55 + cos($seedBase * 0.3 + $i * 0.9) * 0.45);
                $pct = $noise * $vol * 1.3;
                $p = max(5.0, $p * (1 + $pct));
                $closes[] = $p;
            }
            // Rescale series smoothly so the last candle closes at current_price
            $last = end($closes);
            $scale = $targetEnd / $last;

            $prevClose = round($closes[0] * $scale * 0.998, 2);
            for ($i = 0; $i < $candlesCount; $i++) {
                $close = ($i === $candlesCount - 1) ? $targetEnd : round($closes[$i] * $scale, 2);
                $open = $prevClose;
                $wickUp = abs(sin($seedBase + $i * 2.3)) * $vol * $close * 0.9;
                $wickDown = abs(cos($seedBase + $i * 1.9)) * $vol * $close * 0.9;
                $high = round(max($open, $close) + $wickUp, 2);
                $low = round(max(1.0, min($open, $close) - $wickDown), 2);
                $candleVol = 12000 + (abs((int)(sin($seedBase + $i) * 45000)));
                $ts = date('Y-m-d H:i:s', $now - ($candlesCount - 1 - $i) * 60);

                $insert->execute([
                    ':stock_id' => $stock['id'],
                    ':open_p'   => $open,
                    ':high_p'   => $high,
                    ':low_p'    => $low,
                    ':close_p'  => $close,
                    ':vol'      => $candleVol,
                    ':rec_at'   => $ts,
                ]);
                $prevClose = $close;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function jsonSuccess(array $data = [], int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError(string $message, int $code = 400, array $extra = []): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $message] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

function readJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return $_POST ?: [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function getCurrentUserId(): ?int
{
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function requireAuth(): int
{
    $uid = getCurrentUserId();
    if (!$uid) {
        jsonError('Authentication required. Please sign in or use Demo Trader.', 401);
    }
    return $uid;
}
