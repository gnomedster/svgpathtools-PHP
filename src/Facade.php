<?php

declare(strict_types=1);

namespace SvgPathTools;

use SvgPathTools\Geometry\Arc;
use SvgPathTools\Geometry\Bezier;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\PathTools;
use SvgPathTools\Geometry\QuadraticBezier;
use SvgPathTools\Geometry\SegmentInterface;
use SvgPathTools\Geometry\Transform;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Matrix3;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Parser\TransformParser;
use SvgPathTools\Tools\Misctools;
use SvgPathTools\Tools\Polytools;
use SvgPathTools\Tools\Smoothing;

/**
 * Static facade mirroring the symbols exported by Python's svgpathtools
 * package __init__.py.
 */
final class Facade
{
    public static function parsePath(string $pathDefinition, ?Complex $currentPosition = null): Path
    {
        return Path::parse($pathDefinition, $currentPosition);
    }

    public static function parseTransform(?string $transformString, bool $strict = false): Matrix3
    {
        return TransformParser::parse($transformString, $strict);
    }

    public static function bezierPoint(array|object $points, float $t): Complex
    {
        return Bezier::bezierPoint($points, $t);
    }

    public static function bezier2Polynomial(array $points, bool $numpyOrdering = true): array
    {
        return Bezier::bezier2Polynomial($points, $numpyOrdering);
    }

    public static function polynomial2Bezier(Polynomial|array $polynomial): array
    {
        return Bezier::polynomial2Bezier($polynomial);
    }

    public static function splitBezier(array $points, float $t): array
    {
        return Bezier::splitBezier($points, $t);
    }

    public static function bezierBoundingBox(array|object $bezier): array
    {
        return Bezier::bezierBoundingBox($bezier);
    }

    public static function bezierIntersections(array $bezier1, array $bezier2, float $longerLength, float $tol = 1e-8, float $tolDeC = 1e-8): array
    {
        return Bezier::bezierIntersections($bezier1, $bezier2, $longerLength, $tol, $tolDeC);
    }

    public static function bezierByLineIntersections(array $bezier, array $line): array
    {
        return Bezier::bezierByLineIntersections($bezier, $line);
    }

    public static function rotate(Path|SegmentInterface $curve, float $degrees, ?Complex $origin = null): Path|SegmentInterface
    {
        return $curve instanceof Path
            ? Transform::rotatePath($curve, $degrees, $origin)
            : Transform::rotateSegment($curve, $degrees, $origin);
    }

    public static function translate(Path|SegmentInterface $curve, Complex $vector): Path|SegmentInterface
    {
        return $curve instanceof Path
            ? Transform::translatePath($curve, $vector)
            : Transform::translateSegment($curve, $vector);
    }

    public static function scale(Path|SegmentInterface $curve, float $sx, ?float $sy = null, ?Complex $origin = null): Path|SegmentInterface
    {
        return $curve instanceof Path
            ? Transform::scalePath($curve, $sx, $sy, $origin)
            : Transform::scaleSegment($curve, $sx, $sy, $origin);
    }

    public static function transform(Path|SegmentInterface $curve, Matrix3 $matrix): Path|SegmentInterface
    {
        return $curve instanceof Path
            ? Transform::transformPath($curve, $matrix)
            : Transform::transformSegment($curve, $matrix);
    }

    public static function bezierSegment(Complex ...$points): SegmentInterface
    {
        return PathTools::bezierSegment(...$points);
    }

    public static function isBezierSegment(mixed $segment): bool
    {
        return PathTools::isBezierSegment($segment);
    }

    public static function isPathSegment(mixed $segment): bool
    {
        return PathTools::isPathSegment($segment);
    }

    public static function isBezierPath(mixed $path): bool
    {
        return PathTools::isBezierPath($path);
    }

    public static function concatPaths(iterable $paths): Path
    {
        return PathTools::concatPaths($paths);
    }

    public static function poly2Bez(Polynomial|array $polynomial, bool $returnControlPoints = false): SegmentInterface|array
    {
        return PathTools::poly2Bezier($polynomial, $returnControlPoints);
    }

    public static function bpoints2Bezier(array $points): SegmentInterface
    {
        return PathTools::bpoints2Bezier($points);
    }

    public static function closestPointInPath(Complex $point, Path $path): array
    {
        return PathTools::closestPointInPath($point, $path);
    }

    public static function farthestPointInPath(Complex $point, Path $path): array
    {
        return PathTools::farthestPointInPath($point, $path);
    }

    public static function pathEnclosesPt(Complex $point, Complex $outsidePoint, Path $path): bool
    {
        return PathTools::pathEnclosesPoint($point, $outsidePoint, $path);
    }

    public static function bbox2Path(float $xmin, float $xmax, float $ymin, float $ymax): Path
    {
        return PathTools::bbox2Path($xmin, $xmax, $ymin, $ymax);
    }

    public static function polyline(array $points): Path
    {
        return PathTools::polyline($points);
    }

    public static function polygon(array $points): Path
    {
        return PathTools::polygon($points);
    }

    public static function polyroots(iterable $coefficients, bool $realRoots = false, ?callable $condition = null): array
    {
        return Polytools::polyroots($coefficients, $realRoots, $condition);
    }

    public static function polyroots01(iterable $coefficients): array
    {
        return Polytools::polyroots01($coefficients);
    }

    public static function rationalLimit(Polynomial $numerator, Polynomial $denominator, Complex|float|int $point): Complex
    {
        return Polytools::rationalLimit($numerator, $denominator, $point);
    }

    public static function real(Complex|Polynomial $value): float|Polynomial
    {
        return Polytools::real($value);
    }

    public static function imag(Complex|Polynomial $value): float|Polynomial
    {
        return Polytools::imag($value);
    }

    public static function hex2rgb(string $value): array
    {
        return Misctools::hex2rgb($value);
    }

    public static function rgb2hex(array $rgb): string
    {
        return Misctools::rgb2hex($rgb);
    }

    public static function isDifferentiable(Path $path, float $tolerance = 1e-8): bool
    {
        return Smoothing::isDifferentiable($path, $tolerance);
    }

    public static function kinks(Path $path, float $tolerance = 1e-8): array
    {
        return Smoothing::kinks($path, $tolerance);
    }

    public static function smoothedJoint(SegmentInterface $segment0, SegmentInterface $segment1, float $maxJointSize = 3.0, float $tightness = 1.99): array
    {
        return Smoothing::smoothedJoint($segment0, $segment1, $maxJointSize, $tightness);
    }

    public static function smoothedPath(Path $path, float $maxJointSize = 3.0, float $tightness = 1.99, bool $ignoreUnfixableKinks = false): Path
    {
        return Smoothing::smoothedPath($path, $maxJointSize, $tightness, $ignoreUnfixableKinks);
    }

    public static function svg2paths(string $file, mixed ...$options): array
    {
        return \SvgPathTools\Io\SvgToPaths::svg2paths($file, ...$options);
    }

    public static function svg2paths2(string $file, mixed ...$options): array
    {
        return \SvgPathTools\Io\SvgToPaths::svg2paths2($file, ...$options);
    }

    public static function svgstr2paths(string $svgString, mixed ...$options): array
    {
        return \SvgPathTools\Io\SvgToPaths::svgstr2paths($svgString, ...$options);
    }

    public static function path2pathd(mixed $path): string
    {
        return \SvgPathTools\Io\SvgToPaths::path2pathd($path);
    }

    public static function disvg(mixed ...$arguments): mixed
    {
        return \SvgPathTools\Io\Paths2Svg::disvg(...$arguments);
    }

    public static function wsvg(mixed ...$arguments): mixed
    {
        return \SvgPathTools\Io\Paths2Svg::wsvg(...$arguments);
    }

    public static function paths2Drawing(mixed ...$arguments): mixed
    {
        return \SvgPathTools\Io\Paths2Svg::paths2Drawing(...$arguments);
    }
}
