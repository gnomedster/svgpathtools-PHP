<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use RuntimeException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Constants;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Tools\Polytools;

/** Generic degree-n Bezier tools ported from svgpathtools/bezier.py. */
final class Bezier
{
    public static function nChooseK(int $n, int $k): int
    {
        $k = max($k, 0);

        return intdiv(self::factorial($n), self::factorial($k) * self::factorial($n - $k));
    }

    public static function bernstein(int $degree, float $t): array
    {
        $oneMinusT = 1.0 - $t;
        $result = [];
        for ($k = 0; $k <= $degree; ++$k) {
            $result[] = self::nChooseK($degree, $k) * $oneMinusT ** ($degree - $k) * $t ** $k;
        }

        return $result;
    }

    /**
     * @param array<Complex|float|int>|object $points control points (or an object with point())
     */
    public static function bezierPoint(array|object $points, float $t): Complex
    {
        if (is_object($points) && method_exists($points, 'point')) {
            return $points->point($t);
        }
        if (!is_array($points)) {
            throw new InvalidArgumentException('Expected an array of control points.');
        }

        $values = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($points));
        $degree = count($values) - 1;

        if ($degree >= 0 && $degree <= 3) {
            $result = $values[0];
            if ($degree === 0) {
                return $result;
            }

            return match ($degree) {
                1 => $result->add($values[1]->sub($result)->mul($t)),
                2 => $result->add(
                    $values[1]->sub($result)->mul(2)
                        ->add($result->add($values[2])->sub($values[1]->mul(2))->mul($t))
                        ->mul($t)
                ),
                3 => $result->add(
                    $values[1]->sub($result)->mul(3)
                        ->add($result->add($values[2])->sub($values[1]->mul(2))->mul(3)->add(
                            $values[1]->sub($values[2])->mul(3)->sub($result)->add($values[3])->mul($t)
                        )->mul($t))
                        ->mul($t)
                ),
            };
        }

        $result = new Complex();
        $basis = self::bernstein($degree, $t);
        foreach ($basis as $index => $weight) {
            $result = $result->add($values[$index]->mul($weight));
        }

        return $result;
    }

    /**
     * Control points -> descending-order polynomial coefficients.
     *
     * @param array<Complex|float|int> $points
     * @return list<Complex>
     */
    public static function bezier2Polynomial(array $points, bool $numpyOrdering = true): array
    {
        $values = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($points));
        $count = count($values);

        if ($count === 4) {
            $coefficients = [
                $values[0]->neg()->add($values[1]->sub($values[2])->mul(3))->add($values[3]),
                $values[0]->sub($values[1]->mul(2))->add($values[2])->mul(3),
                $values[1]->sub($values[0])->mul(3),
                $values[0],
            ];
        } elseif ($count === 3) {
            $coefficients = [
                $values[0]->sub($values[1]->mul(2))->add($values[2]),
                $values[1]->sub($values[0])->mul(2),
                $values[0],
            ];
        } elseif ($count === 2) {
            $coefficients = [$values[1]->sub($values[0]), $values[0]];
        } elseif ($count === 1) {
            $coefficients = [$values[0]];
        } else {
            $degree = $count - 1;
            $ascending = [];
            for ($j = 0; $j <= $degree; ++$j) {
                $sum = new Complex();
                for ($i = 0; $i <= $j; ++$i) {
                    $sign = (($i + $j) % 2 === 0) ? 1.0 : -1.0;
                    $denominator = self::factorial($i) * self::factorial($j - $i);
                    $sum = $sum->add($values[$i]->mul($sign / $denominator));
                }
                $ascending[] = $sum->mul(self::factorial($degree) / self::factorial($degree - $j));
            }
            $coefficients = array_reverse($ascending);
        }

        return $numpyOrdering ? $coefficients : array_reverse($coefficients);
    }

    /**
     * Descending polynomial coefficients -> Bezier control points.
     *
     * @return list<Complex>
     */
    public static function polynomial2Bezier(Polynomial|array $polynomial): array
    {
        $coefficients = $polynomial instanceof Polynomial ? $polynomial->coefficients() : array_values($polynomial);
        $order = count($coefficients) - 1;

        if ($order === 3) {
            [$c0, $c1, $c2, $c3] = $coefficients;

            return [
                $c3,
                $c2->div(3)->add($c3),
                $c1->add($c2->mul(2))->div(3)->add($c3),
                $c0->add($c1)->add($c2)->add($c3),
            ];
        }
        if ($order === 2) {
            [$c0, $c1, $c2] = $coefficients;

            return [$c2, $c1->div(2)->add($c2), $c0->add($c1)->add($c2)];
        }
        if ($order === 1) {
            [$c0, $c1] = $coefficients;

            return [$c1, $c0->add($c1)];
        }

        throw new InvalidArgumentException('Only linear, quadratic and cubic polynomials are supported.');
    }

    /**
     * Split a Bezier at t using de Casteljau's recursion.
     *
     * @param array<Complex|float|int> $points
     * @return array{array<Complex>, array<Complex>}
     */
    public static function splitBezier(array $points, float $t): array
    {
        $work = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($points));
        $left = [$work[0]];
        $right = [$work[count($work) - 1]];

        while (count($work) > 1) {
            $next = [];
            $last = count($work) - 1;
            for ($index = 0; $index < $last; ++$index) {
                $next[] = $work[$index]->mul(1.0 - $t)->add($work[$index + 1]->mul($t));
            }
            $left[] = $next[0];
            $right[] = $next[count($next) - 1];
            $work = $next;
        }

        return [$left, array_reverse($right)];
    }

    /**
     * @param array<Complex|float|int> $points
     * @return array{array<Complex>, array<Complex>>
     */
    public static function halveBezier(array $points): array
    {
        if (count($points) === 4) {
            [$p0, $p1, $p2, $p3] = array_map(static fn ($p): Complex => Complex::coerce($p), array_values($points));
            $middle = $p0->add($p1->mul(3))->add($p2->mul(3))->add($p3)->div(8);

            return [
                [$p0, $p0->add($p1)->div(2), $p0->add($p1->mul(2))->add($p2)->div(4), $middle],
                [$middle, $p1->add($p2->mul(2))->add($p3)->div(4), $p2->add($p3)->div(2), $p3],
            ];
        }

        return self::splitBezier($points, 0.5);
    }

    /**
     * Minimum and maximum of a real-valued Bezier curve.
     *
     * @param array<Complex|float|int> $points
     * @return array{float, float}
     */
    public static function bezierRealMinmax(array $points): array
    {
        $values = array_map(static fn ($point): float => $point instanceof Complex ? $point->real : (float) $point, array_values($points));
        $extremizers = [0.0, 1.0];

        $useCubicFormula = false;
        if (count($values) === 4) {
            [$a0, $a1, $a2, $a3] = $values;
            $denominator = $a0 - 3 * $a1 + 3 * $a2 - $a3;
            if (abs($denominator) > Constants::FLOAT_EPSILON) {
                $useCubicFormula = true;
                $delta = $a1 * $a1 - ($a0 + $a1) * $a2 + $a2 * $a2 + ($a0 - $a1) * $a3;
                if ($delta >= 0) {
                    $squareRoot = sqrt($delta);
                    $tau = $a0 - 2 * $a1 + $a2;
                    $r1 = ($tau + $squareRoot) / $denominator;
                    $r2 = ($tau - $squareRoot) / $denominator;
                    if (0 < $r1 && $r1 < 1) {
                        $extremizers[] = $r1;
                    }
                    if (0 < $r2 && $r2 < 1) {
                        $extremizers[] = $r2;
                    }
                }
            }
        }

        if (!$useCubicFormula) {
            $polynomial = new Polynomial(self::bezier2Polynomial($values));
            foreach (Polytools::polyroots01($polynomial->derivative()->coefficients()) as $root) {
                $extremizers[] = $root;
            }
        }

        $extrema = array_map(static fn (float $t): float => self::bezierPoint($values, $t)->real, $extremizers);

        return [min($extrema), max($extrema)];
    }

    /**
     * Bounding box of a Bezier curve as [xmin, xmax, ymin, ymax].
     *
     * @param array<Complex|float|int>|object $bezier
     * @return array{float, float, float, float}
     */
    public static function bezierBoundingBox(array|object $bezier): array
    {
        if (is_object($bezier) && method_exists($bezier, 'bbox')) {
            return $bezier->bbox();
        }
        if (!is_array($bezier)) {
            throw new InvalidArgumentException('Expected an array of control points.');
        }

        $points = array_values($bezier);
        if (count($points) === 4) {
            [$xmin, $xmax] = self::bezierRealMinmax(array_map(
                static fn ($point): float => $point instanceof Complex ? $point->real : (float) $point,
                $points
            ));
            [$ymin, $ymax] = self::bezierRealMinmax(array_map(
                static fn ($point): float => $point instanceof Complex ? $point->imag : 0.0,
                $points
            ));

            return [$xmin, $xmax, $ymin, $ymax];
        }

        $polynomial = new Polynomial(self::bezier2Polynomial($points));
        $x = $polynomial->realPart();
        $y = $polynomial->imagPart();
        $xExtremizers = array_merge([0.0, 1.0], Polytools::polyroots($x->derivative()->coefficients(), true, static fn (float $root): bool => $root > 0 && $root < 1));
        $yExtremizers = array_merge([0.0, 1.0], Polytools::polyroots($y->derivative()->coefficients(), true, static fn (float $root): bool => $root > 0 && $root < 1));
        $xExtrema = array_map(static fn (float $t): float => $x($t)->real, $xExtremizers);
        $yExtrema = array_map(static fn (float $t): float => $y($t)->real, $yExtremizers);

        return [min($xExtrema), max($xExtrema), min($yExtrema), max($yExtrema)];
    }

    public static function boxArea(float $xmin, float $xmax, float $ymin, float $ymax): float
    {
        return ($xmax - $xmin) * ($ymax - $ymin);
    }

    public static function intervalIntersectionWidth(float $a, float $b, float $c, float $d): float
    {
        return max(0.0, min($b, $d) - max($a, $c));
    }

    /** @param array{float, float, float, float} $box1 */
    public static function boxesIntersect(array $box1, array $box2): bool
    {
        return self::intervalIntersectionWidth($box1[0], $box1[1], $box2[0], $box2[1]) > 0
            && self::intervalIntersectionWidth($box1[2], $box1[3], $box2[2], $box2[3]) > 0;
    }

    /**
     * Recursive subdivision intersection search.
     *
     * @param array<Complex|float|int> $bezier1
     * @param array<Complex|float|int> $bezier2
     * @return list<array{float, float}>
     */
    public static function bezierIntersections(array $bezier1, array $bezier2, float $longerLength, float $tol = 1e-8, float $tolDeC = 1e-8): array
    {
        if ($longerLength <= 0) {
            throw new InvalidArgumentException('longerLength must be positive.');
        }
        $maxIterations = (int) ceil(1 - log($tolDeC / $longerLength) / log(2));
        $pairList = [new BPair(array_values($bezier1), array_values($bezier2), 0.5, 0.5)];
        $intersections = [];
        $approximatePoints = new ApproxSolutionSet($tol);
        $iteration = 0;

        while ($pairList !== [] && $iteration < $maxIterations) {
            $newPairs = [];
            $delta = 0.5 ** ($iteration + 2);

            foreach ($pairList as $pair) {
                $box1 = self::bezierBoundingBox($pair->bezier1);
                $box2 = self::bezierBoundingBox($pair->bezier2);
                if (!self::boxesIntersect($box1, $box2)) {
                    continue;
                }

                if (self::boxArea(...$box1) < $tolDeC && self::boxArea(...$box2) < $tolDeC) {
                    $point = self::bezierPoint($bezier1, $pair->t1);
                    if (!$approximatePoints->contains($point)) {
                        $approximatePoints->appadd($point);
                        $intersections[] = [$pair->t1, $pair->t2];
                    }

                    foreach ($pairList as $otherPair) {
                        if ($pair->bezier1 === $otherPair->bezier1
                            || $pair->bezier2 === $otherPair->bezier2
                            || $pair->bezier1 === $otherPair->bezier2
                            || $pair->bezier2 === $otherPair->bezier1
                        ) {
                            // Upstream removes the pair from the live list; PHP
                            // arrays are values, so mark it with a sentinel below.
                            $index = array_search($otherPair, $pairList, true);
                            if ($index !== false) {
                                unset($pairList[$index]);
                            }
                        }
                    }
                } else {
                    [$first1, $second1] = self::halveBezier($pair->bezier1);
                    [$first2, $second2] = self::halveBezier($pair->bezier2);
                    $newPairs[] = new BPair($first1, $first2, $pair->t1 - $delta, $pair->t2 - $delta);
                    $newPairs[] = new BPair($first1, $second2, $pair->t1 - $delta, $pair->t2 + $delta);
                    $newPairs[] = new BPair($second1, $first2, $pair->t1 + $delta, $pair->t2 - $delta);
                    $newPairs[] = new BPair($second1, $second2, $pair->t1 + $delta, $pair->t2 + $delta);
                }
            }

            $pairList = array_values($newPairs);
            ++$iteration;
        }

        return $intersections;
    }

    /**
     * Intersections between a Bezier and a line segment.
     *
     * @param array<Complex|float|int> $bezier
     * @param array<Complex|float|int> $line
     * @return list<array{float, float}>
     */
    public static function bezierByLineIntersections(array $bezier, array $line): array
    {
        $bezier = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($bezier));
        $line = array_map(static fn ($point): Complex => Complex::coerce($point), array_values($line));
        if (count($line) !== 2 || $line[0]->equals($line[1])) {
            throw new InvalidArgumentException('A line must have two distinct endpoints.');
        }

        $allSame = true;
        foreach ($bezier as $point) {
            if (!$point->equals($bezier[0])) {
                $allSame = false;
                break;
            }
        }
        if ($allSame) {
            throw new InvalidArgumentException('Bezier is nodal; use point-to-line comparison instead.');
        }

        $shifted = array_map(static fn (Complex $point): Complex => $point->sub($line[0]), $bezier);
        $shiftedEnd = $line[1]->sub($line[0]);
        $lineLength = $shiftedEnd->abs();
        $rotation = Complex::of($lineLength)->div($shiftedEnd);
        $transformed = array_map(static fn (Complex $point): Complex => $point->mul($rotation), $shifted);

        $imaginaryPart = array_map(static fn (Complex $point): float => $point->imag, $transformed);
        $rootCoefficients = self::bezier2Polynomial($imaginaryPart);
        $roots = Polytools::polyroots01($rootCoefficients);

        $realPart = array_map(static fn (Complex $point): float => $point->real, $transformed);
        $intersections = [];
        foreach (array_unique($roots) as $bezierT) {
            $xValue = self::bezierPoint($realPart, $bezierT)->real;
            if ($xValue >= 0 && $xValue <= $lineLength) {
                $intersections[] = [$bezierT, $xValue / $lineLength];
            }
        }

        return $intersections;
    }

    private static function factorial(int $number): int
    {
        $result = 1;
        for ($index = 2; $index <= $number; ++$index) {
            $result *= $index;
        }

        return $result;
    }
}
