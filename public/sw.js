// Service Worker for Consultora DH PWA
//
// Three rules govern everything below:
//
//   1. No authenticated API response is ever cached. `/api/` requests go
//      straight to the network and are never written to a cache.
//   2. Nothing is precached by guessing a filename. Hashed assets under `/build/`
//      are content-addressed and immutable, so they are cached on first use and
//      bounded so old builds never accumulate indefinitely.
//   3. Only the public application shell and manifest are precached, and only
//      when reachable.

const CACHE_NAME = 'consultora-dh-v5';
const SHELL_URL = '/';
const MAX_BUILD_CACHE_ENTRIES = 80;

// Precache entries are literal paths that must exist at install time.
const PRECACHE_URLS = ['/', '/manifest.json'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(async (cache) => {
      // Added one by one: a single unreachable entry must not reject the
      // install and leave the site with no service worker at all.
      await Promise.all(
        PRECACHE_URLS.map(async (url) => {
          try {
            await cache.add(new Request(url, { cache: 'reload' }));
          } catch {
            // Offline at install time, or the entry is not served here.
          }
        })
      );
    })
  );
});

// Activate event - clean old caches and claim clients cleanly.
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((cacheNames) =>
        Promise.all(
          cacheNames
            .filter((name) => name !== CACHE_NAME)
            .map((name) => caches.delete(name))
        )
      )
      .then(() => self.clients.claim())
  );
});

// Fetch event.
//
// The order matters: the API rule comes first, so nothing later can ever be
// read as permission to cache an authenticated response.
self.addEventListener('fetch', (event) => {
  const request = event.request;
  const url = new URL(request.url);

  // Only GET is cacheable.
  if (request.method !== 'GET') {
    return;
  }

  // Cross-origin is not ours to store.
  if (url.origin !== self.location.origin) {
    return;
  }

  // Never cache an authenticated API response. Not on the way in either: a
  // cached API body would be replayed to whoever opens the app next.
  if (url.pathname === '/api' || url.pathname.startsWith('/api/')) {
    event.respondWith(fetch(request).catch(() => offlineResponse()));

    return;
  }

  // Hashed build output is content-addressed and immutable: cache first is safe
  // and fast. Icons, branding and the manifest keep stable names across edits,
  // so they use network-first with the cached copy as offline fallback.
  if (url.pathname.startsWith('/build/')) {
    event.respondWith(cacheFirst(request));
    return;
  }

  if (
    url.pathname.startsWith('/icons/') ||
    url.pathname.startsWith('/branding/') ||
    url.pathname === '/manifest.json'
  ) {
    event.respondWith(networkFirst(request));
    return;
  }

  // Navigations always prefer the network, and the offline fallback is the
  // cached public shell (or a friendly corporate offline screen if the shell
  // itself was evicted).
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((response) => {
          if (response.ok && url.pathname === SHELL_URL) {
            const copy = response.clone();
            void caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
          }

          return response;
        })
        .catch(async () => {
          const cached = await caches.match(SHELL_URL);

          return cached ?? offlineHtmlResponse();
        })
    );
    return;
  }

  // Everything else: network, with the cache as an offline safety net.
  event.respondWith(
    fetch(request).catch(async () => (await caches.match(request)) ?? offlineResponse())
  );
});

/** A `Response`, never `undefined` — used for API and non-navigation subresources. */
function offlineResponse() {
  return new Response('Offline', {
    status: 503,
    statusText: 'Service Unavailable',
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
}

/** Friendly corporate offline fallback when even the cached shell is unavailable. */
function offlineHtmlResponse() {
  const html = `<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sin conexión — Consultora DH</title>
  <style>
    body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;font-family:system-ui,-apple-system,sans-serif;background:#f3f6fa;color:#1c2833}
    .card{max-width:24rem;width:100%;background:#fff;border:1px solid #d8e1eb;border-radius:16px;padding:2rem 1.5rem;text-align:center;box-shadow:0 12px 30px rgba(12,39,66,.08)}
    h1{margin:0 0 .5rem;font-size:1.25rem;color:#0c2742}
    p{margin:0 0 1.25rem;font-size:.92rem;color:#5b6b7a;line-height:1.5}
    button{background:#0273c7;color:#fff;border:0;border-radius:8px;padding:.65rem 1.25rem;font-size:.95rem;font-weight:600;cursor:pointer}
  </style>
</head>
<body>
  <div class="card">
    <h1>Sin conexión a internet</h1>
    <p>Consultora DH no pudo conectarse con el servidor. Verifica tu conexión e inténtalo de nuevo.</p>
    <button type="button" onclick="window.location.reload()">Reintentar</button>
  </div>
</body>
</html>`;

  return new Response(html, {
    status: 503,
    statusText: 'Service Unavailable',
    headers: { 'Content-Type': 'text/html; charset=utf-8' },
  });
}

async function cacheFirst(request) {
  const cached = await caches.match(request);
  if (cached) {
    return cached;
  }

  try {
    const response = await fetch(request);

    if (response.ok && response.type === 'basic') {
      const copy = response.clone();
      void caches.open(CACHE_NAME).then(async (cache) => {
        await cache.put(request, copy);
        await pruneBuildCache(cache);
      });
    }

    return response;
  } catch {
    return offlineResponse();
  }
}

async function pruneBuildCache(cache) {
  try {
    const keys = await cache.keys();
    const buildKeys = keys.filter((req) => new URL(req.url).pathname.startsWith('/build/'));

    if (buildKeys.length <= MAX_BUILD_CACHE_ENTRIES) {
      return;
    }

    const overflow = buildKeys.slice(0, buildKeys.length - MAX_BUILD_CACHE_ENTRIES);
    await Promise.all(overflow.map((req) => cache.delete(req)));
  } catch {
    // Best-effort pruning; never interfere with serving assets.
  }
}

/**
 * Fresh when the network answers, cached when it does not.
 *
 * Used for names that are stable but editable (icons, branding, manifest).
 */
async function networkFirst(request) {
  try {
    const response = await fetch(request);

    if (response.ok && response.type === 'basic') {
      const copy = response.clone();
      void caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
    }

    return response;
  } catch {
    const cached = await caches.match(request);

    if (cached) {
      return cached;
    }

    return offlineResponse();
  }
}

// Push notification event
self.addEventListener('push', (event) => {
  if (!event.data) {
    return;
  }

  let data;
  try {
    data = event.data.json();
  } catch {
    // A payload that is not JSON is not worth showing an empty notification for.
    return;
  }

  const ackUrl = typeof data.ackUrl === 'string' && data.ackUrl !== '' ? data.ackUrl : null;
  const dismissUrl = typeof data.dismissUrl === 'string' && data.dismissUrl !== '' ? data.dismissUrl : null;
  const snoozeUrl = typeof data.snoozeUrl === 'string' && data.snoozeUrl !== '' ? data.snoozeUrl : null;
  const completeUrl = typeof data.completeUrl === 'string' && data.completeUrl !== '' ? data.completeUrl : null;
  const markReadUrl = typeof data.markReadUrl === 'string' && data.markReadUrl !== '' ? data.markReadUrl : null;
  const tag = typeof data.tag === 'string' && data.tag !== '' ? data.tag : undefined;
  const vibrate = Array.isArray(data.vibrate) && data.vibrate.length > 0 ? data.vibrate : [180, 80, 180];
  const actions = Array.isArray(data.actions) && data.actions.length > 0
    ? data.actions
    : dismissUrl !== null
      ? [
          { action: 'open', title: 'Ver' },
          { action: 'dismiss', title: 'Descartar' },
        ]
      : [{ action: 'open', title: 'Ver' }];

  const options = {
    body: data.body || 'Hay algo nuevo en Consultora DH.',
    icon: typeof data.icon === 'string' && data.icon.startsWith('/') ? data.icon : '/icons/icon-192x192.png',
    badge: '/icons/badge-72x72.png',
    vibrate,
    tag,
    renotify: tag !== undefined ? Boolean(data.renotify ?? true) : false,
    timestamp: typeof data.timestamp === 'number' ? data.timestamp : Date.now(),
    // url and taskId are direct properties of the payload (see WebPushService).
    // The URL is validated here as well as on click.
    data: {
      url: safeDestination(data.url),
      taskId: data.taskId ?? null,
      dismissUrl,
      snoozeUrl,
      completeUrl,
      markReadUrl,
    },
    actions,
    requireInteraction: typeof data.requireInteraction === 'boolean' ? data.requireInteraction : false,
  };

  event.waitUntil(
    (async () => {
      await self.registration.showNotification(data.title || 'Consultora DH', options);

      // The device states that it displayed the reminder. Only signed task
      // reminders carry an ackUrl.
      if (ackUrl !== null) {
        await postOrQueue(ackUrl);
      }
    })()
  );
});

// Keep browser push subscriptions synced when the push service rotates endpoints
// or keys in the background (Chrome, Firefox, Safari).
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil(
    (async () => {
      try {
        let applicationServerKey = event.oldSubscription?.options?.applicationServerKey ?? null;

        if (!applicationServerKey) {
          const keyRes = await fetch('/api/push/vapid-public-key', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
          });

          if (!keyRes.ok) {
            return;
          }

          const payload = await keyRes.json();
          if (typeof payload.public_key === 'string' && payload.public_key !== '') {
            applicationServerKey = urlBase64ToUint8Array(payload.public_key);
          }
        }

        if (!applicationServerKey) {
          return;
        }

        const nextSub = await self.registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey,
        });

        const json = nextSub.toJSON();
        if (!json.endpoint || !json.keys?.p256dh || !json.keys?.auth) {
          return;
        }

        await fetch('/api/push/subscriptions', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
          },
          body: JSON.stringify({
            endpoint: json.endpoint,
            keys: { p256dh: json.keys.p256dh, auth: json.keys.auth },
          }),
        });
      } catch {
        // Best-effort silent refresh; active sessions will also reconcile on load.
      }
    })()
  );
});

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const output = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i++) {
    output[i] = raw.charCodeAt(i);
  }
  return output;
}

/**
 * Where a notification is allowed to send somebody.
 *
 * A push payload is data from outside the application: it decides what URL a
 * phone opens. Only a relative path inside this origin is honoured - an
 * absolute URL, a protocol-relative one, or anything with another origin is
 * discarded, because a payload must never be able to turn a notification into a
 * trip to somewhere else.
 */
function safeDestination(candidate) {
  if (typeof candidate !== 'string' || candidate === '') {
    return '/asistente';
  }

  // Must be a single leading slash: `//evil.example` and `\\evil` are
  // protocol-relative URLs, not paths on this site.
  if (!candidate.startsWith('/') || candidate.startsWith('//') || candidate.startsWith('/\\')) {
    return '/asistente';
  }

  return candidate;
}

// Notification click event
self.addEventListener('notificationclick', (event) => {
  event.notification.close();

  const payload = event.notification.data || {};

  // Background interactive actions that do not require opening a tab.
  if (event.action === 'dismiss') {
    event.waitUntil(postOrQueue(payload.dismissUrl));
    return;
  }

  if (event.action === 'snooze') {
    event.waitUntil(postOrQueue(payload.snoozeUrl));
    return;
  }

  if (event.action === 'complete') {
    event.waitUntil(postOrQueue(payload.completeUrl));
    return;
  }

  if (event.action === 'mark_read') {
    event.waitUntil(postOrQueue(payload.markReadUrl));
    return;
  }

  const target = safeDestination(event.notification.data?.url);
  const dismissUrl = payload.dismissUrl;

  event.waitUntil(
    (async () => {
      // Attention first: if the POST fails (offline) it is queued in the
      // outbox and replayed by `sync`.
      await postOrQueue(dismissUrl);

      const clientList = await clients.matchAll({
        type: 'window',
        includeUncontrolled: true,
      });

      let navigationHandled = false;
      let focusedClient = null;

      for (const client of clientList) {
        let sameOrigin = false;

        try {
          sameOrigin = new URL(client.url).origin === self.location.origin;
        } catch {
          sameOrigin = false;
        }

        if (sameOrigin && 'navigate' in client) {
          try {
            await client.navigate(target);
            navigationHandled = true;
            focusedClient = client;
            break;
          } catch {
            // navigate() failed — fall through to openWindow below.
          }
        }
      }

      if (focusedClient && 'focus' in focusedClient) {
        try {
          await focusedClient.focus();
        } catch {
          // focus() failed — not critical; navigation is still authoritative.
        }
      }

      if (!navigationHandled && clients.openWindow) {
        try {
          const newClient = await clients.openWindow(target);
          navigationHandled = true;
          if (newClient && 'focus' in newClient) {
            await newClient.focus();
          }
        } catch {
          // openWindow failed too.
        }
      }
    })()
  );
});

/**
 * POST a signed action URL, queueing it for background sync if the network is
 * not there right now.
 */
async function postOrQueue(url) {
  if (typeof url !== 'string' || url === '') {
    return;
  }

  try {
    if (new URL(url, self.location.origin).origin !== self.location.origin) {
      return;
    }
  } catch {
    return;
  }

  try {
    const response = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
    });

    if (response.ok || (response.status >= 400 && response.status < 500)) {
      return;
    }
  } catch {
    // Fall through to the outbox.
  }

  await enqueueOutbox({ url, method: 'POST', headers: {}, body: null });

  if (self.registration.sync) {
    try {
      await self.registration.sync.register('cdh-outbox');
    } catch {
      // Best effort: the page also retries on reconnect.
    }
  }
}

// Background Sync: replay writes that were made while offline.
self.addEventListener('sync', (event) => {
  if (event.tag === 'cdh-outbox') {
    event.waitUntil(replayOutbox());
  }
});

async function replayOutbox() {
  const requests = await readOutbox();

  for (const entry of requests) {
    try {
      const response = await fetch(entry.url, {
        method: entry.method || 'POST',
        headers: entry.headers || {},
        body: entry.body ?? null,
        credentials: 'include',
      });

      if (response.ok) {
        await deleteOutboxEntry(entry.id);
      } else if (response.status >= 400 && response.status < 500) {
        await deleteOutboxEntry(entry.id);
        await notifyClient({
          type: 'outbox-rejected',
          url: entry.url,
          status: response.status,
        });
      }
    } catch {
      // Still offline. The entry stays and the browser will call `sync` again.
      return;
    }
  }
}

function openOutbox() {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('cdh-outbox', 1);

    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains('requests')) {
        db.createObjectStore('requests', { keyPath: 'id', autoIncrement: true });
      }
    };

    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

async function readOutbox() {
  const db = await openOutbox();

  return new Promise((resolve) => {
    const tx = db.transaction('requests', 'readonly');
    const req = tx.objectStore('requests').getAll();
    req.onsuccess = () => resolve(req.result || []);
    req.onerror = () => resolve([]);
  });
}

async function deleteOutboxEntry(id) {
  const db = await openOutbox();

  return new Promise((resolve) => {
    const tx = db.transaction('requests', 'readwrite');
    tx.objectStore('requests').delete(id);
    tx.oncomplete = () => resolve();
    tx.onerror = () => resolve();
  });
}

async function enqueueOutbox(entry) {
  const db = await openOutbox();

  return new Promise((resolve) => {
    const tx = db.transaction('requests', 'readwrite');
    tx.objectStore('requests').add({
      url: entry.url,
      method: entry.method || 'POST',
      headers: entry.headers || {},
      body: entry.body ?? null,
      queuedAt: Date.now(),
    });
    tx.oncomplete = () => resolve();
    tx.onerror = () => resolve();
  });
}

async function notifyClient(message) {
  const clientList = await clients.matchAll({ type: 'window', includeUncontrolled: true });

  for (const client of clientList) {
    client.postMessage(message);
  }
}

// Page-to-worker messages: controlled update activation + offline outbox writes.
self.addEventListener('message', (event) => {
  const message = event.data;

  if (!message) {
    return;
  }

  if (message.type === 'SKIP_WAITING') {
    void self.skipWaiting();
    return;
  }

  if (message.type === 'CLOSE_NOTIFICATIONS_BY_TAG' && typeof message.tag === 'string' && message.tag !== '') {
    event.waitUntil(
      self.registration
        .getNotifications({ tag: message.tag })
        .then((list) => {
          list.forEach((notification) => notification.close());
        })
        .catch(() => undefined)
    );
    return;
  }

  if (message.type !== 'queue-request') {
    return;
  }

  event.waitUntil(
    (async () => {
      await enqueueOutbox({
        url: message.url,
        method: message.method,
        headers: message.headers,
        body: message.body,
      });

      if (self.registration.sync) {
        try {
          await self.registration.sync.register('cdh-outbox');
        } catch {
          // Registration is best effort: the page also retries on reconnect.
        }
      }
    })()
  );
});
