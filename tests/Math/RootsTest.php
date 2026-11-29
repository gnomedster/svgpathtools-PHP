<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Math;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Math\Roots;
use SvgPathTools\Tools\Polytools;

final class RootsTest extends TestCase
{
    public function testQuadraticRoots(): void
    {
        $roots = Roots::find([1, 0, -1]);
        self::assertCount(2, $roots);
        self::assertEqualsWithDelta(-1.0, $roots[0]->real, 1e-10);
        self::assertEqualsWithDelta(1.0, $roots[1]->real, 1e-10);
    }

    public function testCubicRoots(): void
    {
        $roots = Roots::find([1, -6, 11, -6]);
        self::assertCount(3, $roots);
        $realParts = array_map(static fn (Complex $root): float => $root->real, $roots);
        sort($realParts);
        self::assertEqualsWithDelta([1.0, 2.0, 3.0], $realParts, 1e-9);
    }

    public function testRepeatedRoots(): void
    {
        $roots = Roots::find([1, -2, 1]);
        self::assertCount(2, $roots);
        foreach ($roots as $root) {
            self::assertEqualsWithDelta(1.0, $root->real, 1e-6);
        }
    }

    public function testComplexRoots(): void
    {
        $roots = Roots::find([1, 0, 1]);
        self::assertCount(2, $roots);
        self::assertEqualsWithDelta(1.0, $roots[0]->abs(), 1e-9);
        self::assertEqualsWithDelta(1.0, $roots[1]->abs(), 1e-9);
    }

    public function testPolyroots01ClampsBoundary(): void
    {
        $roots = Polytools::polyroots01([1, -3, 2]);
        self::assertCount(1, $roots);
        self::assertEqualsWithDelta(1.0, $roots[0], 1e-9);
    }

    public function testRationalLimit(): void
    {
        $numerator = new Polynomial([1, -1]);
        $denominator = new Polynomial([1, -1]);
        self::assertEqualsWithDelta(1.0, Polytools::rationalLimit($numerator, $denominator, 2.0)->real, 1e-12);
    }
}
