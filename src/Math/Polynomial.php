<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

use InvalidArgumentException;

/**
 * Complex-coefficient polynomial in descending order:
 * p[0]*x^n + p[1]*x^(n-1) + ... + p[n].
 *
 * Replaces numpy.poly1d. PHP 8.1+ compatible.
 */
final class Polynomial
{
    /** @var list<Complex> */
    private array $coefficients;

    /**
     * @param iterable<Complex|float|int> $coefficients descending-order coefficients
     */
    public function __construct(iterable $coefficients = [])
    {
        $normalized = [];
        foreach ($coefficients as $coefficient) {
            if (!$coefficient instanceof Complex && !is_int($coefficient) && !is_float($coefficient)) {
                throw new InvalidArgumentException('Polynomial coefficients must be complex or real numbers.');
            }
            $normalized[] = Complex::coerce($coefficient);
        }

        $zero = new Complex();
        while (count($normalized) > 1 && $normalized[0]->equals($zero)) {
            array_shift($normalized);
        }
        if ($normalized === []) {
            $normalized = [$zero];
        }

        $this->coefficients = array_values($normalized);
    }

    /** @return list<Complex> */
    public function coefficients(): array
    {
        return $this->coefficients;
    }

    public function degree(): int
    {
        return count($this->coefficients) - 1;
    }

    public function isZero(): bool
    {
        return count($this->coefficients) === 1 && $this->coefficients[0]->isZero();
    }

    public function equals(self $other): bool
    {
        if (count($this->coefficients) !== count($other->coefficients)) {
            return false;
        }
        foreach ($this->coefficients as $index => $coefficient) {
            if (!$coefficient->equals($other->coefficients[$index])) {
                return false;
            }
        }

        return true;
    }

    public function integral(): self
    {
        $degree = $this->degree();
        $integrated = [];
        foreach ($this->coefficients as $index => $coefficient) {
            $power = $degree - $index + 1;
            $integrated[] = $coefficient->div($power);
        }
        $integrated[] = new Complex();

        return new self($integrated);
    }

    public function derivative(int $order = 1): self
    {
        if ($order < 0) {
            throw new InvalidArgumentException('Derivative order must be non-negative.');
        }

        $coefficients = $this->coefficients;
        for ($step = 0; $step < $order; ++$step) {
            $degree = count($coefficients) - 1;
            if ($degree === 0) {
                return new self([new Complex()]);
            }
            $derived = [];
            for ($index = 0; $index < $degree; ++$index) {
                $derived[] = $coefficients[$index]->mul($degree - $index);
            }
            $coefficients = $derived;
        }

        return new self($coefficients);
    }

    public function __invoke(Complex|float|int $x): Complex
    {
        $value = Complex::coerce($x);
        $result = new Complex();

        foreach ($this->coefficients as $coefficient) {
            $result = $result->mul($value)->add($coefficient);
        }

        return $result;
    }

    /**
     * Vectorized evaluation, equivalent to numpy.poly1d.__call__(array).
     *
     * @param iterable<Complex|float|int> $values
     * @return list<Complex>
     */
    public function evaluateAll(iterable $values): array
    {
        $results = [];
        foreach ($values as $value) {
            $results[] = $this($value);
        }

        return $results;
    }

    public function realPart(): self
    {
        return new self(array_map(static fn (Complex $c): float => $c->real, $this->coefficients));
    }

    public function imagPart(): self
    {
        return new self(array_map(static fn (Complex $c): float => $c->imag, $this->coefficients));
    }

    public function add(self|Complex|float|int $other): self
    {
        if (!$other instanceof self) {
            return new self(array_merge($this->coefficients, [Complex::coerce($other)]));
        }

        return $this->addPolynomial($other);
    }

    public function sub(self|Complex|float|int $other): self
    {
        if (!$other instanceof self) {
            return $this->add(Complex::coerce($other)->neg());
        }

        return $this->addPolynomial($other->negate());
    }

    public function mul(self|Complex|float|int $other): self
    {
        if (!$other instanceof self) {
            $scalar = Complex::coerce($other);

            return new self(array_map(static fn (Complex $c): Complex => $c->mul($scalar), $this->coefficients));
        }

        if ($this->isZero() || $other->isZero()) {
            return new self([new Complex()]);
        }

        $degreeA = $this->degree();
        $degreeB = $other->degree();
        $result = array_fill(0, $degreeA + $degreeB + 1, new Complex());

        for ($i = 0; $i <= $degreeA; ++$i) {
            for ($j = 0; $j <= $degreeB; ++$j) {
                $index = $i + $j;
                $result[$index] = $result[$index]->add($this->coefficients[$i]->mul($other->coefficients[$j]));
            }
        }

        return new self($result);
    }

    public function pow(int $exponent): self
    {
        if ($exponent < 0) {
            throw new InvalidArgumentException('Negative polynomial powers are not supported.');
        }

        $result = new self([new Complex(1.0)]);
        for ($i = 0; $i < $exponent; ++$i) {
            $result = $result->mul($this);
        }

        return $result;
    }

    public function negate(): self
    {
        return new self(array_map(static fn (Complex $c): Complex => $c->neg(), $this->coefficients));
    }

    public function __toString(): string
    {
        return implode(', ', array_map(static fn (Complex $c): string => (string) $c, $this->coefficients));
    }

    private function addPolynomial(self $other): self
    {
        $degree = max($this->degree(), $other->degree());
        $result = [];
        for ($position = 0; $position <= $degree; ++$position) {
            $fromThis = $this->coefficients[$degree - $position] ?? new Complex();
            $fromOther = $other->coefficients[$degree - $position] ?? new Complex();
            $result[] = $fromThis->add($fromOther);
        }

        return new self($result);
    }
}
