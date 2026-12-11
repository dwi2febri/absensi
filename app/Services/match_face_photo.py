import base64
import json
import math
import os
from pathlib import Path
import sys

os.environ['OPENCV_IO_MAX_IMAGE_PIXELS'] = '16777216'

import cv2
import numpy as np


class FaceQualityError(ValueError):
    pass


def detect_face(encoded, detector):
    image = cv2.imdecode(np.frombuffer(base64.b64decode(encoded, validate=True), np.uint8), cv2.IMREAD_COLOR)
    if image is None:
        raise FaceQualityError('invalid_image')
    height, width = image.shape[:2]
    if max(height, width) > 960:
        scale = 960 / max(height, width)
        image = cv2.resize(image, (max(1, round(width * scale)), max(1, round(height * scale))))
        height, width = image.shape[:2]
    detector.setInputSize((width, height))
    _, faces = detector.detect(image)
    if faces is None or len(faces) == 0:
        raise FaceQualityError('no_face')
    if len(faces) != 1:
        raise FaceQualityError('multiple_faces')
    if min(faces[0][2:4]) < 55:
        raise FaceQualityError('face_too_small')
    return image, faces[0]


def feature(encoded, detector, recognizer):
    image, face = detect_face(encoded, detector)
    return recognizer.feature(recognizer.alignCrop(image, face))


def main():
    directory = Path(sys.argv[1])
    cv2.setNumThreads(2)
    detector = cv2.FaceDetectorYN.create(str(directory / 'face_detection_yunet_2023mar.onnx'), '', (320, 320))
    payload = json.load(sys.stdin)

    if sys.argv[2:] == ['validate-registration']:
        try:
            detect_face(payload['capture'], detector)
        except FaceQualityError as error:
            print(json.dumps({'invalid': str(error)}))
            return
        print(json.dumps({'valid': True}))
        return

    recognizer = cv2.FaceRecognizerSF.create(str(directory / 'face_recognition_sface_2021dec.onnx'), '')
    vectors = {}
    for key in ('reference', 'capture'):
        try:
            vectors[key] = feature(payload[key], detector, recognizer)
        except (ValueError, cv2.error):
            print(json.dumps({'invalid': key}))
            return
    score = recognizer.match(vectors['reference'], vectors['capture'], cv2.FaceRecognizerSF_FR_COSINE)
    if not math.isfinite(score):
        raise ValueError('invalid model result')
    print(json.dumps({'score': float(score)}))


if __name__ == '__main__':
    main()
