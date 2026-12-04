// public/sw.js
// Service Worker браузерных push-уведомлений (Web Push / VAPID).
// Должен лежать в корне origin (/sw.js), чтобы иметь scope '/'.
// Не бандлится и не хешируется — статический файл из public/.

const DEFAULT_URL = '/app/notifications'
const DEFAULT_TITLE = 'NewNotifications'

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
      await fetch('/api/push/subscriptions', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(subscription.toJSON()),
      })
    } catch (err) {
      console.warn('[sw] pushsubscriptionchange resubscribe failed', err)
    }
  })())
})
