<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Math;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Math\Complex;

final class ComplexTest extends TestCase
{
    public function testArithmetic(): void
    {
        $a = Complex::of(1, 2);
        $b = Complex::of(3, -4);

        self::assertTrue($a->add($b)->equals(Complex::of(4, -2)));
        self::assertTrue($a->sub($b)->equals(Complex::of(-2, 6)));
        self::assertTrue($a->mul($b)->equals(Complex::of(11, 2)));
        self::assertTrue($a->div($b)->equals(Complex::of(-5 / 25, 10 / 25)));
        self::assertTrue($a->mul(2)->equals(Complex::of(2, 4)));
    }

    public function testMagnitudeAndAngle(): void
    {
        self::assertSame(5.0, Complex::of(3, 4)->abs());
        self::assertEqualsWithDelta(0.0, Complex::of(1, 0)->arg(), 1e-15);
        self::assertEqualsWithDelta(M_PI_2, Complex::of(0, 1)->arg(), 1e-15);
    }

    public function testTranscendentalFunctions(): void
    {
        self::assertEqualsWithDelta(-1.0, Complex::of(0, M_PI)->exp()->real, 1e-14);
        self::assertEqualsWithDelta(2.0, Complex::of(-4, 0)->sqrt()->imag, 1e-15);
        self::assertEqualsWithDelta(1.0, Complex::of(M_PI_2, 0)->sin()->real, 1e-15);
        self::assertTrue(Complex::of(1, 0)->pow(3)->equals(Complex::of(1, 0)));
    }

    public function testPolarRoundTrip(): void
    {
        $z = Complex::fromPolar(2.0, 0.7);
        self::assertEqualsWithDelta(2.0, $z->abs(), 1e-15);
        self::assertEqualsWithDelta(0.7, $z->arg(), 1e-15);
    }
}
