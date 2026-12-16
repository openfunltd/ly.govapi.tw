#!/bin/bash
# ivod_frames.py 用的人臉模型（opencv_zoo）：YuNet 偵測（MIT）、SFace 特徵（Apache-2.0）
# 挑頭像判斷眼睛張開：MediaPipe Face Landmarker（Apache-2.0，要 pip install mediapipe；沒裝就改用抬頭比值）
cd "$(dirname "$0")" && mkdir -p models && cd models
for f in face_detection_yunet/face_detection_yunet_2023mar.onnx face_recognition_sface/face_recognition_sface_2021dec.onnx; do
  [ -s "$(basename $f)" ] || curl -sfL -o "$(basename $f)" "https://github.com/opencv/opencv_zoo/raw/main/models/$f"
done
[ -s face_landmarker.task ] || curl -sfL -o face_landmarker.task https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task
ls -la
