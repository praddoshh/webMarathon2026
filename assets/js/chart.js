/**
 * ApexTrade Pro — Custom High-DPI Financial Canvas Charts
 * Renders Candlestick / Area Charts with SMA-20, Volume Histogram & Interactive Crosshair,
 * plus Portfolio Capital Allocation Donut Chart.
 */

class MarketChart {
  constructor(canvasId, hudId) {
    this.canvas = document.getElementById(canvasId);
    this.hud = document.getElementById(hudId);
    this.ctx = this.canvas.getContext('2d');
    this.candles = [];
    this.mode = 'candle'; // 'candle' | 'line'
    this.showSma = true;
    this.showVol = true;
    this.hoverIdx = null;
    this.mousePos = null;

    this.bindEvents();
  }

  bindEvents() {
    this.canvas.addEventListener('mousemove', (e) => {
      const rect = this.canvas.getBoundingClientRect();
      this.mousePos = { x: e.clientX - rect.left, y: e.clientY - rect.top };
      this.draw();
    });
    this.canvas.addEventListener('mouseleave', () => {
      this.mousePos = null;
      this.hoverIdx = null;
      this.draw();
    });
    window.addEventListener('resize', () => this.draw());
  }

  setData(candles) {
    this.candles = candles || [];
    this.draw();
  }

  setOptions({ mode, showSma, showVol }) {
    if (mode !== undefined) this.mode = mode;
    if (showSma !== undefined) this.showSma = showSma;
    if (showVol !== undefined) this.showVol = showVol;
    this.draw();
  }

  draw() {
    const parent = this.canvas.parentElement;
    if (!parent) return;
    const dpr = window.devicePixelRatio || 1;
    const w = parent.clientWidth;
    const h = parent.clientHeight;
    if (w <= 0 || h <= 0) return;

    this.canvas.width = Math.floor(w * dpr);
    this.canvas.height = Math.floor(h * dpr);
    const ctx = this.ctx;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

    const isLight = document.documentElement.getAttribute('data-theme') === 'light';
    const gridColor = isLight ? 'rgba(148, 163, 184, 0.22)' : 'rgba(148, 163, 184, 0.1)';
    const textColor = isLight ? '#475569' : '#94a3b8';
    const upColor = '#10b981';
    const downColor = '#ef4444';
    const lineColor = '#3b82f6';
    const smaColor = '#f59e0b';

    ctx.clearRect(0, 0, w, h);

    if (!this.candles.length) {
      ctx.fillStyle = textColor;
      ctx.font = '13px Inter, sans-serif';
      ctx.fillText('Loading market candles...', w / 2 - 70, h / 2);
      return;
    }

    const pad = { top: 28, right: 66, bottom: 26, left: 12 };
    const plotW = w - pad.left - pad.right;
    const volH = this.showVol ? Math.floor((h - pad.top - pad.bottom) * 0.2) : 0;
    const priceH = (h - pad.top - pad.bottom) - volH - (this.showVol ? 8 : 0);

    // Price range
    let minP = Infinity;
    let maxP = -Infinity;
    let maxVol = 1;
    for (const c of this.candles) {
      if (c.low < minP) minP = c.low;
      if (c.high > maxP) maxP = c.high;
      if (c.volume > maxVol) maxVol = c.volume;
    }
    const pSpan = Math.max(0.05, maxP - minP);
    minP -= pSpan * 0.06;
    maxP += pSpan * 0.06;

    const yForPrice = (p) => pad.top + ((maxP - p) / (maxP - minP)) * priceH;
    const stepX = plotW / Math.max(1, this.candles.length);
    const barW = Math.max(2, Math.min(12, stepX * 0.65));

    // Grid lines & right Y-axis labels
    ctx.strokeStyle = gridColor;
    ctx.lineWidth = 1;
    ctx.font = '11px "JetBrains Mono", monospace';
    ctx.fillStyle = textColor;
    const gridRows = 5;
    for (let i = 0; i <= gridRows; i++) {
      const y = pad.top + (priceH / gridRows) * i;
      const pVal = maxP - ((maxP - minP) / gridRows) * i;
      ctx.beginPath();
      ctx.moveTo(pad.left, y);
      ctx.lineTo(w - pad.right, y);
      ctx.stroke();
      ctx.fillText('$' + pVal.toFixed(2), w - pad.right + 6, y + 4);
    }

    // X-axis time ticks
    const tickEvery = Math.max(1, Math.floor(this.candles.length / 6));
    for (let i = 0; i < this.candles.length; i += tickEvery) {
      const x = pad.left + i * stepX + stepX / 2;
      ctx.beginPath();
      ctx.moveTo(x, pad.top);
      ctx.lineTo(x, h - pad.bottom);
      ctx.stroke();
      ctx.fillText(this.candles[i].time, Math.max(4, x - 16), h - 7);
    }

    // Volume bars
    if (this.showVol) {
      const volBaseY = pad.top + priceH + 8 + volH;
      for (let i = 0; i < this.candles.length; i++) {
        const c = this.candles[i];
        const x = pad.left + i * stepX + (stepX - barW) / 2;
        const bh = Math.max(2, (c.volume / maxVol) * volH);
        ctx.fillStyle = c.close >= c.open ? 'rgba(16, 185, 129, 0.28)' : 'rgba(239, 68, 68, 0.28)';
        ctx.fillRect(x, volBaseY - bh, barW, bh);
      }
    }

    // Candles or Area Line
    if (this.mode === 'candle') {
      for (let i = 0; i < this.candles.length; i++) {
        const c = this.candles[i];
        const cx = pad.left + i * stepX + stepX / 2;
        const isUp = c.close >= c.open;
        const color = isUp ? upColor : downColor;

        const yHigh = yForPrice(c.high);
        const yLow = yForPrice(c.low);
        const yOpen = yForPrice(c.open);
        const yClose = yForPrice(c.close);

        ctx.strokeStyle = color;
        ctx.lineWidth = 1.3;
        ctx.beginPath();
        ctx.moveTo(cx, yHigh);
        ctx.lineTo(cx, yLow);
        ctx.stroke();

        const bodyTop = Math.min(yOpen, yClose);
        const bodyH = Math.max(2, Math.abs(yClose - yOpen));
        ctx.fillStyle = color;
        ctx.fillRect(cx - barW / 2, bodyTop, barW, bodyH);
      }
    } else {
      // Smooth Area Chart
      ctx.beginPath();
      for (let i = 0; i < this.candles.length; i++) {
        const cx = pad.left + i * stepX + stepX / 2;
        const cy = yForPrice(this.candles[i].close);
        if (i === 0) ctx.moveTo(cx, cy);
        else ctx.lineTo(cx, cy);
      }
      ctx.strokeStyle = lineColor;
      ctx.lineWidth = 2.2;
      ctx.stroke();

      const lastX = pad.left + (this.candles.length - 1) * stepX + stepX / 2;
      const firstX = pad.left + stepX / 2;
      ctx.lineTo(lastX, pad.top + priceH);
      ctx.lineTo(firstX, pad.top + priceH);
      ctx.closePath();
      const grad = ctx.createLinearGradient(0, pad.top, 0, pad.top + priceH);
      grad.addColorStop(0, 'rgba(59, 130, 246, 0.30)');
      grad.addColorStop(1, 'rgba(59, 130, 246, 0.01)');
      ctx.fillStyle = grad;
      ctx.fill();
    }

    // SMA 20 Overlay
    if (this.showSma && this.candles.length >= 5) {
      const period = 20;
      ctx.beginPath();
      let started = false;
      for (let i = 0; i < this.candles.length; i++) {
        const start = Math.max(0, i - period + 1);
        const slice = this.candles.slice(start, i + 1);
        const avg = slice.reduce((acc, item) => acc + item.close, 0) / slice.length;
        const cx = pad.left + i * stepX + stepX / 2;
        const cy = yForPrice(avg);
        if (!started) {
          ctx.moveTo(cx, cy);
          started = true;
        } else {
          ctx.lineTo(cx, cy);
        }
      }
      ctx.strokeStyle = smaColor;
      ctx.lineWidth = 1.6;
      ctx.stroke();
    }

    // Live Price Horizontal Dotted Marker
    const lastCandle = this.candles[this.candles.length - 1];
    const lastY = yForPrice(lastCandle.close);
    const liveColor = lastCandle.close >= this.candles[0].open ? upColor : downColor;
    ctx.save();
    ctx.setLineDash([4, 4]);
    ctx.strokeStyle = liveColor;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(pad.left, lastY);
    ctx.lineTo(w - pad.right, lastY);
    ctx.stroke();
    ctx.restore();

    ctx.fillStyle = liveColor;
    ctx.fillRect(w - pad.right + 2, lastY - 9, 62, 18);
    ctx.fillStyle = '#ffffff';
    ctx.font = 'bold 10px "JetBrains Mono", monospace';
    ctx.fillText('$' + lastCandle.close.toFixed(2), w - pad.right + 5, lastY + 3.5);

    // Interactive Hover Crosshair + HUD
    if (this.mousePos && this.mousePos.x >= pad.left && this.mousePos.x <= w - pad.right) {
      const idx = Math.min(
        this.candles.length - 1,
        Math.max(0, Math.floor((this.mousePos.x - pad.left) / stepX))
      );
      const hc = this.candles[idx];
      const hx = pad.left + idx * stepX + stepX / 2;

      ctx.save();
      ctx.setLineDash([3, 3]);
      ctx.strokeStyle = textColor;
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(hx, pad.top);
      ctx.lineTo(hx, h - pad.bottom);
      ctx.moveTo(pad.left, this.mousePos.y);
      ctx.lineTo(w - pad.right, this.mousePos.y);
      ctx.stroke();
      ctx.restore();

      if (this.hud) {
        const cls = hc.close >= hc.open ? 'up' : 'down';
        this.hud.innerHTML =
          `<span>${hc.time}</span> · ` +
          `O <b>$${hc.open.toFixed(2)}</b> ` +
          `H <b>$${hc.high.toFixed(2)}</b> ` +
          `L <b>$${hc.low.toFixed(2)}</b> ` +
          `C <b class="${cls}">$${hc.close.toFixed(2)}</b> · ` +
          `Vol <b>${hc.volume.toLocaleString()}</b>`;
      }
    } else if (this.hud) {
      const lc = lastCandle;
      const cls = lc.close >= lc.open ? 'up' : 'down';
      this.hud.innerHTML =
        `<span>Latest (${lc.time})</span> · ` +
        `O <b>$${lc.open.toFixed(2)}</b> ` +
        `H <b>$${lc.high.toFixed(2)}</b> ` +
        `L <b>$${lc.low.toFixed(2)}</b> ` +
        `C <b class="${cls}">$${lc.close.toFixed(2)}</b>` +
        (this.showSma ? ` · <span style="color:#f59e0b">SMA20</span>` : '');
    }
  }
}

/**
 * Renders the Capital Allocation Donut Chart on Portfolio tab.
 */
function drawAllocationDonut(canvasId, legendId, holdings, cashBalance) {
  const canvas = document.getElementById(canvasId);
  const legend = document.getElementById(legendId);
  if (!canvas || !legend) return;

  const ctx = canvas.getContext('2d');
  const dpr = window.devicePixelRatio || 1;
  const size = 220;
  canvas.width = size * dpr;
  canvas.height = size * dpr;
  canvas.style.width = size + 'px';
  canvas.style.height = size + 'px';
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

  const palette = ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#f97316'];
  const slices = holdings.slice(0, 6).map((h, i) => ({
    label: h.symbol,
    value: h.market_value,
    color: palette[i % palette.length],
  }));

  if (holdings.length > 6) {
    const rest = holdings.slice(6).reduce((s, h) => s + h.market_value, 0);
    slices.push({ label: 'Other', value: rest, color: '#64748b' });
  }
  if (cashBalance > 0) {
    slices.push({ label: 'Cash', value: cashBalance, color: '#334155' });
  }

  const total = slices.reduce((s, x) => s + x.value, 0) || 1;
  const cx = size / 2;
  const cy = size / 2;
  const rOuter = 94;
  const rInner = 62;

  ctx.clearRect(0, 0, size, size);
  let start = -Math.PI / 2;

  for (const s of slices) {
    const angle = (s.value / total) * Math.PI * 2;
    ctx.beginPath();
    ctx.arc(cx, cy, rOuter, start, start + angle);
    ctx.arc(cx, cy, rInner, start + angle, start, true);
    ctx.closePath();
    ctx.fillStyle = s.color;
    ctx.fill();
    start += angle;
  }

  const isLight = document.documentElement.getAttribute('data-theme') === 'light';
  ctx.fillStyle = isLight ? '#0f172a' : '#f1f5f9';
  ctx.font = 'bold 13px "JetBrains Mono", monospace';
  ctx.textAlign = 'center';
  ctx.fillText('$' + Math.round(total).toLocaleString(), cx, cy + 2);
  ctx.fillStyle = '#94a3b8';
  ctx.font = '10px Inter, sans-serif';
  ctx.fillText('TOTAL EQUITY', cx, cy + 16);

  legend.innerHTML = slices
    .map((s) => {
      const pct = ((s.value / total) * 100).toFixed(1);
      return `
        <div class="alloc-row">
          <div class="alloc-left">
            <span class="alloc-swatch" style="background:${s.color}"></span>
            <strong>${s.label}</strong>
          </div>
          <span class="mono">${pct}% · $${s.value.toLocaleString(undefined, { maximumFractionDigits: 0 })}</span>
        </div>`;
    })
    .join('');
}
