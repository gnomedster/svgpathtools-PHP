#!/usr/bin/env python3
"""Brute-force reference for Arc::radialrange() (upstream does not implement it).

Usage: python3 tools/oracle_arc.py > tools/golden_arc.json
"""

import json
import os
import random
import sys

import numpy as np

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(root, "tools", "stubs"))
reference = os.environ.get("SVGPATHTOOLS_PYTHON", os.path.join(root, "python-svgpathtools"))
sys.path.insert(0, reference)

try:
    from svgpathtools import parse_path  # noqa: E402
except ImportError as exc:  # pragma: no cover - tooling only
    raise SystemExit(
        "The upstream Python svgpathtools is required to regenerate golden values.\n"
        "Clone it into ./python-svgpathtools or set SVGPATHTOOLS_PYTHON to its repo root."
    ) from exc

FIXED = [
    ("rotated_arc", "M 600,350 L 650,325 A 25,25 -30 0,1 700,300 L 750,275", 1, (600, 275)),
    ("circle_arc", "M 100,0 A 100,100 0 1,1 100,0.001", 0, (0, 0)),
    ("ellipse_arc", "M 0,0 A 50,20 20 0,1 60,10", 0, (10, 5)),
    ("short_arc", "M 0,0 A 10,10 0 0,1 15,0", 0, (-3, 2)),
]


def random_cases(count=25):
    rng = random.Random(20261129)
    cases = []
    for index in range(count):
        x0 = rng.uniform(-20, 20)
        y0 = rng.uniform(-20, 20)
        rx = rng.uniform(2, 40)
        ry = rng.uniform(2, 40)
        rotation = rng.uniform(-90, 90)
        large = rng.choice([0, 1])
        sweep = rng.choice([0, 1])
        dx = rng.uniform(-0.8 * rx, 0.8 * rx)
        dy = rng.uniform(-0.8 * ry, 0.8 * ry)
        d = f"M {x0},{y0} A {rx},{ry} {rotation} {large},{sweep} {x0 + dx},{y0 + dy}"
        origin = (rng.uniform(-40, 40), rng.uniform(-40, 40))
        cases.append((f"random_{index}", d, 0, origin))
    return cases


def main():
    samples = np.linspace(0.0, 1.0, 300_001)
    output = {}
    for name, d, index, origin in FIXED + random_cases():
        arc = parse_path(d)[index]
        o = complex(*origin)
        points = np.array([arc.point(float(t)) for t in samples])
        distances = np.abs(points - o)
        minimum = int(np.argmin(distances))
        maximum = int(np.argmax(distances))
        output[name] = {
            "d": d,
            "index": index,
            "origin": list(origin),
            "min": [float(distances[minimum]), float(samples[minimum])],
            "max": [float(distances[maximum]), float(samples[maximum])],
        }
    json.dump(output, sys.stdout, indent=2)


if __name__ == "__main__":
    main()
