#!/usr/bin/env python3
import json
import sys
from typing import Optional

try:
    import cv2  # type: ignore
except Exception:
    print(json.dumps({"ok": False, "error": "missing_opencv"}))
    sys.exit(0)


def is_white_pixel(r: int, g: int, b: int, a: Optional[int]) -> bool:
    if a is not None and a <= 55:
        return True
    mn = min(r, g, b)
    mx = max(r, g, b)
    lum = (0.2126 * r) + (0.7152 * g) + (0.0722 * b)
    return mn >= 215 or (lum >= 220 and (mx - mn) <= 35)


def main() -> None:
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "missing_path"}))
        return

    path = sys.argv[1]
    img = cv2.imread(path, cv2.IMREAD_UNCHANGED)
    if img is None:
        print(json.dumps({"ok": False, "error": "unreadable"}))
        return

    height, width = img.shape[:2]
    if width <= 0 or height <= 0:
        print(json.dumps({"ok": False, "error": "invalid_dimensions"}))
        return

    channels = 1 if img.ndim == 2 else img.shape[2]

    def sample(x: int, y: int) -> bool:
        if channels == 1:
            v = int(img[y, x])
            return is_white_pixel(v, v, v, None)
        if channels >= 4:
            b, g, r, a = img[y, x]
            return is_white_pixel(int(r), int(g), int(b), int(a))
        b, g, r = img[y, x]
        return is_white_pixel(int(r), int(g), int(b), None)

    corner_samples = 6
    block = int(max(2, round(min(width, height) * 0.08)))
    block = int(min(block, int(min(width, height) / 2)))
    step_x = block / (corner_samples - 1) if corner_samples > 1 else 0
    step_y = block / (corner_samples - 1) if corner_samples > 1 else 0

    corners = [
        (0, 0),
        (width - 1 - block, 0),
        (0, height - 1 - block),
        (width - 1 - block, height - 1 - block),
    ]

    white_corners = 0
    total_corners = 0
    for x0, y0 in corners:
        x0 = max(0, int(x0))
        y0 = max(0, int(y0))
        for i in range(corner_samples):
            for j in range(corner_samples):
                x = int(min(width - 1, round(x0 + (i * step_x))))
                y = int(min(height - 1, round(y0 + (j * step_y))))
                if sample(x, y):
                    white_corners += 1
                total_corners += 1

    corner_ratio = (white_corners / total_corners) if total_corners else 0.0

    samples_per_edge = 24
    margin = int(max(2, round(min(width, height) * 0.03)))
    margin = int(min(margin, int(min(width, height) / 3)))
    inner_width = max(1, (width - 1) - (margin * 2))
    inner_height = max(1, (height - 1) - (margin * 2))

    coords = set()
    for i in range(samples_per_edge):
        x = int(round(margin + (i * inner_width / max(samples_per_edge - 1, 1))))
        coords.add((x, margin))
        coords.add((x, height - 1 - margin))
    for i in range(samples_per_edge):
        y = int(round(margin + (i * inner_height / max(samples_per_edge - 1, 1))))
        coords.add((margin, y))
        coords.add((width - 1 - margin, y))

    white_edges = 0
    total_edges = 0
    for x, y in coords:
        if sample(x, y):
            white_edges += 1
        total_edges += 1

    edge_ratio = (white_edges / total_edges) if total_edges else 0.0
    ratio = max(corner_ratio, edge_ratio)

    print(json.dumps({"ok": True, "white_ratio": ratio}))


if __name__ == "__main__":
    main()
