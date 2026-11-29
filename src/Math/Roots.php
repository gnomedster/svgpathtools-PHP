<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

/**
 * Polynomial root finding in pure PHP, replacing numpy.roots().
 *
 * Implements the Aberth-Ehrlich iteration (Newton with a repulsion term),
 * which converges for clustered and repeated roots better than plain
 * Durand-Kerner. Polynomial degrees in svgpathtools are small (<= ~10).
 */
final class Roots
{
    /**
     * @param iterable<Complex|float|int> $coefficients descending-order coefficients
     * @return list<Complex>
     */
    public static function find(iterable $coefficients): array
    {
        $zero = new Complex();
        $monic = [];
        foreach ($coefficients as $coefficient) {
            $monic[] = Complex::coerce($coefficient);
        }

        while (count($monic) > 1 && $monic[0]->equals($zero)) {
            array_shift($monic);
        }
        if (count($monic) <= 1) {
            return [];
        }

        $leading = $monic[0];
        if (!$leading->equals(new Complex(1.0))) {
            foreach ($monic as $index => $coefficient) {
                $monic[$index] = $coefficient->div($leading);
            }
        }

        $zeroRootCount = 0;
        while (count($monic) - 1 - $zeroRootCount > 0 && $monic[count($monic) - 1 - $zeroRootCount]->equals($zero)) {
            ++$zeroRootCount;
        }

        $degree = count($monic) - 1 - $zeroRootCount;
        $work = array_slice($monic, 0, $degree + 1);

        if ($degree === 0) {
            return array_fill(0, $zeroRootCount, $zero);
        }
        if ($degree === 1) {
            return array_merge([$work[1]->neg()], array_fill(0, $zeroRootCount, $zero));
        }

        $polynomial = new Polynomial($work);
        $derivative = $polynomial->derivative();

        $radius = 0.0;
        for ($index = 1; $index <= $degree; ++$index) {
            $radius = max($radius, $work[$index]->abs());
        }
        $radius = 1.0 + $radius;

        // Deterministic initial guesses spread around a circle. The rotation
        // avoids placing a seed exactly on the real axis for even degrees.
        $roots = [];
        for ($index = 0; $index < $degree; ++$index) {
            $angle = (2.0 * M_PI * $index / $degree) + 0.31;
            $seedRadius = $radius * (0.55 + 0.45 * (($index % 3) + 1) / 3.0);
            $roots[] = Complex::fromPolar($seedRadius, $angle);
        }

        $one = new Complex(1.0);
        $tolerance = 1e-14 * max(1.0, $radius);

        for ($iteration = 0; $iteration < 300; ++$iteration) {
            $largestStep = 0.0;
            for ($i = 0; $i < $degree; ++$i) {
                $current = $roots[$i];
                $value = $polynomial($current);
                $slope = $derivative($current);

                if ($slope->isZero()) {
                    $roots[$i] = $current->add(Complex::fromPolar(1e-7, $i * 1.7));
                    continue;
                }

                $newtonStep = $value->div($slope);
                $sum = new Complex();
                for ($j = 0; $j < $degree; ++$j) {
                    if ($j === $i) {
                        continue;
                    }
                    $difference = $current->sub($roots[$j]);
                    $sum = $difference->isZero()
                        ? $sum->add(new Complex(1e12))
                        : $sum->add($one->div($difference));
                }

                $denominator = $one->sub($newtonStep->mul($sum));
                $step = $denominator->norm() < 1e-300
                    ? $newtonStep
                    : $newtonStep->div($denominator);

                if ($step->abs() > 10.0 * $radius) {
                    $step = Complex::fromPolar(10.0 * $radius, $step->arg());
                }

                $roots[$i] = $current->sub($step);
                $largestStep = max($largestStep, $step->abs());
            }

            if ($largestStep < $tolerance) {
                break;
            }
        }

        // Final Newton polish.
        for ($i = 0; $i < $degree; ++$i) {
            for ($polish = 0; $polish < 6; ++$polish) {
                $value = $polynomial($roots[$i]);
                if ($value->isZero()) {
                    break;
                }
                $slope = $derivative($roots[$i]);
                if ($slope->isZero()) {
                    break;
                }
                $roots[$i] = $roots[$i]->sub($value->div($slope));
            }
        }

        for ($i = 0; $i < $zeroRootCount; ++$i) {
            $roots[] = $zero;
        }

        usort($roots, static fn (Complex $a, Complex $b): int => [$a->real, $a->imag] <=> [$b->real, $b->imag]);

        return $roots;
    }
}
