// Moroka Plumbing Business Hub - page behaviour.
// No inline scripts are used anywhere, so the Content-Security-Policy can block injected code.
(function () {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  function svgIcon(name, cls) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'icon' + (cls ? ' ' + cls : ''));
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', 'assets/icons.svg#' + name);
    svg.appendChild(use);
    return svg;
  }

  // ---------------------------------------------------------------- mobile menu
  function setNav(open) {
    document.body.classList.toggle('nav-open', open);
    const toggle = $('[data-nav-open]');
    if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-nav-open]')) setNav(!document.body.classList.contains('nav-open'));
    else if (e.target.closest('[data-nav-close]')) setNav(false);
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setNav(false); });

  // ---------------------------------------------------------------- toasts
  function dismissToast(t) {
    if (!t || t.classList.contains('leaving')) return;
    t.classList.add('leaving');
    setTimeout(() => t.remove(), 380);
  }
  $$('.toast').forEach((t) => {
    const timer = setTimeout(() => dismissToast(t), 7000);
    t.addEventListener('mouseenter', () => clearTimeout(timer), { once: true });
    const btn = $('.toast-close', t);
    if (btn) btn.addEventListener('click', () => dismissToast(t));
  });

  // Bring form errors into view for screen-reader and keyboard users.
  const errorBox = $('[data-autofocus]');
  if (errorBox) {
    errorBox.focus({ preventScroll: true });
    errorBox.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }

  // ---------------------------------------------------------------- copy buttons
  document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-copy]');
    if (!btn) return;
    const text = btn.getAttribute('data-copy');
    try {
      await navigator.clipboard.writeText(text);
    } catch (err) {
      const ta = document.createElement('textarea');
      ta.value = text;
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); } catch (ignored) { /* nothing else to try */ }
      ta.remove();
    }
    btn.classList.add('copied');
    const label = btn.getAttribute('aria-label') || '';
    btn.setAttribute('aria-label', 'Copied');
    btn.title = 'Copied';
    setTimeout(() => { btn.classList.remove('copied'); btn.setAttribute('aria-label', label); btn.title = label; }, 1600);
  });

  // ---------------------------------------------------------------- confirmations, print
  $$('[data-confirm]').forEach((btn) => btn.addEventListener('click', (e) => {
    if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
  }));
  $$('[data-print]').forEach((btn) => btn.addEventListener('click', () => window.print()));

  // ---------------------------------------------------------------- quotation / invoice line items
  const list = $('#line-items');
  const add = $('#add-item');
  const total = $('#total-preview');
  function calc() {
    if (!list || !total) return;
    let sum = 0;
    $$('.line-item', list).forEach((row) => {
      const q = parseFloat($('[name="item_qty[]"]', row).value) || 0;
      const p = parseFloat($('[name="item_price[]"]', row).value) || 0;
      sum += Math.round(q * 100) * Math.round(p * 100) / 100;
    });
    total.textContent = 'R ' + (Math.round(sum) / 100).toLocaleString('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  if (add && list) {
    add.addEventListener('click', () => {
      if ($$('.line-item', list).length >= 50) return;
      const row = $('.line-item', list).cloneNode(true);
      $('[name="item_description[]"]', row).value = '';
      $('[name="item_qty[]"]', row).value = '1';
      $('[name="item_price[]"]', row).value = '0';
      list.appendChild(row);
      $('[name="item_description[]"]', row).focus();
    });
    list.addEventListener('input', calc);
    list.addEventListener('click', (e) => {
      if (e.target.closest('.remove-line')) {
        if ($$('.line-item', list).length > 1) e.target.closest('.line-item').remove();
        calc();
      }
    });
    calc();
  }

  // ---------------------------------------------------------------- location sharing
  function locate(onDone, statusEl) {
    if (!('geolocation' in navigator)) {
      statusEl.textContent = 'Your browser cannot share its location.';
      return;
    }
    if (!window.isSecureContext) {
      statusEl.textContent = 'Location sharing needs a secure (https) connection.';
      return;
    }
    statusEl.textContent = 'Finding your location…';
    navigator.geolocation.getCurrentPosition(
      (pos) => onDone(pos.coords),
      (err) => {
        statusEl.textContent = err.code === 1
          ? 'Location permission was blocked. Allow it in your browser settings and try again.'
          : 'Your location could not be found. Please try again or type the address.';
      },
      { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 }
    );
  }
  function fillLocation(form, coords) {
    $('[name=latitude]', form).value = coords.latitude.toFixed(6);
    $('[name=longitude]', form).value = coords.longitude.toFixed(6);
    $('[name=accuracy]', form).value = Math.round(coords.accuracy || 0);
  }
  function clearLocation(form) {
    ['latitude', 'longitude', 'accuracy'].forEach((n) => { const f = $('[name=' + n + ']', form); if (f) f.value = ''; });
  }

  // Request form: "Add my current location" button.
  $$('[data-locate]').forEach((btn) => {
    const form = btn.closest('form');
    const status = $('[data-locate-status]', form);
    btn.addEventListener('click', () => locate((c) => {
      fillLocation(form, c);
      status.textContent = c.accuracy >= 1 ? 'Location added (accurate to about ' + Math.round(c.accuracy) + ' m).' : 'Location added.';
      btn.classList.add('good');
    }, status));
  });

  // ---------------------------------------------------------------- job chat
  const chat = $('[data-chat]');
  if (chat) {
    const log = $('.chat-log', chat);
    const form = $('[data-chat-form]', chat);
    const status = form ? $('.loc-status', form) : null;
    const feed = chat.dataset.feed;
    const me = parseInt(chat.dataset.user || '0', 10);
    let lastId = parseInt(chat.dataset.last || '0', 10);
    let busy = false;
    let stopped = false;

    // Shows a problem under the message box, with a Refresh button when the page is out of date.
    function showProblem(text, offerReload) {
      if (!status) return;
      status.textContent = text + ' ';
      status.classList.add('err');
      if (offerReload) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn secondary small';
        btn.append(svgIcon('refresh'), document.createTextNode('Refresh page'));
        btn.addEventListener('click', () => window.location.reload());
        status.appendChild(btn);
      }
    }
    function stopChat(text) {
      stopped = true;
      showProblem(text, true);
      if (form) $$('textarea, button[type=submit], [data-share-location]', form).forEach((el) => { el.disabled = true; });
    }

    const scrollDown = () => { log.scrollTop = log.scrollHeight; };
    scrollDown();

    function renderMessage(m) {
      const wrap = document.createElement('div');
      wrap.className = 'msg' + (m.kind === 'system' ? ' system' : '') + (m.mine ? ' mine' : '');
      wrap.dataset.id = m.id;
      const bubble = document.createElement('div');
      bubble.className = 'bubble';
      if (m.kind === 'location' && m.lat !== null && m.lng !== null) {
        const card = document.createElement('div');
        card.className = 'loc-card';
        const top = document.createElement('div');
        top.className = 'loc-top';
        const pin = document.createElement('span');
        pin.className = 'pin';
        pin.appendChild(svgIcon('map-pin'));
        const label = document.createElement('div');
        const b = document.createElement('b');
        b.textContent = 'Shared location';
        const small = document.createElement('small');
        small.textContent = m.lat.toFixed(5) + ', ' + m.lng.toFixed(5) + (m.accuracy ? ' · ±' + m.accuracy + ' m' : '');
        label.append(b, document.createElement('br'), small);
        top.append(pin, label);
        card.appendChild(top);
        if (m.body) {
          const note = document.createElement('span');
          note.textContent = m.body;
          card.appendChild(note);
        }
        const a = document.createElement('a');
        a.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(m.lat.toFixed(6) + ',' + m.lng.toFixed(6));
        a.target = '_blank';
        a.rel = 'noopener';
        a.append(svgIcon('navigation'), document.createTextNode('Open in Google Maps'));
        card.appendChild(a);
        bubble.classList.add('loc');
        bubble.appendChild(card);
      } else {
        bubble.textContent = m.body;
      }
      const meta = document.createElement('span');
      meta.className = 'meta';
      meta.textContent = (m.mine ? 'You' : m.sender + ' · ' + m.role) + ' · ' + m.time;
      wrap.append(bubble, meta);
      return wrap;
    }

    async function poll() {
      if (busy || stopped) return;
      busy = true;
      try {
        const seen = document.hidden ? '0' : '1';
        const res = await fetch(feed + '&after=' + lastId + '&seen=' + seen, { headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
        const data = await res.json().catch(() => null);
        if (!data) return;
        if (data.user && me && data.user !== me) {
          stopChat('Someone else has logged in on this browser in another tab, so this page is out of date.');
          return;
        }
        if (!data.ok) {
          if (data.reload) stopChat(data.error);
          return;
        }
        if (data.messages.length) {
          const nearBottom = log.scrollHeight - log.scrollTop - log.clientHeight < 120;
          data.messages.forEach((m) => {
            if (m.id > lastId && !log.querySelector('[data-id="' + m.id + '"]')) log.appendChild(renderMessage(m));
            lastId = Math.max(lastId, m.id);
          });
          const empty = $('.chat-empty', log);
          if (empty) empty.remove();
          if (nearBottom) scrollDown();
        }
      } catch (err) {
        // Network hiccup: try again on the next tick.
      } finally {
        busy = false;
      }
    }

    let timer = null;
    function schedule() {
      clearTimeout(timer);
      timer = setTimeout(async () => { await poll(); schedule(); }, document.hidden ? 15000 : 4000);
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); schedule(); });
    schedule();

    async function send(form) {
      const btn = $('button[type=submit]', form);
      btn.disabled = true;
      try {
        // Read the address with getAttribute: the form also has a field named "action", which the .action property would return instead.
        const res = await fetch(form.getAttribute('action') || window.location.href, {
          method: 'POST',
          body: new FormData(form),
          headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
          credentials: 'same-origin',
        });
        const data = await res.json().catch(() => ({ ok: false, reload: true,
          error: 'The message could not be sent (error ' + res.status + ').' }));
        if (!data.ok) {
          if (data.reload) stopChat(data.error || 'This page is out of date.');
          else showProblem(data.error || 'The message could not be sent.', false);
          return false;
        }
        status.textContent = '';
        status.classList.remove('err');
        $('textarea', form).value = '';
        clearLocation(form);
        await poll();
        scrollDown();
        return true;
      } catch (err) {
        showProblem('You seem to be offline. The message was not sent.', false);
        return false;
      } finally {
        if (!stopped) btn.disabled = false;
      }
    }

    if (form) {
      form.addEventListener('submit', (e) => {
        e.preventDefault();
        if (!$('textarea', form).value.trim() && !$('[name=latitude]', form).value) return;
        send(form);
      });
      $('textarea', form).addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
          e.preventDefault();
          form.requestSubmit();
        }
      });
      const share = $('[data-share-location]', form);
      if (share) {
        share.addEventListener('click', () => locate((c) => {
          fillLocation(form, c);
          status.textContent = 'Sending your location…';
          send(form);
        }, status));
      }
    }
  }

  // ---------------------------------------------------------------- team accounts: suggest firstname.lastname
  const nameSrc = $('[data-email-source]');
  const emailTarget = $('[data-email-target]');
  if (nameSrc && emailTarget) {
    let edited = emailTarget.value !== '';
    emailTarget.addEventListener('input', () => { edited = true; });
    nameSrc.addEventListener('input', () => {
      if (edited) return;
      emailTarget.value = nameSrc.value.trim().toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[^a-z0-9]+/g, '.').replace(/^\.+|\.+$/g, '');
    });
  }

  // ---------------------------------------------------------------- live unread-message counts (every page)
  const unreadFeed = document.body.dataset.unreadFeed;
  if (unreadFeed) {
    const refreshUnread = async () => {
      if (document.hidden) return;
      try {
        const res = await fetch(unreadFeed, { headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
        const data = await res.json();
        if (!data.ok) return;
        $$('[data-unread-total]').forEach((el) => {
          if (el.textContent !== String(data.total)) { el.textContent = data.total; el.classList.remove('bump'); void el.offsetWidth; el.classList.add('bump'); }
        });
        $$('[data-unread-badge]').forEach((el) => { el.textContent = data.total > 0 ? data.total : ''; el.hidden = data.total === 0; });
      } catch (err) { /* try again next time */ }
    };
    setInterval(refreshUnread, 8000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshUnread(); });
  }

  // ---------------------------------------------------------------- stop double submissions
  $$('form').forEach((form) => {
    if (form.hasAttribute('data-chat-form')) return;
    form.addEventListener('submit', () => {
      const btn = form.querySelector('button[type="submit"], button:not([type])');
      if (btn && !btn.disabled) {
        btn.dataset.original = btn.innerHTML;
        setTimeout(() => {
          btn.disabled = true;
          btn.textContent = 'Please wait…';
          btn.prepend(svgIcon('loader', 'spin'));
        }, 0);
      }
    });
  });
  window.addEventListener('pageshow', (e) => {
    if (!e.persisted) return;
    $$('button[data-original]').forEach((btn) => { btn.disabled = false; btn.innerHTML = btn.dataset.original; });
  });
})();
