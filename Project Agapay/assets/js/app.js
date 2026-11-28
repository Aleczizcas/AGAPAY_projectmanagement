/* =====================================================================
   AGAPAY — shared UI behaviour
   Theme persistence, sidebar, PHT clock, live-sync preference, toasts,
   notification chime helpers.
   ===================================================================== */
(function () {
  'use strict';

  var STORAGE = {
    theme: 'agapay.theme',
    sidebar: 'agapay.sidebar',
    chime: 'agapay.chime',
    live: 'agapay.liveSync'
  };

  function store(key, value) {
    try { localStorage.setItem(key, value); } catch (e) {}
  }
  function read(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }

  /* ---------- Theme ---------- */
  function applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    var sun = document.querySelector('#themeToggle .icon-sun');
    var moon = document.querySelector('#themeToggle .icon-moon');
    if (sun && moon) {
      sun.classList.toggle('hidden', theme === 'light');
      moon.classList.toggle('hidden', theme === 'dark');
    }
    window.dispatchEvent(new CustomEvent('agapay:theme', { detail: { theme: theme } }));
  }

  var toggle = document.getElementById('themeToggle');
  if (toggle) {
    applyTheme(document.documentElement.getAttribute('data-theme') || 'dark');
    toggle.addEventListener('click', function () {
      var next = document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
      store(STORAGE.theme, next);
      applyTheme(next);
    });
  }

  /* ---------- Sidebar ---------- */
  var sidebarToggle = document.getElementById('sidebarToggle');
  if (sidebarToggle) {
    sidebarToggle.addEventListener('click', function () {
      if (window.matchMedia('(max-width: 760px)').matches) {
        document.body.classList.toggle('sidebar-open');
      } else {
        document.body.classList.toggle('sidebar-collapsed');
        store(STORAGE.sidebar, document.body.classList.contains('sidebar-collapsed') ? 'collapsed' : 'expanded');
      }
    });
  }

  /* ---------- Philippine clock ---------- */
  var clockEl = document.getElementById('phtClock');
  var dateEl = document.getElementById('phtDate');
  var timeFmt;
  var dateFmt;
  try {
    timeFmt = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    dateFmt = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', month: 'short', day: '2-digit', year: 'numeric' });
  } catch (e) {}

  function tickClock() {
    var now = new Date();
    if (clockEl) { clockEl.textContent = timeFmt ? timeFmt.format(now) : now.toLocaleTimeString(); }
    if (dateEl) { dateEl.textContent = (dateFmt ? dateFmt.format(now) : now.toLocaleDateString()) + ' · PHT'; }
  }
  if (clockEl) { tickClock(); setInterval(tickClock, 1000); }

  /* ---------- Chime preference ---------- */
  var chimeBtn = document.getElementById('chimeToggle');
  var chimeOn = read(STORAGE.chime) !== 'off';
  function renderChime() {
    if (!chimeBtn) { return; }
    chimeBtn.classList.toggle('is-on', chimeOn);
    chimeBtn.setAttribute('aria-pressed', chimeOn ? 'true' : 'false');
    chimeBtn.title = chimeOn ? 'Notification chime: ON' : 'Notification chime: OFF';
  }
  if (chimeBtn) {
    renderChime();
    chimeBtn.addEventListener('click', function () {
      chimeOn = !chimeOn;
      store(STORAGE.chime, chimeOn ? 'on' : 'off');
      renderChime();
      if (chimeOn) { window.AGAPAY.chime(); }
    });
  }

  var audioCtx = null;
  function chime() {
    if (!chimeOn) { return; }
    try {
      var Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) { return; }
      audioCtx = audioCtx || new Ctx();
      if (audioCtx.state === 'suspended') { audioCtx.resume(); }
      var now = audioCtx.currentTime;
      [880, 1174.66].forEach(function (freq, index) {
        var osc = audioCtx.createOscillator();
        var gain = audioCtx.createGain();
        osc.type = 'sine';
        osc.frequency.value = freq;
        var start = now + index * 0.13;
        gain.gain.setValueAtTime(0.0001, start);
        gain.gain.exponentialRampToValueAtTime(0.075, start + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.26);
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.start(start);
        osc.stop(start + 0.3);
      });
    } catch (e) {}
  }

  /* ---------- Toasts ---------- */
  function toast(title, message, options) {
    options = options || {};
    var stack = document.getElementById('toastStack');
    if (!stack) {
      stack = document.createElement('div');
      stack.className = 'toast-stack';
      stack.id = 'toastStack';
      document.body.appendChild(stack);
    }
    var el = document.createElement('div');
    el.className = 'toast';
    el.setAttribute('role', 'status');
    if (options.accent) { el.style.borderLeftColor = options.accent; }
    var wrap = document.createElement('div');
    var t = document.createElement('div');
    t.className = 'toast-title';
    t.textContent = title;
    wrap.appendChild(t);
    if (message) {
      var m = document.createElement('div');
      m.className = 'toast-msg';
      m.textContent = message;
      wrap.appendChild(m);
    }
    var close = document.createElement('button');
    close.className = 'toast-close';
    close.type = 'button';
    close.setAttribute('aria-label', 'Dismiss notification');
    close.textContent = '×';
    close.addEventListener('click', function () { dismiss(); });
    el.appendChild(wrap);
    el.appendChild(close);
    stack.appendChild(el);

    var timer = setTimeout(dismiss, options.duration || 6000);
    function dismiss() {
      clearTimeout(timer);
      el.classList.add('out');
      setTimeout(function () { el.remove(); }, 260);
    }
  }

  function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function parseServerDate(value) {
    if (value instanceof Date) { return value; }
    var s = String(value);
    // API timestamps are PHT wall-clock strings without an offset; pin them to +08:00
    // so they render correctly even when the browser machine runs in another zone.
    if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(s)) {
      s = s.replace(' ', 'T') + '+08:00';
    }
    return new Date(s.replace(' ', 'T'));
  }

  function formatPht(value, withSeconds) {
    if (!value) { return '—'; }
    var d = parseServerDate(value);
    if (isNaN(d.getTime())) { return String(value); }
    try {
      return new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila', month: 'short', day: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit', second: withSeconds === false ? undefined : '2-digit', hour12: true
      }).format(d);
    } catch (e) {
      return d.toLocaleString();
    }
  }

  function timeAgo(value) {
    if (!value) { return '—'; }
    var d = parseServerDate(value);
    if (isNaN(d.getTime())) { return '—'; }
    var diff = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000));
    if (diff < 5) { return 'just now'; }
    if (diff < 60) { return diff + 's ago'; }
    if (diff < 3600) { return Math.floor(diff / 60) + 'm ago'; }
    if (diff < 86400) { return Math.floor(diff / 3600) + 'h ago'; }
    return Math.floor(diff / 86400) + 'd ago';
  }

  async function copyText(text, button) {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
      } else {
        var area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        document.execCommand('copy');
        area.remove();
      }
      if (button) {
        var original = button.textContent;
        button.textContent = 'Copied';
        setTimeout(function () { button.textContent = original; }, 1400);
      }
      return true;
    } catch (e) {
      return false;
    }
  }

  window.AGAPAY = window.AGAPAY || {};
  window.AGAPAY.toast = toast;
  window.AGAPAY.chime = chime;
  window.AGAPAY.esc = escapeHtml;
  window.AGAPAY.formatPht = formatPht;
  window.AGAPAY.timeAgo = timeAgo;
  window.AGAPAY.copyText = copyText;
  window.AGAPAY.chimeEnabled = function () { return chimeOn; };
})();
