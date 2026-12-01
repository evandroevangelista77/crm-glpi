// CRM mobile: permite instalar como aplicativo; as páginas sempre vêm da rede (dados ao vivo).
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', () => {});
