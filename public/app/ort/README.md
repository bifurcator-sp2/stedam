# ONNX Runtime Web (wasm)

Файлы взяты из пакета `onnxruntime-web@1.31.1` (`node_modules/onnxruntime-web/dist`):

- `ort-wasm-simd-threaded.js` — загрузчик wasm (копия `.mjs`, переименована в `.js`,
  потому что статика отдаёт `.mjs` как `application/octet-stream`, и Firefox
  отказывается импортировать такой модуль: `NS_ERROR_CORRUPTED_CONTENT`);
- `ort-wasm-simd-threaded.wasm` — wasm-бинарник.

Нужны, чтобы SFace-модель считалась локально без обращений к CDN.
Пути задаются явно в `app/composables/useFaceEmbeddingModel.ts`:

```ts
ort.env.wasm.wasmPaths = {
  mjs: '<baseURL>ort/ort-wasm-simd-threaded.js',
  wasm: '<baseURL>ort/ort-wasm-simd-threaded.wasm'
}
```
