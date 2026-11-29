<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

use InvalidArgumentException;

/**
 * Minimal 3x3 homogeneous matrix, replacing the numpy 3x3 arrays used for
 * SVG transforms. Only multiplication and point/vector application are needed.
 */
final class Matrix3
{
    private const IDENTITY = [
        [1.0, 0.0, 0.0],
        [0.0, 1.0, 0.0],
        [0.0, 0.0, 1.0],
    ];

    /** @var array{array{float, float, float}, array{float, float, float}, array{float, float, float}} */
    private array $rows;

    /**
     * @param array{array{float, float, float}, array{float, float, float}, array{float, float, float}} $rows
     */
    public function __construct(array $rows)
    {
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 3) {
                throw new InvalidArgumentException('A Matrix3 row must contain exactly 3 numbers.');
            }
            $normalized[] = array_map(static fn ($value): float => (float) $value, array_values($row));
        }
        if (count($normalized) !== 3) {
            throw new InvalidArgumentException('A Matrix3 must have exactly 3 rows.');
        }

        /** @var array{array{float, float, float}, array{float, float, float}, array{float, float, float}} $normalized */
        $this->rows = $normalized;
    }

    public static function identity(): self
    {
        return new self(self::IDENTITY);
    }

    public static function translation(float $x, float $y): self
    {
        $matrix = self::IDENTITY;
        $matrix[0][2] = $x;
        $matrix[1][2] = $y;

        return new self($matrix);
    }

    public static function scaling(float $x, float $y): self
    {
        $matrix = self::IDENTITY;
        $matrix[0][0] = $x;
        $matrix[1][1] = $y;

        return new self($matrix);
    }

    public static function rotation(float $radians): self
    {
        $matrix = self::IDENTITY;
        $matrix[0][0] = cos($radians);
        $matrix[0][1] = -sin($radians);
        $matrix[1][0] = sin($radians);
        $matrix[1][1] = cos($radians);

        return new self($matrix);
    }

    public static function skewX(float $radians): self
    {
        $matrix = self::IDENTITY;
        $matrix[0][1] = tan($radians);

        return new self($matrix);
    }

    public static function skewY(float $radians): self
    {
        $matrix = self::IDENTITY;
        $matrix[1][0] = tan($radians);

        return new self($matrix);
    }

    /** @return array{array{float, float, float}, array{float, float, float}, array{float, float, float}} */
    public function rows(): array
    {
        return $this->rows;
    }

    public function get(int $row, int $column): float
    {
        return $this->rows[$row][$column];
    }

    public function set(int $row, int $column, float $value): void
    {
        $this->rows[$row][$column] = $value;
    }

    public function multiply(self $other): self
    {
        $result = [];
        for ($i = 0; $i < 3; ++$i) {
            $row = [];
            for ($j = 0; $j < 3; ++$j) {
                $sum = 0.0;
                for ($k = 0; $k < 3; ++$k) {
                    $sum += $this->rows[$i][$k] * $other->rows[$k][$j];
                }
                $row[] = $sum;
            }
            $result[] = $row;
        }

        /** @var array{array{float, float, float}, array{float, float, float}, array{float, float, float}} $result */
        return new self($result);
    }

    public function applyToPoint(Complex $point): Complex
    {
        return $this->apply($point, 1.0);
    }

    public function applyToVector(Complex $vector): Complex
    {
        return $this->apply($vector, 0.0);
    }

    public function isIdentity(float $tolerance = 1e-15): bool
    {
        for ($i = 0; $i < 3; ++$i) {
            for ($j = 0; $j < 3; ++$j) {
                $expected = $i === $j ? 1.0 : 0.0;
                if (abs($this->rows[$i][$j] - $expected) > $tolerance) {
                    return false;
                }
            }
        }

        return true;
    }

    private function apply(Complex $value, float $homogeneous): Complex
    {
        $x = $this->rows[0][0] * $value->real + $this->rows[0][1] * $value->imag + $this->rows[0][2] * $homogeneous;
        $y = $this->rows[1][0] * $value->real + $this->rows[1][1] * $value->imag + $this->rows[1][2] * $homogeneous;

        return new Complex($x, $y);
    }
}
