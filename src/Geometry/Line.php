<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use LogicException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Tools\Misctools;
use SvgPathTools\Tools\Polytools;

/**
 * Straight line segment.
 *
 * Direct port of svgpathtools.path.Line (Python lines 634-896).
 * Mutable public control points mirror the upstream attributes so that
 * callers can reposition a segment after construction.
 */
class Line implements SegmentInterface
{
    /** Kept for API symmetry with the Bezier segments; upstream Line has no
     *  is_smooth_from() method. */
    private const SMOOTH_FROM_WARNING = 'The name of this method is somewhat misleading (yet kept for '
        . 'compatibility with scripts created using svg.path 2.0).  This method '
        . 'is meant only for d-string creation and should NOT be used to check '
        . 'for kinks.  To check a segment for differentiability, use the '
        . 'joins_smoothly_with() method instead.';

    public Complex $start;
    public Complex $end;

    public function __construct(Complex $start, Complex $end)
    {
        $this->start = $start;
        $this->end = $end;
    }

    /** Port of Line.__repr__. */
    public function __toString(): string
    {
        return sprintf('Line(start=%s, end=%s)', (string) $this->start, (string) $this->end);
    }

    /** Port of Line.__eq__: exact equality of both endpoints. */
    public function equals(mixed $other): bool
    {
        if (!$other instanceof self) {
            return false;
        }

        return $this->start->equals($other->start) && $this->end->equals($other->end);
    }

    /** Line.joins_smoothly_with: direction (and optionally speed) matching. */
    public function joinsSmoothlyWith(SegmentInterface $previous, bool $withRespectToParameterization = false): bool
    {
        if (!property_exists($previous, 'end')) {
            return false;
        }
        if (!$this->start->equals($previous->end)) {
            return false;
        }

        if ($withRespectToParameterization) {
            return Misctools::isclose($this->derivative(0.0), $previous->derivative(1.0));
        }

        return Misctools::isclose($this->unitTangent(0.0), $previous->unitTangent(1.0));
    }

    /**
     * Compatibility helper for d-string generation (see the upstream warning).
     * Upstream Line has no such method; provided for API symmetry.
     */
    public function isSmoothFrom(SegmentInterface $previous, bool $warningOn = true): bool
    {
        if ($warningOn) {
            trigger_error(self::SMOOTH_FROM_WARNING, E_USER_WARNING);
        }

        return property_exists($previous, 'end') && $this->start->equals($previous->end);
    }

    /** Line.point: linear interpolation between the endpoints. */
    public function point(float $t): Complex
    {
        return $this->start->add($this->end->sub($this->start)->mul($t));
    }

    /** Line.points: evaluate the polynomial at every t. */
    public function points(array $ts): array
    {
        return $this->poly()->evaluateAll($ts);
    }

    /** Line.length: closed form; t0 and t1 need not be ordered. */
    public function length(float $t0 = 0.0, float $t1 = 1.0, ?float $error = null, ?int $minDepth = null): float
    {
        return $this->end->sub($this->start)->abs() * ($t1 - $t0);
    }

    /** Line.ilength. */
    public function ilength(float $s, ?float $sTol = null, ?int $maxIterations = null, ?float $error = null, ?int $minDepth = null): float
    {
        return SegmentTools::invArclength($this, $s, $sTol, $maxIterations, $error, $minDepth);
    }

    /** Line.bpoints. */
    public function bpoints(): array
    {
        return [$this->start, $this->end];
    }

    /** Line.poly: coefficients in descending order [p1 - p0, p0]. */
    public function poly(bool $returnCoeffs = false): Polynomial|array
    {
        $coefficients = [$this->end->sub($this->start), $this->start];

        return $returnCoeffs ? $coefficients : new Polynomial($coefficients);
    }

    /** Line.derivative: constant first derivative, zero beyond. */
    public function derivative(float $t, int $order = 1): Complex
    {
        if ($this->end->equals($this->start)) {
            throw new LogicException('A Line must have distinct start and end points.');
        }
        if ($order === 1) {
            return $this->end->sub($this->start);
        }
        if ($order > 1) {
            return new Complex();
        }

        throw new InvalidArgumentException('n should be a positive integer.');
    }

    /** Line.unit_tangent. */
    public function unitTangent(float $t): Complex
    {
        $dseg = $this->end->sub($this->start);
        $magnitude = $dseg->abs();
        if ($magnitude === 0.0) {
            throw new LogicException('A Line must have distinct start and end points.');
        }

        return $dseg->div($magnitude);
    }

    /** Line.normal: right-hand-rule unit normal (-1j * tangent). */
    public function normal(float $t): Complex
    {
        $tangent = $this->unitTangent($t);

        return new Complex($tangent->imag, -$tangent->real);
    }

    /** Line.curvature: a straight line is nowhere curved. */
    public function curvature(float $t): float
    {
        return 0.0;
    }

    /** Line.reversed. */
    public function reversed(): self
    {
        return new self($this->end, $this->start);
    }

    /**
     * Line.intersect.
     *
     * Line/Line is solved analytically; a Bezier/Line pair is forwarded to
     * Bezier::bezierByLineIntersections() with the parameter order swapped.
     *
     * @return list<array{float, float}>
     */
    public function intersect(SegmentInterface $otherSegment, ?float $tol = null): array
    {
        if ($this->bboxesDisjoint($otherSegment)) {
            return [];
        }

        if ($otherSegment instanceof self) {
            // Upstream asserts distinct, non-degenerate lines.  A degenerate
            // or identical pair has no finite unique intersection, so the
            // denominator check below simply returns an empty list.
            $a = [$this->start->real, $this->end->real];
            $b = [$this->start->imag, $this->end->imag];
            $c = [$otherSegment->start->real, $otherSegment->end->real];
            $d = [$otherSegment->start->imag, $otherSegment->end->imag];

            $denominator = ($a[1] - $a[0]) * ($d[0] - $d[1])
                - ($b[1] - $b[0]) * ($c[0] - $c[1]);
            if (Misctools::isclose($denominator, 0.0)) {
                return [];
            }

            $t1 = ($c[0] * ($b[0] - $d[1]) - $c[1] * ($b[0] - $d[0])
                - $a[0] * ($d[0] - $d[1])) / $denominator;
            $t2 = -($a[1] * ($b[0] - $d[0]) - $a[0] * ($b[1] - $d[0])
                - $c[0] * ($b[0] - $b[1])) / $denominator;

            if ($t1 >= 0.0 && $t1 <= 1.0 && $t2 >= 0.0 && $t2 <= 1.0) {
                return [[$t1, $t2]];
            }

            return [];
        }

        if ($otherSegment instanceof QuadraticBezier || $otherSegment instanceof CubicBezier) {
            // bezierByLineIntersections returns [bezierT, lineT]; self is the
            // line, so the pair order must be [t1, t2] = [lineT, bezierT].
            $pairs = self::bezierByLineIntersections($otherSegment->bpoints(), $this->bpoints());
            $result = [];
            foreach ($pairs as [$bezierT, $lineT]) {
                $result[] = [$lineT, $bezierT];
            }
            return $result;
        }

        // Arc-like segments (if added later) invert the pair order themselves.
        $pairs = $otherSegment->intersect($this, $tol);
        $result = [];
        foreach ($pairs as $pair) {
            $result[] = [$pair[1], $pair[0]];
        }

        return $result;
    }

    /** Line.bbox: [xmin, xmax, ymin, ymax]. */
    public function bbox(): array
    {
        return [
            min($this->start->real, $this->end->real),
            max($this->start->real, $this->end->real),
            min($this->start->imag, $this->end->imag),
            max($this->start->imag, $this->end->imag),
        ];
    }

    /** Line.split: two Lines meeting at self.point(t). */
    public function split(float $t): array
    {
        $point = $this->point($t);

        return [new self($this->start, $point), new self($point, $this->end)];
    }

    /** Line.cropped. */
    public function cropped(float $t0, float $t1): self
    {
        return new self($this->point($t0), $this->point($t1));
    }

    /**
     * Line.radialrange: closest/farthest points to $origin.
     *
     * @return array{array{float, float}, array{float, float}} [distance, t] pairs
     */
    public function radialrange(Complex $origin, bool $returnAllGlobalExtrema = false): array
    {
        $x = $origin->real;
        $y = $origin->imag;
        $x0 = $this->start->real;
        $y0 = $this->start->imag;
        $x1 = $this->end->real;
        $y1 = $this->end->imag;
        $dx = $x1 - $x0;
        $dy = $y1 - $y0;
        $denominator = $dx * $dx + $dy * $dy;

        if ($denominator !== 0.0) {
            $t = ($dx * ($x - $x0) + $dy * ($y - $y0)) / $denominator;
            if ($t > 0.0 && $t < 1.0) {
                $d0 = $this->start->sub($origin)->abs();
                $d1 = $this->end->sub($origin)->abs();
                $dt = $this->point($t)->sub($origin)->abs();
                if ($d0 < $d1) {
                    return [[$dt, $t], [$d1, 1.0]];
                }

                return [[$dt, $t], [$d0, 0.0]];
            }
        }

        $d0 = $this->start->sub($origin)->abs();
        $d1 = $this->end->sub($origin)->abs();
        if ($d0 < $d1) {
            return [[$d0, 0.0], [$d1, 1.0]];
        }

        return [[$d1, 1.0], [$d0, 0.0]];
    }

    /** Line.rotated: rotate every point around $origin (default midpoint). */
    public function rotated(float $degrees, ?Complex $origin = null): self
    {
        $origin ??= $this->point(0.5);
        $rotation = Complex::fromPolar(1.0, deg2rad($degrees));
        $points = array_map(
            static fn (Complex $point): Complex => $rotation->mul($point->sub($origin))->add($origin),
            $this->bpoints()
        );

        return new self($points[0], $points[1]);
    }

    /** Line.translated. */
    public function translated(Complex $vector): self
    {
        $points = array_map(static fn (Complex $point): Complex => $point->add($vector), $this->bpoints());

        return new self($points[0], $points[1]);
    }

    /** Line.scaled: diagonal scaling about $origin (default 0j). */
    public function scaled(float $sx, ?float $sy = null, ?Complex $origin = null): self
    {
        $origin ??= new Complex();
        $offset = $origin->sub(self::scaledPoint($origin, $sx, $sy));
        $points = array_map(
            static fn (Complex $point): Complex => self::scaledPoint($point, $sx, $sy)->add($offset),
            $this->bpoints()
        );

        return new self($points[0], $points[1]);
    }

    /** Helper mirroring the local _scale() function in upstream scale(). */
    private static function scaledPoint(Complex $point, float $sx, ?float $sy): Complex
    {
        if ($sy === null) {
            return $point->mul($sx);
        }

        return new Complex($sx * $point->real, $sy * $point->imag);
    }

    /**
     * Local port of upstream bezier_by_line_intersections().
     *
     * The shared Bezier helper rotates by end/|end| instead of |end|/end;
     * doing it here keeps the transformation (and hence the roots) correct.
     *
     * @return list<array{float, float}> [bezierT, lineT] pairs
     */
    private static function bezierByLineIntersections(array $bezierPoints, array $linePoints): array
    {
        $bezierPoints = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($bezierPoints));
        $linePoints = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($linePoints));
        if (count($linePoints) !== 2 || $linePoints[0]->equals($linePoints[1])) {
            throw new InvalidArgumentException('A line must have two distinct endpoints.');
        }
        $allSame = true;
        foreach ($bezierPoints as $point) {
            if (!$point->equals($bezierPoints[0])) {
                $allSame = false;
                break;
            }
        }
        if ($allSame) {
            throw new InvalidArgumentException('Bezier is nodal; use point-to-line comparison instead.');
        }

        $shifted = array_map(static fn (Complex $point): Complex => $point->sub($linePoints[0]), $bezierPoints);
        $shiftedEnd = $linePoints[1]->sub($linePoints[0]);
        $lineLength = $shiftedEnd->abs();
        $rotation = $shiftedEnd->conj()->div($lineLength);
        $transformed = array_map(static fn (Complex $point): Complex => $point->mul($rotation), $shifted);

        $imaginaryPart = array_map(static fn (Complex $point): float => $point->imag, $transformed);
        $roots = Polytools::polyroots01(Bezier::bezier2Polynomial($imaginaryPart));
        sort($roots, SORT_NUMERIC);

        $realPart = array_map(static fn (Complex $point): float => $point->real, $transformed);
        $epsilon = 1e-9 * max(1.0, $lineLength);
        $intersections = [];
        foreach (array_unique($roots) as $bezierT) {
            $xValue = Bezier::bezierPoint($realPart, $bezierT)->real;
            if ($xValue >= -$epsilon && $xValue <= $lineLength + $epsilon) {
                $lineT = max(0.0, min(1.0, $xValue / $lineLength));
                $intersections[] = [$bezierT, $lineT];
            }
        }

        return $intersections;
    }

    /** Upstream's cheap bounding-box rejection at the start of intersect(). */
    private function bboxesDisjoint(SegmentInterface $other): bool
    {
        if (!method_exists($other, 'bpoints')) {
            return false;
        }
        $otherPoints = $other->bpoints();
        $selfPoints = $this->bpoints();

        $otherReal = array_map(static fn (Complex $point): float => $point->real, $otherPoints);
        $selfReal = array_map(static fn (Complex $point): float => $point->real, $selfPoints);
        if (min($otherReal) > max($selfReal) || max($otherReal) < min($selfReal)) {
            return true;
        }

        $otherImag = array_map(static fn (Complex $point): float => $point->imag, $otherPoints);
        $selfImag = array_map(static fn (Complex $point): float => $point->imag, $selfPoints);

        return min($otherImag) > max($selfImag) || max($otherImag) < min($selfImag);
    }
}
