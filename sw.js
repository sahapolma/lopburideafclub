// Service Worker: ทำให้ติดตั้งเป็นแอปได้ และแสดงหน้าแจ้งเตือนเมื่อออฟไลน์
// ไม่แคชหน้าเว็บ/ข้อมูล เพื่อไม่ให้เห็นข้อมูลเก่าหรือเวอร์ชันเก่า
const CACHE = 'fa-shell-v1';
self.addEventListener('install', e => { e.waitUntil(caches.open(CACHE).then(c => c.add('offline.html')).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  if (e.request.mode !== 'navigate') return; // api.php และไฟล์อื่นไปที่เครือข่ายตามปกติ
  e.respondWith(fetch(e.request).catch(() => caches.match('offline.html')));
});
