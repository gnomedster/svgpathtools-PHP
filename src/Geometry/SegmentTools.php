<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use RuntimeException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Constants;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Math\Quadrature;
use SvgPathTools\Tools\Polytools;

/** Module-level segment algorithms from svgpathtools/path.py. */
final class SegmentTools
{
    public static function bezierUnitTangent(SegmentInterface $segment, float $t): Complex
    {
        $derivative = $segment->derivative($t);
        $magnitude = $derivative->abs();
        if ($magnitude > 0.0) {
            return $derivative->div($magnitude);
        }

        if (!method_exists($segment, 'poly')) {
            throw new RuntimeException('Unit tangent is not well defined at t = ' . $t);
        }

        $derivativePolynomial = $segment->poly()->derivative();
        $squared = $derivativePolynomial->pow(2);
        $magnitudeSquared = $derivativePolynomial->realPart()->pow(2)
            ->add($derivativePolynomial->imagPart()->pow(2));

        try {
            return Polytools::rationalLimit($squared, $magnitudeSquared, $t)->sqrt();
        } catch (InvalidArgumentException) {
            $before = $derivativePolynomial($t - 1e-4);
            $after = $derivativePolynomial($t + 1e-4);
            throw new RuntimeException(
                "Unit tangent appears to not be well-defined at t = {$t}, "
                . "derivative(t-1e-4) = {$before}, derivative(t+1e-4) = {$after}"
            );
        }
    }

    public static function segmentCurvature(SegmentInterface $segment, float $t, bool $useInfinity = false): float
    {
        $first = $segment->derivative($t);
        $second = $segment->derivative($t, 2);
        $numerator = abs($first->real * $second->imag - $first->imag * $second->real);
        $denominator = $first->abs() ** 3;

        if ($denominator > 0.0) {
            return $numerator / $denominator;
        }

        if (!method_exists($segment, 'poly')) {
            if ($useInfinity) {
                return INF;
            }

            return 0.0;
        }

        $polynomial = $segment->poly();
        $derivative = $polynomial->derivative();
        $secondDerivative = $derivative->derivative();
        $dx = $derivative->realPart();
        $dy = $derivative->imagPart();
        $ddx = $secondDerivative->realPart();
        $ddy = $secondDerivative->imagPart();
        $squaredNumerator = $dx->mul($ddy)->sub($dy->mul($ddx))->pow(2);
        $squaredDenominator = $dx->pow(2)->add($dy->pow(2))->pow(3);
        $limit = Polytools::rationalLimit($squaredNumerator, $squaredDenominator, $t);

        return $limit->real < 0.0 ? 0.0 : sqrt($limit->real);
    }

    /**
     * @return array{array{float, Complex}, array{float, Complex}}
     */
    public static function bezierRadialrange(SegmentInterface $segment, Complex $origin, bool $returnAllGlobalExtrema = false): array
    {
        if (!method_exists($segment, 'poly')) {
            throw new RuntimeException('Radial range requires a Bezier segment.');
        }
        if ($returnAllGlobalExtrema) {
            throw new RuntimeException('Returning all global extrema is not implemented.');
        }

        $shifted = $segment->poly()->sub($origin);
        $radiusSquared = $shifted->realPart()->pow(2)->add($shifted->imagPart()->pow(2));
        $extremizers = array_merge([0.0, 1.0], Polytools::polyroots01($radiusSquared->derivative()->coefficients()));

        $extrema = [];
        foreach ($extremizers as $t) {
            $extrema[] = [$segment->point($t)->sub($origin)->abs(), $t];
        }

        usort($extrema, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return [$extrema[0], $extrema[count($extrema) - 1]];
    }

    public static function invArclength(
        SegmentInterface|Path $curve,
        float $s,
        ?float $sTol = null,
        ?int $maxIterations = null,
        ?float $error = null,
        ?int $minDepth = null
    ): float {
        $sTol ??= Constants::ILENGTH_S_TOL;
        $maxIterations ??= Constants::ILENGTH_MAXITS;
        $error ??= Constants::ILENGTH_ERROR;
        $minDepth ??= Constants::ILENGTH_MIN_DEPTH;

        $curveLength = $curve->length(error: $error, minDepth: $minDepth);
        if ($curveLength <= 0.0) {
            throw new RuntimeException('Cannot invert arc length of a zero-length curve.');
        }
        if ($s < 0.0 || $s > $curveLength) {
            throw new InvalidArgumentException('s is not in interval [0, curve.length()].');
        }
        if ($s === 0.0) {
            return 0.0;
        }
        if ($s === $curveLength) {
            return 1.0;
        }

        if ($curve instanceof Path) {
            $lengths = [];
            foreach ($curve as $segment) {
                $lengths[] = $segment->length(error: $error, minDepth: $minDepth);
            }
            $sum = 0.0;
            foreach ($lengths as $index => $length) {
                if ($sum <= $s && $s <= $sum + $length) {
                    $t = self::invArclength($curve[$index], $s - $sum, $sTol, $maxIterations, $error, $minDepth);

                    return $curve->segmentToT($index, $t);
                }
                $sum += $length;
            }

            return 1.0;
        }

        if ($curve instanceof Line) {
            return $s / $curveLength;
        }

        // Bisection on arc length: robust and parity-compatible with the
        // upstream iterative approach for Bezier and Arc segments.
        $low = 0.0;
        $high = 1.0;
        for ($iteration = 0; $iteration < $maxIterations; ++$iteration) {
            $middle = ($low + $high) / 2.0;
            $lengthAtMiddle = $curve->length(0.0, $middle, $error, $minDepth);
            if (abs($lengthAtMiddle - $s) < $sTol) {
                return $middle;
            }
            if ($lengthAtMiddle < $s) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return ($low + $high) / 2.0;
    }

    public static function segmentLength(callable $pointAt, float $start, float $end, Complex $startPoint, Complex $endPoint, float $error, int $minDepth): float
    {
        return Quadrature::segmentLength($pointAt, $start, $end, $startPoint, $endPoint, $error, $minDepth, 0);
    }
}
