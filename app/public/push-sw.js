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
  const data = event.notification.data || {};
  const url = data.submission_id ? `/reports/${data.submission_id}`
    : data.announcement_id ? `/announcements?id=${data.announcement_id}`
      : '/notifications';
  event.waitUntil(clients.openWindow(url));
});
