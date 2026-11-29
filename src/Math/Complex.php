<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

use DivisionByZeroError;

/**
 * Immutable complex number. This is the point AND vector type used throughout
 * the port, exactly as Python's built-in complex is used upstream.
 *
 * PHP 8.1+ compatible: readonly properties, no operator overloading, no 8.6
 * features.
 *
 * @author Andrew Port (Python original), ported to PHP
 */
final class Complex
{
    public readonly float $real;
    public readonly float $imag;

    public function __construct(float $real = 0.0, float $imag = 0.0)
    {
        $this->real = $real;
        $this->imag = $imag;
    }

    public static function of(float|int $real, float|int $imag = 0): self
    {
        return new self((float) $real, (float) $imag);
    }

    public static function fromPolar(float $radius, float $angle): self
    {
        return new self($radius * cos($angle), $radius * sin($angle));
    }

    public static function coerce(self|float|int $value): self
    {
        return $value instanceof self ? $value : self::of($value);
    }

    public function add(self|float|int $other): self
    {
        $o = self::coerce($other);

        return new self($this->real + $o->real, $this->imag + $o->imag);
    }

    public function sub(self|float|int $other): self
    {
        $o = self::coerce($other);

        return new self($this->real - $o->real, $this->imag - $o->imag);
    }

    public function mul(self|float|int $other): self
    {
        if (!$other instanceof self) {
            $s = (float) $other;

            return new self($this->real * $s, $this->imag * $s);
        }

        return new self(
            $this->real * $other->real - $this->imag * $other->imag,
            $this->real * $other->imag + $this->imag * $other->real
        );
    }

    public function div(self|float|int $other): self
    {
        if (!$other instanceof self) {
            $s = (float) $other;
            if ($s == 0.0) {
                throw new DivisionByZeroError('Division by zero.');
            }

            return new self($this->real / $s, $this->imag / $s);
        }

        $denominator = $other->norm();
        if ($denominator == 0.0) {
            throw new DivisionByZeroError('Division by zero complex number.');
        }

        return new self(
            ($this->real * $other->real + $this->imag * $other->imag) / $denominator,
            ($this->imag * $other->real - $this->real * $other->imag) / $denominator
        );
    }

    public function neg(): self
    {
        return new self(-$this->real, -$this->imag);
    }

    public function abs(): float
    {
        return hypot($this->real, $this->imag);
    }

    public function norm(): float
    {
        return ($this->real * $this->real) + ($this->imag * $this->imag);
    }

    public function arg(): float
    {
        return atan2($this->imag, $this->real);
    }

    public function conj(): self
    {
        return new self($this->real, -$this->imag);
    }

    public function isZero(): bool
    {
        return $this->real == 0.0 && $this->imag == 0.0;
    }

    public function equals(self $other): bool
    {
        return $this->real === $other->real && $this->imag === $other->imag;
    }

    public function isClose(self $other, float $relativeTolerance = 1e-5, float $absoluteTolerance = 1e-8): bool
    {
        return $this->sub($other)->abs() <= $absoluteTolerance + $relativeTolerance * $other->abs();
    }

    /** Principal square root (matches cmath.sqrt / numpy.sqrt branch cut). */
    public function sqrt(): self
    {
        $radius = $this->abs();
        if ($radius == 0.0) {
            return new self(0.0, 0.0);
        }

        $sign = $this->imag < 0.0 ? -1.0 : 1.0;

        return new self(
            sqrt(($radius + $this->real) / 2.0),
            $sign * sqrt(($radius - $this->real) / 2.0)
        );
    }

    public function exp(): self
    {
        $magnitude = exp($this->real);

        return new self($magnitude * cos($this->imag), $magnitude * sin($this->imag));
    }

    public function log(): self
    {
        return new self(log($this->abs()), $this->arg());
    }

    public function sin(): self
    {
        return new self(
            sin($this->real) * cosh($this->imag),
            cos($this->real) * sinh($this->imag)
        );
    }

    public function cos(): self
    {
        return new self(
            cos($this->real) * cosh($this->imag),
            -sin($this->real) * sinh($this->imag)
        );
    }

    public function pow(int|float|self $exponent): self
    {
        if ($exponent instanceof self) {
            return $exponent->mul($this->log())->exp();
        }
        if (is_int($exponent)) {
            if ($exponent === 0) {
                return new self(1.0, 0.0);
            }
            $negative = $exponent < 0;
            $power = abs($exponent);
            $result = new self(1.0, 0.0);
            $base = $this;
            while ($power > 0) {
                if (($power & 1) === 1) {
                    $result = $result->mul($base);
                }
                $power >>= 1;
                if ($power > 0) {
                    $base = $base->mul($base);
                }
            }

            return $negative ? new self(1.0, 0.0)->div($result) : $result;
        }

        return $this->log()->mul($exponent)->exp();
    }

    /** @return array{float, float} */
    public function toArray(): array
    {
        return [$this->real, $this->imag];
    }

    public function __toString(): string
    {
        $sign = $this->imag < 0.0 ? '-' : '+';

        return sprintf('(%s%s%si)', self::formatFloat($this->real), $sign, self::formatFloat(abs($this->imag)));
    }

    private static function formatFloat(float $value): string
    {
        $formatted = sprintf('%.15g', $value);

        return $formatted === '-0' ? '0' : $formatted;
    }
}
