<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use SvgPathTools\Math\Complex;

/** Behaves like a set but treats points within $tolerance as equal. */
final class ApproxSolutionSet
{
    /** @var list<Complex> */
    private array $points = [];

    public function __construct(private readonly float $tolerance)
    {
    }

    public function contains(Complex $point): bool
    {
        foreach ($this->points as $existing) {
            if ($existing->sub($point)->abs() < $this->tolerance) {
                return true;
            }
        }

        return false;
    }

    public function appadd(Complex $point): void
    {
        if (!$this->contains($point)) {
            $this->points[] = $point;
        }
    }
}
