# ONNX Runtime Web (wasm)

Файлы взяты из пакета `onnxruntime-web@1.31.1` (`node_modules/onnxruntime-web/dist`):

- `ort-wasm-simd-threaded.mjs` — загрузчик wasm;
- `ort-wasm-simd-threaded.wasm` — wasm-бинарник.

Нужны, чтобы SFace-модель считалась локально без обращений к CDN.
Путь подключается в `app/composables/useFaceEmbeddingModel.ts`:
`ort.env.wasm.wasmPaths = '<baseURL>ort/'`.
