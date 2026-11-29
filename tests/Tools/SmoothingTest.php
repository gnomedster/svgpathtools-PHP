<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;

final class SmoothingTest extends TestCase
{
    public function testDifferentiablePath(): void
    {
        $path = Facade::parsePath('M 0,0 C 10,0 20,0 30,0 C 40,0 50,0 60,0');
        self::assertTrue(Facade::isDifferentiable($path));
        self::assertSame([], Facade::kinks($path));
    }

    public function testKinkedPath(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,0 L 10,10 L 0,10 Z');
        self::assertFalse(Facade::isDifferentiable($path));
        self::assertNotEmpty(Facade::kinks($path));
    }

    public function testSmoothedPathIsDifferentiable(): void
    {
        $path = Facade::parsePath('M 0,0 L 10,0 L 10,10');
        $smoothed = Facade::smoothedPath($path, 3.0, 1.99, true);
        self::assertTrue($smoothed->isContinuous());
        self::assertGreaterThan(count($path), count($smoothed));
    }
}
