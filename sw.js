// 婚禮管理系統 - service worker
// 只負責一件事：收到推播時顯示系統通知，點通知時打開對應頁面
// 沒有做離線快取等其他 PWA 功能，不影響網站原本的行為

self.addEventListener('install', function (event) {
  self.skipWaiting();
});

self.addEventListener('activate', function (event) {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('push', function (event) {
  var data = { title: '婚禮管理系統', body: '有新的通知', url: '/wedding/pages/guests.php' };
  try {
    if (event.data) data = Object.assign(data, event.data.json());
  } catch (e) {}

  var options = {
    body: data.body,
    icon: '/wedding/assets/icons/icon-192.png',
    badge: '/wedding/assets/icons/icon-192.png',
    data: { url: data.url },
    vibrate: [200, 100, 200],
  };

  event.waitUntil(self.registration.showNotification(data.title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '/wedding/pages/guests.php';

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        if (client.url.indexOf(url) !== -1 && 'focus' in client) return client.focus();
      }
      if (self.clients.openWindow) return self.clients.openWindow(url);
    })
  );
});
