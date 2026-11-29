<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

use InvalidArgumentException;

/**
 * Numerical integration helpers replacing scipy.integrate.quad and the
 * upstream recursive arc-length approximation.
 */
final class Quadrature
{
    /**
     * Gauss-Legendre nodes and weights on [-1, 1], computed by Newton's method.
     *
     * @return array{nodes: list<float>, weights: list<float>}
     */
    public static function gaussLegendre(int $order): array
    {
        if ($order < 1) {
            throw new InvalidArgumentException('Quadrature order must be positive.');
        }

        $half = intdiv($order + 1, 2);
        $nodes = [];
        $weights = [];

        for ($index = 1; $index <= $half; ++$index) {
            $x = cos(M_PI * ($index - 0.25) / ($order + 0.5));
            $derivative = 1.0;

            for ($iteration = 0; $iteration < 100; ++$iteration) {
                if ($order === 1) {
                    $polynomial = $x;
                    $derivative = 1.0;
                } else {
                    $previous = 1.0;
                    $current = $x;
                    for ($degree = 2; $degree <= $order; ++$degree) {
                        $next = ((2 * $degree - 1) * $x * $current - ($degree - 1) * $previous) / $degree;
                        $previous = $current;
                        $current = $next;
                    }
                    $polynomial = $current;
                    $derivative = $order * ($x * $polynomial - $previous) / ($x * $x - 1.0);
                }

                $delta = $polynomial / $derivative;
                $x -= $delta;
                if (abs($delta) < 1e-15) {
                    break;
                }
            }

            $weight = 2.0 / ((1.0 - $x * $x) * $derivative * $derivative);
            $nodes[$index - 1] = -$x;
            $weights[$index - 1] = $weight;
            if (2 * $index - 1 < $order) {
                $nodes[$order - $index] = $x;
                $weights[$order - $index] = $weight;
            }
        }

        ksort($nodes);
        ksort($weights);

        return ['nodes' => array_values($nodes), 'weights' => array_values($weights)];
    }

    public static function integrate(callable $function, float $lower, float $upper, float $epsilon = 1e-12, int $limit = 1000): float
    {
        if ($lower === $upper) {
            return 0.0;
        }
        if ($upper < $lower) {
            return -self::integrate($function, $upper, $lower, $epsilon, $limit);
        }

        $middle = ($lower + $upper) / 2.0;
        $leftValue = $function($lower);
        $rightValue = $function($upper);
        $middleValue = $function($middle);
        $whole = self::simpson($lower, $upper, $leftValue, $rightValue, $middleValue);

        return self::adapt($function, $lower, $upper, $leftValue, $rightValue, $middleValue, $whole, $epsilon, 0, min($limit, 60));
    }

    /**
     * Direct port of upstream segment_length(): recursively approximate by
     * straight lines until the subdivision error is below $error.
     *
     * @param callable(float): Complex $pointAt
     */
    public static function segmentLength(
        callable $pointAt,
        float $start,
        float $end,
        Complex $startPoint,
        Complex $endPoint,
        float $error = 1e-12,
        int $minDepth = 5,
        int $depth = 0
    ): float {
        $middle = ($start + $end) / 2.0;
        $middlePoint = $pointAt($middle);
        $chordLength = $endPoint->sub($startPoint)->abs();
        $firstHalf = $middlePoint->sub($startPoint)->abs();
        $secondHalf = $endPoint->sub($middlePoint)->abs();
        $refinedLength = $firstHalf + $secondHalf;

        if (($refinedLength - $chordLength > $error) || $depth < $minDepth) {
            ++$depth;

            return self::segmentLength($pointAt, $start, $middle, $startPoint, $middlePoint, $error, $minDepth, $depth)
                + self::segmentLength($pointAt, $middle, $end, $middlePoint, $endPoint, $error, $minDepth, $depth);
        }

        return $refinedLength;
    }

    private static function simpson(float $lower, float $upper, float $left, float $right, float $middle): float
    {
        return ($upper - $lower) * ($left + 4.0 * $middle + $right) / 6.0;
    }

    private static function adapt(
        callable $function,
        float $lower,
        float $upper,
        float $leftValue,
        float $rightValue,
        float $middleValue,
        float $whole,
        float $epsilon,
        int $depth,
        int $maxDepth
    ): float {
        $middle = ($lower + $upper) / 2.0;
        $leftMiddle = ($lower + $middle) / 2.0;
        $rightMiddle = ($middle + $upper) / 2.0;
        $leftMiddleValue = $function($leftMiddle);
        $rightMiddleValue = $function($rightMiddle);

        $left = self::simpson($lower, $middle, $leftValue, $middleValue, $leftMiddleValue);
        $right = self::simpson($middle, $upper, $middleValue, $rightValue, $rightMiddleValue);
        $combined = $left + $right;
        $difference = $combined - $whole;

        if ($depth >= $maxDepth || abs($difference) <= 15.0 * $epsilon) {
            return $combined + $difference / 15.0;
        }

        return self::adapt($function, $lower, $middle, $leftValue, $middleValue, $leftMiddleValue, $left, $epsilon / 2.0, $depth + 1, $maxDepth)
            + self::adapt($function, $middle, $upper, $middleValue, $rightValue, $rightMiddleValue, $right, $epsilon / 2.0, $depth + 1, $maxDepth);
    }
}
