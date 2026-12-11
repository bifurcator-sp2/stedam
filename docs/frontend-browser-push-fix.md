# Инструкция для агента фронтенда: браузерные push-уведомления

Документ описывает, что нужно поправить в Nuxt-фронтенде
(`/home/stedam-app/nuxt-app`), чтобы браузерные push-уведомления работали
локально на `http://stedam.localhost` и не ломались на проде.

> **Текущий статус:** бэкенд и собранный `public/app/sw.js` в
> `/home/stedam` уже исправлены. **Исходники фронтенда не менялись.**
> Главная проблема — исходный `public/sw.js` всё ещё старая версия и при
> следующей сборке перезапишет исправленный артефакт.

---

## 1. Контекст

| Что | Где |
|---|---|
| Фронтенд | `/home/stedam-app/nuxt-app` |
| Nuxt | 4, `baseURL: '/app/'`, `ssr: false`, `nitro.preset: 'static'` |
| Куда собирается | `nitro.output.publicDir = '/home/stedam/public/app'` |
| Симлинк | `/home/stedam-app/nuxt-app/dist -> /home/stedam/public/app` |
| Бэкенд | Laravel, `/home/stedam`, API `/api/push/*` |
| Текущий исправленный SW | `/home/stedam/public/app/sw.js` (поправлен вручную) |
| Исходник SW | `/home/stedam-app/nuxt-app/public/sw.js` (**старый, без push**) |

Что уже проверено на бэкенде и в браузере:

- `http://stedam.localhost` — secure context в Chromium (`isSecureContext === true`);
  сам `.localhost` не был причиной.
- VAPID JWT теперь подписывается в формате JWS ES256 (raw `R||S`), FCM его
  принимает.
- Payload шифруется по RFC 8291/8188 и расшифровывается независимой
  реализацией.
- API подписок на `.localhost` работает: логин + `POST /api/push/subscriptions`
  → `201`.

Осталось привести исходник фронтенда в соответствие с уже исправленным
билдом.

---

## 2. Диагноз: что не так во фронтенде

1. **В `public/sw.js` нет обработчика `push`.** Push приходит, но
   `showNotification()` никто не вызывает → уведомление не показывается.
2. **Нет `install`/`activate` с `skipWaiting()`/`claim()`.** Старая версия SW
   может оставаться активной до закрытия всех вкладок.
3. **`pushsubscriptionchange` отправляет POST без `X-XSRF-TOKEN`.** Sanctum
   отвечает `419`, переподписка не сохраняется.
4. **`useBrowserPush.ts` → `getRegistration()` возвращает существующую
   регистрацию, не вызывая `update()`.** После деплоя нового SW старый может
   оставаться активным.
5. **`plugins/browser-push.client.ts` срабатывает один раз при старте SPA.**
   Если пользователь вошёл позже без перезагрузки, `syncOnLogin()` не
   вызывается.

`PushNotificationsToggle.vue`, `LogoutButton.vue` и routeRules в
`nuxt.config.ts` — в целом корректные, их можно не менять.

---

## 3. Правки

### 3.1. `public/sw.js` — заменить полностью

Файл должен остаться в `public/sw.js` (не переносить в корень проекта:
сборка сама кладёт его в `/app/sw.js`).

```js
// public/sw.js
// Service Worker браузерных push-уведомлений (Web Push / VAPID).
// При сборке Nuxt копируется в publicDir как /app/sw.js (baseURL '/app/'),
// поэтому регистрируется со scope '/app/'.
// Не бандлится и не хешируется — статический файл из public/.

const DEFAULT_URL = '/app/notifications'
const DEFAULT_TITLE = 'NewNotifications'
const DEFAULT_ICON = '/app/favicon.ico'

// Новый SW должен активироваться сразу, не дожидаясь закрытия всех вкладок.
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))

// Push от бэкенда: показываем уведомление. Без этого обработчика браузер
// либо не показывает ничего, либо показывает служебное «сайт обновился».
self.addEventListener('push', (event) => {
  let payload = {}
  try {
    payload = event.data ? event.data.json() : {}
  } catch (_) {
    payload = { body: event.data ? event.data.text() : '' }
  }

  const title = typeof payload.title === 'string' && payload.title
    ? payload.title
    : DEFAULT_TITLE
  const body = typeof payload.body === 'string' && payload.body
    ? payload.body
    : DEFAULT_TITLE
  const url = typeof payload.url === 'string' && payload.url
    ? payload.url
    : DEFAULT_URL

  const options = {
    body,
    icon: payload.icon || DEFAULT_ICON,
    data: { url, raw: payload },
  }

  if (payload.badge) options.badge = payload.badge

  event.waitUntil(self.registration.showNotification(title, options))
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
```

### 3.2. `app/composables/useBrowserPush.ts` — обновить `getRegistration()`

Сейчас (около строк 65–70):

```ts
async function getRegistration(): Promise<ServiceWorkerRegistration> {
  const existing = await navigator.serviceWorker.getRegistration(SW_SCOPE)
  if (existing) return existing
  const reg = await navigator.serviceWorker.register(SW_URL, { scope: SW_SCOPE })
  await navigator.serviceWorker.ready
  return reg
}
```

Заменить на:

```ts
async function getRegistration(): Promise<ServiceWorkerRegistration> {
  const existing = await navigator.serviceWorker.getRegistration(SW_SCOPE)

  if (existing) {
    // Подтянуть свежий sw.js: иначе после фикса push-обработчика старый SW
    // может оставаться активным до следующей навигации/перезагрузки.
    await existing.update().catch(() => {})
    await navigator.serviceWorker.ready
    return existing
  }

  const reg = await navigator.serviceWorker.register(SW_URL, {
    scope: SW_SCOPE,
    updateViaCache: 'none'
  })
  await navigator.serviceWorker.ready
  return reg
}
```

`SW_URL = '/app/sw.js'` и `SW_SCOPE = '/app/'` менять не нужно.

### 3.3. `app/plugins/browser-push.client.ts` — заменить полностью

Сейчас плагин проверяет `user.value` один раз при старте. Нужно реагировать
на вход, который случился позже:

```ts
// app/plugins/browser-push.client.ts
//
// Триггер подписки «по входу» (см. docs/browser-push-spec.md §4.3):
// если пользователь авторизован и браузер уже разрешил уведомления —
// тихо (без запроса разрешения) обновляем/создаём push-подписку.
import { watch } from 'vue'

export default defineNuxtPlugin(() => {
  const { user } = useSanctumAuth()
  const { syncOnLogin, refreshState } = useBrowserPush()

  // Плагин выполняется один раз при старте SPA, а вход может произойти
  // позже без перезагрузки — поэтому реагируем на появление пользователя.
  watch(
    () => Boolean(user.value),
    (loggedIn) => {
      if (!loggedIn) return
      refreshState()
        .then(() => syncOnLogin())
        .catch(() => {})
    },
    { immediate: true }
  )
})
```

### 3.4. Что НЕ менять

- `SW_URL`, `SW_SCOPE`, пути `/api/push/*`.
- Формат тела `sub.toJSON()` — бэкенд сам разбирает `endpoint`/`keys`.
- Payload push: `{ type, title, body, url, data }`, текст фиксированный
  `NewNotifications`.
- `PushNotificationsToggle.vue` и `LogoutButton.vue` — логика корректная.
- `nuxt.config.ts` routeRules для `/app/sw.js` уже содержат
  `Cache-Control: no-cache` и `Service-Worker-Allowed: /app/`.
- Бэкенд `/home/stedam` — не трогать.

---

## 4. Сборка

**Внимание:** `nitro.output.publicDir` указывает на
`/home/stedam/public/app`, то есть `npm run build` перезапишет собранные
файлы бэкенда, включая `sw.js`. Сначала внесите правки из раздела 3, потом
собирайте.

```bash
cd /home/stedam-app/nuxt-app

node --check public/sw.js
grep -n "addEventListener('push'" public/sw.js
npm run typecheck

npm run build

grep -n "addEventListener('push'" /home/stedam/public/app/sw.js
```

После сборки `push`-обработчик должен быть и в исходнике, и в
`/home/stedam/public/app/sw.js`.

---

## 5. Проверка в браузере

1. Открыть `http://stedam.localhost/app`, войти.
2. DevTools → Application → Service Workers: `/app/sw.js`, scope `/app/`,
   статус `activated`.
3. Профиль → включить push-уведомления.
4. Проверить запись в `push_subscriptions`.
5. Вызвать database-уведомление.
6. Ожидаемо: появляется `NewNotifications`, клик ведёт на
   `/app/notifications`.

Если установлен старый SW:

- DevTools → Application → Service Workers → **Update** или **Unregister**;
- либо hard reload страницы.

В коде это дополнительно закрыто `existing.update()` и
`updateViaCache: 'none'`.

---

## 6. Критерии приёмки

- [ ] `node --check public/sw.js` проходит.
- [ ] В `public/sw.js` есть `addEventListener('push'`.
- [ ] В `public/sw.js` есть `showNotification`.
- [ ] В `pushsubscriptionchange` отправляется `X-XSRF-TOKEN` (через
      `self.cookieStore`).
- [ ] `getRegistration()` вызывает `existing.update()` и регистрирует с
      `updateViaCache: 'none'`.
- [ ] Плагин реагирует на вход через `watch(() => Boolean(user.value))`.
- [ ] После `npm run build` в `/home/stedam/public/app/sw.js` есть
      `push`-обработчик.
- [ ] `npm run typecheck` не даёт новых ошибок.
- [ ] В браузере push включается, подписка сохраняется и уведомление
      отображается.
- [ ] Бэкенд не изменён; коммитов/пушей нет (если не сказано иное).

---

## 7. Git-замечание

В фронтенд-репозитории `public/sw.js` сейчас **untracked**:

```bash
git -C /home/stedam-app/nuxt-app status --short public/sw.js
# ?? public/sw.js
```

Если файл не добавить в репозиторий, чистый clone/build не получит SW.
Это нужно учесть в рамках правил фронтенд-проекта. Без отдельного указания
не коммитить.

---

## 8. Контракт бэкенда (для справки)

| Метод | Путь | Назначение |
|---|---|---|
| `GET` | `/api/push/vapid-public-key` | `{ publicKey: "<base64url>" }`, без авторизации |
| `POST` | `/api/push/subscriptions` | `sub.toJSON()`, `auth:sanctum`, CSRF |
| `DELETE` | `/api/push/subscriptions` | `{ endpoint }`, `auth:sanctum`, CSRF |

Payload push:

```json
{
  "type": "NewNotifications",
  "title": "NewNotifications",
  "body": "NewNotifications",
  "url": "/app/notifications",
  "data": { "...": "данные database-уведомления" }
}
```

Backend-тесты уже проходят:

```bash
docker exec stedam-laravel.test-1 php artisan test \
  tests/Unit/Infrastructure/WebPush tests/Feature/Notifications
```

---

## 9. Если что-то не работает

| Симптом | Что проверить |
|---|---|
| Уведомление не появляется | Есть ли `push`-обработчик в `sw.js`; обновился ли SW; разрешение `granted` |
| `push subscribe failed: 419` | Нет `X-XSRF-TOKEN`; в SW нет `cookieStore` (не Chromium) — подписка переотправится через `syncOnLogin` при следующем входе |
| Старый SW не обновляется | DevTools → Update/Unregister; `existing.update()`, `updateViaCache: 'none'` |
| `403/410` от push-сервиса | Это бэкенд/подписка, не фронт; 410 — подписка протухла, переподписаться |
| `push subscribe failed: 401` | Пользователь не авторизован / сессия Sanctum не установлена |
| `415/422` | Проверить, что отправляется `sub.toJSON()`, а не сам объект `PushSubscription` |
