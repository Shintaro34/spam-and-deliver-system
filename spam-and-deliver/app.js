/* =========================================================
   Spam & Deliver – website (browser side)
   All data lives in MySQL. This file only shows pages and
   talks to api.php. The business rules are in inc/logic.php.

   Code map
     1. API helper ......... api(), loadState()
     2. Helpers ............ formatting, stock labels, toast, confirm
     3. Router
     4. Customer views ..... home, services, book, my bookings
     5. Admin .............. login, bookings, inventory, schedule,
                              staff (owner), account, tests
   ========================================================= */
'use strict';

/* ---------- 1. API helper ---------- */
const state = { services: [], slots: [], maxPerSlot: 3, blockedDates: [], lowStock: 5, today: '', me: null };
let csrf = '';

class ApiError extends Error {
  constructor(message, status, errors, data) { super(message); this.status = status; this.errors = errors || {}; this.data = data || {}; }
}

async function api(action, opts = {}, retried = false) {
  const { method = 'GET', body = null, query = {} } = opts;
  const url = 'api.php?' + new URLSearchParams({ action, ...query });
  const headers = { Accept: 'application/json' };
  const init = { method, headers, credentials: 'same-origin' };
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json';
    headers['X-CSRF-Token'] = csrf;
    init.body = JSON.stringify(body || {});
  }
  let res;
  try { res = await fetch(url, init); }
  catch (e) { throw new ApiError('Cannot reach the server. Is Apache (or the PHP server) running?', 0); }
  let data = null;
  try { data = await res.json(); } catch (e) { /* not JSON */ }
  if (!res.ok || !data || data.ok === false) {
    if (data && data.code === 'csrf' && !retried) { await loadState(); return api(action, opts, true); }
    throw new ApiError((data && data.error) || `Server error (${res.status})`, res.status, data && data.errors, data);
  }
  return data;
}

async function loadState() {
  const s = await api('state');
  csrf = s.csrf;
  Object.assign(state, { services: s.services, slots: s.slots, maxPerSlot: s.maxPerSlot, blockedDates: s.blockedDates, lowStock: s.lowStock, today: s.today, me: s.me });
}

/* ---------- 2. Helpers ---------- */
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const fmtDate = s => new Date(s + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' });
const getService = id => state.services.find(s => s.id === Number(id));
const isOwner = () => state.me && state.me.role === 'owner';

function stockInfo(s) {
  if (s.status === 'out') return { cls: 'out', label: 'Out of stock', pct: 0 };
  if (s.status === 'low') return { cls: 'low', label: `Only ${s.stock} left`, pct: Math.max(8, s.stock * 5) };
  return { cls: 'in', label: `${s.stock} in stock`, pct: Math.min(100, s.stock * 5) };
}

let toastTimer;
function toast(msg) {
  const t = $('#toast'); t.textContent = msg; t.classList.add('show');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
}

// Two-step confirmation: the first press asks, a second press within 4 s confirms.
let pendingConfirm = { msg: '', until: 0 };
function confirmTwice(msg) {
  const now = Date.now();
  if (pendingConfirm.msg === msg && now < pendingConfirm.until) { pendingConfirm = { msg: '', until: 0 }; return true; }
  pendingConfirm = { msg, until: now + 4000 };
  toast(msg + ' Press the same button again to confirm.');
  return false;
}

function showFatal(e) {
  const dbProblem = e.status === 503 || (e.data && e.data.setup);
  $('#app').innerHTML = `
    <div class="panel login" style="max-width:560px">
      <h2>${dbProblem ? 'The database is not ready' : 'Something went wrong'}</h2>
      <p>${esc(e.message)}</p>
      ${dbProblem ? `<ol class="hint">
        <li>Start <b>MySQL</b> (XAMPP Control Panel → Start).</li>
        <li>Open <a href="setup.php"><b>setup.php</b></a> once to create the database and the owner account.</li>
        <li>Check <code>inc/config.php</code> if your MySQL user or password is different.</li></ol>` : ''}
      <p><button class="btn" type="button" id="retry">Try again</button></p>
    </div>`;
  $('#retry').onclick = () => router();
}

/* ---------- 3. Router ---------- */
const routes = { home: viewHome, services: viewServices, book: viewBook, 'my-bookings': viewMyBookings, admin: viewAdmin };
const cleanHash = h => String(h || '').replace(/^#\/?/, '') || 'home';
let currentHash = cleanHash(location.hash);
let routeSeq = 0;

function navigate(target) {
  currentHash = cleanHash(target);
  try { history.replaceState(null, '', '#/' + currentHash); } catch (e) { /* ignore */ }
  router();
}
document.addEventListener('click', e => {
  const a = e.target.closest('a[href^="#/"]');
  if (!a) return;
  e.preventDefault();
  navigate(a.getAttribute('href'));
});
window.addEventListener('hashchange', () => { currentHash = cleanHash(location.hash); router(); });

async function router() {
  const my = ++routeSeq;
  const [path, query = ''] = currentHash.split('?');
  const params = new URLSearchParams(query);
  $$('nav a').forEach(a => a.classList.toggle('active', a.dataset.route === path));
  $('#nav').classList.remove('open');
  window.scrollTo(0, 0);
  $('#app').innerHTML = '<div class="empty">Loading…</div>';
  try { await loadState(); } catch (e) { if (my === routeSeq) showFatal(e); return; }
  if (my !== routeSeq) return;
  $('#app').innerHTML = '';
  (routes[path] || viewHome)(params);
}

/* ---------- 4. Customer views ---------- */
function serviceCard(s) {
  const st = stockInfo(s);
  return `
    <article class="card ${st.cls === 'out' ? 'is-out' : ''}">
      <div class="emoji">${esc(s.emoji || '📦')}</div>
      <h3>${esc(s.name)}</h3>
      <p>${esc(s.desc)}</p>
      <div class="stockbar ${st.cls}"><i style="width:${st.pct}%"></i></div>
      <div class="row">
        <span class="price">${money(s.price)}</span>
        <span class="badge ${st.cls}">${st.label}</span>
      </div>
      ${st.cls === 'out'
        ? '<button class="btn disabled" type="button" disabled>Unavailable</button>'
        : `<a class="btn" href="#/book?service=${s.id}">Book this</a>`}
    </article>`;
}

function viewHome() {
  $('#app').innerHTML = `
    <section class="hero">
      <div>
        <h1>Book your order online – no more back-and-forth messages.</h1>
        <p>See what's available, check live stock, pick a date and time, and reserve in minutes.</p>
        <p><a class="btn" href="#/book">Book now</a> &nbsp; <a class="btn secondary" href="#/services">View services</a></p>
      </div>
      <div class="art">🍽️</div>
    </section>

    <section class="steps">
      <div class="step"><b>1</b><h3>Choose a service</h3><p>Browse offers and see how many are still in stock.</p></div>
      <div class="step"><b>2</b><h3>Pick date &amp; time</h3><p>Only open slots are shown, so no double bookings.</p></div>
      <div class="step"><b>3</b><h3>Get confirmation</h3><p>Receive a reference code and track your booking anytime.</p></div>
    </section>

    <div class="section-title"><h2>Featured offers</h2><a href="#/services">See all →</a></div>
    <div class="grid">${state.services.slice(0, 3).map(serviceCard).join('') || '<div class="empty">No services yet.</div>'}</div>`;
}

function viewServices() {
  $('#app').innerHTML = `
    <h1>Our Services</h1>
    <div class="toolbar">
      <input id="q" type="search" placeholder="Search services…" aria-label="Search services">
      <select id="avail" aria-label="Filter by availability">
        <option value="all">All items</option>
        <option value="in">Available only</option>
        <option value="low">Low stock</option>
        <option value="out">Out of stock</option>
      </select>
    </div>
    <div class="grid" id="list"></div>`;
  const render = () => {
    const q = $('#q').value.toLowerCase(), f = $('#avail').value;
    const items = state.services.filter(s => {
      const matchQ = (s.name + ' ' + s.desc).toLowerCase().includes(q);
      const matchF = f === 'all' || (f === 'in' && s.status !== 'out') || s.status === f;
      return matchQ && matchF;
    });
    $('#list').innerHTML = items.length ? items.map(serviceCard).join('') : '<div class="empty">No services match your search.</div>';
  };
  $('#q').addEventListener('input', render); $('#avail').addEventListener('change', render); render();
}

function viewBook(params) {
  const preselect = Number(params.get('service'));
  const bookable = state.services.filter(s => s.stock > 0);

  $('#app').innerHTML = `
    <h1>Make a Booking</h1>
    <form class="panel" id="bookForm" novalidate>
      <div class="form-grid">
        <div><label for="name">Full name *</label><input id="name" autocomplete="name" maxlength="100"><div class="error" data-err="name"></div></div>
        <div><label for="phone">Phone number *</label><input id="phone" type="tel" autocomplete="tel" placeholder="09XXXXXXXXX" maxlength="15"><div class="error" data-err="phone"></div></div>
        <div class="full"><label for="email">Email *</label><input id="email" type="email" autocomplete="email" maxlength="120"><div class="error" data-err="email"></div></div>

        <div class="full">
          <label for="service">Service / item *</label>
          <select id="service">
            <option value="">Select a service…</option>
            ${state.services.map(s => `<option value="${s.id}" ${s.stock <= 0 ? 'disabled' : ''} ${s.id === preselect && s.stock > 0 ? 'selected' : ''}>
              ${esc(s.name)} – ${money(s.price)} (${stockInfo(s).label})</option>`).join('')}
          </select>
          <div class="hint" id="stockHint"></div>
          <div class="error" data-err="service"></div>
        </div>

        <div><label for="qty">Quantity *</label><input id="qty" type="number" min="1" value="1"><div class="error" data-err="qty"></div></div>
        <div><label for="date">Preferred date *</label><input id="date" type="date" min="${esc(state.today)}"><div class="error" data-err="date"></div></div>

        <div class="full">
          <label>Time slot *</label>
          <div class="slots" id="slots"><span class="hint">Pick a date to see available times.</span></div>
          <div class="error" data-err="time"></div>
        </div>

        <div class="full"><label for="notes">Notes (optional)</label><textarea id="notes" rows="3" maxlength="500" placeholder="Special requests, event details…"></textarea><div class="error" data-err="notes"></div></div>
      </div>

      <div class="summary" id="summary" hidden></div>
      <p style="margin-top:1.2rem"><button class="btn" type="submit" id="submitBtn" ${bookable.length ? '' : 'disabled'}>Submit booking</button></p>
      ${bookable.length ? '' : '<p class="error">All items are currently out of stock. Please check back later.</p>'}
    </form>`;

  let selectedTime = '';
  let slotInfo = null;
  let slotToken = 0;
  const f = id => $('#' + id);
  const setErr = (k, msg) => { const e = $(`[data-err="${k}"]`); if (e) e.textContent = msg || ''; };

  function updateSummary() {
    const s = getService(f('service').value), q = parseInt(f('qty').value, 10) || 0, box = f('summary');
    if (!s || q < 1) { box.hidden = true; return; }
    box.hidden = false;
    box.innerHTML = `<b>Order summary:</b> ${q} × ${esc(s.name)} = <b>${money(q * s.price)}</b>
      ${f('date').value && selectedTime ? `<br>${esc(fmtDate(f('date').value))} at ${esc(selectedTime)}` : ''}`;
  }

  function updateStockHint() {
    const s = getService(f('service').value);
    if (!s) { f('stockHint').textContent = ''; f('qty').removeAttribute('max'); updateSummary(); return; }
    f('qty').max = s.stock;
    if (parseInt(f('qty').value, 10) > s.stock) f('qty').value = s.stock;
    f('stockHint').innerHTML = `<span class="badge ${stockInfo(s).cls}">${stockInfo(s).label}</span>`;
    updateSummary();
  }

  function drawSlots() {
    const box = f('slots');
    if (!f('date').value) { box.innerHTML = '<span class="hint">Pick a date to see available times.</span>'; return; }
    if (!slotInfo) { box.innerHTML = '<span class="hint">Checking available times…</span>'; return; }
    if (slotInfo.closed) { selectedTime = ''; box.innerHTML = '<span class="error">Sorry, we are closed on this date. Please choose another day.</span>'; return; }
    if (!slotInfo.slots.length) { box.innerHTML = '<span class="hint">No time slots are set up yet.</span>'; return; }
    if (selectedTime && !slotInfo.slots.some(s => s.label === selectedTime && s.left > 0)) selectedTime = '';
    box.innerHTML = slotInfo.slots.map(s => `
      <button type="button" class="slot ${s.left <= 0 ? 'full' : ''} ${s.label === selectedTime ? 'selected' : ''}" data-time="${esc(s.label)}" ${s.left <= 0 ? 'disabled' : ''}>
        ${esc(s.label)}<small>${s.left <= 0 ? 'Full' : s.left + ' open'}</small></button>`).join('');
  }

  async function loadSlots() {
    const date = f('date').value, token = ++slotToken;
    slotInfo = null; drawSlots();
    if (!date) return;
    try {
      const r = await api('slots', { query: { date } });
      if (token !== slotToken) return;
      slotInfo = r;
    } catch (e) {
      if (token !== slotToken) return;
      f('slots').innerHTML = `<span class="error">${esc(e.message)}</span>`; return;
    }
    drawSlots(); updateSummary();
  }

  f('service').addEventListener('change', updateStockHint);
  f('qty').addEventListener('input', updateStockHint);
  f('date').addEventListener('change', () => { selectedTime = ''; loadSlots(); updateSummary(); });
  f('slots').addEventListener('click', e => {
    const b = e.target.closest('.slot'); if (!b || b.disabled) return;
    selectedTime = b.dataset.time; setErr('time'); drawSlots(); updateSummary();
  });

  f('bookForm').addEventListener('submit', async e => {
    e.preventDefault();
    ['name', 'phone', 'email', 'service', 'qty', 'date', 'time', 'notes'].forEach(k => setErr(k));
    const btn = f('submitBtn'); btn.disabled = true;
    try {
      const r = await api('book', { method: 'POST', body: {
        name: f('name').value.trim(), phone: f('phone').value.trim(), email: f('email').value.trim(),
        serviceId: f('service').value, qty: parseInt(f('qty').value, 10), date: f('date').value,
        time: selectedTime, notes: f('notes').value.trim() } });
      showConfirmation(r.booking);
    } catch (err) {
      btn.disabled = false;
      if (err.status === 422 && Object.keys(err.errors).length) {
        Object.entries(err.errors).forEach(([k, m]) => setErr(k, m));
        toast('Please fix the highlighted fields');
        try { await loadState(); } catch (x) { /* keep the form */ }
        updateStockHint(); loadSlots();
      } else toast(err.message);
    }
  });

  updateStockHint();
}

function showConfirmation(b) {
  $('#app').innerHTML = `
    <div class="panel confirm">
      <div class="tick">✅</div>
      <h2>Booking request submitted!</h2>
      <p>Keep your reference code. The business will confirm your booking shortly.</p>
      <div class="ref">${esc(b.ref)}</div>
      <div class="details">
        <div><span>Name</span><b>${esc(b.name)}</b></div>
        <div><span>Service</span><b>${esc(b.serviceName)} × ${b.qty}</b></div>
        <div><span>Date</span><b>${esc(fmtDate(b.date))}</b></div>
        <div><span>Time</span><b>${esc(b.time)}</b></div>
        <div><span>Total</span><b>${money(b.total)}</b></div>
        <div><span>Status</span><span class="badge pending">Pending</span></div>
      </div>
      <p style="margin-top:1.2rem"><a class="btn" href="#/my-bookings">View my bookings</a> <a class="btn secondary" href="#/home">Home</a></p>
    </div>`;
}

function viewMyBookings() {
  $('#app').innerHTML = `
    <h1>My Bookings</h1>
    <form class="panel" id="lookup" style="margin-bottom:1rem">
      <div class="form-grid">
        <div><label for="lkEmail">Email used when booking</label><input id="lkEmail" type="email" required></div>
        <div><label for="lkRef">Reference code (optional)</label><input id="lkRef" placeholder="SD-XXXXXX"></div>
      </div>
      <p><button class="btn" type="submit">Find bookings</button></p>
    </form>
    <div id="results"></div>`;

  let last = { email: '', ref: '' };
  async function search() {
    try {
      const r = await api('lookup', { method: 'POST', body: last });
      $('#results').innerHTML = r.bookings.length ? `
        <div class="table-wrap"><table>
          <thead><tr><th>Ref</th><th>Service</th><th>Qty</th><th>Date</th><th>Time</th><th>Total</th><th>Status</th><th></th></tr></thead>
          <tbody>${r.bookings.map(b => `<tr>
            <td><b>${esc(b.ref)}</b></td><td>${esc(b.serviceName)}</td><td>${b.qty}</td><td>${esc(fmtDate(b.date))}</td><td>${esc(b.time)}</td>
            <td>${money(b.total)}</td><td><span class="badge ${esc(b.status)}">${esc(b.status)}</span></td>
            <td>${b.status === 'pending' ? `<button class="btn red sm" type="button" data-cancel="${esc(b.ref)}">Cancel</button>` : ''}</td></tr>`).join('')}
          </tbody></table></div>` : '<div class="empty">No bookings found for that email.</div>';
    } catch (e) { toast(e.message); }
  }

  $('#lookup').addEventListener('submit', e => {
    e.preventDefault();
    last = { email: $('#lkEmail').value.trim(), ref: $('#lkRef').value.trim() };
    search();
  });
  $('#results').addEventListener('click', async e => {
    const ref = e.target.dataset.cancel; if (!ref) return;
    if (!confirmTwice('Cancel this booking?')) return;
    try { await api('cancel', { method: 'POST', body: { ref, email: last.email } }); toast('Booking cancelled'); }
    catch (err) { toast(err.message); }
    search();
  });
}

/* ---------- 5. Admin ---------- */
let adminTab = 'bookings';
let guideHidden = false;
let adminSeq = 0;
let lastResults = null;

function viewAdmin() {
  if (state.me) { renderAdmin(); return; }
  $('#app').innerHTML = `
    <form class="panel login" id="login">
      <h2>Staff login</h2>
      <p class="hint">For the owner and trusted staff only.</p>
      <label for="un">Username</label><input id="un" autocomplete="username" required autofocus>
      <label for="pw" style="margin-top:.8rem">Password</label><input id="pw" type="password" autocomplete="current-password" required>
      <div class="error" id="pwErr"></div>
      <p><button class="btn" type="submit">Log in</button></p>
    </form>`;
  $('#login').addEventListener('submit', async e => {
    e.preventDefault();
    $('#pwErr').textContent = '';
    try {
      const r = await api('login', { method: 'POST', body: { username: $('#un').value, password: $('#pw').value } });
      csrf = r.csrf; state.me = r.me; adminTab = 'bookings'; guideHidden = false;
      renderAdmin();
    } catch (err) { $('#pwErr').textContent = err.message; }
  });
}

// Run an admin action. Returns the response, or null after showing the error.
async function act(action, body, okMsg) {
  try {
    const r = await api(action, { method: 'POST', body });
    if (okMsg) toast(okMsg);
    return r;
  } catch (e) {
    if (e.status === 401) { state.me = null; toast('Please log in again.'); viewAdmin(); return null; }
    toast(e.message);
    return null;
  }
}

function adminTabs() {
  const tabs = { bookings: 'Bookings', inventory: 'Inventory', schedule: 'Schedule' };
  if (isOwner()) tabs.staff = 'Staff';
  tabs.account = 'My Account';
  tabs.quality = 'Tests & Traceability';
  return tabs;
}

async function renderAdmin() {
  const my = ++adminSeq;
  let bookings;
  try { [bookings] = await Promise.all([api('admin/bookings').then(r => r.bookings), loadState()]); }
  catch (e) {
    if (my !== adminSeq) return;
    if (e.status === 401) { state.me = null; viewAdmin(); return; }
    showFatal(e); return;
  }
  if (my !== adminSeq) return;
  if (!state.me) { viewAdmin(); return; }

  const tabs = adminTabs();
  if (!tabs[adminTab]) adminTab = 'bookings';
  const stats = {
    pending: bookings.filter(b => b.status === 'pending').length,
    confirmed: bookings.filter(b => b.status === 'confirmed').length,
    low: state.services.filter(s => s.status === 'low').length,
    out: state.services.filter(s => s.status === 'out').length,
    revenue: bookings.filter(b => b.status === 'confirmed').reduce((t, b) => t + b.total, 0)
  };

  $('#app').innerHTML = `
    <div class="section-title" style="margin-top:0"><h1>Admin Dashboard</h1>
      <span><small class="hint">${esc(state.me.fullName)} · ${esc(state.me.role)}</small> &nbsp;<button class="btn secondary sm" type="button" id="logout">Log out</button></span></div>
    ${guideHidden ? '' : `
    <div class="panel guide">
      <button class="guide-close" type="button" id="guideClose" title="Hide guide" aria-label="Hide guide">×</button>
      <h3>Admin guide</h3>
      <ol>
        <li><b>Bookings tab:</b> make a booking from the customer side, then confirm or cancel it here. Cancelling gives the stock back.</li>
        <li><b>Inventory tab:</b> change stock with +/− or by typing a number, and add, edit or delete a service.</li>
        <li><b>Schedule tab:</b> add or remove time slots, set the bookings per slot, and block a date.</li>
        ${isOwner() ? '<li><b>Staff tab:</b> add trusted staff, reset their passwords, or remove them.</li>' : ''}
        <li><b>Tests &amp; Traceability tab:</b> run the automated test cases, see which requirement each test proves, and load sample or reset demo data before a presentation.</li>
      </ol>
    </div>`}
    <div class="stats">
      <div class="stat"><b>${stats.pending}</b><span>Pending bookings</span></div>
      <div class="stat"><b>${stats.confirmed}</b><span>Confirmed</span></div>
      <div class="stat"><b>${stats.low}</b><span>Low-stock items</span></div>
      <div class="stat"><b>${stats.out}</b><span>Out of stock</span></div>
      <div class="stat"><b>${money(stats.revenue)}</b><span>Confirmed sales</span></div>
    </div>
    <div class="tabs">${Object.entries(tabs).map(([t, label]) => `<button class="tab ${adminTab === t ? 'active' : ''}" type="button" data-tab="${t}">${label}</button>`).join('')}</div>
    <div id="tabBody"></div>`;

  $('#logout').onclick = async () => {
    try { const r = await api('logout', { method: 'POST' }); csrf = r.csrf; } catch (e) { /* ignore */ }
    state.me = null; guideHidden = false; viewAdmin();
  };
  const gc = $('#guideClose'); if (gc) gc.onclick = () => { guideHidden = true; renderAdmin(); };
  $$('.tab').forEach(b => b.onclick = () => { adminTab = b.dataset.tab; renderAdmin(); });
  ({ bookings: adminBookings, inventory: adminInventory, schedule: adminSchedule, staff: adminStaff, account: adminAccount, quality: adminQuality })[adminTab]($('#tabBody'), bookings);
}

function adminBookings(root, bookings) {
  root.innerHTML = `
    <div class="toolbar">
      <input id="bq" type="search" placeholder="Search name, email or reference…" aria-label="Search bookings">
      <select id="bs" aria-label="Filter by status"><option value="all">All statuses</option><option>pending</option><option>confirmed</option><option>cancelled</option></select>
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Ref</th><th>Customer</th><th>Contact</th><th>Item</th><th>Qty</th><th>Date / Time</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody id="bbody"></tbody></table></div>`;

  const render = () => {
    const q = $('#bq').value.toLowerCase(), st = $('#bs').value;
    const rows = bookings.filter(b => (st === 'all' || b.status === st) && (b.name + b.email + b.ref).toLowerCase().includes(q));
    $('#bbody').innerHTML = rows.length ? rows.map(b => `<tr>
      <td><b>${esc(b.ref)}</b></td><td>${esc(b.name)}${b.notes ? `<br><small title="${esc(b.notes)}">📝 ${esc(b.notes.slice(0, 30))}${b.notes.length > 30 ? '…' : ''}</small>` : ''}</td>
      <td>${esc(b.phone)}<br><small>${esc(b.email)}</small></td><td>${esc(b.serviceName)}</td><td>${b.qty}</td>
      <td>${esc(fmtDate(b.date))}<br><small>${esc(b.time)}</small></td><td>${money(b.total)}</td>
      <td><span class="badge ${esc(b.status)}">${esc(b.status)}</span></td>
      <td><div class="actions">
        ${b.status !== 'confirmed' ? `<button class="btn green sm" type="button" data-a="confirmed" data-r="${esc(b.ref)}">${b.status === 'cancelled' ? 'Restore' : 'Confirm'}</button>` : ''}
        ${b.status !== 'cancelled' ? `<button class="btn red sm" type="button" data-a="cancelled" data-r="${esc(b.ref)}">Cancel</button>` : ''}
        ${isOwner() ? `<button class="btn secondary sm" type="button" data-a="delete" data-r="${esc(b.ref)}" title="Delete record">🗑</button>` : ''}
      </div></td></tr>`).join('') : '<tr><td colspan="9" class="empty">No bookings yet.</td></tr>';
  };
  $('#bq').oninput = render; $('#bs').onchange = render; render();

  $('#bbody').onclick = async e => {
    const btn = e.target.closest('button[data-a]'); if (!btn) return;
    const { a, r } = btn.dataset;
    let res;
    if (a === 'delete') {
      if (!confirmTwice('Delete this booking record permanently?')) return;
      res = await act('admin/booking_delete', { ref: r }, 'Booking deleted');
    } else res = await act('admin/booking_status', { ref: r, status: a }, 'Booking ' + a);
    if (res) renderAdmin();
  };
}

function adminInventory(root) {
  root.innerHTML = `
    <div class="table-wrap"><table>
      <thead><tr><th>Item</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>${state.services.map(s => { const st = stockInfo(s); return `<tr>
        <td>${esc(s.emoji)} <b>${esc(s.name)}</b></td><td>${money(s.price)}</td>
        <td><div class="stock-edit">
          <button class="btn secondary sm" type="button" data-adj="-1" data-id="${s.id}" aria-label="Remove one">−</button>
          <input type="number" min="0" value="${s.stock}" data-set="${s.id}" aria-label="Stock for ${esc(s.name)}">
          <button class="btn secondary sm" type="button" data-adj="1" data-id="${s.id}" aria-label="Add one">+</button></div></td>
        <td><span class="badge ${st.cls}">${st.label}</span></td>
        <td><div class="actions"><button class="btn secondary sm" type="button" data-edit="${s.id}">Edit</button>
        ${isOwner() ? `<button class="btn red sm" type="button" data-del="${s.id}">Delete</button>` : ''}</div></td></tr>`; }).join('')}
      </tbody></table></div>

    <form class="panel" id="svcForm" style="margin-top:1.2rem">
      <h3 id="formTitle">Add new service</h3>
      <input type="hidden" id="sid">
      <div class="form-grid">
        <div><label for="sname">Name *</label><input id="sname" required maxlength="100"></div>
        <div><label for="semoji">Emoji icon</label><input id="semoji" maxlength="8" placeholder="🍱"></div>
        <div><label for="sprice">Price (₱) *</label><input id="sprice" type="number" min="0" step="0.01" required></div>
        <div><label for="sstock">Stock quantity *</label><input id="sstock" type="number" min="0" step="1" required></div>
        <div class="full"><label for="sdesc">Description</label><textarea id="sdesc" rows="2" maxlength="500"></textarea></div>
      </div>
      <p><button class="btn" type="submit" id="saveBtn">Add service</button>
      <button class="btn secondary" type="button" id="resetBtn" hidden>Cancel edit</button></p>
    </form>`;

  root.onclick = async e => {
    const t = e.target.closest('button'); if (!t) return;
    if (t.dataset.adj) {
      if (await act('admin/service_stock', { id: +t.dataset.id, delta: +t.dataset.adj })) renderAdmin();
    } else if (t.dataset.del) {
      const s = getService(t.dataset.del);
      if (!confirmTwice(`Delete "${s.name}"?`)) return;
      if (await act('admin/service_delete', { id: s.id }, 'Service deleted')) renderAdmin();
    } else if (t.dataset.edit) {
      const s = getService(t.dataset.edit);
      $('#sid').value = s.id; $('#sname').value = s.name; $('#semoji').value = s.emoji || '';
      $('#sprice').value = s.price; $('#sstock').value = s.stock; $('#sdesc').value = s.desc;
      $('#formTitle').textContent = 'Edit service'; $('#saveBtn').textContent = 'Save changes'; $('#resetBtn').hidden = false;
      $('#svcForm').scrollIntoView({ behavior: 'smooth' });
    }
  };
  root.onchange = async e => {
    if (!e.target.dataset.set) return;
    if (await act('admin/service_stock', { id: +e.target.dataset.set, stock: e.target.value }, 'Stock updated')) renderAdmin(); else renderAdmin();
  };
  $('#resetBtn').onclick = renderAdmin;
  $('#svcForm').onsubmit = async e => {
    e.preventDefault();
    const id = $('#sid').value;
    const r = await act('admin/service_save', {
      id: id || null, name: $('#sname').value, emoji: $('#semoji').value, price: $('#sprice').value,
      stock: $('#sstock').value, desc: $('#sdesc').value }, id ? 'Service updated' : 'Service added');
    if (r) renderAdmin();
  };
}

function adminSchedule(root) {
  root.innerHTML = `
    <div class="panel">
      <h3>Time slots</h3>
      <div class="chips">${state.slots.map(t => `<span class="chip">${esc(t)}<button type="button" data-rm="${esc(t)}" title="Remove" aria-label="Remove ${esc(t)}">×</button></span>`).join('') || '<span class="hint">No slots set.</span>'}</div>
      <form id="slotForm" class="toolbar"><input id="newSlot" placeholder="e.g. 07:00 PM" maxlength="20" required aria-label="New time slot"><button class="btn sm" type="submit">Add slot</button></form>

      <h3 style="margin-top:1.5rem">Capacity</h3>
      <form id="capForm" class="toolbar"><div style="max-width:220px"><label for="cap">Max bookings per slot</label>
        <input id="cap" type="number" min="1" value="${state.maxPerSlot}"></div>
        <div style="align-self:end"><button class="btn sm" type="submit">Save</button></div></form>

      <h3 style="margin-top:1.5rem">Closed dates</h3>
      <div class="chips">${state.blockedDates.map(d => `<span class="chip">${esc(fmtDate(d))}<button type="button" data-rd="${esc(d)}" title="Remove" aria-label="Reopen ${esc(d)}">×</button></span>`).join('') || '<span class="hint">No closed dates.</span>'}</div>
      <form id="blockForm" class="toolbar"><input id="newBlock" type="date" min="${esc(state.today)}" required aria-label="Date to close"><button class="btn sm" type="submit">Block date</button></form>
    </div>`;

  root.onclick = async e => {
    const b = e.target.closest('button'); if (!b) return;
    if (b.dataset.rm !== undefined) { if (await act('admin/slot_remove', { label: b.dataset.rm })) renderAdmin(); }
    if (b.dataset.rd) { if (await act('admin/block_remove', { date: b.dataset.rd })) renderAdmin(); }
  };
  $('#slotForm').onsubmit = async e => { e.preventDefault(); if (await act('admin/slot_add', { label: $('#newSlot').value })) renderAdmin(); };
  $('#capForm').onsubmit = async e => { e.preventDefault(); if (await act('admin/capacity', { maxPerSlot: $('#cap').value }, 'Capacity saved')) renderAdmin(); };
  $('#blockForm').onsubmit = async e => { e.preventDefault(); if (await act('admin/block_add', { date: $('#newBlock').value })) renderAdmin(); };
}

async function adminStaff(root) {
  let users;
  try { users = (await api('owner/users')).users; } catch (e) { root.innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
  root.innerHTML = `
    <div class="table-wrap"><table>
      <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Reset password</th><th></th></tr></thead>
      <tbody>${users.map(u => `<tr>
        <td><b>${esc(u.fullName)}</b>${u.id === state.me.id ? ' <small class="hint">(you)</small>' : ''}</td><td>${esc(u.username)}</td>
        <td><span class="badge ${u.role === 'owner' ? 'confirmed' : 'pending'}">${esc(u.role)}</span></td>
        <td><div class="stock-edit"><input type="password" minlength="8" placeholder="New password" data-pw="${u.id}" style="width:150px;text-align:left" aria-label="New password for ${esc(u.username)}">
          <button class="btn secondary sm" type="button" data-setpw="${u.id}">Set</button></div></td>
        <td>${u.id === state.me.id ? '' : `<button class="btn red sm" type="button" data-deluser="${u.id}" data-name="${esc(u.fullName)}">Remove</button>`}</td></tr>`).join('')}
      </tbody></table></div>

    <form class="panel" id="userForm" style="margin-top:1.2rem" autocomplete="off">
      <h3>Add trusted staff</h3>
      <p class="hint">Staff can manage bookings, stock and the schedule. Only the owner can delete bookings and services, manage staff, or reset demo data.</p>
      <div class="form-grid">
        <div><label for="ufull">Full name *</label><input id="ufull" required maxlength="100"></div>
        <div><label for="uname">Username *</label><input id="uname" required pattern="[A-Za-z0-9_.]{3,30}" title="3 to 30 letters, numbers, dot or underscore"></div>
        <div class="full"><label for="upass">Password * (at least 8 characters)</label><input id="upass" type="password" minlength="8" required></div>
      </div>
      <p><button class="btn" type="submit">Add staff account</button></p>
    </form>`;

  root.onclick = async e => {
    const b = e.target.closest('button'); if (!b) return;
    if (b.dataset.setpw) {
      const pw = $(`[data-pw="${b.dataset.setpw}"]`).value;
      if (await act('owner/user_password', { id: +b.dataset.setpw, password: pw }, 'Password changed')) renderAdmin();
    } else if (b.dataset.deluser) {
      if (!confirmTwice(`Remove the account of ${b.dataset.name}?`)) return;
      if (await act('owner/user_delete', { id: +b.dataset.deluser }, 'Account removed')) renderAdmin();
    }
  };
  $('#userForm').onsubmit = async e => {
    e.preventDefault();
    if (await act('owner/user_add', { fullName: $('#ufull').value, username: $('#uname').value, password: $('#upass').value }, 'Staff account added')) renderAdmin();
  };
}

function adminAccount(root) {
  root.innerHTML = `
    <form class="panel" id="pwForm" style="max-width:480px" autocomplete="off">
      <h3>Change my password</h3>
      <p class="hint">Signed in as <b>${esc(state.me.username)}</b> (${esc(state.me.role)}).</p>
      <label for="pcur">Current password</label><input id="pcur" type="password" required>
      <label for="pnew" style="margin-top:.8rem">New password (at least 8 characters)</label><input id="pnew" type="password" minlength="8" required>
      <p><button class="btn" type="submit">Change password</button></p>
    </form>`;
  $('#pwForm').onsubmit = async e => {
    e.preventDefault();
    if (await act('account/password', { current: $('#pcur').value, new: $('#pnew').value }, 'Password changed')) { $('#pwForm').reset(); }
  };
}

async function adminQuality(root) {
  root.innerHTML = '<div class="empty">Loading…</div>';
  let q;
  try { q = await api('admin/quality'); } catch (e) { root.innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
  const res = lastResults, byId = res ? Object.fromEntries(res.list.map(r => [r.id, r])) : {};
  const passed = res ? res.list.filter(r => r.pass).length : 0;
  const badge = st => st === 'Pass' ? 'in' : st === 'Fail' ? 'out' : st === 'Manual' ? 'low' : '';
  const reqStatus = id => {
    if (!res) return '—';
    const mine = q.tests.filter(t => t.req.includes(id));
    if (!mine.length) return 'Manual';
    return mine.every(t => byId[t.id] && byId[t.id].pass) ? 'Pass' : 'Fail';
  };

  root.innerHTML = `
    <div class="panel" style="margin-bottom:1.2rem">
      <div class="section-title" style="margin:0 0 .6rem"><h3 style="margin:0">Automated test cases</h3>
        <button class="btn sm" type="button" id="runTests" ${q.sqlite ? '' : 'disabled'}>▶ Run all tests</button></div>
      <p class="hint">${esc(q.note || (q.sqlite ? 'The tests run on a temporary test database, so your real bookings and stock are not changed.' : 'The pdo_sqlite PHP extension is not enabled, so use the command line: php tools/run_tests.php'))}</p>
      <p>${res ? `<b>${passed} / ${res.list.length} passed</b> · last run ${esc(res.when)}` : '<span class="hint">Not run yet. Press "Run all tests".</span>'}</p>
      <div class="table-wrap"><table>
        <thead><tr><th>Test</th><th>Requirement</th><th>What it checks</th><th>Result</th></tr></thead>
        <tbody>${q.tests.map(t => { const r = byId[t.id]; const st = r ? (r.pass ? 'Pass' : 'Fail') : '—';
          return `<tr><td><b>${t.id}</b></td><td>${t.req.join(', ')}</td><td class="wrap">${esc(t.name)}${r && !r.pass ? `<br><small style="color:var(--bad)">${esc(r.detail)}</small>` : ''}</td>
          <td><span class="badge ${badge(st)}">${st}</span></td></tr>`; }).join('')}</tbody></table></div>
    </div>

    <div class="panel" style="margin-bottom:1.2rem">
      <h3>Manual test cases</h3>
      <div class="table-wrap"><table>
        <thead><tr><th>Test</th><th>Requirement</th><th>Steps and expected result</th></tr></thead>
        <tbody>${q.manual.map(t => `<tr><td><b>${t.id}</b></td><td>${t.req.join(', ')}</td><td class="wrap"><b>${esc(t.name)}.</b> ${esc(t.steps)}</td></tr>`).join('')}</tbody></table></div>
    </div>

    <div class="panel" style="margin-bottom:1.2rem">
      <h3>Traceability matrix</h3>
      <p class="hint">Requirement → screen → design component → code → test → result.</p>
      <div class="table-wrap"><table>
        <thead><tr><th>Req ID</th><th>Requirement</th><th>Screen</th><th>Design component</th><th>Code location</th><th>Tests</th><th>Result</th></tr></thead>
        <tbody>${q.requirements.map(r => { const ids = [...q.tests, ...q.manual].filter(t => t.req.includes(r.id)).map(t => t.id).join(', '); const st = reqStatus(r.id);
          return `<tr><td><b>${r.id}</b></td><td class="wrap">${esc(r.text)}</td><td class="wrap">${esc(r.screen)}</td><td>${esc(r.component)}</td><td class="wrap"><code>${esc(r.code)}</code></td><td class="wrap">${ids}</td>
          <td><span class="badge ${badge(st)}">${st}</span></td></tr>`; }).join('')}</tbody></table></div>
    </div>

    <div class="panel" style="margin-bottom:1.2rem">
      <h3>Known limitations</h3>
      <ul>
        <li>Runs on one computer (localhost) for the demo. Putting it online needs hosting, HTTPS and a stronger backup plan.</li>
        <li>Confirmation is shown on screen only. No email or SMS is sent.</li>
        <li>Anyone with a customer's email address can see that customer's bookings (there are no customer accounts).</li>
        <li>Payments, delivery, inventory purchasing and a mobile app are outside the project scope.</li>
      </ul>
    </div>

    ${isOwner() ? `<div class="panel">
      <h3>Demo tools (owner)</h3>
      <p class="hint">Use before a presentation so the demo starts from a clean, known state. Staff accounts are kept.</p>
      <p><button class="btn secondary sm" type="button" id="loadSample">Add sample bookings</button>
         <button class="btn red sm" type="button" id="resetDemo">Reset services, bookings and schedule to demo defaults</button></p>
    </div>` : ''}`;

  $('#runTests').onclick = async () => {
    const r = await act('admin/run_tests', {});
    if (r) { lastResults = { when: r.when, list: r.results }; toast('Tests finished'); renderAdmin(); }
  };
  const ls = $('#loadSample'); if (ls) ls.onclick = async () => { const r = await act('owner/load_sample', {}); if (r) { toast(r.added + ' sample bookings added'); renderAdmin(); } };
  const rd = $('#resetDemo'); if (rd) rd.onclick = async () => {
    if (!confirmTwice('Delete ALL bookings and restore the default services and schedule?')) return;
    if (await act('owner/reset_demo', {}, 'Demo data restored')) { lastResults = null; renderAdmin(); }
  };
}

/* ---------- Init ---------- */
$('#year').textContent = new Date().getFullYear();
$('#menuBtn').addEventListener('click', () => $('#nav').classList.toggle('open'));
router();
