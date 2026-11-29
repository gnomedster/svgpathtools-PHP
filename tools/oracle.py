#!/usr/bin/env python3
"""Generate golden values with the upstream Python svgpathtools.

Usage: python3 tools/oracle.py tools/cases.json > tools/golden.json
"""

import json
import os
import sys

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(root, "tools", "stubs"))
reference = os.environ.get("SVGPATHTOOLS_PYTHON", os.path.join(root, "python-svgpathtools"))
sys.path.insert(0, reference)

try:
    from svgpathtools import parse_path
except ImportError as exc:  # pragma: no cover - tooling only
    raise SystemExit(
        "The upstream Python svgpathtools is required to regenerate golden values.\n"
        "Clone it into ./python-svgpathtools or set SVGPATHTOOLS_PYTHON to its repo root."
    ) from exc


def compute_case(case):
    path = parse_path(case["d"])
    result = {
        "length": path.length(),
        "bbox": list(path.bbox()),
        "segment_count": len(path),
        "points": [],
        "segment_lengths": [],
    }
    for t in case.get("t_values", [0.0, 0.25, 0.5, 0.75, 1.0]):
        point = path.point(t)
        result["points"].append([point.real, point.imag])
    for segment in path:
        result["segment_lengths"].append(segment.length())
    result["segments"] = []
    for segment in path:
        properties = {
            "class": type(segment).__name__,
            "length": segment.length(),
            "bbox": list(segment.bbox()),
        }
        for t in (0.0, 0.5, 1.0):
            point = segment.point(t)
            properties[f"point_{t}"] = [point.real, point.imag]
            derivative = segment.derivative(t)
            properties[f"derivative_{t}"] = [derivative.real, derivative.imag]
            tangent = segment.unit_tangent(t)
            properties[f"tangent_{t}"] = [tangent.real, tangent.imag]
            properties[f"curvature_{t}"] = segment.curvature(t)
        result["segments"].append(properties)
    try:
        if path.isclosed():
            result["area"] = path.area()
    except (AssertionError, ValueError, ZeroDivisionError):
        pass

    xmin, xmax, ymin, ymax = path.bbox()
    y = (ymin + ymax) / 2
    from svgpathtools import Line, Path  # noqa: E402
    test_path = Path(Line(complex(xmin - 1, y), complex(xmax + 1, y)))
    intersections = path.intersect(test_path)
    result["intersections"] = sorted(float(item[0][0]) for item in intersections)

    result["ilength"] = [path.ilength(path.length() * f) for f in (0.25, 0.5, 0.75)]
    from svgpathtools import Arc  # noqa: E402
    if not any(isinstance(segment, Arc) for segment in path):
        result["radialrange"] = [
            [value, float(t), int(index)]
            for value, t, index in path.radialrange(complex(xmin - 1, ymin - 1))
        ]
    result["cropped_length"] = path.cropped(0.25, 0.75).length()
    return result


def main():
    with open(sys.argv[1], encoding="utf-8") as handle:
        cases = json.load(handle)
    output = {case["name"]: compute_case(case) for case in cases}
    json.dump(output, sys.stdout, indent=2)


if __name__ == "__main__":
    main()
