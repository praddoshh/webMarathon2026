/**
 * ApexTrade Pro — Full-Stack Interactive Paper-Trading Application
 */

const state = {
  user: null,
  stocks: [],
  prevPrices: {},
  news: [],
  holdings: [],
  summary: null,
  orders: [],
  transactions: [],
  leaderboard: [],
  activeSymbol: 'AAPL',
  activeTimeframe: '1m',
  marketFilter: 'ALL',
  searchQuery: '',
  orderSide: 'BUY',
  orderType: 'MARKET',
  feedRunning: true,
  activeView: 'terminal',
  tickTimer: null,
  chart: null,
};

// ==================== UTILITIES ====================
const fmtMoney = (n) =>
  '$' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const fmtSignedMoney = (n) => {
  const val = Number(n || 0);
  return (val >= 0 ? '+' : '-') + fmtMoney(Math.abs(val));
};

const fmtSignedPct = (n) => {
  const val = Number(n || 0);
  return `${val >= 0 ? '+' : ''}${val.toFixed(2)}%`;
};

const fmtCompact = (n) => {
  const v = Number(n || 0);
  if (v >= 1e9) return (v / 1e9).toFixed(2) + 'B';
  if (v >= 1e6) return (v / 1e6).toFixed(2) + 'M';
  if (v >= 1e3) return (v / 1e3).toFixed(1) + 'K';
  return String(v);
};

async function apiFetch(url, options = {}) {
  const res = await fetch(url, {
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    ...options,
  });
  const data = await res.json().catch(() => ({ ok: false, error: 'Invalid server response' }));
  if (!res.ok || !data.ok) {
    throw new Error(data.error || `Request failed (${res.status})`);
  }
  return data;
}

function showToast(message, type = 'info') {
  const stack = document.getElementById('toastStack');
  const el = document.createElement('div');
  el.className = `toast ${type}`;
  el.textContent = message;
  stack.appendChild(el);
  setTimeout(() => el.remove(), 4200);
}

function getActiveStock() {
  return state.stocks.find((s) => s.symbol === state.activeSymbol) || state.stocks[0] || null;
}

function getHoldingForSymbol(symbol) {
  return state.holdings.find((h) => h.symbol === symbol) || null;
}

// ==================== INITIALIZATION ====================
document.addEventListener('DOMContentLoaded', async () => {
  state.chart = new MarketChart('priceChart', 'chartHud');
  initTheme();
  bindUIEvents();

  await refreshAuth();
  await refreshMarket(false);
  await loadCandles();
  if (state.user) {
    await Promise.all([refreshPortfolio(), refreshOrders()]);
  }
  await refreshLeaderboard();

  startTickLoop();
});

function initTheme() {
  const saved = localStorage.getItem('apextrade_theme') || 'dark';
  applyTheme(saved);
}

function applyTheme(theme) {
  document.documentElement.setAttribute('data-theme', theme);
  localStorage.setItem('apextrade_theme', theme);
  document.getElementById('themeIconSun').classList.toggle('hidden', theme === 'dark');
  document.getElementById('themeIconMoon').classList.toggle('hidden', theme === 'light');
  if (state.chart) state.chart.draw();
  if (state.activeView === 'portfolio' && state.summary) {
    drawAllocationDonut('allocationChart', 'allocLegend', state.holdings, state.summary.cash_balance);
  }
}

function startTickLoop() {
  if (state.tickTimer) clearInterval(state.tickTimer);
  state.tickTimer = setInterval(async () => {
    if (!state.feedRunning) return;
    await refreshMarket(true);
  }, 2000);
}

// ==================== DATA LOADERS ====================
async function refreshAuth() {
  try {
    const res = await apiFetch('api/auth.php?action=me');
    state.user = res.user;
    renderUserMenu();
  } catch (e) {
    showToast(e.message, 'error');
  }
}

async function refreshMarket(triggerTick = true) {
  try {
    const res = await apiFetch(`api/market.php?action=list&tick=${triggerTick ? '1' : '0'}`);
    const oldPrices = { ...state.prevPrices };
    state.stocks = res.stocks || [];
    state.news = res.news || [];

    for (const s of state.stocks) {
      state.prevPrices[s.symbol] = s.current_price;
    }

    document.getElementById('serverClock').textContent = res.server_time || '--:--:--';
    document.getElementById('stockCountTag').textContent = `${state.stocks.length} Symbols`;

    renderTickerTape();
    renderStockList(oldPrices);
    renderActiveQuote(oldPrices);
    renderOrderBook();
    renderNewsFeed();
    populateTxSymbolFilter();
    updateOrderEstimate();

    if (res.triggered_orders && res.triggered_orders.length) {
      for (const ord of res.triggered_orders) {
        showToast(
          `${ord.order_type} ${ord.side} triggered: ${ord.quantity} ${ord.symbol} @ ${fmtMoney(ord.fill_price)}`,
          'success'
        );
      }
      await refreshOrders();
    }

    if (state.user) {
      await refreshPortfolio();
    }
    if (state.activeView === 'terminal' && triggerTick) {
      await loadCandles();
    }
    if (state.activeView === 'leaderboard' || triggerTick) {
      await refreshLeaderboard();
    }
  } catch (e) {
    // Silent retry on transient tick network issue
    console.warn('Tick error:', e.message);
  }
}

async function loadCandles() {
  const sym = state.activeSymbol;
  if (!sym) return;
  try {
    const res = await apiFetch(`api/market.php?action=candles&symbol=${encodeURIComponent(sym)}&tf=${state.activeTimeframe}`);
    state.chart.setData(res.candles || []);
  } catch (e) {
    console.warn('Candle load error:', e.message);
  }
}

async function refreshPortfolio() {
  if (!state.user) return;
  try {
    const res = await apiFetch('api/portfolio.php?action=summary');
    state.summary = res.summary;
    state.holdings = res.holdings || [];

    document.getElementById('topNetWorth').textContent = fmtMoney(state.summary.net_worth);
    document.getElementById('topCash').textContent = fmtMoney(state.summary.cash_balance);

    renderMiniPosition();
    updateOrderEstimate();
    if (state.activeView === 'portfolio') {
      renderPortfolioView();
    }
  } catch (e) {
    console.warn('Portfolio error:', e.message);
  }
}

async function refreshOrders() {
  if (!state.user) {
    state.orders = [];
    renderPendingOrders();
    return;
  }
  try {
    const res = await apiFetch('api/trade.php?action=orders');
    state.orders = res.orders || [];
    renderPendingOrders();
  } catch (e) {
    console.warn('Orders error:', e.message);
  }
}

async function refreshTransactions() {
  if (!state.user) {
    document.getElementById('transactionsTableBody').innerHTML =
      '<tr><td colspan="8" class="empty-state">Sign in to view your executed transaction ledger.</td></tr>';
    return;
  }
  const sym = document.getElementById('txFilterSymbol').value;
  const side = document.getElementById('txFilterSide').value;
  const qs = new URLSearchParams({ action: 'transactions', symbol: sym, side });
  try {
    const res = await apiFetch(`api/portfolio.php?${qs.toString()}`);
    state.transactions = res.transactions || [];
    renderTransactionsTable();
  } catch (e) {
    showToast(e.message, 'error');
  }
}

async function refreshLeaderboard() {
  try {
    const res = await apiFetch('api/leaderboard.php');
    state.leaderboard = res.leaderboard || [];
    const me = state.leaderboard.find((x) => x.is_current_user);
    document.getElementById('navRankPill').textContent = me ? `#${me.rank}` : '#--';
    if (state.activeView === 'leaderboard') {
      renderLeaderboardView();
    }
  } catch (e) {
    console.warn('Leaderboard error:', e.message);
  }
}

// ==================== RENDERERS ====================
function renderUserMenu() {
  const u = state.user;
  if (u) {
    document.getElementById('userDisplayName').textContent = u.display_name.split(' ')[0];
    document.getElementById('userAvatar').textContent = u.display_name.charAt(0).toUpperCase();
    document.getElementById('userAvatar').style.background = u.avatar_color || '#2563eb';
    document.getElementById('ddFullName').textContent = u.display_name;
    document.getElementById('ddEmail').textContent = `@${u.username} · ${u.email}`;
    document.getElementById('ddLogoutAction').classList.remove('hidden');
    document.getElementById('ddResetAction').classList.remove('hidden');
  } else {
    document.getElementById('userDisplayName').textContent = 'Sign In';
    document.getElementById('userAvatar').textContent = '?';
    document.getElementById('userAvatar').style.background = '#64748b';
    document.getElementById('ddFullName').textContent = 'Guest Mode';
    document.getElementById('ddEmail').textContent = 'Sign in or click Demo Trader';
    document.getElementById('ddLogoutAction').classList.add('hidden');
    document.getElementById('ddResetAction').classList.add('hidden');
    document.getElementById('topNetWorth').textContent = '$0.00';
    document.getElementById('topCash').textContent = '$0.00';
  }
}

function renderTickerTape() {
  const tape = document.getElementById('tickerTape');
  tape.innerHTML = state.stocks
    .map((s) => {
      const cls = s.change >= 0 ? 'up' : 'down';
      return `
        <div class="tape-item" data-sym="${s.symbol}">
          <span class="tape-sym">${s.symbol}</span>
          <span class="tape-price mono">${fmtMoney(s.current_price)}</span>
          <span class="mono ${cls}">${fmtSignedPct(s.change_pct)}</span>
        </div>`;
    })
    .join('');
}

function renderStockList(oldPrices = {}) {
  const listEl = document.getElementById('stockList');
  const q = state.searchQuery.toLowerCase();

  const filtered = state.stocks.filter((s) => {
    if (q && !s.symbol.toLowerCase().includes(q) && !s.company_name.toLowerCase().includes(q)) {
      return false;
    }
    if (state.marketFilter === 'WATCHLIST' && !s.in_watchlist) return false;
    if (state.marketFilter === 'GAINERS' && s.change < 0) return false;
    if (state.marketFilter === 'LOSERS' && s.change >= 0) return false;
    return true;
  });

  if (!filtered.length) {
    listEl.innerHTML = '<div class="empty-state">No matching stocks found</div>';
    return;
  }

  listEl.innerHTML = filtered
    .map((s) => {
      const cls = s.change >= 0 ? 'up' : 'down';
      const active = s.symbol === state.activeSymbol ? 'active' : '';
      const prev = oldPrices[s.symbol];
      let flash = '';
      if (prev !== undefined && s.current_price > prev) flash = 'flash-up';
      else if (prev !== undefined && s.current_price < prev) flash = 'flash-down';

      return `
        <div class="stock-row ${active} ${flash}" data-sym="${s.symbol}">
          <div class="sr-left">
            <div class="sr-sym-row">
              <span class="sr-sym">${s.symbol}</span>
              ${s.in_watchlist ? '<span class="sr-star">★</span>' : ''}
            </div>
            <div class="sr-name">${s.company_name}</div>
          </div>
          <div class="sr-right">
            <div class="sr-price mono">${fmtMoney(s.current_price)}</div>
            <span class="sr-pct mono ${cls}">${fmtSignedPct(s.change_pct)}</span>
          </div>
        </div>`;
    })
    .join('');
}

function renderActiveQuote(oldPrices = {}) {
  const s = getActiveStock();
  if (!s) return;

  document.getElementById('activeSymbol').textContent = s.symbol;
  document.getElementById('activeSector').textContent = s.sector;
  document.getElementById('activeCompany').textContent = s.company_name;
  document.getElementById('ticketSymbolTag').textContent = s.symbol;
  document.getElementById('posSymbol').textContent = s.symbol;

  const starBtn = document.getElementById('watchlistToggleBtn');
  starBtn.classList.toggle('starred', !!s.in_watchlist);

  const priceEl = document.getElementById('activePrice');
  priceEl.textContent = fmtMoney(s.current_price);
  const prev = oldPrices[s.symbol];
  priceEl.classList.remove('flash-up', 'flash-down');
  if (prev !== undefined && s.current_price > prev) {
    void priceEl.offsetWidth;
    priceEl.classList.add('flash-up');
  } else if (prev !== undefined && s.current_price < prev) {
    void priceEl.offsetWidth;
    priceEl.classList.add('flash-down');
  }

  const deltaEl = document.getElementById('activeDelta');
  const cls = s.change >= 0 ? 'up' : 'down';
  deltaEl.className = `price-delta mono ${cls}`;
  deltaEl.textContent = `${fmtSignedMoney(s.change)} (${fmtSignedPct(s.change_pct)}) Today`;

  document.getElementById('statOpen').textContent = fmtMoney(s.open_price);
  document.getElementById('statPrevClose').textContent = fmtMoney(s.prev_close);
  document.getElementById('statHigh').textContent = fmtMoney(s.day_high);
  document.getElementById('statLow').textContent = fmtMoney(s.day_low);
  document.getElementById('statVol').textContent = fmtCompact(s.volume);
  document.getElementById('statMcap').textContent = '$' + s.market_cap_b.toFixed(1) + 'B';
}

function renderOrderBook() {
  const s = getActiveStock();
  if (!s) return;
  const mid = s.current_price;
  const spread = Math.max(0.01, Number((mid * 0.0003).toFixed(2)));
  document.getElementById('spreadTag').textContent = `Spread: ${fmtMoney(spread)}`;

  const bidsEl = document.getElementById('obBids');
  const asksEl = document.getElementById('obAsks');

  const levels = 6;
  let bidRows = '';
  let askRows = '';
  const seed = Math.floor(mid * 100);

  for (let i = 0; i < levels; i++) {
    const step = Math.max(0.01, Number((spread * (i + 1) * 0.8).toFixed(2)));
    const bidP = (mid - step).toFixed(2);
    const askP = (mid + step).toFixed(2);
    const bidQty = 80 + ((seed * (i + 3) * 17) % 620);
    const askQty = 80 + ((seed * (i + 5) * 23) % 620);
    const bidW = Math.min(100, Math.round((bidQty / 700) * 100));
    const askW = Math.min(100, Math.round((askQty / 700) * 100));

    bidRows += `
      <div class="ob-row mono" data-ob-price="${bidP}" title="Click to set Limit Price">
        <div class="ob-bar bid" style="width:${bidW}%"></div>
        <span>${bidQty}</span>
        <span class="up">${bidP}</span>
      </div>`;
    askRows += `
      <div class="ob-row mono" data-ob-price="${askP}" title="Click to set Limit Price">
        <div class="ob-bar ask" style="width:${askW}%"></div>
        <span class="down">${askP}</span>
        <span>${askQty}</span>
      </div>`;
  }
  bidsEl.innerHTML = bidRows;
  asksEl.innerHTML = askRows;
}

function renderNewsFeed() {
  const el = document.getElementById('newsFeed');
  if (!state.news.length) {
    el.innerHTML = '<div class="empty-state">No market headlines yet</div>';
    return;
  }
  el.innerHTML = state.news
    .map(
      (n) => `
      <div class="news-item" data-sym="${n.symbol || ''}">
        <div class="news-meta">
          ${n.symbol ? `<span class="news-sym">${n.symbol}</span>` : ''}
          <span class="sent-badge ${n.sentiment}">${n.sentiment}</span>
        </div>
        <div class="news-headline">${n.headline}</div>
      </div>`
    )
    .join('');
}

function updateOrderEstimate() {
  const s = getActiveStock();
  if (!s) return;
  const qty = Math.max(0, parseInt(document.getElementById('orderQty').value || '0', 10));
  const targetInput = parseFloat(document.getElementById('targetPrice').value || '0');
  const execPrice = state.orderType === 'MARKET' ? s.current_price : (targetInput > 0 ? targetInput : s.current_price);
  const total = qty * execPrice;

  document.getElementById('estPrice').textContent = fmtMoney(execPrice);
  document.getElementById('estTotal').textContent = fmtMoney(total);
  document.getElementById('ticketCash').textContent = state.summary
    ? fmtMoney(state.summary.cash_balance)
    : '$0.00';

  const holding = getHoldingForSymbol(s.symbol);
  document.getElementById('positionHint').textContent = `Owned: ${holding ? holding.quantity : 0} sh`;

  const btn = document.getElementById('submitOrderBtn');
  btn.className = `submit-order-btn ${state.orderSide.toLowerCase()}`;
  btn.textContent =
    state.orderType === 'MARKET'
      ? `Place ${state.orderSide} Order · ${s.symbol}`
      : `Place ${state.orderType} ${state.orderSide} · ${s.symbol}`;
}

function renderMiniPosition() {
  const s = getActiveStock();
  const body = document.getElementById('miniPosBody');
  if (!s) return;
  const h = getHoldingForSymbol(s.symbol);
  if (!h) {
    body.innerHTML = '<span style="color:var(--text-muted)">No open position in ' + s.symbol + '</span>';
    return;
  }
  const cls = h.unrealized_pnl >= 0 ? 'up' : 'down';
  body.innerHTML = `
    <div><span style="color:var(--text-muted)">Qty:</span> <strong class="mono">${h.quantity}</strong></div>
    <div><span style="color:var(--text-muted)">Avg:</span> <strong class="mono">${fmtMoney(h.avg_buy_price)}</strong></div>
    <div><span style="color:var(--text-muted)">P&amp;L:</span> <strong class="mono ${cls}">${fmtSignedMoney(h.unrealized_pnl)} (${fmtSignedPct(h.unrealized_pct)})</strong></div>
  `;
}

function renderPendingOrders() {
  const el = document.getElementById('pendingOrdersList');
  const pending = state.orders.filter((o) => o.status === 'PENDING');
  document.getElementById('pendingCountTag').textContent = String(pending.length);

  if (!pending.length) {
    el.innerHTML = '<div class="empty-state">No open limit/stop orders</div>';
    return;
  }

  el.innerHTML = pending
    .map(
      (o) => `
      <div class="pending-item">
        <div>
          <div><span class="side-badge ${o.side}">${o.side}</span> <strong>${o.symbol}</strong> · ${o.order_type}</div>
          <div class="mono" style="color:var(--text-secondary);margin-top:3px">
            ${o.quantity} sh @ ${fmtMoney(o.target_price)} (Live ${fmtMoney(o.current_price)})
          </div>
        </div>
        <button class="cancel-ord-btn" data-cancel-id="${o.id}">Cancel</button>
      </div>`
    )
    .join('');
}

function renderPortfolioView() {
  if (!state.summary) return;
  const sm = state.summary;

  document.getElementById('pfNetWorth').textContent = fmtMoney(sm.net_worth);
  const retEl = document.getElementById('pfTotalReturn');
  retEl.className = `kpi-sub mono ${sm.total_return >= 0 ? 'up' : 'down'}`;
  retEl.textContent = `${fmtSignedMoney(sm.total_return)} (${fmtSignedPct(sm.total_return_pct)}) all-time`;

  document.getElementById('pfCash').textContent = fmtMoney(sm.cash_balance);
  document.getElementById('pfReserved').textContent = `Reserved in orders: ${fmtMoney(sm.reserved_cash)}`;
  document.getElementById('pfMarketValue').textContent = fmtMoney(sm.market_value);
  document.getElementById('pfPositionsCount').textContent = `${state.holdings.length} open positions`;

  const uEl = document.getElementById('pfUnrealized');
  uEl.className = `kpi-value mono ${sm.unrealized_pnl >= 0 ? 'up' : 'down'}`;
  uEl.textContent = fmtSignedMoney(sm.unrealized_pnl);

  const dEl = document.getElementById('pfDayPnl');
  dEl.className = `kpi-sub mono ${sm.day_pnl >= 0 ? 'up' : 'down'}`;
  dEl.textContent = `Today: ${fmtSignedMoney(sm.day_pnl)}`;

  const rEl = document.getElementById('pfRealized');
  rEl.className = `kpi-value mono ${sm.realized_pnl >= 0 ? 'up' : 'down'}`;
  rEl.textContent = fmtSignedMoney(sm.realized_pnl);

  const tbody = document.getElementById('holdingsTableBody');
  if (!state.holdings.length) {
    tbody.innerHTML = '<tr><td colspan="8" class="empty-state">You hold 100% cash. Buy stocks from the Trade Terminal to build your portfolio!</td></tr>';
  } else {
    tbody.innerHTML = state.holdings
      .map((h) => {
        const cls = h.unrealized_pnl >= 0 ? 'up' : 'down';
        return `
          <tr>
            <td><strong>${h.symbol}</strong><div style="font-size:0.72rem;color:var(--text-muted)">${h.company_name}</div></td>
            <td class="num mono">${h.quantity}</td>
            <td class="num mono">${fmtMoney(h.avg_buy_price)}</td>
            <td class="num mono">${fmtMoney(h.current_price)}</td>
            <td class="num mono"><strong>${fmtMoney(h.market_value)}</strong></td>
            <td class="num mono ${cls}">${fmtSignedMoney(h.unrealized_pnl)}<br><small>${fmtSignedPct(h.unrealized_pct)}</small></td>
            <td class="num mono">${h.weight_pct.toFixed(1)}%</td>
            <td class="num">
              <button class="table-action-btn" data-quick-trade="${h.symbol}" data-side="BUY">Buy</button>
              <button class="table-action-btn" data-quick-trade="${h.symbol}" data-side="SELL">Sell</button>
            </td>
          </tr>`;
      })
      .join('');
  }

  drawAllocationDonut('allocationChart', 'allocLegend', state.holdings, sm.cash_balance);
}

function populateTxSymbolFilter() {
  const sel = document.getElementById('txFilterSymbol');
  if (sel.options.length > 1 || !state.stocks.length) return;
  for (const s of state.stocks) {
    const opt = document.createElement('option');
    opt.value = s.symbol;
    opt.textContent = s.symbol;
    sel.appendChild(opt);
  }
}

function renderTransactionsTable() {
  const tbody = document.getElementById('transactionsTableBody');
  if (!state.transactions.length) {
    tbody.innerHTML = '<tr><td colspan="8" class="empty-state">No executed trades match the current filters.</td></tr>';
    return;
  }
  tbody.innerHTML = state.transactions
    .map((t) => {
      let pnlCell = '<span style="color:var(--text-muted)">—</span>';
      if (t.realized_pnl !== null) {
        const cls = t.realized_pnl >= 0 ? 'up' : 'down';
        pnlCell = `<span class="mono ${cls}">${fmtSignedMoney(t.realized_pnl)}</span>`;
      }
      return `
        <tr>
          <td class="mono" style="font-size:0.77rem">${t.executed_at}</td>
          <td><strong>${t.symbol}</strong></td>
          <td><span class="side-badge ${t.side}">${t.side}</span></td>
          <td>${t.order_type}</td>
          <td class="num mono">${t.quantity}</td>
          <td class="num mono">${fmtMoney(t.price)}</td>
          <td class="num mono"><strong>${fmtMoney(t.total_amount)}</strong></td>
          <td class="num">${pnlCell}</td>
        </tr>`;
    })
    .join('');
}

function renderLeaderboardView() {
  const list = state.leaderboard;
  const podiumEl = document.getElementById('leaderboardPodium');
  const tbody = document.getElementById('leaderboardTableBody');
  const banner = document.getElementById('yourRankBanner');

  const me = list.find((x) => x.is_current_user);
  banner.textContent = me
    ? `Your Rank: #${me.rank} of ${list.length} · Return ${fmtSignedPct(me.return_pct)}`
    : 'Sign in to compete on the leaderboard';

  const medals = ['🥇', '🥈', '🥉'];
  podiumEl.innerHTML = list
    .slice(0, 3)
    .map((e, i) => {
      const cls = e.return_pct >= 0 ? 'up' : 'down';
      return `
        <div class="podium-card rank-${i + 1}">
          <div>
            <div style="font-size:0.75rem;color:var(--text-muted)">${medals[i]} Rank #${e.rank}</div>
            <div style="font-weight:800;font-size:1.02rem;margin:2px 0">${e.display_name}</div>
            <div style="font-size:0.75rem;color:var(--text-secondary)">Top: <strong>${e.top_symbol}</strong> · ${e.trade_count} trades</div>
          </div>
          <div style="text-align:right">
            <div class="mono" style="font-weight:800;font-size:1.1rem">${fmtMoney(e.net_worth)}</div>
            <div class="mono ${cls}" style="font-size:0.8rem;font-weight:700">${fmtSignedPct(e.return_pct)}</div>
          </div>
        </div>`;
    })
    .join('');

  tbody.innerHTML = list
    .map((e) => {
      const cls = e.total_return >= 0 ? 'up' : 'down';
      return `
        <tr class="${e.is_current_user ? 'me-row' : ''}">
          <td class="mono"><strong>#${e.rank}</strong></td>
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <span class="avatar-dot" style="background:${e.avatar_color}">${e.display_name.charAt(0).toUpperCase()}</span>
              <div>
                <strong>${e.display_name}</strong> ${e.is_current_user ? '<span class="brand-badge">YOU</span>' : ''}
                <div style="font-size:0.72rem;color:var(--text-muted)">@${e.username}</div>
              </div>
            </div>
          </td>
          <td class="num mono"><strong>${fmtMoney(e.net_worth)}</strong></td>
          <td class="num mono ${cls}">${fmtSignedMoney(e.total_return)} (${fmtSignedPct(e.return_pct)})</td>
          <td class="num mono">${fmtMoney(e.holdings_value)}</td>
          <td class="num mono">${fmtMoney(e.cash_balance)}</td>
          <td class="num"><strong>${e.top_symbol}</strong></td>
          <td class="num mono">${e.trade_count}</td>
        </tr>`;
    })
    .join('');
}

// ==================== EVENT BINDINGS ====================
function bindUIEvents() {
  // Navigation tabs
  document.querySelectorAll('.nav-tab').forEach((btn) => {
    btn.addEventListener('click', () => switchView(btn.dataset.view));
  });
  document.getElementById('brandHome').addEventListener('click', () => switchView('terminal'));

  // Theme toggle
  document.getElementById('themeToggleBtn').addEventListener('click', () => {
    const curr = document.documentElement.getAttribute('data-theme') || 'dark';
    applyTheme(curr === 'dark' ? 'light' : 'dark');
  });

  // Live tick pause/resume
  document.getElementById('toggleFeedBtn').addEventListener('click', () => {
    state.feedRunning = !state.feedRunning;
    document.getElementById('feedDot').classList.toggle('paused', !state.feedRunning);
    document.getElementById('feedLabel').textContent = state.feedRunning ? 'LIVE MARKET' : 'PAUSED';
    showToast(state.feedRunning ? 'Live price feed resumed' : 'Live price feed paused');
  });

  // Market screener search & filters
  document.getElementById('marketSearch').addEventListener('input', (e) => {
    state.searchQuery = e.target.value;
    renderStockList();
  });
  document.getElementById('marketFilters').addEventListener('click', (e) => {
    const btn = e.target.closest('.pill-btn');
    if (!btn) return;
    document.querySelectorAll('#marketFilters .pill-btn').forEach((b) => b.classList.remove('active'));
    btn.classList.add('active');
    state.marketFilter = btn.dataset.filter;
    renderStockList();
  });

  // Selecting stock from list, ticker tape, or news
  const selectStockHandler = (e) => {
    const el = e.target.closest('[data-sym]');
    if (!el || !el.dataset.sym) return;
    selectSymbol(el.dataset.sym);
  };
  document.getElementById('stockList').addEventListener('click', selectStockHandler);
  document.getElementById('tickerTape').addEventListener('click', selectStockHandler);
  document.getElementById('newsFeed').addEventListener('click', selectStockHandler);

  // Watchlist star toggle
  document.getElementById('watchlistToggleBtn').addEventListener('click', async () => {
    try {
      const res = await apiFetch('api/market.php?action=watchlist', {
        method: 'POST',
        body: JSON.stringify({ symbol: state.activeSymbol }),
      });
      showToast(
        res.in_watchlist ? `${res.symbol} added to Watchlist` : `${res.symbol} removed from Watchlist`,
        'info'
      );
      await refreshMarket(false);
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Chart toolbar controls
  document.getElementById('timeframeBtns').addEventListener('click', async (e) => {
    const btn = e.target.closest('.tf-btn');
    if (!btn) return;
    document.querySelectorAll('#timeframeBtns .tf-btn').forEach((b) => b.classList.remove('active'));
    btn.classList.add('active');
    state.activeTimeframe = btn.dataset.tf;
    await loadCandles();
  });

  document.getElementById('modeCandleBtn').addEventListener('click', () => {
    document.getElementById('modeCandleBtn').classList.add('active');
    document.getElementById('modeLineBtn').classList.remove('active');
    state.chart.setOptions({ mode: 'candle' });
  });
  document.getElementById('modeLineBtn').addEventListener('click', () => {
    document.getElementById('modeLineBtn').classList.add('active');
    document.getElementById('modeCandleBtn').classList.remove('active');
    state.chart.setOptions({ mode: 'line' });
  });
  document.getElementById('toggleSmaBtn').addEventListener('click', (e) => {
    const active = e.target.classList.toggle('active');
    state.chart.setOptions({ showSma: active });
  });
  document.getElementById('toggleVolBtn').addEventListener('click', (e) => {
    const active = e.target.classList.toggle('active');
    state.chart.setOptions({ showVol: active });
  });

  // Order book click fills Limit price
  const obClick = (e) => {
    const row = e.target.closest('[data-ob-price]');
    if (!row) return;
    setOrderType('LIMIT');
    document.getElementById('targetPrice').value = row.dataset.obPrice;
    updateOrderEstimate();
  };
  document.getElementById('obBids').addEventListener('click', obClick);
  document.getElementById('obAsks').addEventListener('click', obClick);

  // Order ticket controls
  document.getElementById('sideBuyBtn').addEventListener('click', () => setOrderSide('BUY'));
  document.getElementById('sideSellBtn').addEventListener('click', () => setOrderSide('SELL'));

  document.getElementById('orderTypeTabs').addEventListener('click', (e) => {
    const btn = e.target.closest('.otype-btn');
    if (!btn) return;
    setOrderType(btn.dataset.type);
  });

  document.getElementById('orderQty').addEventListener('input', updateOrderEstimate);
  document.getElementById('targetPrice').addEventListener('input', updateOrderEstimate);

  document.getElementById('fillCurrentPriceBtn').addEventListener('click', () => {
    const s = getActiveStock();
    if (s) {
      document.getElementById('targetPrice').value = s.current_price.toFixed(2);
      updateOrderEstimate();
    }
  });

  document.querySelectorAll('.qty-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      const val = chip.dataset.qty;
      const qtyInput = document.getElementById('orderQty');
      if (val === 'MAX') {
        const s = getActiveStock();
        if (!s) return;
        if (state.orderSide === 'BUY') {
          const cash = state.summary ? state.summary.cash_balance : 0;
          const p = state.orderType === 'MARKET'
            ? s.current_price
            : (parseFloat(document.getElementById('targetPrice').value || '0') || s.current_price);
          qtyInput.value = Math.max(1, Math.floor(cash / Math.max(0.01, p)));
        } else {
          const h = getHoldingForSymbol(s.symbol);
          qtyInput.value = h ? h.quantity : 1;
        }
      } else {
        qtyInput.value = val;
      }
      updateOrderEstimate();
    });
  });

  // Submit Order
  document.getElementById('orderForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!state.user) {
      openAuthModal();
      return;
    }
    const payload = {
      symbol: state.activeSymbol,
      side: state.orderSide,
      order_type: state.orderType,
      quantity: parseInt(document.getElementById('orderQty').value || '0', 10),
      target_price: document.getElementById('targetPrice').value,
    };
    try {
      const res = await apiFetch('api/trade.php?action=execute', {
        method: 'POST',
        body: JSON.stringify(payload),
      });
      showToast(res.message, 'success');
      await Promise.all([refreshPortfolio(), refreshOrders(), refreshLeaderboard()]);
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Cancel pending order
  document.getElementById('pendingOrdersList').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-cancel-id]');
    if (!btn) return;
    try {
      await apiFetch('api/trade.php?action=cancel', {
        method: 'POST',
        body: JSON.stringify({ order_id: parseInt(btn.dataset.cancelId, 10) }),
      });
      showToast('Pending order cancelled', 'info');
      await Promise.all([refreshPortfolio(), refreshOrders()]);
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Quick trade from Portfolio table
  document.getElementById('holdingsTableBody').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-quick-trade]');
    if (!btn) return;
    selectSymbol(btn.dataset.quickTrade);
    setOrderSide(btn.dataset.side);
    switchView('terminal');
  });

  // Transactions filters & CSV export
  document.getElementById('txFilterSymbol').addEventListener('change', refreshTransactions);
  document.getElementById('txFilterSide').addEventListener('change', refreshTransactions);
  document.getElementById('exportCsvBtn').addEventListener('click', exportTransactionsCsv);

  // Wallet Deposit / Withdraw modal
  let activeWalletType = 'DEPOSIT';
  const walletModal = document.getElementById('walletModal');
  document.getElementById('openWalletBtn').addEventListener('click', async () => {
    if (!state.user) { openAuthModal(); return; }
    walletModal.classList.remove('hidden');
    await loadWalletHistoryMini();
  });
  document.getElementById('closeWalletModal').addEventListener('click', () => walletModal.classList.add('hidden'));
  document.querySelectorAll('#walletTypeTabs .auth-tab').forEach((tab) => {
    tab.addEventListener('click', () => {
      document.querySelectorAll('#walletTypeTabs .auth-tab').forEach((t) => t.classList.remove('active'));
      tab.classList.add('active');
      activeWalletType = tab.dataset.wtype;
      document.getElementById('walletSubmitBtn').textContent =
        activeWalletType === 'DEPOSIT' ? 'Confirm Deposit' : 'Confirm Withdrawal';
    });
  });
  document.getElementById('walletForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiFetch('api/wallet.php?action=submit', {
        method: 'POST',
        body: JSON.stringify({
          type: activeWalletType,
          amount: parseFloat(document.getElementById('walletAmount').value || '0'),
          method: document.getElementById('walletMethod').value,
          mode: document.getElementById('walletMode').value,
          note: document.getElementById('walletNote').value,
        }),
      });
      showToast(res.message, 'success');
      document.getElementById('walletNote').value = '';
      await Promise.all([loadWalletHistoryMini(), refreshPortfolio(), refreshLeaderboard()]);
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // User dropdown & Auth modal
  const userDropdown = document.getElementById('userDropdown');
  document.getElementById('userBtn').addEventListener('click', (e) => {
    e.stopPropagation();
    userDropdown.classList.toggle('hidden');
  });
  document.addEventListener('click', () => userDropdown.classList.add('hidden'));

  document.getElementById('ddAuthAction').addEventListener('click', openAuthModal);
  document.getElementById('closeAuthModal').addEventListener('click', closeAuthModal);
  document.getElementById('ddDemoAction').addEventListener('click', loginAsDemo);
  document.getElementById('modalDemoBtn').addEventListener('click', loginAsDemo);

  document.getElementById('ddLogoutAction').addEventListener('click', async () => {
    await apiFetch('api/auth.php?action=logout', { method: 'POST' });
    state.user = null;
    state.summary = null;
    state.holdings = [];
    state.orders = [];
    renderUserMenu();
    renderMiniPosition();
    renderPendingOrders();
    showToast('Signed out of ApexTrade Pro');
  });

  document.getElementById('ddResetAction').addEventListener('click', async () => {
    if (!confirm('Reset your paper account back to $100,000.00 cash and clear holdings/history?')) return;
    try {
      const res = await apiFetch('api/auth.php?action=reset_account', { method: 'POST' });
      state.user = res.user;
      showToast(res.message, 'success');
      await Promise.all([refreshPortfolio(), refreshOrders(), refreshLeaderboard()]);
      if (state.activeView === 'transactions') await refreshTransactions();
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  document.querySelectorAll('.auth-tab').forEach((tab) => {
    tab.addEventListener('click', () => {
      document.querySelectorAll('.auth-tab').forEach((t) => t.classList.remove('active'));
      tab.classList.add('active');
      const mode = tab.dataset.auth;
      document.getElementById('loginForm').classList.toggle('hidden', mode !== 'login');
      document.getElementById('registerForm').classList.toggle('hidden', mode !== 'register');
      document.getElementById('authError').classList.add('hidden');
    });
  });

  document.getElementById('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    await submitAuth('login', {
      identity: document.getElementById('loginIdentity').value,
      password: document.getElementById('loginPassword').value,
    });
  });

  document.getElementById('registerForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    await submitAuth('register', {
      display_name: document.getElementById('regDisplayName').value,
      username: document.getElementById('regUsername').value,
      email: document.getElementById('regEmail').value,
      password: document.getElementById('regPassword').value,
    });
  });
}

// ==================== VIEW & STATE ACTIONS ====================
function switchView(viewName) {
  state.activeView = viewName;
  document.querySelectorAll('.nav-tab').forEach((b) => b.classList.toggle('active', b.dataset.view === viewName));
  document.querySelectorAll('.view').forEach((v) => v.classList.toggle('active', v.id === `view-${viewName}`));

  if (viewName === 'terminal') state.chart.draw();
  if (viewName === 'portfolio') refreshPortfolio();
  if (viewName === 'transactions') refreshTransactions();
  if (viewName === 'leaderboard') refreshLeaderboard();
}

function selectSymbol(symbol) {
  state.activeSymbol = symbol;
  renderStockList();
  renderActiveQuote();
  renderOrderBook();
  renderMiniPosition();
  const s = getActiveStock();
  if (s && state.orderType !== 'MARKET') {
    document.getElementById('targetPrice').value = s.current_price.toFixed(2);
  }
  updateOrderEstimate();
  loadCandles();
}

function setOrderSide(side) {
  state.orderSide = side;
  document.getElementById('sideBuyBtn').classList.toggle('active', side === 'BUY');
  document.getElementById('sideSellBtn').classList.toggle('active', side === 'SELL');
  updateOrderTypeHint();
  updateOrderEstimate();
}

function setOrderType(type) {
  state.orderType = type;
  document.querySelectorAll('#orderTypeTabs .otype-btn').forEach((b) =>
    b.classList.toggle('active', b.dataset.type === type)
  );
  const row = document.getElementById('targetPriceRow');
  row.classList.toggle('hidden', type === 'MARKET');
  if (type !== 'MARKET') {
    const s = getActiveStock();
    const input = document.getElementById('targetPrice');
    if (s && (!input.value || parseFloat(input.value) <= 0)) {
      input.value = s.current_price.toFixed(2);
    }
  }
  updateOrderTypeHint();
  updateOrderEstimate();
}

function updateOrderTypeHint() {
  const label = document.getElementById('targetPriceLabel');
  const hint = document.getElementById('orderTypeHint');
  if (state.orderType === 'LIMIT') {
    label.textContent = 'Limit Price ($)';
    hint.textContent =
      state.orderSide === 'BUY'
        ? 'Auto-executes when live price drops to or below Limit Price.'
        : 'Auto-executes when live price rises to or above Limit Price.';
  } else if (state.orderType === 'STOP') {
    label.textContent = 'Stop Trigger Price ($)';
    hint.textContent =
      state.orderSide === 'BUY'
        ? 'Breakout buy: triggers when live price rises to or above Stop Price.'
        : 'Stop-loss: triggers when live price falls to or below Stop Price.';
  }
}

function openAuthModal() {
  document.getElementById('authError').classList.add('hidden');
  document.getElementById('authModal').classList.remove('hidden');
}

function closeAuthModal() {
  document.getElementById('authModal').classList.add('hidden');
}

async function loginAsDemo() {
  try {
    const res = await apiFetch('api/auth.php?action=demo_login', { method: 'POST' });
    state.user = res.user;
    closeAuthModal();
    renderUserMenu();
    showToast(`Signed in as ${res.user.display_name}`, 'success');
    await Promise.all([refreshPortfolio(), refreshOrders(), refreshLeaderboard()]);
  } catch (err) {
    showToast(err.message, 'error');
  }
}

async function submitAuth(action, body) {
  const errEl = document.getElementById('authError');
  errEl.classList.add('hidden');
  try {
    const res = await apiFetch(`api/auth.php?action=${action}`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
    state.user = res.user;
    closeAuthModal();
    renderUserMenu();
    showToast(`Welcome, ${res.user.display_name}!`, 'success');
    await Promise.all([refreshMarket(false), refreshPortfolio(), refreshOrders(), refreshLeaderboard()]);
  } catch (err) {
    errEl.textContent = err.message;
    errEl.classList.remove('hidden');
  }
}

async function loadWalletHistoryMini() {
  const box = document.getElementById('walletHistoryMini');
  if (!box) return;
  try {
    const res = await apiFetch('api/wallet.php?action=list');
    const list = res.wallet_transactions || [];
    if (!list.length) {
      box.innerHTML = '<div class="empty-state" style="padding:10px">No deposits or withdrawals yet</div>';
      return;
    }
    box.innerHTML = list.slice(0, 8).map((w) => {
      const cls = w.type === 'DEPOSIT' ? 'up' : 'down';
      const sign = w.type === 'DEPOSIT' ? '+' : '-';
      return `
        <div class="pending-item">
          <div>
            <strong>${w.type}</strong> · <span style="color:var(--text-muted)">${w.method}</span>
            <div style="font-size:0.7rem;color:var(--text-muted)">${w.created_at}</div>
          </div>
          <div style="text-align:right">
            <div class="mono ${cls}" style="font-weight:700">${sign}${fmtMoney(w.amount)}</div>
            <span class="status-badge ${w.status}">${w.status}</span>
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    box.innerHTML = `<div class="empty-state">${e.message}</div>`;
  }
}

function exportTransactionsCsv() {
  if (!state.transactions.length) {
    showToast('No transactions to export', 'info');
    return;
  }
  const headers = ['ID', 'Executed At', 'Symbol', 'Side', 'Order Type', 'Quantity', 'Price', 'Total Amount', 'Realized PnL'];
  const lines = [headers.join(',')];
  for (const t of state.transactions) {
    lines.push([
      t.id,
      `"${t.executed_at}"`,
      t.symbol,
      t.side,
      t.order_type,
      t.quantity,
      t.price,
      t.total_amount,
      t.realized_pnl ?? '',
    ].join(','));
  }
  const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `apextrade-transactions-${new Date().toISOString().slice(0, 10)}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}
