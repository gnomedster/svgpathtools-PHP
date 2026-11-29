<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Geometry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;

/**
 * Port of python-svgpathtools/test/test_generation.py.
 *
 * The Python helper compares the d-string token by token with numpy.isclose;
 * PHP's float formatting differs from Python's, so the same numeric
 * comparison is used here instead of a literal string comparison.
 */
final class GenerationTest extends TestCase
{
    #[DataProvider('svgSpecExamples')]
    public function testPathParsing(string $pathDefinition, string $expected): void
    {
        $this->assertDStringsAlmostEqual(Facade::parsePath($pathDefinition)->d(), $expected);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function svgSpecExamples(): array
    {
        return [
            ['M 100,100 L 300,100 L 200,300 Z',
                'M 100.0,100.0 L 300.0,100.0 L 200.0,300.0 L 100.0,100.0'],
            ['M 0,0 L 50,20 M 100,100 L 300,100 L 200,300 Z',
                'M 0.0,0.0 L 50.0,20.0 M 100.0,100.0 L 300.0,100.0 L 200.0,300.0 L 100.0,100.0'],
            ['M 100,100 L 200,200', 'M 100.0,100.0 L 200.0,200.0'],
            ['M 100,200 L 200,100 L -100,-200', 'M 100.0,200.0 L 200.0,100.0 L -100.0,-200.0'],
            ['M 100,200 C 100,100 250,100 250,200 S 400,300 400,200',
                'M 100.0,200.0 C 100.0,100.0 250.0,100.0 250.0,200.0 C 250.0,300.0 400.0,300.0 400.0,200.0'],
            ['M 100,200 C 100,100 400,100 400,200',
                'M 100.0,200.0 C 100.0,100.0 400.0,100.0 400.0,200.0'],
            ['M 100,500 C 25,400 475,400 400,500',
                'M 100.0,500.0 C 25.0,400.0 475.0,400.0 400.0,500.0'],
            ['M 100,800 C 175,700 325,700 400,800',
                'M 100.0,800.0 C 175.0,700.0 325.0,700.0 400.0,800.0'],
            ['M 600,200 C 675,100 975,100 900,200',
                'M 600.0,200.0 C 675.0,100.0 975.0,100.0 900.0,200.0'],
            ['M 600,500 C 600,350 900,650 900,500',
                'M 600.0,500.0 C 600.0,350.0 900.0,650.0 900.0,500.0'],
            ['M 600,800 C 625,700 725,700 750,800 S 875,900 900,800',
                'M 600.0,800.0 C 625.0,700.0 725.0,700.0 750.0,800.0 C 775.0,900.0 875.0,900.0 900.0,800.0'],
            ['M 200,300 Q 400,50 600,300 T 1000,300',
                'M 200.0,300.0 Q 400.0,50.0 600.0,300.0 Q 800.0,550.0 1000.0,300.0'],
            ['M -3.4E+38,3.4E+38 L -3.4E-38,3.4E-38',
                'M -3.4e+38,3.4e+38 L -3.4e-38,3.4e-38'],
            ['M 0,0 L 50,20 M 50,20 L 200,100 Z',
                'M 0.0,0.0 L 50.0,20.0 L 200.0,100.0 L 50.0,20.0'],
            ['M 600,350 L 650,325 A 25,25 -30 0,1 700,300 L 750,275',
                'M 600.0,350.0 L 650.0,325.0 A 27.9508497187,27.9508497187 -30.0 0,1 700.0,300.0 L 750.0,275.0'],
        ];
    }

    public function testNormalizing(): void
    {
        // Relative paths are made absolute, subpaths merged and syntax normalized.
        $d = 'M0 0L3.4E2-10L100.0,100M100,100l100,-100';
        $result = Facade::parsePath($d)->d();
        self::assertContains(
            $result,
            ['M 0,0 L 340,-10 L 100,100 L 200,0', 'M 0.0,0.0 L 340.0,-10.0 L 100.0,100.0 L 200.0,0.0']
        );
    }

    public function testFloatingPointStability(): void
    {
        $d = 'M 70.63,10.42 C 0.11,0.33 -0.89,2.09 -1.54,2.45 C -4.95,2.73 -17.52,7.24 -39.46,11.04';
        self::assertSame($d, Facade::parsePath($d)->d());
    }

    private function assertDStringsAlmostEqual(string $actual, string $expected, float $delta = 1e-9): void
    {
        $split = static fn (string $value): array => array_values(array_filter(
            preg_split('/[,\s]+/', $value) ?: [],
            static fn (string $part): bool => $part !== ''
        ));

        $actualParts = $split($actual);
        $expectedParts = $split($expected);
        self::assertCount(count($expectedParts), $actualParts, "d-string mismatch:\n{$actual}\n{$expected}");

        foreach ($actualParts as $index => $part) {
            $other = $expectedParts[$index];
            if (ctype_alpha($part)) {
                self::assertSame($other, $part);
            } else {
                self::assertEqualsWithDelta((float) $other, (float) $part, $delta, "Token {$index} of '{$actual}'");
            }
        }
    }
}
