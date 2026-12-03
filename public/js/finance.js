/* Distributor finance pages: payment allocation helper and payment reminders. Works without it (server validates everything). */
(function () {
  'use strict';
  var d = document;
  var inr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 0, maximumFractionDigits: 2 });
  // Work in paise (integers) so 0.1 + 0.2 style float errors never show up in totals.
  function paise(v) { var n = parseFloat(v); return isNaN(n) ? 0 : Math.round(n * 100); }
  function fmt(p) { return inr.format(p / 100); }

  /* ---------- Allocation: live total, advance left, over-allocation guard, "fill oldest first" ---------- */
  [].forEach.call(d.querySelectorAll('form[data-alloc-form]'), function (form) {
    var inputs = [].slice.call(form.querySelectorAll('[data-alloc-input]'));
    if (!inputs.length) return;
    var amount = form.querySelector('[data-alloc-amount]');
    var fixed = form.getAttribute('data-available');
    var total = form.querySelector('[data-alloc-total]'), left = form.querySelector('[data-alloc-left]'), over = form.querySelector('[data-alloc-over]');
    var submit = form.querySelector('button[type=submit]');
    var available = function () { return fixed !== null ? paise(fixed) : paise(amount && amount.value); };
    var live = function () { return inputs.filter(function (i) { return !i.disabled; }); };

    function update() {
      var on = live(), sum = 0, bad = false;
      on.forEach(function (i) {
        var v = paise(i.value), wrong = v < 0 || v > paise(i.getAttribute('data-pending'));
        i.classList.toggle('is-invalid', wrong); bad = bad || wrong; sum += v;
      });
      var a = available(), tooMuch = sum > a;
      total.textContent = fmt(sum);
      left.textContent = fmt(Math.max(0, a - sum));
      over.hidden = !tooMuch;
      if (submit) submit.disabled = on.length > 0 && (tooMuch || bad);
    }
    function fill() {
      var rest = available();
      live().forEach(function (i) {
        var take = Math.min(paise(i.getAttribute('data-pending')), Math.max(0, rest));
        i.value = take ? (take / 100).toFixed(2) : ''; rest -= take;
      });
      update();
    }
    form.addEventListener('input', update);
    // Conditional sections toggle on document "change" (admin.js); read the new state after it ran.
    form.addEventListener('change', function () { setTimeout(update, 0); });
    form.addEventListener('click', function (e) {
      if (e.target.closest('[data-alloc-fill]')) { e.preventDefault(); fill(); }
      var full = e.target.closest('[data-alloc-full]');
      if (full) {
        e.preventDefault();
        var i = full.closest('.alloc-item').querySelector('[data-alloc-input]');
        i.value = (paise(i.getAttribute('data-pending')) / 100).toFixed(2); update(); i.focus();
      }
    });
    update();
  });

  /* ---------- Reminders: copy (logged via fetch) and WhatsApp (opens in a new tab, logged by the server) ---------- */
  function copyText(ta) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(ta.value);
    ta.select();
    return d.execCommand('copy') ? Promise.resolve() : Promise.reject(new Error('copy'));
  }
  d.addEventListener('click', function (e) {
    var b = e.target.closest('[data-copy-reminder]'); if (!b) return;
    var form = b.closest('form'), ta = form.querySelector('textarea[name=message]'), st = form.querySelector('[data-reminder-status]');
    copyText(ta).then(function () {
      st.textContent = 'Copied to clipboard. Logging…';
      var fd = new FormData(form); fd.set('channel', 'copy');
      return fetch(form.action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
        .then(function (j) { st.textContent = 'Copied to clipboard and logged (' + j.last_reminder + '). Paste it into WhatsApp, SMS or email.'; })
        .catch(function () { st.textContent = 'Copied to clipboard, but the reminder could not be logged. Check your connection.'; });
    }, function () { ta.select(); st.textContent = 'Could not copy automatically — the message is selected, press Ctrl+C.'; });
  });
  d.addEventListener('submit', function (e) {
    var f = e.target; if (!f.hasAttribute || !f.hasAttribute('data-reminder-form')) return;
    // The form posts to a new tab; give this page its buttons back once the tab has opened.
    setTimeout(function () {
      [].forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = false; var s = b.querySelector('.spin'); if (s) s.remove(); });
      var st = f.querySelector('[data-reminder-status]'); if (st) st.textContent = 'WhatsApp opened in a new tab with the message filled in. Reminder logged.';
    }, 1500);
  });
})();
