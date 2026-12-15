/*
 * Push notifications on this device. Nothing is asked on page load: the browser's permission prompt appears only after the
 * reader presses "Turn on", either on the account page or in the short note shown after following a fighter.
 */
(function () {
  'use strict';
  var cfg = window.mmafPush || {};
  if (!cfg.restUrl) { return; }
  var SNOOZE_DAYS = 30;
  var session = null;

  function storage(key, value) {
    try {
      if (value === undefined) { return window.localStorage.getItem(key); }
      if (value === null) { window.localStorage.removeItem(key); } else { window.localStorage.setItem(key, value); }
    } catch (error) { return null; }
    return null;
  }
  function supported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; }
  function ios() { return /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); }
  function standalone() { return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true; }
  function platform() { var ua = navigator.userAgent; return /Android/i.test(ua) ? 'android' : (ios() ? 'ios' : (/Mobi/i.test(ua) ? 'other' : 'desktop')); }
  function browser() {
    var ua = navigator.userAgent;
    if (/Edg\//.test(ua)) { return 'edge'; }
    if (/SamsungBrowser/.test(ua)) { return 'samsung'; }
    if (/OPR\//.test(ua)) { return 'opera'; }
    if (/Firefox\//.test(ua)) { return 'firefox'; }
    if (/Chrome\//.test(ua) || /CriOS/.test(ua)) { return 'chrome'; }
    if (/Safari\//.test(ua)) { return 'safari'; }
    return 'other';
  }
  function keyBytes(text) {
    var base = String(text || '').replace(/-/g, '+').replace(/_/g, '/');
    var raw = window.atob(base + '===='.slice(0, (4 - base.length % 4) % 4));
    var bytes = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) { bytes[i] = raw.charCodeAt(i); }
    return bytes;
  }
  function sameKey(subscription) {
    var key = subscription && subscription.options ? subscription.options.applicationServerKey : null;
    if (!key) { return true; }
    var a = new Uint8Array(key), b = keyBytes(cfg.publicKey);
    if (a.length !== b.length) { return false; }
    for (var i = 0; i < a.length; i++) { if (a[i] !== b[i]) { return false; } }
    return true;
  }
  function cookie(value) {
    var base = encodeURIComponent(cfg.cookie) + '=' + (value ? encodeURIComponent(value) : '') + '; path=' + (cfg.cookiePath || '/') + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    document.cookie = value ? base + '; max-age=31536000' : base + '; max-age=0';
  }
  function hasCookie() { return document.cookie.split('; ').some(function (part) { return part.indexOf(encodeURIComponent(cfg.cookie) + '=') === 0; }); }

  // The same GET the follow buttons use: a running import holds admin POSTs, never this.
  function sessionInfo() {
    if (session) { return session; }
    var url = String(cfg.ajaxUrl || '');
    url += (url.indexOf('?') < 0 ? '?' : '&') + 'action=mmaf_notification_session';
    session = fetch(url, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (r) { return r.data || { loggedIn: false }; }).catch(function () { session = null; return { loggedIn: false }; });
    return session;
  }
  function api(path, options) {
    options = options || {};
    return sessionInfo().then(function (s) {
      options.credentials = 'same-origin';
      options.headers = { 'Content-Type': 'application/json', 'X-WP-Nonce': s.nonce || '' };
      return fetch(cfg.restUrl + (path ? '/' + path : ''), options).then(function (r) {
        return r.text().then(function (text) {
          var data = null; try { data = JSON.parse(text); } catch (error) { data = null; }
          if (!r.ok) { throw new Error((data && data.message) || (r.status === 503 ? 'The site is paused for a moment. Try again in a minute.' : 'Something went wrong. Try again.')); }
          return data || {};
        });
      });
    });
  }

  function registration() {
    return navigator.serviceWorker.register(cfg.swUrl, { scope: cfg.scope }).then(function () { return navigator.serviceWorker.ready; });
  }
  function current() {
    if (!supported()) { return Promise.resolve(null); }
    return navigator.serviceWorker.getRegistration(cfg.scope).then(function (reg) { return reg ? reg.pushManager.getSubscription() : null; }).catch(function () { return null; });
  }
  /** on, off (can ask), denied, ios-install (iPhone in Safari: add to Home Screen first), unsupported. */
  function state() {
    if (!supported()) { return Promise.resolve(ios() && !standalone() ? 'ios-install' : 'unsupported'); }
    if (Notification.permission === 'denied') { return Promise.resolve('denied'); }
    return current().then(function (sub) { return sub && Notification.permission === 'granted' ? 'on' : 'off'; });
  }
  function save(subscription) {
    var json = subscription.toJSON();
    return api('subscriptions', { method: 'POST', body: JSON.stringify({ endpoint: json.endpoint, p256dh: json.keys.p256dh, auth: json.keys.auth, platform: platform(), browser: browser() }) }).then(function (result) {
      cookie(result.device);
      return sessionInfo().then(function (s) { storage('mmafPushSync', JSON.stringify({ endpoint: json.endpoint, user: s.userId, at: Date.now() })); return result; });
    });
  }
  function subscribe(reg) {
    return reg.pushManager.getSubscription()
      .then(function (sub) { return sub && !sameKey(sub) ? sub.unsubscribe().then(function () { return null; }) : sub; })
      .then(function (sub) { return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(cfg.publicKey) }); });
  }
  /** Must run inside the click that asked for it: Safari shows the permission prompt only for a user gesture. */
  function enable() {
    if (!supported()) { return Promise.reject(new Error('This browser can’t show push notifications.')); }
    return Promise.resolve(Notification.requestPermission()).then(function (permission) {
      if (permission !== 'granted') { throw new Error(permission === 'denied' ? 'Notifications are blocked for this site. You can allow them in your browser’s site settings.' : 'Nothing changed. You can turn them on any time.'); }
      return registration();
    }).then(subscribe).then(save);
  }
  function disable() {
    return current().then(function (sub) {
      if (!sub) { return null; }
      var endpoint = sub.endpoint;
      return sub.unsubscribe().then(function () { return api('subscriptions', { method: 'DELETE', body: JSON.stringify({ endpoint: endpoint }) }); });
    }).then(function () { cookie(''); storage('mmafPushSync', null); });
  }
  /** Keeps this device registered to whoever is signed in. Runs only where the reader already allowed notifications. */
  function sync() {
    if (!supported() || Notification.permission !== 'granted') { return; }
    current().then(function (sub) {
      if (!sub) { return null; }
      return sessionInfo().then(function (s) {
        if (!s.loggedIn) { return null; }
        if (!sameKey(sub)) { return registration().then(subscribe).then(save); }
        var last = null; try { last = JSON.parse(storage('mmafPushSync') || 'null'); } catch (error) { last = null; }
        if (hasCookie() && last && last.endpoint === sub.endpoint && last.user === s.userId && Date.now() - last.at < 864e5) { return null; }
        return save(sub);
      });
    }).catch(function () {});
  }

  // Account page: one section, its parts shown by state.
  function panel() { return document.querySelector('[data-mmaf-push]'); }
  function say(text) { var out = document.querySelector('[data-mmaf-push-message]'); if (out) { out.textContent = text || ''; } }
  function render() {
    var root = panel();
    if (!root) { return Promise.resolve(); }
    return state().then(function (value) {
      root.setAttribute('data-state', value);
      Array.prototype.forEach.call(root.querySelectorAll('[data-push-when]'), function (part) { part.hidden = part.getAttribute('data-push-when').split(' ').indexOf(value) < 0; });
      if (value !== 'on') { return; }
      return api('').then(function (data) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-mmaf-push-pref]'), function (box) { box.checked = !!(data.preferences || {})[box.getAttribute('data-mmaf-push-pref')]; box.disabled = false; });
        var count = document.querySelector('[data-mmaf-push-devices]');
        var n = (data.devices || []).length;
        if (count) { count.textContent = n > 1 ? 'Push is on for ' + n + ' of your devices.' : ''; }
      }).catch(function () {});
    });
  }
  function busy(button, on) { if (button) { button.disabled = on; } }

  // A short note after following a fighter: the one moment push is obviously useful.
  var prompt = null;
  function snoozed() { var at = Number(storage('mmafPushPromptAt') || 0); return at && Date.now() - at < SNOOZE_DAYS * 864e5; }
  function closePrompt() { if (prompt) { prompt.remove(); prompt = null; } }
  function showPrompt(kind) {
    if (prompt || snoozed() || panel()) { return; }
    storage('mmafPushPromptAt', String(Date.now()));
    prompt = document.createElement('div');
    prompt.className = 'mmaf-push-prompt';
    prompt.setAttribute('role', 'region');
    prompt.setAttribute('aria-label', 'Fight alerts');
    var install = kind === 'ios-install';
    prompt.innerHTML = '<p class="mmaf-push-prompt__text"><strong></strong> <span></span></p><div class="mmaf-push-prompt__actions"><button type="button" class="mmaf-push-prompt__yes"></button><button type="button" class="mmaf-push-prompt__no">Not now</button></div>';
    prompt.querySelector('strong').textContent = install ? 'Want fight alerts on your iPhone?' : 'Want an alert when they fight?';
    prompt.querySelector('span').textContent = install ? 'Add MMA Future to your Home Screen first, then turn them on.' : 'One short notification when a fight is announced, and a reminder before it.';
    prompt.querySelector('.mmaf-push-prompt__yes').textContent = install ? 'Show me how' : 'Turn on';
    prompt.addEventListener('click', function (event) {
      var yes = event.target.closest('.mmaf-push-prompt__yes'), no = event.target.closest('.mmaf-push-prompt__no');
      if (no) { closePrompt(); return; }
      if (!yes) { return; }
      if (install) { window.location = cfg.accountUrl + '#push'; return; }
      yes.disabled = true;
      enable().then(function () { prompt.querySelector('span').textContent = 'Done. You’ll get alerts on this device.'; prompt.querySelector('.mmaf-push-prompt__actions').hidden = true; setTimeout(closePrompt, 2600); })
        .catch(function (error) { prompt.querySelector('span').textContent = error.message; yes.hidden = true; prompt.querySelector('.mmaf-push-prompt__no').textContent = 'Close'; });
    });
    document.body.appendChild(prompt);
  }

  document.addEventListener('click', function (event) {
    var follow = event.target.closest('[data-mmaf-follow]');
    if (follow) {
      // notifications.js flips aria-pressed once the server confirms the follow.
      setTimeout(function () {
        if (follow.getAttribute('aria-pressed') !== 'true') { return; }
        state().then(function (value) { if (value === 'off' || value === 'ios-install') { showPrompt(value); } });
      }, 1200);
      return;
    }
    var on = event.target.closest('[data-mmaf-push-enable]');
    if (on) { busy(on, true); say('Waiting for your browser…'); enable().then(function () { say('Push is on for this device.'); return render(); }).catch(function (error) { say(error.message); return render(); }).then(function () { busy(on, false); }); return; }
    var off = event.target.closest('[data-mmaf-push-disable]');
    if (off) { busy(off, true); disable().then(function () { say('Push is off for this device.'); return render(); }).catch(function (error) { say(error.message); }).then(function () { busy(off, false); }); return; }
    var test = event.target.closest('[data-mmaf-push-test]');
    if (test) { busy(test, true); say('Sending…'); api('test', { method: 'POST' }).then(function (r) { say(r.message); }).catch(function (error) { say(error.message); }).then(function () { busy(test, false); }); }
  });
  document.addEventListener('change', function (event) {
    var box = event.target.closest('[data-mmaf-push-pref]');
    if (!box) { return; }
    var body = {}; body[box.getAttribute('data-mmaf-push-pref')] = box.checked;
    box.disabled = true;
    api('preferences', { method: 'POST', body: JSON.stringify(body) }).then(function () { say('Saved.'); }).catch(function (error) { box.checked = !box.checked; say(error.message); }).then(function () { box.disabled = false; });
  });

  function start() { render(); sync(); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
  window.mmafPushState = state;
})();
