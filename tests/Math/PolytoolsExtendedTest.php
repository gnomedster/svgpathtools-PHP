<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Math;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;
use SvgPathTools\Geometry\Bezier;
use SvgPathTools\Geometry\CubicBezier;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Polynomial;

/**
 * Port of python-svgpathtools/test/test_polytools.py and test/test_bezier.py.
 */
final class PolytoolsExtendedTest extends TestCase
{
    public function testRationalLimit(): void
    {
        // (3x^3 + x)/(4x^2 - 2x) -> -1/2 as x -> 0
        self::assertEqualsWithDelta(
            -0.5,
            Facade::rationalLimit(new Polynomial([3, 0, 1, 0]), new Polynomial([4, -2, 0]), 0.0)->real,
            1e-12
        );

        // (3x^2)/(4x^2 - 2x) -> 0 as x -> 0
        self::assertEqualsWithDelta(
            0.0,
            Facade::rationalLimit(new Polynomial([3, 0, 0]), new Polynomial([4, -2, 0]), 0.0)->real,
            1e-12
        );
    }

    /**
     * Port of TestBezier2Polynomial: for degrees 1..9 the polynomial obtained
     * from the control points must reproduce b(t) at sampled t values.
     */
    public function testBezier2Polynomial(): void
    {
        foreach (range(1, 9) as $degree) {
            $points = self::controlPoints($degree);
            $polynomial = new Polynomial(Facade::bezier2Polynomial($points));
            foreach (self::sampleTs() as $t) {
                self::assertEqualsWithDelta(
                    Facade::bezierPoint($points, $t)->real,
                    $polynomial($t)->real,
                    1e-9,
                    "degree {$degree}, t={$t}, real part"
                );
                self::assertEqualsWithDelta(
                    Facade::bezierPoint($points, $t)->imag,
                    $polynomial($t)->imag,
                    1e-9,
                    "degree {$degree}, t={$t}, imag part"
                );
            }
        }
    }

    /**
     * Port of TestPolynomial2Bezier: polynomial2bezier() only handles linear
     * and quadratic polynomials (upstream's range(1, 3)).
     */
    public function testPolynomial2Bezier(): void
    {
        foreach ([1, 2] as $degree) {
            $coefficients = array_map(
                static fn (int $index): float => 0.1 * ($index + 1) + 0.05,
                range(0, $degree)
            );
            $polynomial = new Polynomial($coefficients);
            $points = Facade::polynomial2Bezier($polynomial);
            foreach (self::sampleTs() as $t) {
                $value = $polynomial($t);
                $onBezier = Facade::bezierPoint($points, $t);
                self::assertEqualsWithDelta($value->real, $onBezier->real, 1e-12, "degree {$degree}, t={$t}, real part");
                self::assertEqualsWithDelta($value->imag, $onBezier->imag, 1e-12, "degree {$degree}, t={$t}, imag part");
            }
        }
    }

    public function testBezierBoundingBox(): void
    {
        $zeroDenominator = new CubicBezier(
            Complex::of(612.547, 109.3261),
            Complex::of(579.967, -19.4422),
            Complex::of(428.0344, -19.4422),
            Complex::of(395.4374, 109.3261)
        );
        $this->assertBox([395.4374, 612.547, 12.7498749, 109.3261], Facade::bezierBoundingBox($zeroDenominator));

        $startEnd = new CubicBezier(
            Complex::of(886.8238, 354.8439),
            Complex::of(884.4765, 340.5983),
            Complex::of(877.6258, 330.0518),
            Complex::of(868.2909, 323.2453)
        );
        $this->assertBox([868.2909, 886.8238, 323.2453, 354.8439], Facade::bezierBoundingBox($startEnd));

        $general = new CubicBezier(
            Complex::of(295.2282, 402.0233),
            Complex::of(310.3734, 355.5329),
            Complex::of(343.547, 340.5983),
            Complex::of(390.122, 355.7018)
        );
        $this->assertBox([295.2282, 390.122, 350.030030142, 402.0233], Facade::bezierBoundingBox($general));
    }

    public function testBezierRealMinMax(): void
    {
        // Global extrema at the endpoints.
        [$min, $max] = Bezier::bezierRealMinmax([354.8439, 340.5983, 330.0518, 323.2453]);
        self::assertEqualsWithDelta(323.2453, $min, 1e-5);
        self::assertEqualsWithDelta(354.8439, $max, 1e-5);

        // Interior extremum.
        [$min, $max] = Bezier::bezierRealMinmax([402.0233, 355.5329, 340.5983, 355.7018]);
        self::assertEqualsWithDelta(350.030030142, $min, 1e-5);
        self::assertEqualsWithDelta(402.0233, $max, 1e-5);
    }

    public function testBezierRealMinMaxZeroDenominator(): void
    {
        [$minimum, $maximum] = Bezier::bezierRealMinmax([109.3261, -19.4422, -19.4422, 109.3261]);
        self::assertEqualsWithDelta(12.7498749, $minimum, 1e-5);
        self::assertEqualsWithDelta(109.3261, $maximum, 1e-5);
    }

    /** @return list<Complex> */
    private static function controlPoints(int $degree): array
    {
        $points = [];
        for ($index = 0; $index <= $degree; ++$index) {
            $points[] = Complex::of(sin($index + 1.0), cos($index + 1.0));
        }

        return $points;
    }

    /** @return list<float> */
    private static function sampleTs(): array
    {
        return [0.0, 1 / 9, 2 / 9, 1 / 3, 4 / 9, 5 / 9, 2 / 3, 7 / 9, 8 / 9, 1.0];
    }

    /** @param array{float, float, float, float} $expected */
    private function assertBox(array $expected, array $actual, float $delta = 1e-5): void
    {
        self::assertCount(4, $actual);
        foreach ($expected as $index => $value) {
            self::assertEqualsWithDelta($value, $actual[$index], $delta, "bbox[{$index}]");
        }
    }
}
