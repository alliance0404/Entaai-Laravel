#!/usr/bin/env python3
import sys, json, os

try:
    import cv2
    import numpy as np
except Exception as e:
    print(json.dumps({"ok": False, "error": "import_error", "detail": str(e)}))
    sys.exit(0)


def main():
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "missing_path"}))
        return

    path = sys.argv[1]
    if not os.path.isfile(path):
        print(json.dumps({"ok": False, "error": "file_not_found"}))
        return

    img = cv2.imread(path)
    if img is None:
        print(json.dumps({"ok": False, "error": "imread_failed"}))
        return

    h, w = img.shape[:2]
    max_side = max(h, w)
    if max_side > 256:
        scale = 256.0 / max_side
        img = cv2.resize(img, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)

    gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    hsv = cv2.cvtColor(img, cv2.COLOR_BGR2HSV)

    sat_mean = float(np.mean(hsv[:, :, 1]))
    lap_var = float(cv2.Laplacian(gray, cv2.CV_64F).var())

    edges = cv2.Canny(gray, 100, 200)
    edge_density = float(np.mean(edges > 0))

    small = cv2.resize(img, (64, 64), interpolation=cv2.INTER_AREA)
    quant = (small // 32) * 32
    uniq = int(len(np.unique(quant.reshape(-1, 3), axis=0)))

    score = 0.0
    if uniq < 120:
        score += 0.5
    if lap_var < 90:
        score += 0.25
    if edge_density < 0.07:
        score += 0.15
    if sat_mean > 70:
        score += 0.1

    is_cartoon = score >= 0.75

    print(json.dumps({
        "ok": True,
        "is_cartoon": is_cartoon,
        "score": round(score, 3),
        "metrics": {
            "unique_colors": uniq,
            "laplacian_var": round(lap_var, 3),
            "edge_density": round(edge_density, 4),
            "saturation_mean": round(sat_mean, 3),
        },
    }))


if __name__ == "__main__":
    main()
