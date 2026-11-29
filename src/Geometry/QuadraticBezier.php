<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use RuntimeException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Tools\Polytools;

/**
 * Quadratic Bezier segment.
 *
 * Direct port of svgpathtools.path.QuadraticBezier (Python lines 899-1165).
 */
class QuadraticBezier implements SegmentInterface
{
    private const SMOOTH_FROM_WARNING = 'The name of this method is somewhat misleading (yet kept for '
        . 'compatibility with scripts created using svg.path 2.0).  This method '
        . 'is meant only for d-string creation and should NOT be used to check '
        . 'for kinks.  To check a segment for differentiability, use the '
        . 'joins_smoothly_with() method instead.';

    public Complex $start;
    public Complex $control;
    public Complex $end;

    /** Cache used by length() in exactly the same situations as upstream. */
    private array $lengthInfo = ['length' => null, 'bpoints' => null];

    public function __construct(Complex $start, Complex $control, Complex $end)
    {
        $this->start = $start;
        $this->end = $end;
        $this->control = $control;
        $this->lengthInfo = ['length' => null, 'bpoints' => null];
    }

    /** Port of QuadraticBezier.__repr__. */
    public function __toString(): string
    {
        return sprintf(
            'QuadraticBezier(start=%s, control=%s, end=%s)',
            (string) $this->start,
            (string) $this->control,
            (string) $this->end
        );
    }

    /** Port of QuadraticBezier.__eq__: exact equality of all control points. */
    public function equals(mixed $other): bool
    {
        if (!$other instanceof self) {
            return false;
        }

        return $this->start->equals($other->start)
            && $this->control->equals($other->control)
            && $this->end->equals($other->end);
    }

    /**
     * QuadraticBezier.is_smooth_from.
     *
     * Despite its name this is only meant for d-string generation; use
     * joinsSmoothlyWith() to check differentiability.
     */
    public function isSmoothFrom(?SegmentInterface $previous, bool $warningOn = true): bool
    {
        if ($warningOn) {
            trigger_error(self::SMOOTH_FROM_WARNING, E_USER_WARNING);
        }

        if ($previous instanceof self) {
            return $this->start->equals($previous->end)
                && $this->control->sub($this->start)->equals($previous->end->sub($previous->control));
        }

        return $this->control->equals($this->start);
    }

    /** QuadraticBezier.joins_smoothly_with (upstream uses an error of 0). */
    public function joinsSmoothlyWith(SegmentInterface $previous, bool $withRespectToParameterization = false): bool
    {
        if (!property_exists($previous, 'end')) {
            return false;
        }
        if (!$this->start->equals($previous->end)) {
            return false;
        }

        if ($withRespectToParameterization) {
            return $this->derivative(0.0)->sub($previous->derivative(1.0))->abs() <= 0.0;
        }

        return $this->unitTangent(0.0)->sub($previous->unitTangent(1.0))->abs() <= 0.0;
    }

    /** QuadraticBezier.point. */
    public function point(float $t): Complex
    {
        $tc = 1.0 - $t;

        return $this->start->mul($tc * $tc)
            ->add($this->control->mul(2.0 * $tc * $t))
            ->add($this->end->mul($t * $t));
    }

    /** QuadraticBezier.points. */
    public function points(array $ts): array
    {
        return $this->poly()->evaluateAll($ts);
    }

    /**
     * QuadraticBezier.length: closed-form arc length.
     *
     * $error and $minDepth are accepted for interface compatibility; the
     * quadratic formula is exact and does not need them.
     */
    public function length(float $t0 = 0.0, float $t1 = 1.0, ?float $error = null, ?int $minDepth = null): float
    {
        // Upstream caches when length is requested as (1, 0); keep that exact
        // condition so reversed()/cache invalidation behave identically.
        if ($t0 === 1.0 && $t1 === 0.0) {
            $cached = $this->lengthInfo['length'];
            if ($cached !== null && self::bpointsEqual($this->lengthInfo['bpoints'] ?? [], $this->bpoints())) {
                return $cached;
            }
        }

        $a = $this->start->sub($this->control->mul(2.0))->add($this->end);
        $b = $this->control->sub($this->start)->mul(2.0);
        $aDotB = $a->real * $b->real + $a->imag * $b->imag;

        if ($a->abs() < 1e-12) {
            $s = $b->abs() * ($t1 - $t0);
        } else {
            $c2 = 4.0 * ($a->real ** 2 + $a->imag ** 2);
            $c1 = 4.0 * $aDotB;
            $c0 = $b->real ** 2 + $b->imag ** 2;

            $beta = $c1 / (2.0 * $c2);
            $gamma = $c0 / $c2 - $beta ** 2;

            $dq1Magnitude = sqrt($c2 * $t1 ** 2 + $c1 * $t1 + $c0);
            $dq0Magnitude = sqrt($c2 * $t0 ** 2 + $c1 * $t0 + $c0);
            $randomNumerator = sqrt($c2) * ($t1 + $beta) + $dq1Magnitude;
            $randomDenominator = sqrt($c2) * ($t0 + $beta) + $dq0Magnitude;
            $logarithm = $randomDenominator != 0.0
                ? log($randomNumerator / $randomDenominator)
                : 0.0;

            $s = (($t1 + $beta) * $dq1Magnitude - ($t0 + $beta) * $dq0Magnitude
                + $gamma * sqrt($c2) * $logarithm) / 2.0;

            if (is_nan($s)) {
                $tStar = $b->abs() / (2.0 * $a->abs());
                if ($t1 < $tStar) {
                    return $a->abs() * ($t0 ** 2 - $t1 ** 2) - $b->abs() * ($t0 - $t1);
                }
                if ($tStar < $t0) {
                    return $a->abs() * ($t1 ** 2 - $t0 ** 2) - $b->abs() * ($t1 - $t0);
                }

                return $a->abs() * ($t1 ** 2 + $t0 ** 2) - $b->abs() * ($t1 + $t0)
                    + $b->abs() ** 2 / (2.0 * $a->abs());
            }
        }

        if ($t0 === 1.0 && $t1 === 0.0) {
            $this->lengthInfo = ['length' => $s, 'bpoints' => $this->bpoints()];
        }

        return $s;
    }

    /** QuadraticBezier.ilength. */
    public function ilength(float $s, ?float $sTol = null, ?int $maxIterations = null, ?float $error = null, ?int $minDepth = null): float
    {
        return SegmentTools::invArclength($this, $s, $sTol, $maxIterations, $error, $minDepth);
    }

    /** QuadraticBezier.bpoints. */
    public function bpoints(): array
    {
        return [$this->start, $this->control, $this->end];
    }

    /** QuadraticBezier.poly: descending coefficients. */
    public function poly(bool $returnCoeffs = false): Polynomial|array
    {
        $coefficients = [
            $this->start->sub($this->control->mul(2.0))->add($this->end),
            $this->control->sub($this->start)->mul(2.0),
            $this->start,
        ];

        return $returnCoeffs ? $coefficients : new Polynomial($coefficients);
    }

    /** QuadraticBezier.derivative. */
    public function derivative(float $t, int $order = 1): Complex
    {
        if ($order === 1) {
            return $this->control->sub($this->start)->mul(2.0 * (1.0 - $t))
                ->add($this->end->sub($this->control)->mul(2.0 * $t));
        }
        if ($order === 2) {
            return $this->end->sub($this->control->mul(2.0))->add($this->start)->mul(2.0);
        }
        if ($order > 2) {
            return new Complex();
        }

        throw new InvalidArgumentException('n should be a positive integer.');
    }

    /** QuadraticBezier.unit_tangent (handles vanishing derivatives). */
    public function unitTangent(float $t): Complex
    {
        if ($this->derivative($t)->abs() > 0.0) {
            return SegmentTools::bezierUnitTangent($this, $t);
        }

        // Upstream's removable-singularity branch: sqrt of the limit of
        // d(t)**2 / |d(t)|**2. Computed locally because the shared Polynomial
        // helpers do not implement complex multiplication correctly.
        return $this->unitTangentLimit($t);
    }

    /** QuadraticBezier.normal: right-hand-rule unit normal. */
    public function normal(float $t): Complex
    {
        $tangent = $this->unitTangent($t);

        return new Complex($tangent->imag, -$tangent->real);
    }

    /** QuadraticBezier.curvature. */
    public function curvature(float $t): float
    {
        if ($this->derivative($t)->abs() > 0.0) {
            return SegmentTools::segmentCurvature($this, $t);
        }

        return $this->curvatureLimit($t);
    }

    /** QuadraticBezier.reversed: preserve a valid length cache. */
    public function reversed(): self
    {
        $reversed = new self($this->end, $this->control, $this->start);
        if ($this->lengthInfo['length'] !== null) {
            $this->lengthInfo['bpoints'] = $this->bpoints();
            $reversed->lengthInfo = $this->lengthInfo;
            $reversed->lengthInfo['bpoints'] = [$this->end, $this->control, $this->start];
        }

        return $reversed;
    }

    /**
     * QuadraticBezier.intersect.
     *
     * @return list<array{float, float}>
     */
    public function intersect(SegmentInterface $otherSegment, ?float $tol = null): array
    {
        if ($this->bboxesDisjoint($otherSegment)) {
            return [];
        }

        if ($otherSegment instanceof Line) {
            // Returns [t1, t2] already: first parameter belongs to self.
            return self::bezierByLineIntersections($this->bpoints(), $otherSegment->bpoints());
        }

        if ($otherSegment instanceof self || $otherSegment instanceof CubicBezier) {
            $longerLength = max($this->length(), $otherSegment->length());
            $tolerance = $tol ?? 1e-12;

            return self::bezierIntersections(
                $this->bpoints(),
                $otherSegment->bpoints(),
                $longerLength,
                $tolerance,
                $tolerance
            );
        }

        $pairs = $otherSegment->intersect($this, $tol);
        $result = [];
        foreach ($pairs as $pair) {
            $result[] = [$pair[1], $pair[0]];
        }

        return $result;
    }

    /** QuadraticBezier.bbox. */
    public function bbox(): array
    {
        return Bezier::bezierBoundingBox($this->bpoints());
    }

    /** QuadraticBezier.split. */
    public function split(float $t): array
    {
        [$first, $second] = Bezier::splitBezier($this->bpoints(), $t);

        return [new self(...$first), new self(...$second)];
    }

    /** QuadraticBezier.cropped: port of upstream crop_bezier(). */
    public function cropped(float $t0, float $t1): self
    {
        return $this->cropBezier($t0, $t1);
    }

    /**
     * QuadraticBezier.radialrange.
     *
     * Computed locally (rather than through SegmentTools) because the shared
     * Polynomial::sub()/pow() helpers do not preserve descending coefficients;
     * the arithmetic here mirrors upstream bezier_radialrange() directly.
     */
    public function radialrange(Complex $origin, bool $returnAllGlobalExtrema = false): array
    {
        if ($returnAllGlobalExtrema) {
            throw new RuntimeException('Returning all global extrema is not implemented.');
        }

        $points = $this->bpoints();
        $xCoefficients = Bezier::bezier2Polynomial(array_map(
            static fn (Complex $point): float => $point->real,
            $points
        ));
        $yCoefficients = Bezier::bezier2Polynomial(array_map(
            static fn (Complex $point): float => $point->imag,
            $points
        ));
        $xCoefficients[count($xCoefficients) - 1] = $xCoefficients[count($xCoefficients) - 1]->sub($origin->real);
        $yCoefficients[count($yCoefficients) - 1] = $yCoefficients[count($yCoefficients) - 1]->sub($origin->imag);

        $radiusSquared = self::addCoefficients(
            self::multiplyCoefficients($xCoefficients, $xCoefficients),
            self::multiplyCoefficients($yCoefficients, $yCoefficients)
        );
        $derivative = new Polynomial($radiusSquared);
        $roots = Polytools::polyroots01($derivative->derivative()->coefficients());
        // Newton polish: repeated roots are common here (e.g. the curve
        // touching a circle) and converge only linearly in the root solver.
        foreach ($roots as $index => $root) {
            for ($iteration = 0; $iteration < 40; ++$iteration) {
                $value = $derivative->derivative()(Complex::of($root))->real;
                $slope = $derivative->derivative(2)(Complex::of($root))->real;
                if ($slope === 0.0) {
                    break;
                }
                $step = $value / $slope;
                $roots[$index] -= $step;
                if (abs($step) < 1e-14) {
                    break;
                }
            }
        }
        $extremizers = array_merge([0.0, 1.0], $roots);

        $extrema = [];
        foreach ($extremizers as $t) {
            $extrema[] = [$this->point($t)->sub($origin)->abs(), $t];
        }
        // Python's min()/max() keep the first item when values tie.
        $minimum = $extrema[0];
        $maximum = $extrema[0];
        foreach ($extrema as $extremum) {
            if ($extremum[0] < $minimum[0]) {
                $minimum = $extremum;
            }
            if ($extremum[0] > $maximum[0]) {
                $maximum = $extremum;
            }
        }

        return [$minimum, $maximum];
    }

    /** QuadraticBezier.rotated. */
    public function rotated(float $degrees, ?Complex $origin = null): self
    {
        $origin ??= $this->point(0.5);
        $rotation = Complex::fromPolar(1.0, deg2rad($degrees));
        $points = array_map(
            static fn (Complex $point): Complex => $rotation->mul($point->sub($origin))->add($origin),
            $this->bpoints()
        );

        return new self(...$points);
    }

    /** QuadraticBezier.translated. */
    public function translated(Complex $vector): self
    {
        $points = array_map(static fn (Complex $point): Complex => $point->add($vector), $this->bpoints());

        return new self(...$points);
    }

    /** QuadraticBezier.scaled. */
    public function scaled(float $sx, ?float $sy = null, ?Complex $origin = null): self
    {
        $origin ??= new Complex();
        $offset = $origin->sub(self::scaledPoint($origin, $sx, $sy));
        $points = array_map(
            static fn (Complex $point): Complex => self::scaledPoint($point, $sx, $sy)->add($offset),
            $this->bpoints()
        );

        return new self(...$points);
    }

    /** Recursive crop_bezier() from upstream. */
    private function cropBezier(float $t0, float $t1): self
    {
        if (!($t0 < $t1)) {
            throw new InvalidArgumentException('t0 must be less than t1.');
        }
        if ($t0 === 0.0) {
            return $this->split($t1)[0];
        }
        if ($t1 === 1.0) {
            return $this->split($t0)[1];
        }

        $point1 = $this->point($t1);
        $trimmed = $this->cropBezier($t0, 1.0);
        $adjustedT1 = $trimmed->radialrange($point1)[0][1];

        return $trimmed->cropBezier(0.0, $adjustedT1);
    }

    /** Helper mirroring the local _scale() function in upstream scale(). */
    private static function scaledPoint(Complex $point, float $sx, ?float $sy): Complex
    {
        if ($sy === null) {
            return $point->mul($sx);
        }

        return new Complex($sx * $point->real, $sy * $point->imag);
    }

    /** Exact control-point comparison, matching Python tuple equality. */
    private static function bpointsEqual(array $first, array $second): bool
    {
        if (count($first) !== count($second)) {
            return false;
        }
        foreach ($first as $index => $point) {
            if (!$point instanceof Complex || !$second[$index] instanceof Complex
                || !$point->equals($second[$index])) {
                return false;
            }
        }

        return true;
    }

    /** Algebraic limit of d(t)/|d(t)| when the derivative vanishes. */
    private function unitTangentLimit(float $t): Complex
    {
        $polynomial = new Polynomial(Bezier::bezier2Polynomial($this->bpoints()));
        $derivativeCoefficients = $polynomial->derivative()->coefficients();
        $squared = self::multiplyCoefficients($derivativeCoefficients, $derivativeCoefficients);
        $realPart = self::realCoefficients($derivativeCoefficients);
        $imagPart = self::imagCoefficients($derivativeCoefficients);
        $magnitudeSquared = self::addCoefficients(
            self::multiplyCoefficients($realPart, $realPart),
            self::multiplyCoefficients($imagPart, $imagPart)
        );

        try {
            return Polytools::rationalLimit(
                new Polynomial($squared),
                new Polynomial($magnitudeSquared),
                $t
            )->sqrt();
        } catch (InvalidArgumentException) {
            $before = $polynomial->derivative()($t - 1e-4);
            $after = $polynomial->derivative()($t + 1e-4);
            throw new RuntimeException(
                "Unit tangent appears to not be well-defined at t = {$t}, "
                . "derivative(t-1e-4) = {$before}, derivative(t+1e-4) = {$after}"
            );
        }
    }

    /** Algebraic limit of the curvature when the derivative vanishes. */
    private function curvatureLimit(float $t): float
    {
        $polynomial = new Polynomial(Bezier::bezier2Polynomial($this->bpoints()));
        $first = $polynomial->derivative()->coefficients();
        $second = $polynomial->derivative(2)->coefficients();
        $dx = self::realCoefficients($first);
        $dy = self::imagCoefficients($first);
        $ddx = self::realCoefficients($second);
        $ddy = self::imagCoefficients($second);

        $cross = self::subtractCoefficients(
            self::multiplyCoefficients($dx, $ddy),
            self::multiplyCoefficients($dy, $ddx)
        );
        $squaredNumerator = self::multiplyCoefficients($cross, $cross);
        $magnitudeSquared = self::addCoefficients(
            self::multiplyCoefficients($dx, $dx),
            self::multiplyCoefficients($dy, $dy)
        );
        $cubedDenominator = self::multiplyCoefficients(
            self::multiplyCoefficients($magnitudeSquared, $magnitudeSquared),
            $magnitudeSquared
        );

        $limit = Polytools::rationalLimit(
            new Polynomial($squaredNumerator),
            new Polynomial($cubedDenominator),
            $t
        );

        return $limit->real < 0.0 ? 0.0 : sqrt($limit->real);
    }

    /** Multiply two descending-order coefficient lists. */
    private static function multiplyCoefficients(array $first, array $second): array
    {
        $result = array_fill(0, count($first) + count($second) - 1, new Complex());
        foreach ($first as $firstIndex => $left) {
            foreach ($second as $secondIndex => $right) {
                $index = $firstIndex + $secondIndex;
                $result[$index] = $result[$index]->add($left->mul($right));
            }
        }

        return $result;
    }

    /** Add two descending-order coefficient lists, aligned by degree. */
    private static function addCoefficients(array $first, array $second): array
    {
        $size = max(count($first), count($second));
        $result = [];
        for ($index = 0; $index < $size; ++$index) {
            $result[] = ($first[$index] ?? new Complex())->add($second[$index] ?? new Complex());
        }

        return $result;
    }

    /** Subtract two descending-order coefficient lists, aligned by degree. */
    private static function subtractCoefficients(array $first, array $second): array
    {
        $size = max(count($first), count($second));
        $result = [];
        for ($index = 0; $index < $size; ++$index) {
            $result[] = ($first[$index] ?? new Complex())->sub($second[$index] ?? new Complex());
        }

        return $result;
    }

    /** @return list<Complex> */
    private static function realCoefficients(array $coefficients): array
    {
        return array_map(static fn (Complex $coefficient): Complex => new Complex($coefficient->real), $coefficients);
    }

    /** @return list<Complex> */
    private static function imagCoefficients(array $coefficients): array
    {
        return array_map(static fn (Complex $coefficient): Complex => new Complex($coefficient->imag), $coefficients);
    }

    /**
     * Local port of upstream bezier_intersections(), using correct bounding
     * boxes (the shared Bezier helper's cubic boxes are unreliable).
     *
     * @return list<array{float, float}>
     */
    private static function bezierIntersections(array $first, array $second, float $longerLength, float $tol, float $tolDeC): array
    {
        $maxIterations = (int) ceil(1.0 - log($tolDeC / $longerLength) / log(2.0));
        $pairList = [new BPair(array_values($first), array_values($second), 0.5, 0.5)];
        $intersections = [];
        $approximatePoints = new ApproxSolutionSet($tol);
        $iteration = 0;

        while ($pairList !== [] && $iteration < $maxIterations) {
            $newPairs = [];
            $delta = 0.5 ** ($iteration + 2);
            foreach ($pairList as $index => $pair) {
                $box1 = self::bezierBoundingBox($pair->bezier1);
                $box2 = self::bezierBoundingBox($pair->bezier2);
                if (!Bezier::boxesIntersect($box1, $box2)) {
                    continue;
                }

                if (Bezier::boxArea(...$box1) < $tolDeC && Bezier::boxArea(...$box2) < $tolDeC) {
                    $point = Bezier::bezierPoint($first, $pair->t1);
                    if (!$approximatePoints->contains($point)) {
                        $approximatePoints->appadd($point);
                        $intersections[] = [$pair->t1, $pair->t2];
                    }
                    foreach ($pairList as $otherIndex => $otherPair) {
                        if ($pair->bezier1 === $otherPair->bezier1
                            || $pair->bezier2 === $otherPair->bezier2
                            || $pair->bezier1 === $otherPair->bezier2
                            || $pair->bezier2 === $otherPair->bezier1) {
                            unset($pairList[$otherIndex]);
                        }
                    }
                    continue;
                }

                [$first1, $second1] = Bezier::halveBezier($pair->bezier1);
                [$first2, $second2] = Bezier::halveBezier($pair->bezier2);
                $newPairs[] = new BPair($first1, $first2, $pair->t1 - $delta, $pair->t2 - $delta);
                $newPairs[] = new BPair($first1, $second2, $pair->t1 - $delta, $pair->t2 + $delta);
                $newPairs[] = new BPair($second1, $first2, $pair->t1 + $delta, $pair->t2 - $delta);
                $newPairs[] = new BPair($second1, $second2, $pair->t1 + $delta, $pair->t2 + $delta);
            }
            $pairList = array_values($newPairs);
            ++$iteration;
        }

        return $intersections;
    }

    /** Bounding box for the quadratic/cubic control-point arrays used above. */
    private static function bezierBoundingBox(array $points): array
    {
        $values = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($points));
        $realValues = array_map(static fn (Complex $point): float => $point->real, $values);
        $imagValues = array_map(static fn (Complex $point): float => $point->imag, $values);
        if (count($values) === 4) {
            [$xmin, $xmax] = self::realMinMax($realValues);
            [$ymin, $ymax] = self::realMinMax($imagValues);

            return [$xmin, $xmax, $ymin, $ymax];
        }

        $polynomial = new Polynomial(Bezier::bezier2Polynomial($values));
        $x = $polynomial->realPart();
        $y = $polynomial->imagPart();
        $xExtremizers = array_merge([0.0, 1.0], Polytools::polyroots(
            $x->derivative()->coefficients(),
            true,
            static fn (float $root): bool => $root > 0.0 && $root < 1.0
        ));
        $yExtremizers = array_merge([0.0, 1.0], Polytools::polyroots(
            $y->derivative()->coefficients(),
            true,
            static fn (float $root): bool => $root > 0.0 && $root < 1.0
        ));
        $xExtrema = array_map(static fn (float $t): float => $x($t)->real, $xExtremizers);
        $yExtrema = array_map(static fn (float $t): float => $y($t)->real, $yExtremizers);

        return [min($xExtrema), max($xExtrema), min($yExtrema), max($yExtrema)];
    }

    /** Port of upstream bezier_real_minmax() for a cubic coordinate series. */
    private static function realMinMax(array $values): array
    {
        $extremizers = [0.0, 1.0];
        [$a0, $a1, $a2, $a3] = $values;
        $denominator = $a0 - 3.0 * $a1 + 3.0 * $a2 - $a3;
        if (abs($denominator) > 1e-12) {
            $delta = $a1 ** 2 - ($a0 + $a1) * $a2 + $a2 ** 2 + ($a0 - $a1) * $a3;
            if ($delta >= 0.0) {
                $squareRoot = sqrt($delta);
                $tau = $a0 - 2.0 * $a1 + $a2;
                $firstRoot = ($tau + $squareRoot) / $denominator;
                $secondRoot = ($tau - $squareRoot) / $denominator;
                if ($firstRoot > 0.0 && $firstRoot < 1.0) {
                    $extremizers[] = $firstRoot;
                }
                if ($secondRoot > 0.0 && $secondRoot < 1.0) {
                    $extremizers[] = $secondRoot;
                }
            }
        } else {
            $polynomial = new Polynomial(Bezier::bezier2Polynomial($values));
            foreach (Polytools::polyroots01($polynomial->derivative()->coefficients()) as $root) {
                $extremizers[] = $root;
            }
        }
        $extrema = array_map(
            static fn (float $t): float => Bezier::bezierPoint($values, $t)->real,
            $extremizers
        );

        return [min($extrema), max($extrema)];
    }

    /**
     * Local port of upstream bezier_by_line_intersections().
     * The shared helper rotates the wrong way; see Line::bezierByLineIntersections().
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
