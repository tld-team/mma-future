/* MMA Future push service worker. Shows notifications and opens them; it never intercepts page requests or caches anything. */
'use strict';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (event) {
  var data = {};
  try { data = event.data ? event.data.json() : {}; } catch (error) { data = { body: event.data ? event.data.text() : '' }; }
  var options = {
    body: data.body || '',
    icon: data.icon || undefined,
    tag: data.tag || undefined,
    // A reminder that replaces an earlier one about the same event should still be noticed.
    renotify: !!data.tag,
    timestamp: data.ts || Date.now(),
    data: { url: data.url || self.registration.scope, id: data.id || 0, sig: data.sig || '', click: data.click || '' }
  };
  event.waitUntil(self.registration.showNotification(data.title || 'MMA Future', options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var info = event.notification.data || {};
  var target = new URL(info.url || self.registration.scope, self.registration.scope).href;
  var report = info.click && info.id ? fetch(info.click, { method: 'POST', credentials: 'omit', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: info.id, sig: info.sig }) }).catch(function () {}) : Promise.resolve();
  var open = self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windows) {
    for (var i = 0; i < windows.length; i++) { if (windows[i].url === target && 'focus' in windows[i]) { return windows[i].focus(); } }
    // Reuse a tab of this site rather than stacking new ones.
    for (var j = 0; j < windows.length; j++) {
      if (new URL(windows[j].url).origin === self.location.origin && 'navigate' in windows[j]) {
        return windows[j].navigate(target).then(function (client) { return client ? client.focus() : self.clients.openWindow(target); }).catch(function () { return self.clients.openWindow(target); });
      }
    }
    return self.clients.openWindow(target);
  });
  event.waitUntil(Promise.all([report, open]));
});

// The push service can replace a subscription on its own; tell the site the new endpoint, proven by the old one.
self.addEventListener('pushsubscriptionchange', function (event) {
  var old = event.oldSubscription;
  var key = old && old.options ? old.options.applicationServerKey : null;
  if (!old || !key) { return; }
  var rotate = new URL('?rest_route=/mma-future/v1/notifications/push/rotate', self.registration.scope).href;
  event.waitUntil(
    (event.newSubscription ? Promise.resolve(event.newSubscription) : self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }))
      .then(function (subscription) {
        var json = subscription.toJSON();
        return fetch(rotate, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ old_endpoint: old.endpoint, endpoint: json.endpoint, p256dh: json.keys.p256dh, auth: json.keys.auth }) });
      })
      .catch(function () {})
  );
});
