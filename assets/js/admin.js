/**
 * ApexTrade Pro — Admin & Database Operations Console Controller
 */

const admState = {
  data: null,
  activeTab: 'wallet',
};

const fmtMoney = (n) =>
  '$' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const fmtSignedMoney = (n) => {
  const v = Number(n || 0);
  return (v >= 0 ? '+' : '-') + fmtMoney(Math.abs(v));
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

function showToast(msg, type = 'info') {
  const stack = document.getElementById('toastStack');
  const el = document.createElement('div');
  el.className = `toast ${type}`;
  el.textContent = msg;
  stack.appendChild(el);
  setTimeout(() => el.remove(), 4000);
}

document.addEventListener('DOMContentLoaded', async () => {
  const theme = localStorage.getItem('apextrade_theme') || 'dark';
  document.documentElement.setAttribute('data-theme', theme);

  bindAdminEvents();
  await loadDashboard();
  setInterval(loadDashboard, 5000);
});

async function loadDashboard() {
  try {
    const res = await apiFetch('api/admin.php?action=dashboard');
    admState.data = res;
    renderKPIs();
    populateSelectors();
    renderWalletTable();
    renderExecutedTable();
    renderOrdersTable();
    renderUsersAndHoldings();
    renderStocksTable();
  } catch (err) {
    showToast(err.message, 'error');
  }
}

function renderKPIs() {
  const k = admState.data.kpis;
  document.getElementById('admAum').textContent = fmtMoney(k.total_aum);
  document.getElementById('admUsersCount').textContent = `${k.total_users} registered traders`;
  document.getElementById('admVolume').textContent = fmtMoney(k.trade_volume);
  document.getElementById('admTradesCount').textContent = `${k.executed_trades_count} filled executions`;
  document.getElementById('admDeposits').textContent = fmtMoney(k.total_deposits);
  document.getElementById('admWithdrawals').textContent = fmtMoney(k.total_withdrawals);
  document.getElementById('admPendingAll').textContent = String(k.pending_wallet_count + k.pending_orders_count);
  document.getElementById('admPendingSub').textContent =
    `${k.pending_wallet_count} wallet · ${k.pending_orders_count} orders`;
  document.getElementById('badgePendingWallet').textContent = String(k.pending_wallet_count);
  document.getElementById('badgePendingOrders').textContent = String(k.pending_orders_count);
}

function populateSelectors() {
  const userSel = document.getElementById('admWalletUser');
  if (userSel.options.length === 0 && admState.data.users.length) {
    userSel.innerHTML = admState.data.users
      .map((u) => `<option value="${u.id}">${u.display_name} (@${u.username}) — ${fmtMoney(u.cash_balance)}</option>`)
      .join('');
  }

  const stockSel = document.getElementById('admStockSym');
  if (stockSel.options.length === 0 && admState.data.stocks.length) {
    stockSel.innerHTML = admState.data.stocks
      .map((s) => `<option value="${s.symbol}">${s.symbol} — ${s.company_name}</option>`)
      .join('');
    document.getElementById('admStockPrice').value = Number(admState.data.stocks[0].current_price).toFixed(2);
  }
}

function renderWalletTable() {
  if (!admState.data) return;
  const q = document.getElementById('filterWalletUser').value.trim().toLowerCase();
  const typeFilter = document.getElementById('filterWalletType').value;
  const statusFilter = document.getElementById('filterWalletStatus').value;

  const rows = admState.data.wallet_transactions.filter((w) => {
    if (typeFilter && w.type !== typeFilter) return false;
    if (statusFilter && w.status !== statusFilter) return false;
    if (q) {
      const hay = `${w.display_name} ${w.username} ${w.method} ${w.note || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  const tbody = document.getElementById('admWalletTableBody');
  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="9" class="empty-state">No deposit/withdrawal records match filters</td></tr>';
    return;
  }

  tbody.innerHTML = rows
    .map((w) => {
      const cls = w.type === 'DEPOSIT' ? 'up' : 'down';
      const sign = w.type === 'DEPOSIT' ? '+' : '-';
      const actions =
        w.status === 'PENDING'
          ? `<button class="btn-approve" data-wallet-id="${w.id}" data-decision="APPROVE">Approve</button>
             <button class="btn-reject" data-wallet-id="${w.id}" data-decision="REJECT">Reject</button>`
          : `<span style="color:var(--text-muted);font-size:0.74rem">${w.processed_at || 'Settled'}</span>`;

      return `
        <tr>
          <td class="mono">#${w.id}</td>
          <td>
            <strong>${w.display_name}</strong>
            <div style="font-size:0.72rem;color:var(--text-muted)">@${w.username}</div>
          </td>
          <td><span class="side-badge ${w.type === 'DEPOSIT' ? 'BUY' : 'SELL'}">${w.type}</span></td>
          <td>
            <div>${w.method}</div>
            ${w.note ? `<div style="font-size:0.71rem;color:var(--text-muted)">${w.note}</div>` : ''}
          </td>
          <td class="num mono ${cls}"><strong>${sign}${fmtMoney(w.amount)}</strong></td>
          <td class="num mono">${w.balance_after !== null ? fmtMoney(w.balance_after) : '—'}</td>
          <td><span class="status-badge ${w.status}">${w.status}</span></td>
          <td class="mono" style="font-size:0.74rem">${w.created_at}</td>
          <td class="num">${actions}</td>
        </tr>`;
    })
    .join('');
}

function renderExecutedTable() {
  if (!admState.data) return;
  const q = document.getElementById('filterExecSearch').value.trim().toLowerCase();
  const side = document.getElementById('filterExecSide').value;

  const rows = admState.data.transactions.filter((t) => {
    if (side && t.side !== side) return false;
    if (q && !`${t.username} ${t.display_name} ${t.symbol}`.toLowerCase().includes(q)) return false;
    return true;
  });

  const tbody = document.getElementById('admExecTableBody');
  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="10" class="empty-state">No executed orders found</td></tr>';
    return;
  }

  tbody.innerHTML = rows
    .map((t) => {
      let pnlHtml = '<span style="color:var(--text-muted)">—</span>';
      if (t.realized_pnl !== null) {
        const cls = t.realized_pnl >= 0 ? 'up' : 'down';
        pnlHtml = `<span class="mono ${cls}">${fmtSignedMoney(t.realized_pnl)}</span>`;
      }
      return `
        <tr>
          <td class="mono">#${t.id}</td>
          <td class="mono" style="font-size:0.75rem">${t.executed_at}</td>
          <td><strong>${t.display_name}</strong><div style="font-size:0.71rem;color:var(--text-muted)">@${t.username}</div></td>
          <td><strong>${t.symbol}</strong></td>
          <td><span class="side-badge ${t.side}">${t.side}</span></td>
          <td>${t.order_type}</td>
          <td class="num mono">${t.quantity}</td>
          <td class="num mono">${fmtMoney(t.price)}</td>
          <td class="num mono"><strong>${fmtMoney(t.total_amount)}</strong></td>
          <td class="num">${pnlHtml}</td>
        </tr>`;
    })
    .join('');
}

function renderOrdersTable() {
  if (!admState.data) return;
  const statusFilter = document.getElementById('filterOrderStatus').value;
  const rows = admState.data.orders.filter((o) => !statusFilter || o.status === statusFilter);

  const tbody = document.getElementById('admOrdersTableBody');
  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="10" class="empty-state">No orders in this status</td></tr>';
    return;
  }

  tbody.innerHTML = rows
    .map((o) => {
      const priceShown = o.executed_price !== null ? o.executed_price : o.target_price;
      const ops =
        o.status === 'PENDING'
          ? `<button class="btn-approve" data-order-id="${o.id}" data-op="FORCE_FILL">Fill Now</button>
             <button class="btn-reject" data-order-id="${o.id}" data-op="CANCEL">Cancel</button>`
          : `<span style="color:var(--text-muted);font-size:0.74rem">—</span>`;
      return `
        <tr>
          <td class="mono">#${o.id}</td>
          <td><strong>${o.display_name}</strong><div style="font-size:0.71rem;color:var(--text-muted)">@${o.username}</div></td>
          <td><strong>${o.symbol}</strong></td>
          <td><span class="side-badge ${o.side}">${o.side}</span> · ${o.order_type}</td>
          <td class="num mono">${o.quantity}</td>
          <td class="num mono">${priceShown !== null ? fmtMoney(priceShown) : 'MKT'}</td>
          <td class="num mono">${fmtMoney(o.current_price)}</td>
          <td><span class="status-badge ${o.status}">${o.status}</span></td>
          <td class="mono" style="font-size:0.74rem">${o.created_at}</td>
          <td class="num">${ops}</td>
        </tr>`;
    })
    .join('');
}

function renderUsersAndHoldings() {
  if (!admState.data) return;
  document.getElementById('admUsersTableBody').innerHTML = admState.data.users
    .map((u) => {
      const pnlCls = u.realized_pnl >= 0 ? 'up' : 'down';
      return `
        <tr>
          <td class="mono">#${u.id}</td>
          <td><strong>${u.display_name}</strong><div style="font-size:0.71rem;color:var(--text-muted)">@${u.username}</div></td>
          <td style="font-size:0.78rem">${u.email}</td>
          <td class="num mono">${fmtMoney(u.cash_balance)}</td>
          <td class="num mono">${fmtMoney(u.holdings_value)}</td>
          <td class="num mono"><strong>${fmtMoney(u.net_worth)}</strong></td>
          <td class="num mono ${pnlCls}">${fmtSignedMoney(u.realized_pnl)}</td>
          <td class="num mono">${u.trade_count}</td>
        </tr>`;
    })
    .join('');

  const hBody = document.getElementById('admHoldingsTableBody');
  if (!admState.data.holdings.length) {
    hBody.innerHTML = '<tr><td colspan="7" class="empty-state">No open holdings</td></tr>';
    return;
  }
  hBody.innerHTML = admState.data.holdings
    .map((h) => {
      const cls = Number(h.unrealized_pnl) >= 0 ? 'up' : 'down';
      return `
        <tr>
          <td><strong>${h.display_name}</strong> <span style="color:var(--text-muted)">@${h.username}</span></td>
          <td><strong>${h.symbol}</strong></td>
          <td class="num mono">${h.quantity}</td>
          <td class="num mono">${fmtMoney(h.avg_buy_price)}</td>
          <td class="num mono">${fmtMoney(h.current_price)}</td>
          <td class="num mono"><strong>${fmtMoney(h.market_value)}</strong></td>
          <td class="num mono ${cls}">${fmtSignedMoney(h.unrealized_pnl)}</td>
        </tr>`;
    })
    .join('');
}

function renderStocksTable() {
  if (!admState.data) return;
  document.getElementById('admStocksTableBody').innerHTML = admState.data.stocks
    .map(
      (s) => `
      <tr data-pick-stock="${s.symbol}" data-pick-price="${s.current_price}" style="cursor:pointer">
        <td><strong>${s.symbol}</strong></td>
        <td>${s.company_name}</td>
        <td><span class="sector-badge">${s.sector}</span></td>
        <td class="num mono"><strong>${fmtMoney(s.current_price)}</strong></td>
        <td class="num mono">${fmtMoney(s.prev_close)}</td>
        <td class="num mono">${Number(s.volume).toLocaleString()}</td>
      </tr>`
    )
    .join('');
}

function bindAdminEvents() {
  document.querySelectorAll('[data-atab]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const tab = btn.dataset.atab;
      admState.activeTab = tab;
      document.querySelectorAll('[data-atab]').forEach((b) => b.classList.toggle('active', b.dataset.atab === tab));
      document.querySelectorAll('.view').forEach((v) => v.classList.toggle('active', v.id === `atab-${tab}`));
    });
  });

  document.getElementById('refreshAdminBtn').addEventListener('click', loadDashboard);

  // Filters
  ['filterWalletUser', 'filterWalletType', 'filterWalletStatus'].forEach((id) =>
    document.getElementById(id).addEventListener('input', renderWalletTable)
  );
  ['filterExecSearch', 'filterExecSide'].forEach((id) =>
    document.getElementById(id).addEventListener('input', renderExecutedTable)
  );
  document.getElementById('filterOrderStatus').addEventListener('change', renderOrdersTable);

  // Direct Admin Deposit / Withdrawal
  document.getElementById('adminWalletForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiFetch('api/admin.php?action=admin_wallet_adjust', {
        method: 'POST',
        body: JSON.stringify({
          user_id: parseInt(document.getElementById('admWalletUser').value, 10),
          type: document.getElementById('admWalletType').value,
          amount: parseFloat(document.getElementById('admWalletAmount').value || '0'),
          method: document.getElementById('admWalletMethod').value,
          note: document.getElementById('admWalletNote').value,
        }),
      });
      showToast(res.message, 'success');
      document.getElementById('admWalletNote').value = '';
      document.getElementById('admWalletUser').innerHTML = '';
      await loadDashboard();
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Approve / Reject pending wallet request
  document.getElementById('admWalletTableBody').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-wallet-id]');
    if (!btn) return;
    try {
      const res = await apiFetch('api/admin.php?action=process_wallet', {
        method: 'POST',
        body: JSON.stringify({
          id: parseInt(btn.dataset.walletId, 10),
          decision: btn.dataset.decision,
        }),
      });
      showToast(res.message, 'success');
      document.getElementById('admWalletUser').innerHTML = '';
      await loadDashboard();
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Force Fill / Cancel pending orders
  document.getElementById('admOrdersTableBody').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-order-id]');
    if (!btn) return;
    try {
      const res = await apiFetch('api/admin.php?action=admin_order_action', {
        method: 'POST',
        body: JSON.stringify({
          order_id: parseInt(btn.dataset.orderId, 10),
          op: btn.dataset.op,
        }),
      });
      showToast(res.message, 'success');
      await loadDashboard();
    } catch (err) {
      showToast(err.message, 'error');
    }
  });

  // Stock editor click-to-load & save
  document.getElementById('admStocksTableBody').addEventListener('click', (e) => {
    const row = e.target.closest('[data-pick-stock]');
    if (!row) return;
    document.getElementById('admStockSym').value = row.dataset.pickStock;
    document.getElementById('admStockPrice').value = Number(row.dataset.pickPrice).toFixed(2);
  });

  document.getElementById('admMarketForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await apiFetch('api/admin.php?action=adjust_stock', {
        method: 'POST',
        body: JSON.stringify({
          symbol: document.getElementById('admStockSym').value,
          price: parseFloat(document.getElementById('admStockPrice').value || '0'),
          sentiment: document.getElementById('admNewsSentiment').value,
          headline: document.getElementById('admNewsHeadline').value,
        }),
      });
      showToast(res.message, 'success');
      document.getElementById('admNewsHeadline').value = '';
      await loadDashboard();
    } catch (err) {
      showToast(err.message, 'error');
    }
  });
}
