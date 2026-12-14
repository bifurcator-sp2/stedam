# SFace (MobileFaceNet) ONNX

Модель распознавания лиц для локального матчинга в браузере.

- Источник: https://github.com/opencv/opencv_zoo/tree/main/models/face_recognition_sface
- Файл: `face_recognition_sface_2021dec_int8.onnx`
- Лицензия: Apache 2.0, см. `LICENSE.sface` рядом.
- Вход: `1×3×112×112`, RGB, значения 0..255 (как в OpenCV `FaceRecognizerSF::feature`:
  `blobFromImage(img, 1, (112,112), mean=0, swapRB=true)`).
- Выход: `1×128`, L2-нормализуется в приложении.

Используется только для подсказки аккаунта после Face Mesh; само лицо
не является фактором аутентификации — вход по-прежнему требует код из письма.
