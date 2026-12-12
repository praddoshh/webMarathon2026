-- ============================================================================
-- ApexTrade Pro - Virtual Stock Market & Paper-Trading App
-- MySQL / MariaDB Schema & Realistic Seed Data
-- ============================================================================

CREATE DATABASE IF NOT EXISTS paper_trade_pro
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE paper_trade_pro;

-- ----------------------------------------------------------------------------
-- 1. Users (Traders)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(40) NOT NULL UNIQUE,
  display_name VARCHAR(60) NOT NULL,
  email VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  avatar_color VARCHAR(16) NOT NULL DEFAULT '#2563eb',
  cash_balance DECIMAL(15,2) NOT NULL DEFAULT 100000.00,
  starting_cash DECIMAL(15,2) NOT NULL DEFAULT 100000.00,
  realized_pnl DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  is_bot TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 2. Stocks / Tradable Instruments
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS stocks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  symbol VARCHAR(12) NOT NULL UNIQUE,
  company_name VARCHAR(100) NOT NULL,
  sector VARCHAR(40) NOT NULL,
  current_price DECIMAL(12,2) NOT NULL,
  open_price DECIMAL(12,2) NOT NULL,
  prev_close DECIMAL(12,2) NOT NULL,
  day_high DECIMAL(12,2) NOT NULL,
  day_low DECIMAL(12,2) NOT NULL,
  volume BIGINT NOT NULL DEFAULT 0,
  market_cap_b DECIMAL(10,2) NOT NULL DEFAULT 100.00,
  volatility DECIMAL(6,4) NOT NULL DEFAULT 0.0080,
  drift DECIMAL(7,5) NOT NULL DEFAULT 0.00020,
  last_tick_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 3. Price History (OHLCV Candles for Charting)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS price_history (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  stock_id INT NOT NULL,
  open_price DECIMAL(12,2) NOT NULL,
  high_price DECIMAL(12,2) NOT NULL,
  low_price DECIMAL(12,2) NOT NULL,
  close_price DECIMAL(12,2) NOT NULL,
  volume INT NOT NULL DEFAULT 0,
  recorded_at DATETIME NOT NULL,
  INDEX idx_stock_time (stock_id, recorded_at),
  CONSTRAINT fk_ph_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 4. Portfolio Holdings
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS holdings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  stock_id INT NOT NULL,
  quantity INT NOT NULL DEFAULT 0,
  avg_buy_price DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_stock (user_id, stock_id),
  CONSTRAINT fk_hold_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_hold_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 5. Orders (Market, Limit & Stop-Loss Orders)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS orders (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  stock_id INT NOT NULL,
  side ENUM('BUY', 'SELL') NOT NULL,
  order_type ENUM('MARKET', 'LIMIT', 'STOP') NOT NULL DEFAULT 'MARKET',
  quantity INT NOT NULL,
  target_price DECIMAL(12,2) NULL,
  executed_price DECIMAL(12,2) NULL,
  status ENUM('PENDING', 'FILLED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  filled_at TIMESTAMP NULL,
  INDEX idx_orders_user (user_id, status, created_at),
  INDEX idx_orders_pending (status, stock_id),
  CONSTRAINT fk_ord_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ord_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 6. Transaction History (Executed Ledger)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS transactions (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  stock_id INT NOT NULL,
  order_id BIGINT NULL,
  side ENUM('BUY', 'SELL') NOT NULL,
  order_type ENUM('MARKET', 'LIMIT', 'STOP') NOT NULL DEFAULT 'MARKET',
  quantity INT NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  total_amount DECIMAL(15,2) NOT NULL,
  realized_pnl DECIMAL(15,2) NULL,
  executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tx_user_time (user_id, executed_at DESC),
  CONSTRAINT fk_tx_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_tx_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 7. User Watchlist
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS watchlist (
  user_id INT NOT NULL,
  stock_id INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, stock_id),
  CONSTRAINT fk_wl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_wl_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 8. Market News / Catalysts Feed
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS market_news (
  id INT AUTO_INCREMENT PRIMARY KEY,
  symbol VARCHAR(12) NULL,
  headline VARCHAR(220) NOT NULL,
  sentiment ENUM('BULLISH', 'BEARISH', 'NEUTRAL') NOT NULL DEFAULT 'NEUTRAL',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 9. Market Simulation State (Prevents excessive tick churn across clients)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS market_state (
  id TINYINT PRIMARY KEY,
  last_tick_ms BIGINT NOT NULL DEFAULT 0,
  market_sentiment DECIMAL(5,3) NOT NULL DEFAULT 0.000
) ENGINE=InnoDB;

INSERT IGNORE INTO market_state (id, last_tick_ms, market_sentiment) VALUES (1, 0, 0.020);

-- ============================================================================
-- SEED DATA: 12 Diverse Market Stocks
-- ============================================================================
INSERT IGNORE INTO stocks (symbol, company_name, sector, current_price, open_price, prev_close, day_high, day_low, volume, market_cap_b, volatility, drift) VALUES
('AAPL',  'Apple Inc.',              'Technology',    228.45, 225.80, 224.90, 230.10, 224.50, 48210400, 3450.20, 0.0055, 0.00025),
('NVDA',  'NVIDIA Corporation',      'Semiconductors',142.80, 138.20, 137.40, 144.30, 137.10, 81450200, 3510.80, 0.0110, 0.00045),
('MSFT',  'Microsoft Corp.',         'Technology',    442.15, 439.50, 438.90, 444.00, 437.80, 22190800, 3280.50, 0.0048, 0.00020),
('TSLA',  'Tesla, Inc.',             'Automotive/EV', 318.60, 312.00, 314.20, 322.40, 309.50, 69300500, 1015.40, 0.0145, 0.00030),
('AMZN',  'Amazon.com Inc.',         'E-Commerce',    214.30, 211.90, 211.10, 215.70, 210.40, 38120900, 2240.10, 0.0068, 0.00028),
('GOOGL', 'Alphabet Inc.',           'Technology',    189.75, 188.40, 188.10, 191.20, 187.30, 26540100, 2330.60, 0.0060, 0.00022),
('META',  'Meta Platforms Inc.',     'Social & AI',   596.40, 588.00, 585.50, 601.20, 584.20, 18940300, 1510.70, 0.0085, 0.00035),
('JPM',   'JPMorgan Chase & Co.',    'Financials',    246.90, 245.10, 244.60, 248.10, 243.90, 11450600,  702.30, 0.0042, 0.00018),
('XOM',   'Exxon Mobil Corp.',       'Energy',        118.25, 119.40, 119.80, 120.10, 117.60, 16230400,  525.90, 0.0052, 0.00010),
('LLY',   'Eli Lilly & Co.',         'Healthcare',    812.50, 804.00, 801.20, 818.40, 799.80,  4820100,  771.40, 0.0072, 0.00030),
('NFLX',  'Netflix Inc.',            'Entertainment', 884.10, 876.00, 872.50, 890.00, 871.20,  5910200,  380.20, 0.0082, 0.00025),
('BTCX',  'Apex Bitcoin Spot ETF',   'Digital Assets', 96.40,  93.80,  92.50,  97.80,  91.90, 54800900,  145.60, 0.0165, 0.00040);

-- ============================================================================
-- SEED DATA: Demo User + 5 Competitive Leaderboard Traders
-- Password for all demo accounts: demo1234
-- ============================================================================
INSERT IGNORE INTO users (id, username, display_name, email, password_hash, avatar_color, cash_balance, starting_cash, realized_pnl, is_bot) VALUES
(1, 'alex_trader', 'Alex Mercer (Demo)', 'alex@apextrade.io', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#2563eb', 48520.50, 100000.00, 4280.50, 0),
(2, 'quant_queen', 'Elena Vance',        'elena@apextrade.io','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#10b981', 31400.00, 100000.00, 11250.00, 1),
(3, 'bull_master', 'Marcus Sterling',    'marcus@apextrade.io','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#f59e0b', 22850.00, 100000.00, 8410.00, 1),
(4, 'aria_alpha',  'Aria Chen',          'aria@apextrade.io',  '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#8b5cf6', 44100.00, 100000.00, 5600.00, 1),
(5, 'day_sniper',  'Devon Brooks',       'devon@apextrade.io', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#ec4899', 62300.00, 100000.00, 1920.00, 1),
(6, 'value_hawk',  'Samira Patel',       'samira@apextrade.io','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '#06b6d4', 58900.00, 100000.00, -1140.00, 1);

-- Seed Holdings for Demo & Leaderboard Traders
INSERT IGNORE INTO holdings (user_id, stock_id, quantity, avg_buy_price) VALUES
-- Alex Mercer (Demo User #1)
(1, 1,  80, 218.5000),  -- AAPL
(1, 2, 140, 131.2000),  -- NVDA
(1, 3,  35, 430.0000),  -- MSFT
(1, 12, 50,  89.4000),  -- BTCX
-- Elena Vance (#2)
(2, 2, 320, 124.5000),  -- NVDA
(2, 7,  65, 560.0000),  -- META
(2, 10, 18, 780.0000),  -- LLY
-- Marcus Sterling (#3)
(3, 4, 150, 298.0000),  -- TSLA
(3, 5, 140, 202.0000),  -- AMZN
(3, 12,110,  88.0000),  -- BTCX
-- Aria Chen (#4)
(4, 1, 120, 220.0000),  -- AAPL
(4, 3,  55, 432.0000),  -- MSFT
(4, 6,  60, 182.0000),  -- GOOGL
-- Devon Brooks (#5)
(5, 8,  90, 240.0000),  -- JPM
(5, 11, 20, 860.0000),  -- NFLX
-- Samira Patel (#6)
(6, 9, 210, 122.0000),  -- XOM
(6, 6,  70, 191.5000);  -- GOOGL

-- Seed Pending Limit Order for Demo User
INSERT IGNORE INTO orders (id, user_id, stock_id, side, order_type, quantity, target_price, status) VALUES
(1, 1, 4, 'BUY', 'LIMIT', 15, 310.00, 'PENDING');

-- Seed Realistic Transaction History for Demo User
INSERT IGNORE INTO transactions (id, user_id, stock_id, side, order_type, quantity, price, total_amount, realized_pnl, executed_at) VALUES
(1, 1, 1, 'BUY',  'MARKET', 100, 218.50, 21850.00, NULL,    DATE_SUB(NOW(), INTERVAL 3 DAY)),
(2, 1, 2, 'BUY',  'MARKET', 140, 131.20, 18368.00, NULL,    DATE_SUB(NOW(), INTERVAL 2 DAY)),
(3, 1, 3, 'BUY',  'LIMIT',   35, 430.00, 15050.00, NULL,    DATE_SUB(NOW(), INTERVAL 36 HOUR)),
(4, 1, 1, 'SELL', 'MARKET',  20, 229.10,  4582.00, 212.00,  DATE_SUB(NOW(), INTERVAL 14 HOUR)),
(5, 1, 7, 'BUY',  'MARKET',  20, 565.00, 11300.00, NULL,    DATE_SUB(NOW(), INTERVAL 12 HOUR)),
(6, 1, 7, 'SELL', 'MARKET',  20, 594.00, 11880.00, 580.00,  DATE_SUB(NOW(), INTERVAL 4 HOUR)),
(7, 1, 12,'BUY',  'MARKET',  50,  89.40,  4470.00, NULL,    DATE_SUB(NOW(), INTERVAL 2 HOUR));

-- Seed Watchlist for Demo User
INSERT IGNORE INTO watchlist (user_id, stock_id) VALUES
(1, 1), (1, 2), (1, 4), (1, 7), (1, 12);

-- ----------------------------------------------------------------------------
-- 10. Wallet Transactions (Deposits, Withdrawals & Admin Adjustments)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS wallet_transactions (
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
) ENGINE=InnoDB;

-- Seed Market News Feed
INSERT IGNORE INTO market_news (id, symbol, headline, sentiment) VALUES
(1, 'NVDA',  'NVIDIA unveils next-gen inference cluster architecture; institutional volume surges 28%', 'BULLISH'),
(2, 'AAPL',  'Apple Services revenue hits record quarterly run-rate ahead of developer keynote', 'BULLISH'),
(3, 'TSLA',  'Tesla expands autonomous fleet testing across three major metro corridors', 'BULLISH'),
(4, 'XOM',   'Crude inventories climb above consensus forecast, weighing on integrated energy majors', 'BEARISH'),
(5, 'BTCX',  'Spot digital asset ETFs record $640M net daily inflows from pension desks', 'BULLISH'),
(6, 'META',  'Meta AI assistant crosses 850M monthly active users across social ecosystems', 'BULLISH');

-- Seed Wallet Transactions (Deposits & Withdrawals)
INSERT IGNORE INTO wallet_transactions (id, user_id, type, method, amount, balance_after, status, note, created_at, processed_at) VALUES
(1, 1, 'DEPOSIT',    'Virtual Wire',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY)),
(2, 2, 'DEPOSIT',    'ACH Transfer',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 4 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY)),
(3, 3, 'DEPOSIT',    'Virtual Wire',   100000.00, 100000.00, 'COMPLETED', 'Initial paper trading funding', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY)),
(4, 1, 'DEPOSIT',    'Instant Card',     5000.00,  53520.50, 'COMPLETED', 'Margin top-up for tech rally',  DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY)),
(5, 4, 'WITHDRAWAL', 'Bank Payout',      2500.00,  44100.00, 'COMPLETED', 'Realized profit payout',        DATE_SUB(NOW(), INTERVAL 10 HOUR), DATE_SUB(NOW(), INTERVAL 9 HOUR)),
(6, 5, 'WITHDRAWAL', 'Virtual Wire',     4000.00,       NULL, 'PENDING',   'Withdrawal awaiting admin review', DATE_SUB(NOW(), INTERVAL 2 HOUR), NULL),
(7, 6, 'DEPOSIT',    'ACH Transfer',    10000.00,       NULL, 'PENDING',   'ACH deposit awaiting clearance',   DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL);
