# ApexTrade Pro — Virtual Stock Market & Paper-Trading App

Full-stack simulated trading terminal built with **HTML5, CSS3, Vanilla JavaScript, PHP 8+, and MySQL**.

## Implemented Features
- **Live Simulated Price Ticks (`api/market.php`, `config/trading_engine.php`)**: Realistic geometric Brownian motion + mean reversion across 12 stocks (`AAPL`, `NVDA`, `MSFT`, `TSLA`, `AMZN`, `GOOGL`, `META`, `JPM`, `XOM`, `LLY`, `NFLX`, `BTCX`) with OHLCV candle recording, Level 2 Order Book depth, and live Market Catalysts feed.
- **Interactive Canvas Charts (`assets/js/chart.js`)**: Candlestick & Area modes, `1m` / `5m` / `15m` / `1H` timeframes, `SMA 20` overlay, Volume bars, and crosshair OHLCV inspection HUD.
- **Atomic PHP/MySQL Order Execution (`api/trade.php`)**: Supports **Market**, **Limit**, and **Stop-Loss** Buy/Sell orders using `PDO` transactions and `SELECT ... FOR UPDATE` row locking, cash/share escrow for pending orders, automatic Limit/Stop execution on live ticks, weighted average cost basis, and realized P&L tracking.
- **Portfolio Holdings & P&L (`api/portfolio.php`)**: Real-time mark-to-market net worth, unrealized P&L, realized P&L, day P&L, capital allocation donut chart, and quick-trade triggers.
- **Transaction History & CSV Export**: Immutable ledger of executed trades with symbol/side filtering and one-click CSV export.
- **Live Leaderboard (`api/leaderboard.php`)**: Real-time equity rankings across all traders with top-3 podium cards and live rank badge.
- **Auth & 1-Click Demo Mode (`api/auth.php`)**: Instant Demo Trader session (`alex_trader` / `demo1234`), registration with `$100,000.00` virtual cash, and 1-click account reset.

## Quick Setup (XAMPP / PHP + MySQL)
1. Start **MySQL** (via XAMPP Control Panel or MySQL 8.0 service).
2. Default DB config in `config/db.php` uses `127.0.0.1:3306`, user `root`, empty password `""` (override via env vars `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` if needed).
3. On first request, `config/db.php` automatically creates `paper_trade_pro`, loads `sql/schema.sql`, and seeds 65 OHLCV candles per stock. (Or import `sql/schema.sql` manually in phpMyAdmin / MySQL CLI.)
4. Serve the project with PHP or Apache:
   ```powershell
   C:\xampp\php\php.exe -S 127.0.0.1:8000
   ```
5. Open `http://127.0.0.1:8000` in your browser.
