# Модели распознавания лиц

## face_landmarker.task — лендмарки (MediaPipe Tasks Vision)

- Источник: https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task
- Новый FaceLandmarker (Tasks Vision) вместо legacy Face Mesh.
- 478 лендмарков (468 + радужка), индексы совместимы со старым Face Mesh.
- Лицензия: Apache 2.0 (MediaPipe), см. `LICENSE.mediapipe`.
- Используется и на логине, и в калибровке взгляда (WebGazer-трекер).

## sface.onnx — эмбеддинги (SFace, MobileFaceNet, float32)

- Источник: https://github.com/opencv/opencv_zoo/tree/main/models/face_recognition_sface
- Файл: `face_recognition_sface_2021dec.onnx` (переименован в `sface.onnx`).
- Лицензия: Apache 2.0, см. `LICENSE.sface` рядом.
- Вход: `1×3×112×112`, RGB, значения 0..255 (как в OpenCV `FaceRecognizerSF::feature`:
  `blobFromImage(img, 1, (112,112), mean=0, swapRB=true)`).
- Выход: `1×128`, L2-нормализуется в приложении.
- Используется только для подсказки аккаунта после FaceLandmarker.
