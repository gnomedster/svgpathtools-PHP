# svgpathtools (PHP)

I was a little kid when I first came across PHP almost 20 years ago and immediately fell in love. While I've written several full stack projects over the years, but never got the time to contribute to the community, this repo is my small (but first of many) contribution. As the founder and lead developer at [oowia print on demand](https://www.oowia.com/), SVG Path Tools has helped me tremendously several times, thus, this repo is a native PHP port of [svgpathtools](https://github.com/mathandy/svgpathtools). Parse, inspect, transform and generate SVG paths without Python, NumPy or SciPy.

Requires **PHP 8.1+** (verified on 8.5.13 and 8.6) with the `dom`, `xmlreader` and `mbstring` extensions.

## Features

- Full SVG path grammar: `M`, `L`, `H`, `V`, `C`, `S`, `Q`, `T`, `A` and `Z`, absolute and relative, including implicit commands and degenerate arcs.
- All five segment types with a consistent API: `Line`, `QuadraticBezier`, `CubicBezier`, `Arc` and the `Path` collection.
- Geometry: points, derivatives, tangents, normals, curvature, arc length, inverse arc length, bounding boxes, radial ranges, area, intersections, cropping and splitting.
- Transformations: rotation, translation, scaling, arbitrary 3×3 affine matrices and SVG `transform` strings.
- SVG I/O: load paths from files or strings (with group/transform handling via DOM and XMLReader), write SVG with `wsvg`/`disvg`, and edit documents with `Document`/`SaxDocument`.
- Polynomial and Bézier utilities, root finding, quadrature, colour helpers and path smoothing.

## Installation

The easiest way is Composer:

```bash
composer require gnomedster/svgpathtools-php
```

Then include `vendor/autoload.php` in your project.

If you prefer to work from a checkout:

```bash
git clone https://github.com/gnomedster/svgpathtools-PHP.git svgpathtools-php
cd svgpathtools-php
composer install
```

## Quick start

```php
<?php

require 'vendor/autoload.php';

use SvgPathTools\Facade;
use SvgPathTools\Math\Complex;

$path = Facade::parsePath('M 100,100 L 300,100 L 200,300 Z');

echo count($path);              // 3 segments
echo $path->d();                // M 100,100 L 300,100 L 200,300 L 100,100
echo $path->length();           // 647.21359549996

[$xmin, $xmax, $ymin, $ymax] = $path->bbox();
$point = $path->point(0.5);     // SvgPathTools\Math\Complex
echo $point->real . ',' . $point->imag;

$matrix = Facade::parseTransform('translate(10,20) rotate(30)');
$rotated = $path->transformed($matrix);
```

Both `Complex::of(1, 2)` and `(new Complex(1.0, 2.0))` represent the point `1 + 2i`. Points and vectors share this one type, as in the Python original.

## API

`SvgPathTools\Facade` exposes the package-level helpers (`parsePath`, `parseTransform`, `polyroots`, `concatPaths`, `svg2paths`, `wsvg`, `smoothedPath`, …). Geometry classes live in `SvgPathTools\Geometry`, numeric primitives in `SvgPathTools\Math`, parsers in `SvgPathTools\Parser`, SVG I/O in `SvgPathTools\Io` and helpers in `SvgPathTools\Tools`.

`Path` implements `ArrayAccess`, `IteratorAggregate` and `Countable`, so it behaves much like a Python list of segments:

```php
$path[0];             // first segment
foreach ($path as $segment) { /* ... */ }
count($path);
```

Segment properties such as `start`, `end`, `control`, `control1` and `control2` are public and mutable.

See [PHP_PORT.md](PHP_PORT.md) for the full architecture, design decisions and compatibility notes.

## Testing

```bash
composer install
vendor/bin/phpunit

# Extra standalone checks (no PHPUnit required)
php tools/smoke_math.php
php tools/smoke_path.php
php tools/smoke_io.php

# Differential checks against committed golden values from the Python original
php tools/differential.php tools/cases.json tools/golden.json
php tools/check_arc.php
```

The current suite has 135 tests / 1,381 assertions plus 824 differential and 58 arc-specific checks.

Maintainers can regenerate the golden fixtures by cloning the upstream Python project into `python-svgpathtools/` (or pointing `SVGPATHTOOLS_PYTHON` at a checkout) and running `tools/oracle.py` / `tools/oracle_arc.py`. That checkout is not included in this repository.

## Differences from the Python original

- Points are immutable `Complex` objects and arithmetic uses method calls (`$a->add($b)->mul($t)`) because PHP has no operator overloading.
- NumPy/SciPy are replaced by small pure-PHP implementations (`Polynomial`, `Matrix3`, `Roots`, `Quadrature`).
- `svgwrite` is replaced by direct `DOMDocument` SVG generation.
- `Arc::radialrange()` is implemented analytically here; upstream leaves it unimplemented.

## Licence

MIT. The original Python library is copyright Andrew Port and Lennart Regebro; see the licence notices in the upstream project. This port retains the same licence and attribution.