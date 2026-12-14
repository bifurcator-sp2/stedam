// public/sw.js
// Service Worker браузерных push-уведомлений (Web Push / VAPID).
// При сборке Nuxt копируется в publicDir как /app/sw.js (baseURL '/app/'),
// поэтому регистрируется со scope '/app/'.
// Не бандлится и не хешируется — статический файл из public/.

const DEFAULT_URL = '/app/profile/notifications'
const DEFAULT_TITLE = 'NewNotifications'
const DEFAULT_ICON = '/app/favicon.ico'

// Новый SW должен активироваться сразу, не дожидаясь закрытия всех вкладок.
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))

// Push от бэкенда. Системное уведомление физически не показываем: приложение
// реагирует само — Service Worker пересылает событие открытым вкладкам, а они
// тихо перезапрашивают счётчик непрочитанных (app/composables/useNotifications.ts).
//
// showNotification всё равно вызываем и тут же закрываем: подписка создана с
// userVisibleOnly: true, и если на push не показать ни одного уведомления,
// Chrome сам покажет служебное «сайт обновился в фоне».
const SILENT_TAG = 'stedam-silent-push'

self.addEventListener('push', (event) => {
  let payload = {}
  try {
    payload = event.data ? event.data.json() : {}
  } catch (_) {
    payload = { body: event.data ? event.data.text() : '' }
  }

  const url = typeof payload.url === 'string' && payload.url
    ? payload.url
    : DEFAULT_URL

  event.waitUntil((async () => {
    // 1. Открытые вкладки: сигнал «перезапроси данные».
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
    for (const client of windows) {
      client.postMessage({ type: 'push', payload })
    }

    // 2. Молчаливое уведомление — только чтобы выполнить контракт браузера,
    //    и сразу закрываем, чтобы пользователь его не видел.
    await self.registration.showNotification(DEFAULT_TITLE, {
      body: DEFAULT_TITLE,
      icon: DEFAULT_ICON,
      tag: SILENT_TAG,
      silent: true,
      data: { url, raw: payload },
    })
    const shown = await self.registration.getNotifications({ tag: SILENT_TAG })
    shown.forEach(notification => notification.close())
  })())
})

// Клик по уведомлению: фокусируем существующую вкладку или открываем новую.
self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const url = event.notification.data?.url || DEFAULT_URL

  event.waitUntil((async () => {
    const clientsList = await clients.matchAll({ type: 'window', includeUncontrolled: true })
    for (const c of clientsList) {
      if ('focus' in c) {
        if ('navigate' in c) {
          try { await c.navigate(url) } catch (_) { /* navigate может быть недоступен */ }
        }
        return c.focus()
      }
    }
    return clients.openWindow(url)
  })())
})

// VAPID public key из base64url в Uint8Array для applicationServerKey.
function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4)
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/')
  const raw = atob(base64)
  const out = new Uint8Array(raw.length)
  for (let i = 0; i < raw.length; ++i) out[i] = raw.charCodeAt(i)
  return out
}

// Sanctum-запросы из stateful SPA требуют X-XSRF-TOKEN. В Service Worker
// нет document.cookie, но в Chromium доступен Cookie Store API.
async function xsrfToken() {
  try {
    if (self.cookieStore) {
      const cookie = await self.cookieStore.get('XSRF-TOKEN')
      return cookie ? decodeURIComponent(cookie.value) : null
    }
  } catch (_) {
    // Cookie Store API может быть недоступен/запрещён — просто без заголовка.
  }
  return null
}

// Браузер может сам инвалидировать подписку — переоформляем молча,
// если пользователь уже дал разрешение.
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    let subscription = null
    try {
      const res = await fetch('/api/push/vapid-public-key', { credentials: 'include' })
      const { publicKey } = await res.json()
      subscription = await self.registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(publicKey),
      })

      const headers = { 'Content-Type': 'application/json', Accept: 'application/json' }
      const token = await xsrfToken()
      if (token) headers['X-XSRF-TOKEN'] = token

      await fetch('/api/push/subscriptions', {
        method: 'POST',
        credentials: 'include',
        headers,
        body: JSON.stringify(subscription.toJSON()),
      })
    } catch (err) {
      console.warn('[sw] pushsubscriptionchange resubscribe failed', err)
    }
  })())
})
