#!/usr/bin/env python3
import sys, json, argparse, os

try:
    import cv2
except Exception as e:
    print(json.dumps({"ok": False, "error": "import_error", "detail": str(e)}))
    sys.exit(0)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("image", help="path to image (local)")
    ap.add_argument("--max-side", type=int, default=640)
    args = ap.parse_args()

    path = args.image
    if not os.path.isfile(path):
        print(json.dumps({"ok": False, "error": "file_not_found"}))
        return

    img = cv2.imread(path)
    if img is None:
        print(json.dumps({"ok": False, "error": "imread_failed"}))
        return

    orig_h, orig_w = img.shape[:2]
    m = max(orig_h, orig_w)
    scale = 1.0
    if m > args.max_side:
        scale = args.max_side / float(m)
        img = cv2.resize(img, (int(orig_w * scale), int(orig_h * scale)), interpolation=cv2.INTER_AREA)

    gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    faces_count = 0
    best_faces = None
    cascade_specs = [
        ("haarcascade_frontalface_default.xml", 1.1, 5, (50, 50)),
        ("haarcascade_frontalface_alt2.xml", 1.1, 4, (40, 40)),
        ("haarcascade_profileface.xml", 1.1, 4, (40, 40)),
        ("lbpcascade_frontalface.xml", 1.1, 3, (40, 40)),
        ("haarcascade_frontalface_default.xml", 1.05, 3, (24, 24)),
        ("haarcascade_frontalface_alt2.xml", 1.05, 3, (24, 24)),
        ("haarcascade_profileface.xml", 1.05, 3, (24, 24)),
    ]
    for filename, scale_factor, min_neighbors, min_size in cascade_specs:
        cascade_path = cv2.data.haarcascades + filename
        if not os.path.isfile(cascade_path):
            continue
        clf = cv2.CascadeClassifier(cascade_path)
        faces = clf.detectMultiScale(
            gray,
            scaleFactor=scale_factor,
            minNeighbors=min_neighbors,
            minSize=min_size,
        )
        if len(faces) > faces_count:
            faces_count = len(faces)
            best_faces = faces

    if faces_count > 1:
        faces_for_area = best_faces if best_faces is not None else []
        areas = [(fw * fh) for (_, _, fw, fh) in faces_for_area]
        max_area = max(areas) if areas else 0
        if max_area > 0:
            dominant = [i for i, a in enumerate(areas) if a >= (max_area * 0.55)]
            if len(dominant) == 1:
                faces_count = 1
            else:
                faces_count = len(dominant)

    box = None
    source = None
    if faces_count > 0 and best_faces is not None:
        areas = [(fw * fh) for (_, _, fw, fh) in best_faces]
        idx = areas.index(max(areas)) if areas else 0
        fx, fy, fw, fh = best_faces[idx]
        scale_x = orig_w / float(img.shape[1])
        scale_y = orig_h / float(img.shape[0])
        box = [
            int(round(fx * scale_x)),
            int(round(fy * scale_y)),
            int(round(fw * scale_x)),
            int(round(fh * scale_y)),
        ]
        source = "haar"

    if faces_count == 0:
        _, mask = cv2.threshold(gray, 245, 255, cv2.THRESH_BINARY_INV)
        kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (5, 5))
        mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, kernel, iterations=2)
        contours, _ = cv2.findContours(mask, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        min_area = (img.shape[0] * img.shape[1]) * 0.02
        large = [c for c in contours if cv2.contourArea(c) >= min_area]
        if len(large) == 1:
            faces_count = 1
        elif len(large) > 1:
            areas = sorted([cv2.contourArea(c) for c in large], reverse=True)
            if areas and (areas[0] / max(sum(areas), 1)) >= 0.75:
                faces_count = 1
        if faces_count == 1 and large:
            largest = max(large, key=cv2.contourArea)
            x, y, w, h = cv2.boundingRect(largest)
            scale_x = orig_w / float(img.shape[1])
            scale_y = orig_h / float(img.shape[0])
            box = [
                int(round(x * scale_x)),
                int(round(y * scale_y)),
                int(round(w * scale_x)),
                int(round(h * scale_y)),
            ]
            source = "contour"

    payload = {"ok": True, "faces": faces_count}
    if box:
        payload["box"] = box
    if source:
        payload["source"] = source
    print(json.dumps(payload))


if __name__ == "__main__":
    main()
