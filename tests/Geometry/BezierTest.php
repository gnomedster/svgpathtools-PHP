<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Geometry\Bezier;
use SvgPathTools\Math\Complex;

final class BezierTest extends TestCase
{
    public function testQuadraticPoint(): void
    {
        $points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 0)];
        $point = Bezier::bezierPoint($points, 0.5);
        self::assertTrue($point->equals(Complex::of(1, 1)), (string) $point);
    }

    public function testCubicPointEndpoints(): void
    {
        $points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 2), Complex::of(3, 0)];
        self::assertTrue(Bezier::bezierPoint($points, 0.0)->equals($points[0]));
        self::assertTrue(Bezier::bezierPoint($points, 1.0)->equals($points[3]));
    }

    public function testBezierToPolynomialRoundTrip(): void
    {
        $points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 0)];
        $coefficients = Bezier::bezier2Polynomial($points);
        self::assertCount(3, $coefficients);
        self::assertTrue(Bezier::polynomial2Bezier($coefficients)[1]->equals($points[1]));
    }

    public function testSplitBezier(): void
    {
        $points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 0)];
        [$left, $right] = Bezier::splitBezier($points, 0.5);
        self::assertCount(3, $left);
        self::assertCount(3, $right);
        self::assertTrue(Bezier::bezierPoint($left, 1.0)->equals(Bezier::bezierPoint($right, 0.0)));
    }

    public function testBoundingBox(): void
    {
        $points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 0)];
        self::assertSame([0.0, 2.0, 0.0, 1.0], Bezier::bezierBoundingBox($points));
    }

    public function testBezierLineIntersections(): void
    {
        $bezier = [Complex::of(0, 0), Complex::of(0, 2), Complex::of(2, 2), Complex::of(2, 0)];
        $line = [Complex::of(-1, 1), Complex::of(3, 1)];
        $intersections = Bezier::bezierByLineIntersections($bezier, $line);
        self::assertCount(2, $intersections);
        $parameters = array_column($intersections, 0);
        sort($parameters);
        self::assertEqualsWithDelta(0.2113248654051871, $parameters[0], 1e-9);
        self::assertEqualsWithDelta(0.7886751345948129, $parameters[1], 1e-9);
    }
}
