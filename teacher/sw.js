// teacher/sw.js - Service Worker (Portal do Professor)
const CACHE_NAME = 'sge-teacher-v4';
const STATIC_ASSETS = [
  '../assets/css/teacher.css?v=2.0',
  '../assets/img/pwa-teacher-192.png?v=4',
  '../assets/img/pwa-teacher-512.png?v=4'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)).catch(() => {})
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') return;

  const url = new URL(event.request.url);
  // Network-first para páginas PHP/HTML (evita sessão desatualizada)
  if (event.request.mode === 'navigate' || url.pathname.endsWith('.php')) {
    event.respondWith(
      fetch(event.request).catch(() =>
        new Response(
          '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sem conexão</title><style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:#f8fafc;color:#1e293b;text-align:center;padding:20px}.box{background:#fff;padding:28px;border-radius:12px;border:1px solid #e2e8f0;max-width:360px}button{margin-top:14px;background:#8e44ad;color:#fff;border:none;padding:10px 18px;border-radius:8px;font-weight:600;cursor:pointer}</style></head><body><div class="box"><h3>Você está offline</h3><p>Verifique sua conexão com a internet para acessar o Portal do Professor.</p><button onclick="location.reload()">Tentar novamente</button></div></body></html>',
          { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
        )
      )
    );
    return;
  }

  // Cache-first com fallback de rede para estáticos
  event.respondWith(
    caches.match(event.request).then((cached) => cached || fetch(event.request))
  );
});
