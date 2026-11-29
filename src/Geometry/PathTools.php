<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;

/** Module-level path helpers from svgpathtools/path.py. */
final class PathTools
{
    public static function isBezierSegment(mixed $segment): bool
    {
        return $segment instanceof Line || $segment instanceof QuadraticBezier || $segment instanceof CubicBezier;
    }

    public static function isPathSegment(mixed $segment): bool
    {
        return $segment instanceof SegmentInterface;
    }

    public static function isBezierPath(mixed $path): bool
    {
        if (!$path instanceof Path) {
            return false;
        }
        foreach ($path as $segment) {
            if (!self::isBezierSegment($segment)) {
                return false;
            }
        }

        return true;
    }

    /** @param iterable<Path> $paths */
    public static function concatPaths(iterable $paths): Path
    {
        $segments = [];
        foreach ($paths as $path) {
            foreach ($path as $segment) {
                $segments[] = $segment;
            }
        }

        return new Path($segments);
    }

    public static function bbox2Path(float $xmin, float $xmax, float $ymin, float $ymax): Path
    {
        $bottom = new Line(new Complex($xmin, $ymin), new Complex($xmax, $ymin));
        $right = new Line(new Complex($xmax, $ymin), new Complex($xmax, $ymax));
        $top = new Line(new Complex($xmin, $ymax), new Complex($xmax, $ymax));
        $left = new Line(new Complex($xmin, $ymin), new Complex($xmin, $ymax));

        return new Path([$bottom, $right, $top->reversed(), $left->reversed()]);
    }

    /** @param array<Complex|float|int> $points */
    public static function polyline(array $points): Path
    {
        $segments = [];
        $count = count($points);
        for ($index = 0; $index < $count - 1; ++$index) {
            $segments[] = new Line(Complex::coerce($points[$index]), Complex::coerce($points[$index + 1]));
        }

        return new Path($segments);
    }

    /** @param array<Complex|float|int> $points */
    public static function polygon(array $points): Path
    {
        $segments = [];
        $count = count($points);
        for ($index = 0; $index < $count; ++$index) {
            $segments[] = new Line(Complex::coerce($points[$index]), Complex::coerce($points[($index + 1) % $count]));
        }

        return new Path($segments);
    }

    /**
     * @param array<Complex|float|int> $controlPoints
     */
    public static function bpoints2Bezier(array $controlPoints): SegmentInterface
    {
        $points = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($controlPoints));

        return match (count($points)) {
            4 => new CubicBezier($points[0], $points[1], $points[2], $points[3]),
            3 => new QuadraticBezier($points[0], $points[1], $points[2]),
            2 => new Line($points[0], $points[1]),
            default => throw new InvalidArgumentException('Bezier control points must be 2, 3 or 4 points.'),
        };
    }

    public static function poly2Bezier(Polynomial|array $polynomial, bool $returnControlPoints = false): SegmentInterface|array
    {
        $points = Bezier::polynomial2Bezier($polynomial);

        return $returnControlPoints ? $points : self::bpoints2Bezier($points);
    }

    public static function bez2Polynomial(SegmentInterface|array $bezier, bool $numpyOrdering = true): array
    {
        $points = $bezier instanceof SegmentInterface && method_exists($bezier, 'bpoints')
            ? $bezier->bpoints()
            : $bezier;

        return Bezier::bezier2Polynomial($points, $numpyOrdering);
    }

    public static function bezierSegment(Complex ...$points): SegmentInterface
    {
        return self::bpoints2Bezier($points);
    }

    /** @return array{float, float, int} */
    public static function closestPointInPath(Complex $point, Path $path): array
    {
        return $path->radialrange($point)[0];
    }

    /** @return array{float, float, int} */
    public static function farthestPointInPath(Complex $point, Path $path): array
    {
        return $path->radialrange($point)[1];
    }

    public static function pathEnclosesPoint(Complex $point, Complex $outsidePoint, Path $path): bool
    {
        if (!$path->isClosed()) {
            throw new InvalidArgumentException('Path must be closed.');
        }
        $intersections = (new Path([new Line($point, $outsidePoint)]))->intersect($path);

        return count($intersections) % 2 === 1;
    }
}
