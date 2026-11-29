# svgpathtools — native PHP port

This directory contains a native PHP port of [svgpathtools](https://github.com/mathandy/svgpathtools).
The PHP port lives in `src/`. The upstream Python project is **not** part of the
published repository; a local checkout in `python-svgpathtools/` is ignored by
Git and is only needed to regenerate the differential-test golden files.

## Compatibility

* Verified on **PHP 8.5.13** (WSL2) with Composer 2.10.3.
* Source uses only PHP 8.1+ features (readonly properties, union types, named
  arguments, first-class callables). **No PHP 8.6-only features** are used, so
  the port also runs on 8.5.x.
* Required extensions: `dom`, `xmlreader`, `mbstring`.

## Layout

| PHP namespace | Directory | Python counterpart |
|---|---|---|
| `SvgPathTools\Math` | `src/Math` | `numpy` replacements: `Complex`, `Polynomial`, `Matrix3`, `Roots`, `Quadrature`, `Constants` |
| `SvgPathTools\Geometry` | `src/Geometry` | `path.py`, `bezier.py` (segments, `Path`, transforms, intersection algorithms) |
| `SvgPathTools\Parser` | `src/Parser` | `parser.py` (`parse_path`, `parse_transform`) |
| `SvgPathTools\Io` | `src/Io` | `svg_to_paths.py`, `document.py`, `svg_io_sax.py`, `paths2svg.py` |
| `SvgPathTools\Tools` | `src/Tools` | `polytools.py`, `misctools.py`, `smoothing.py` |
| `SvgPathTools\Exception` | `src/Exception` | warning/exception types |
| `SvgPathTools\Facade` | `src/Facade.php` | package-level exports of `__init__.py` |

## Installation

```bash
composer install
```

## Quick start

```php
<?php
require 'vendor/autoload.php';

use SvgPathTools\Facade;
use SvgPathTools\Math\Complex;

$path = Facade::parsePath('M 100,100 L 300,100 L 200,300 Z');
echo count($path);          // 3
echo $path->d();            // M 100,100 L 300,100 L 200,300 L 100,100
echo $path->length();       // 647.21359549996
[$xmin, $xmax, $ymin, $ymax] = $path->bbox();

$point = $path->point(0.5); // Complex
echo $point->real . ',' . $point->imag;

$transform = Facade::parseTransform('translate(10,20) rotate(30)');
$rotated = $path->transformed($transform);
```

## Key design decisions

* **Points are `Complex` objects.** Python's `complex` is used as the point and
  vector type throughout upstream; PHP has no complex primitive or operator
  overloading, so arithmetic is expressed as method chains
  (`$a->add($b)->mul($t)`).
* **`Polynomial` replaces `numpy.poly1d`**, with complex coefficients in
  descending order, `derivative()`, `integral()`, evaluation and arithmetic.
* **Root finding** uses a deterministic Aberth–Ehrlich iteration implemented in
  pure PHP (`SvgPathTools\Math\Roots`), replacing `numpy.roots`.
* **Integration** uses adaptive Simpson quadrature
  (`SvgPathTools\Math\Quadrature`) plus the upstream recursive `segmentLength`
  fallback, replacing `scipy.integrate.quad`.
* **Matrices** are a minimal 3×3 homogeneous `Matrix3` class instead of numpy
  arrays; SVG transforms parse into these and compose by multiplication.
* **SVG I/O** uses `DOMDocument`/`XMLReader` instead of ElementTree/minidom and
  builds SVG markup without `svgwrite`.
* **`Path` implements `ArrayAccess`, `IteratorAggregate` and `Countable`** to
  mirror Python's `MutableSequence` behaviour. Segment properties (`start`,
  `end`, `control`, etc.) are public and mutable.

## Verification

```bash
# PHPUnit suite (ported and new tests)
vendor/bin/phpunit

# Standalone smoke tests (no PHPUnit needed)
php tools/smoke_math.php
php tools/smoke_path.php

# Differential tests using the committed golden fixtures (no Python needed)
php tools/differential.php tools/cases.json tools/golden.json
php tools/check_arc.php

# Optional: regenerate the golden files from the upstream Python implementation.
# Requires a local checkout of the upstream repo, either at ./python-svgpathtools
# or wherever SVGPATHTOOLS_PYTHON points:
python3 tools/oracle.py tools/cases.json > tools/golden.json
python3 tools/oracle_arc.py > tools/golden_arc.json
```

The differential harness compares path lengths, bounding boxes, sampled points,
per-segment points/derivatives/tangents/curvature/bboxes, intersections,
inverse arc length, radial ranges, cropped lengths and enclosed areas against
the upstream Python code. `Arc::radialrange()` has no upstream implementation,
so it is validated against brute-force sampling of 29 fixed and randomized
arcs. Current status on PHP 8.5.13: **135 PHPUnit tests passing**,
**824 differential checks with 0 failures**, **58 arc radialrange checks with
0 failures**.

`tools/golden.json` and `tools/golden_arc.json` are committed test fixtures, so
the whole verification suite runs with PHP only. The Python oracles are
maintainer tools and are not required to use or test the library.

## Licence

The upstream library is MIT licensed (copyright Andrew Port and Lennart
Regebro). This port retains the same licence; see
`python-svgpathtools/LICENSE.txt` and `python-svgpathtools/LICENSE2.txt`.
