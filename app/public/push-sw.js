// Web Push service worker — shows the notification and deep-links on tap.
self.addEventListener('push', (event) => {
  const payload = event.data ? event.data.json() : {};
  event.waitUntil(self.registration.showNotification(payload.title || 'CUC Reporting', {
    body: payload.body || '',
    data: payload.data || {},
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const submission = event.notification.data && event.notification.data.submission_id;
  const url = submission ? `/reports/${submission}` : '/notifications';
  event.waitUntil(clients.openWindow(url));
});
