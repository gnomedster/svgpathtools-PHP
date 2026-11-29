<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Matrix3;

/** Geometric transforms ported from svgpathtools/path.py. */
final class Transform
{
    public static function rotateSegment(SegmentInterface $segment, float $degrees, ?Complex $origin = null): SegmentInterface
    {
        return $segment->rotated($degrees, $origin);
    }

    public static function translateSegment(SegmentInterface $segment, Complex $vector): SegmentInterface
    {
        return $segment->translated($vector);
    }

    public static function scaleSegment(SegmentInterface $segment, float $sx, ?float $sy = null, ?Complex $origin = null): SegmentInterface
    {
        return $segment->scaled($sx, $sy, $origin ?? new Complex());
    }

    public static function transformSegment(SegmentInterface $segment, Matrix3 $matrix): SegmentInterface
    {
        if ($matrix->isIdentity()) {
            return $segment;
        }

        if ($segment instanceof Arc) {
            return self::transformArc($segment, $matrix);
        }
        if (!method_exists($segment, 'bpoints')) {
            throw new InvalidArgumentException('Unsupported segment type.');
        }

        $points = array_map(static fn (Complex $point): Complex => $matrix->applyToPoint($point), $segment->bpoints());

        return PathTools::bpoints2Bezier($points);
    }

    public static function rotatePath(Path $path, float $degrees, ?Complex $origin = null): Path
    {
        $origin ??= $path->count() > 0 ? $path->point(0.5) : new Complex();

        return self::transformSegmentsTogether($path, static fn (SegmentInterface $segment): SegmentInterface => $segment->rotated($degrees, $origin));
    }

    public static function translatePath(Path $path, Complex $vector): Path
    {
        return self::transformSegmentsTogether($path, static fn (SegmentInterface $segment): SegmentInterface => $segment->translated($vector));
    }

    public static function scalePath(Path $path, float $sx, ?float $sy = null, ?Complex $origin = null): Path
    {
        $origin ??= new Complex();

        return self::transformSegmentsTogether($path, static fn (SegmentInterface $segment): SegmentInterface => $segment->scaled($sx, $sy, $origin));
    }

    public static function transformPath(Path $path, Matrix3 $matrix): Path
    {
        if ($matrix->isIdentity()) {
            return $path;
        }

        return self::transformSegmentsTogether($path, static fn (SegmentInterface $segment): SegmentInterface => self::transformSegment($segment, $matrix));
    }

    /**
     * Apply a transformation to every segment while preserving continuity at
     * the joints, exactly like upstream transform_segments_together().
     *
     * @param callable(SegmentInterface): SegmentInterface $transformation
     */
    public static function transformSegmentsTogether(Path $path, callable $transformation): Path
    {
        $transformed = [];
        foreach ($path as $segment) {
            $transformed[] = $transformation($segment);
        }
        $count = count($transformed);
        foreach ($path->joints() as $index => [$first, $second]) {
            if ($first->end->equals($second->start) && $count > 0) {
                $transformed[$index]->end = $transformed[($index + 1) % $count]->start;
            }
        }

        return new Path($transformed);
    }

    private static function transformArc(Arc $arc, Matrix3 $matrix): SegmentInterface
    {
        $newStart = $matrix->applyToPoint($arc->start);
        $newEnd = $matrix->applyToPoint($arc->point(1.0));

        $rxSquared = $arc->radius->real ** 2;
        $rySquared = $arc->radius->imag ** 2;
        if ($rxSquared == 0.0 || $rySquared == 0.0) {
            return new Line($newStart, $newEnd);
        }

        $a = $matrix->get(0, 0);
        $b = $matrix->get(0, 1);
        $c = $matrix->get(1, 0);
        $d = $matrix->get(1, 1);
        $determinant = $a * $d - $b * $c;
        if ($determinant == 0.0) {
            return new Line($newStart, $newEnd);
        }

        // D = inv(T).T * diag(1/rx^2, 1/ry^2) * inv(T), symmetric 2x2.
        $invA = $d / $determinant;
        $invB = -$b / $determinant;
        $invC = -$c / $determinant;
        $invD = $a / $determinant;
        $q11 = 1.0 / $rxSquared;
        $q22 = 1.0 / $rySquared;
        $d11 = $invA * $q11 * $invA + $invC * $q22 * $invC;
        $d12 = $invA * $q11 * $invB + $invC * $q22 * $invD;
        $d22 = $invB * $q11 * $invB + $invD * $q22 * $invD;

        $trace = $d11 + $d22;
        $difference = sqrt(($d11 - $d22) ** 2 + 4.0 * $d12 * $d12);
        $lambda1 = ($trace + $difference) / 2.0;
        $lambda2 = ($trace - $difference) / 2.0;
        if ($lambda1 <= 0.0 || $lambda2 <= 0.0) {
            return new Line($newStart, $newEnd);
        }

        $newRadius = new Complex(1.0 / sqrt($lambda1), 1.0 / sqrt($lambda2));
        if ($newRadius->real == 0.0 || $newRadius->imag == 0.0) {
            return new Line($newStart, $newEnd);
        }

        $eigenvectorX = $d12;
        $eigenvectorY = $lambda1 - $d11;
        if (abs($eigenvectorX) < 1e-15 && abs($eigenvectorY) < 1e-15) {
            $eigenvectorX = 1.0;
            $eigenvectorY = 0.0;
        }
        $rotation = rad2deg(atan2($eigenvectorY, $eigenvectorX));
        $newSweep = $a * $d >= 0.0 ? $arc->sweep : !$arc->sweep;

        return new Arc(
            $newStart,
            $newRadius,
            $arc->rotation + $rotation,
            $arc->large_arc,
            $newSweep,
            $newEnd,
            true
        );
    }
}
