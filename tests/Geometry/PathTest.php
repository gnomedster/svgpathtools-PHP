<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Math\Complex;

final class PathTest extends TestCase
{
    public function testParseAndSerialize(): void
    {
        $d = 'M 100,100 L 300,100 L 200,300 Z';
        self::assertSame('M 100,100 L 300,100 L 200,300 L 100,100', Facade::parsePath($d)->d());
    }

    public function testSmoothCommands(): void
    {
        $path = Facade::parsePath('M 100,200 C 100,100 250,100 250,200 S 400,300 400,200');
        self::assertSame(
            'M 100,200 C 100,100 250,100 250,200 C 250,300 400,300 400,200',
            $path->d()
        );
    }

    public function testClosedFlag(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,0 Z');
        self::assertTrue($path->isClosed());
        self::assertTrue($path->getClosed());
    }

    public function testLengthAndPoint(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,0 L 10,10');
        self::assertEqualsWithDelta(20.0, $path->length(), 1e-12);
        self::assertTrue($path->point(0.0)->equals(Complex::of(0, 0)));
        self::assertTrue($path->point(1.0)->equals(Complex::of(10, 10)));
    }

    public function testBoundingBox(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,5 L 5,20');
        self::assertSame([0.0, 10.0, 0.0, 20.0], $path->bbox());
    }

    public function testRelativeSerialization(): void
    {
        $path = Facade::parsePath('M0 0L3.4E2-10L100.0,100M100,100l100,-100');
        self::assertContains(
            $path->d(),
            ['M 0,0 L 340,-10 L 100,100 L 200,0', 'M 0.0,0.0 L 340.0,-10.0 L 100.0,100.0 L 200.0,0.0']
        );
    }

    public function testMutationInvalidatesLength(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,0');
        self::assertEqualsWithDelta(10.0, $path->length(), 1e-12);
        $path[0]->end = Complex::of(20, 0);
        $path->offsetSet(0, $path[0]);
        self::assertEqualsWithDelta(20.0, $path->length(), 1e-12);
    }
}
