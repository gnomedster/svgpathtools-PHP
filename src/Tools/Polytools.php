<?php

declare(strict_types=1);

namespace SvgPathTools\Tools;

use InvalidArgumentException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Math\Roots;

/** Tooling for polynomials, ported from svgpathtools/polytools.py. */
final class Polytools
{
    /**
     * Roots of a polynomial with descending coefficients.
     *
     * @param iterable<Complex|float|int> $coefficients
     * @return list<Complex|float> floats when $realroots is true
     */
    public static function polyroots(iterable $coefficients, bool $realroots = false, ?callable $condition = null): array
    {
        $roots = Roots::find($coefficients);

        if ($realroots) {
            $roots = array_values(array_filter(
                $roots,
                static fn (Complex $root): bool => Misctools::isclose($root->imag, 0.0)
            ));
            $roots = array_map(static fn (Complex $root): float => $root->real, $roots);
        }

        if ($condition !== null) {
            $roots = array_values(array_filter($roots, $condition));
        }

        $duplicates = [];
        $count = count($roots);
        for ($first = 0; $first < $count; ++$first) {
            for ($second = $first + 1; $second < $count; ++$second) {
                if (Misctools::isclose($roots[$first], $roots[$second])) {
                    $duplicates[$second] = true;
                }
            }
        }

        $result = [];
        foreach ($roots as $index => $root) {
            if (!isset($duplicates[$index])) {
                $result[] = $root;
            }
        }

        return $result;
    }

    /**
     * Real roots in the closed interval [0, 1].
     *
     * @param iterable<Complex|float|int> $coefficients
     * @return list<float>
     */
    public static function polyroots01(iterable $coefficients): array
    {
        $epsilon = 1e-12;
        /** @var list<float> $roots */
        $roots = self::polyroots(
            $coefficients,
            true,
            static fn (float $root): bool => $root >= -$epsilon && $root <= 1.0 + $epsilon
        );

        return array_map(static fn (float $root): float => max(0.0, min(1.0, $root)), $roots);
    }

    public static function rationalLimit(Polynomial $numerator, Polynomial $denominator, Complex|float|int $point): Complex
    {
        if ($denominator->isZero()) {
            throw new InvalidArgumentException('Denominator must not be the zero polynomial.');
        }

        $value = Complex::coerce($point);
        $numeratorValue = $numerator($value);
        $denominatorValue = $denominator($value);

        if (!$denominatorValue->isZero()) {
            return $numeratorValue->div($denominatorValue);
        }
        if ($numeratorValue->isZero()) {
            return self::rationalLimit($numerator->derivative(), $denominator->derivative(), $point);
        }

        throw new InvalidArgumentException('Limit does not exist.');
    }

    public static function real(Complex|Polynomial $value): float|Polynomial
    {
        return $value instanceof Polynomial ? $value->realPart() : $value->real;
    }

    public static function imag(Complex|Polynomial $value): float|Polynomial
    {
        return $value instanceof Polynomial ? $value->imagPart() : $value->imag;
    }

    public static function polyRealPart(Polynomial $polynomial): Polynomial
    {
        return $polynomial->realPart();
    }

    public static function polyImagPart(Polynomial $polynomial): Polynomial
    {
        return $polynomial->imagPart();
    }
}
