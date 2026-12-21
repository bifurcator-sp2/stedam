# MediaPipe Tasks Vision (wasm)

Файлы из пакета `@mediapipe/tasks-vision@1.4.0` (`node_modules/@mediapipe/tasks-vision/wasm`):

- `vision_wasm_internal.js` — загрузчик wasm;
- `vision_wasm_internal.wasm` — wasm-бинарник.

Подключаются в `app/utils/faceLandmarker.ts` через
`FilesetResolver.forVisionTasks('<baseURL>mediapipe/tasks')`.
Модель — `public/models/face/face_landmarker.task`.
