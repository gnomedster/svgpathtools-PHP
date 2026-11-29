<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;
use SvgPathTools\Geometry\Arc;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Math\Complex;

final class ArcTest extends TestCase
{
    private function exampleArc(): Arc
    {
        $path = Facade::parsePath('M 600,350 L 650,325 A 25,25 -30 0,1 700,300 L 750,275');

        return $path[1];
    }

    public function testEndpointsAndAutoscaledRadius(): void
    {
        $arc = $this->exampleArc();
        self::assertEqualsWithDelta(650.0, $arc->point(0.0)->real, 1e-9);
        self::assertEqualsWithDelta(325.0, $arc->point(0.0)->imag, 1e-9);
        self::assertEqualsWithDelta(700.0, $arc->point(1.0)->real, 1e-9);
        self::assertEqualsWithDelta(300.0, $arc->point(1.0)->imag, 1e-9);
        self::assertEqualsWithDelta(27.9508497187474, $arc->radius->real, 1e-9);
        self::assertEqualsWithDelta(-30.0, $arc->rotation, 1e-12);
    }

    public function testDerivedCenter(): void
    {
        $arc = $this->exampleArc();
        self::assertEqualsWithDelta(675.0, $arc->center->real, 1e-9);
        self::assertEqualsWithDelta(312.5, $arc->center->imag, 1e-9);
    }

    public function testBoundingBoxContainsEndpoints(): void
    {
        [$xmin, $xmax, $ymin, $ymax] = $this->exampleArc()->bbox();
        self::assertLessThanOrEqual(650.0, $xmin);
        self::assertGreaterThanOrEqual(700.0, $xmax);
        self::assertLessThanOrEqual(300.0, $ymin);
        self::assertGreaterThanOrEqual(325.0, $ymax);
    }

    public function testArcLineIntersections(): void
    {
        $arc = $this->exampleArc();
        $line = new Line(new Complex(599.0, 312.5), new Complex(751.0, 312.5));
        $intersections = $arc->intersect($line);
        self::assertCount(1, $intersections);
        self::assertEqualsWithDelta(0.147583617650434, $intersections[0][0], 1e-8);
        self::assertEqualsWithDelta(0.316112830797715, $intersections[0][1], 1e-8);
    }

    public function testReversedArc(): void
    {
        $arc = $this->exampleArc();
        $reversed = $arc->reversed();
        self::assertTrue($reversed->start->equals($arc->end));
        self::assertTrue($reversed->end->equals($arc->start));
        self::assertNotSame($arc->sweep, $reversed->sweep);
    }

    public function testSerializationRoundTrip(): void
    {
        $path = Facade::parsePath('M 600,350 L 650,325 A 25,25 -30 0,1 700,300 L 750,275');
        $reparsed = Facade::parsePath($path->d());
        self::assertCount(3, $reparsed);
        self::assertTrue($reparsed[1]->point(0.5)->equals($path[1]->point(0.5)));
    }

    public function testRadialRange(): void
    {
        $arc = $this->exampleArc();
        [$minimum, $maximum] = $arc->radialrange(new Complex(600, 275));
        self::assertEqualsWithDelta(55.9016994375, $minimum[0], 1e-8);
        self::assertEqualsWithDelta(0.2951672353, $minimum[1], 1e-8);
        self::assertEqualsWithDelta(103.0776406404, $maximum[0], 1e-8);
        self::assertEqualsWithDelta(1.0, $maximum[1], 1e-8);
    }

    public function testRadialRangeOnNegativeSweepArc(): void
    {
        $arc = Facade::parsePath('M 0,0 A 20,20 0 0,0 30,0')[0];
        [$minimum, $maximum] = $arc->radialrange(new Complex(15, 0));
        self::assertTrue($minimum[0] <= $maximum[0]);
        self::assertGreaterThanOrEqual(0.0, $minimum[1]);
        self::assertLessThanOrEqual(1.0, $maximum[1]);
    }

    public function testArcToCubicCurves(): void
    {
        $arc = $this->exampleArc();
        $cubics = $arc->asCubicCurves(3);
        self::assertCount(3, $cubics);
        self::assertTrue($cubics[0]->start->equals($arc->start));
        self::assertTrue($cubics[2]->end->equals($arc->end));
    }
}
