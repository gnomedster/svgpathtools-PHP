<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Parser;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SvgPathTools\Exception\SvgSyntaxWarning;
use SvgPathTools\Exception\WarningCollector;
use SvgPathTools\Facade;
use SvgPathTools\Geometry\Arc;
use SvgPathTools\Geometry\CubicBezier;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\QuadraticBezier;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Matrix3;

/**
 * Port of python-svgpathtools/test/test_parsing.py.
 */
final class ParsingTest extends TestCase
{
    private const DELTA = 1e-9;

    protected function setUp(): void
    {
        WarningCollector::clear();
        WarningCollector::setEscalate(false);
    }

    protected function tearDown(): void
    {
        WarningCollector::setEscalate(false);
        WarningCollector::clear();
    }

    public function testSvgExamples(): void
    {
        $path = $this->parseWithSpecs('M 100 100 L 300 100 L 200 300 z', [
            self::lineSpec(100, 100, 300, 100),
            self::lineSpec(300, 100, 200, 300),
            self::lineSpec(200, 300, 100, 100),
        ]);
        self::assertTrue($path->isClosed());

        $this->parseWithSpecs('M 0 0 L 50 20 M 100 100 L 300 100 L 200 300 z', [
            self::lineSpec(0, 0, 50, 20),
            self::lineSpec(100, 100, 300, 100),
            self::lineSpec(300, 100, 200, 300),
            self::lineSpec(200, 300, 100, 100),
        ]);

        self::assertTrue(Facade::parsePath('M 100 100 L 200 200')
            ->equals(Facade::parsePath('M100 100L200 200')));
        self::assertTrue(Facade::parsePath('M 100 200 L 200 100 L -100 -200')
            ->equals(Facade::parsePath('M 100 200 L 200 100 -100 -200')));

        $this->parseWithSpecs("M100,200 C100,100 250,100 250,200\n S400,300 400,200", [
            self::cubicSpec(100, 200, 100, 100, 250, 100, 250, 200),
            self::cubicSpec(250, 200, 250, 300, 400, 300, 400, 200),
        ]);
        $this->parseWithSpecs('M100,200 C100,100 400,100 400,200', [
            self::cubicSpec(100, 200, 100, 100, 400, 100, 400, 200),
        ]);
        $this->parseWithSpecs('M100,500 C25,400 475,400 400,500', [
            self::cubicSpec(100, 500, 25, 400, 475, 400, 400, 500),
        ]);
        $this->parseWithSpecs('M100,800 C175,700 325,700 400,800', [
            self::cubicSpec(100, 800, 175, 700, 325, 700, 400, 800),
        ]);
        $this->parseWithSpecs('M600,200 C675,100 975,100 900,200', [
            self::cubicSpec(600, 200, 675, 100, 975, 100, 900, 200),
        ]);
        $this->parseWithSpecs('M600,500 C600,350 900,650 900,500', [
            self::cubicSpec(600, 500, 600, 350, 900, 650, 900, 500),
        ]);
        $this->parseWithSpecs("M600,800 C625,700 725,700 750,800\n S875,900 900,800", [
            self::cubicSpec(600, 800, 625, 700, 725, 700, 750, 800),
            self::cubicSpec(750, 800, 775, 900, 875, 900, 900, 800),
        ]);
        $this->parseWithSpecs('M200,300 Q400,50 600,300 T1000,300', [
            self::quadSpec(200, 300, 400, 50, 600, 300),
            self::quadSpec(600, 300, 800, 550, 1000, 300),
        ]);

        $this->parseWithSpecs('M300,200 h-150 a150,150 0 1,0 150,-150 z', [
            self::lineSpec(300, 200, 150, 200),
            self::arcSpec(150, 200, 300, 50, 0.0, true, false, [150, 150]),
            self::lineSpec(300, 50, 300, 200),
        ]);
        $this->parseWithSpecs('M275,175 v-150 a150,150 0 0,0 -150,150 z', [
            self::lineSpec(275, 175, 275, 25),
            self::arcSpec(275, 25, 125, 175, 0.0, false, false, [150, 150]),
            self::lineSpec(125, 175, 275, 175),
        ]);

        // Repeated arcs with radii too small for the chord: autoscaling is
        // expected, so only the geometry (endpoints/flags/rotation) is checked.
        $this->parseWithSpecs('M600,350 l 50,-25 a25,25 -30 0,1 50,-25 l 50,-25 '
            . 'a25,50 -30 0,1 50,-25 l 50,-25 a25,75 -30 0,1 50,-25 l 50,-25 '
            . 'a25,100 -30 0,1 50,-25 l 50,-25', [
            self::lineSpec(600, 350, 650, 325),
            self::arcSpec(650, 325, 700, 300, -30.0, false, true),
            self::lineSpec(700, 300, 750, 275),
            self::arcSpec(750, 275, 800, 250, -30.0, false, true),
            self::lineSpec(800, 250, 850, 225),
            self::arcSpec(850, 225, 900, 200, -30.0, false, true),
            self::lineSpec(900, 200, 950, 175),
            self::arcSpec(950, 175, 1000, 150, -30.0, false, true),
            self::lineSpec(1000, 150, 1050, 125),
        ]);
    }

    public function testOthers(): void
    {
        $this->parseWithSpecs('M 0 0 L 50 20 m 50 80 L 300 100 L 200 300 z', [
            self::lineSpec(0, 0, 50, 20),
            self::lineSpec(100, 100, 300, 100),
            self::lineSpec(300, 100, 200, 300),
            self::lineSpec(200, 300, 100, 100),
        ]);

        // First control point of a leading S coincides with the current point.
        $this->parseWithSpecs('M100,200 s 150,-100 150,0', [
            self::cubicSpec(100, 200, 100, 200, 250, 100, 250, 200),
        ]);
        $this->parseWithSpecs('M100,200 t 150,0', [
            self::quadSpec(100, 200, 100, 200, 250, 200),
        ]);
        $this->parseWithSpecs('M100,200 q 0,0 150,0', [
            self::quadSpec(100, 200, 100, 200, 250, 200),
        ]);
    }

    public function testNegative(): void
    {
        self::assertTrue(Facade::parsePath('M100,200c10-5,20-10,30-20')
            ->equals(Facade::parsePath('M 100 200 c 10 -5 20 -10 30 -20')));
    }

    public function testArcFlagPacking(): void
    {
        $equivalents = [
            ['M 0 0 A 5 5 0 0110 0', 'M 0 0 A 5 5 0 0 1 10 0'],
            ['M 0 0 A 5 5 0 1110 0', 'M 0 0 A 5 5 0 1 1 10 0'],
            ['M 0 0 A 5 5 0 0010 0', 'M 0 0 A 5 5 0 0 0 10 0'],
            ['M 0 0 a 5 5 0 0010 0', 'M 0 0 a 5 5 0 0 0 10 0'],
            ['M 0 0 A 5 5 0 01-10 0', 'M 0 0 A 5 5 0 0 1 -10 0'],
            ['M 0 0 A 5 5 0 0 1 10 0 5 5 0 1120 0', 'M 0 0 A 5 5 0 0 1 10 0 5 5 0 1 1 20 0'],
        ];
        foreach ($equivalents as [$packed, $spaced]) {
            self::assertTrue(Facade::parsePath($packed)->equals(Facade::parsePath($spaced)), $packed);
        }

        $arc = Facade::parsePath('M 0 0 A 5 5 0 0110 0')[0];
        self::assertInstanceOf(Arc::class, $arc);
        self::assertFalse($arc->large_arc);
        self::assertTrue($arc->sweep);
        self::assertTrue($arc->end->equals(Complex::of(10, 0)));

        $icon = Facade::parsePath('M12 0a3.543 3.543 0 00-1.267 2.471A3.543 3.543 0 0012 0z');
        self::assertCount(2, $icon);
        foreach ($icon as $segment) {
            self::assertInstanceOf(Arc::class, $segment);
        }
        self::assertFalse($icon[0]->large_arc);
        self::assertFalse($icon[0]->sweep);
    }

    public function testNumbers(): void
    {
        $parsed = Facade::parsePath('M-3.4e38 3.4E+38L-3.4E-38,3.4e-38');
        $expected = new Path([new Line(Complex::of(-3.4e38, 3.4e38), Complex::of(-3.4e-38, 3.4e-38))]);
        self::assertTrue($parsed->equals($expected));
    }

    public function testErrors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Facade::parsePath('M 100 100 L 200 200 Z 100 200');
    }

    #[DataProvider('truncatedCommands')]
    public function testTruncatedCommands(string $d): void
    {
        $this->expectException(InvalidArgumentException::class);
        Facade::parsePath($d);
    }

    /**
     * @return list<array{string}>
     */
    public static function truncatedCommands(): array
    {
        return [
            ['M'], ['M 10'], ['M 0 0 L'], ['M 0 0 C 1 1 2 2'],
            ['H'], ['V'], ['Q 1 1'], ['A 1 1 0 0 1'],
        ];
    }

    public function testLeadingSmoothCommand(): void
    {
        $this->parseWithSpecs('S 1 1 2 2', [
            self::cubicSpec(0, 0, 0, 0, 1, 1, 2, 2),
        ]);
        $this->parseWithSpecs('T 1 1', [
            self::quadSpec(0, 0, 0, 0, 1, 1),
        ]);
    }

    public function testTransform(): void
    {
        $this->assertMatrixEquals([
            [1.0, 3.0, 5.0],
            [2.0, 4.0, 6.0],
            [0.0, 0.0, 1.0],
        ], Facade::parseTransform('matrix(1.0 2.0 3.0 4.0 5.0 6.0)'));

        $translate = Facade::parseTransform('translate(-36 45.5)');
        $this->assertMatrixEquals([
            [1.0, 0.0, -36.0],
            [0.0, 1.0, 45.5],
            [0.0, 0.0, 1.0],
        ], $translate);
        $this->assertMatrixEquals([
            [1.0, 0.0, -36.0],
            [0.0, 1.0, 0.0],
            [0.0, 0.0, 1.0],
        ], Facade::parseTransform('translate(-36)'));

        $this->assertMatrixEquals([
            [10.0, 0.0, 0.0],
            [0.0, 10.0, 0.0],
            [0.0, 0.0, 1.0],
        ], Facade::parseTransform('scale(10)'));
        $scale = Facade::parseTransform('scale(10 0.5)');
        $this->assertMatrixEquals([
            [10.0, 0.0, 0.0],
            [0.0, 0.5, 0.0],
            [0.0, 0.0, 1.0],
        ], $scale);

        $rotation = Facade::parseTransform('rotate(-10 50 100)');
        $this->assertMatrixEquals(self::rotationMatrix(-10.0, 50.0, 100.0), $rotation);
        $this->assertMatrixEquals(
            self::rotationMatrix(50.0, 0.0, 0.0),
            Facade::parseTransform('rotate(50)')
        );

        $skewX = Facade::parseTransform('skewX(40)');
        $this->assertMatrixEquals([
            [1.0, tan(deg2rad(40.0)), 0.0],
            [0.0, 1.0, 0.0],
            [0.0, 0.0, 1.0],
        ], $skewX);
        $skewY = Facade::parseTransform('skewY(30)');
        $this->assertMatrixEquals([
            [1.0, 0.0, 0.0],
            [tan(deg2rad(30.0)), 1.0, 0.0],
            [0.0, 0.0, 1.0],
        ], $skewY);

        $expected = (new Matrix3(self::rotationMatrix(-10.0, 50.0, 100.0)))
            ->multiply(new Matrix3([[1.0, 0.0, -36.0], [0.0, 1.0, 45.5], [0.0, 0.0, 1.0]]))
            ->multiply(new Matrix3([[1.0, tan(deg2rad(40.0)), 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]]))
            ->multiply(new Matrix3([[10.0, 0.0, 0.0], [0.0, 0.5, 0.0], [0.0, 0.0, 1.0]]));
        $this->assertMatrixEquals($expected->rows(), Facade::parseTransform(
            "rotate(-10 50 100)\n translate(-36 45.5)\n skewX(40)\n scale(10 0.5)"
        ));
    }

    public function testTransformWhitespace(): void
    {
        $this->assertMatrixEquals([
            [1.0, 3.0, 5.0],
            [2.0, 4.0, 6.0],
            [0.0, 0.0, 1.0],
        ], Facade::parseTransform("matrix(1, 2,\n3  4\t5 6)"));
    }

    #[DataProvider('malformedTransforms')]
    public function testTransformMalformedLenient(string $bad, bool $identity): void
    {
        WarningCollector::clear();
        $matrix = Facade::parseTransform($bad);
        self::assertNotEmpty(WarningCollector::all(), $bad);
        if ($identity) {
            self::assertTrue($matrix->isIdentity(), $bad);
        } else {
            // 'rotate(30))' keeps its valid first substring.
            $this->assertMatrixEquals(self::rotationMatrix(30.0, 0.0, 0.0), $matrix);
        }
    }

    #[DataProvider('malformedTransforms')]
    public function testTransformMalformedStrict(string $bad, bool $identity): void
    {
        $this->expectException(InvalidArgumentException::class);
        Facade::parseTransform($bad, true);
    }

    /**
     * @return list<array{string, bool}>
     */
    public static function malformedTransforms(): array
    {
        return [
            ['matrix(1 x 3 4 5 6)', true],
            ['translate(a)', true],
            ['scale()', true],
            ['rotate(1 2 z)', true],
            ['bogus(5)', true],
            ['notmatrix(1 0 0 1 0 0)', true],
            ['translate(nan)', true],
            ['scale(1 inf)', true],
            ['translate(1_0)', true],
            ['scale(1e999)', true],
            ['foo(1', true],
            ['matrix', true],
            ['matrix(1(2)', true],
            ['rotate(30))', false],
        ];
    }

    public function testTransformStrictErrorMessage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('rotate(1 2');
        Facade::parseTransform('rotate(1 2)', true);
    }

    #[DataProvider('emptyTransforms')]
    public function testEmptyTransforms(?string $empty): void
    {
        WarningCollector::clear();
        self::assertTrue(Facade::parseTransform($empty, true)->isIdentity());
        self::assertSame([], WarningCollector::all());
    }

    /**
     * @return list<array{?string}>
     */
    public static function emptyTransforms(): array
    {
        return [[null], [''], ['none'], [' none ']];
    }

    public function testTransformSeparators(): void
    {
        $expected = Facade::parseTransform('translate(10 20) rotate(30)', true)->rows();
        foreach ([
            'translate(10 20),rotate(30)',
            'translate(10 20) , rotate(30)',
            "translate(10 20)\nrotate(30)",
            'translate(10 20)rotate(30)',
            'translate(10 20),rotate(30),',
            'translate(10 20),rotate(30) , ',
        ] as $transform) {
            WarningCollector::clear();
            $this->assertMatrixEquals($expected, Facade::parseTransform($transform, true), $transform);
            self::assertSame([], WarningCollector::all(), $transform);
        }
    }

    public function testTransformWarningCategory(): void
    {
        WarningCollector::clear();
        Facade::parseTransform('translate(a)');
        $warnings = WarningCollector::all();
        self::assertNotEmpty($warnings);
        foreach ($warnings as $warning) {
            self::assertInstanceOf(SvgSyntaxWarning::class, $warning);
        }
    }

    public function testDocumentStrictTransformParsing(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<path d="M 0,0 L 1,1" transform="translate(a)"/></svg>';

        WarningCollector::clear();
        [$paths] = Facade::svgstr2paths($svg);
        self::assertCount(1, $paths);
        self::assertNotEmpty(WarningCollector::all());
    }

    public function testDocumentWarningEscalation(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<path d="M 0,0 L 1,1" transform="translate(a)"/></svg>';
        WarningCollector::clear();
        WarningCollector::setEscalate(true);
        try {
            $this->expectException(\SvgPathTools\Exception\SvgSyntaxWarning::class);
            Facade::svgstr2paths($svg);
        } finally {
            WarningCollector::setEscalate(false);
        }
    }

    public function testDocumentOptInStrictTransformParsing(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<path d="M 0,0 L 1,1" transform="translate(a)"/></svg>';
        $this->expectException(InvalidArgumentException::class);
        Facade::svgstr2paths($svg, false, null, true);
    }

    public function testSaxDocumentStrictTransformParsing(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<path d="M 0,0 L 1,1" transform="translate(a)"/></svg>';
        $filename = sys_get_temp_dir() . '/svgpathtools-' . bin2hex(random_bytes(8)) . '.svg';
        try {
            file_put_contents($filename, $svg);

            WarningCollector::clear();
            [$paths] = Facade::svg2paths($filename);
            self::assertCount(1, $paths);
            self::assertNotEmpty(WarningCollector::all());

            $this->expectException(InvalidArgumentException::class);
            Facade::svg2paths($filename, false, null, true);
        } finally {
            @unlink($filename);
        }
    }

    public function testPathdInit(): void
    {
        $d = 'M 100 100 L 300 100 L 200 300 z';
        $relative = 'm 100 100 L 300 100 L 200 300 z';
        $current = Complex::of(50, 50);

        self::assertCount(0, Facade::parsePath(''));
        self::assertTrue(Facade::parsePath($d)->equals(Facade::parsePath($d)));
        self::assertFalse(Facade::parsePath($relative, $current)->equals(Facade::parsePath($relative)));
        self::assertFalse(Facade::parsePath($relative)->equals(Facade::parsePath($relative, $current)));
        self::assertTrue(Facade::parsePath($relative, $current)->equals(Facade::parsePath($relative, $current)));
    }

    public function testIssue99DefaultD(): void
    {
        $path = Facade::parsePath('M  100 250    S  200 200   200 250     300 300   300 250');
        self::assertSame(
            'M 100,250 C 100,250 200,200 200,250 C 200,300 300,300 300,250',
            $path->d()
        );
        self::assertNotSame(
            'M 100,250 C 100,250 200,200 200,250 C 200,250 300,300 300,250',
            $path->d()
        );
    }

    public function testIssue99SmoothD(): void
    {
        $path = Facade::parsePath('M  100 250    S  200 200   200 250     300 300   300 250');
        self::assertSame(
            'M 100,250 S 200,200 200,250 S 300,300 300,250',
            $path->d(true)
        );
    }

    /**
     * @param list<array<string, mixed>> $specs
     */
    private function parseWithSpecs(string $d, array $specs, ?Complex $currentPosition = null): Path
    {
        $path = Facade::parsePath($d, $currentPosition);
        self::assertCount(count($specs), $path, $d);
        foreach ($specs as $index => $spec) {
            $segment = $path[$index];
            self::assertInstanceOf($spec['class'], $segment, "Segment {$index} of '{$d}'");
            foreach (['start', 'end', 'control', 'control1', 'control2'] as $property) {
                if (!isset($spec[$property])) {
                    continue;
                }
                $point = $segment->$property;
                self::assertEqualsWithDelta($spec[$property][0], $point->real, self::DELTA, "{$property}.real #{$index}");
                self::assertEqualsWithDelta($spec[$property][1], $point->imag, self::DELTA, "{$property}.imag #{$index}");
            }
            if (isset($spec['radius'])) {
                self::assertEqualsWithDelta($spec['radius'][0], $segment->radius->real, self::DELTA, "radius.real #{$index}");
                self::assertEqualsWithDelta($spec['radius'][1], $segment->radius->imag, self::DELTA, "radius.imag #{$index}");
            }
            if (isset($spec['rotation'])) {
                self::assertEqualsWithDelta($spec['rotation'], $segment->rotation, self::DELTA, "rotation #{$index}");
            }
            foreach (['large_arc', 'sweep'] as $property) {
                if (isset($spec[$property])) {
                    self::assertSame($spec[$property], $segment->$property, "{$property} #{$index}");
                }
            }
        }

        return $path;
    }

    /** @return array<string, mixed> */
    private static function lineSpec(float $x0, float $y0, float $x1, float $y1): array
    {
        return ['class' => Line::class, 'start' => [$x0, $y0], 'end' => [$x1, $y1]];
    }

    /** @return array<string, mixed> */
    private static function cubicSpec(
        float $x0, float $y0, float $c1x, float $c1y,
        float $c2x, float $c2y, float $x1, float $y1
    ): array {
        return [
            'class' => CubicBezier::class,
            'start' => [$x0, $y0], 'control1' => [$c1x, $c1y],
            'control2' => [$c2x, $c2y], 'end' => [$x1, $y1],
        ];
    }

    /** @return array<string, mixed> */
    private static function quadSpec(float $x0, float $y0, float $cx, float $cy, float $x1, float $y1): array
    {
        return [
            'class' => QuadraticBezier::class,
            'start' => [$x0, $y0], 'control' => [$cx, $cy], 'end' => [$x1, $y1],
        ];
    }

    /** @return array<string, mixed> */
    private static function arcSpec(
        float $x0, float $y0, float $x1, float $y1, float $rotation,
        bool $largeArc, bool $sweep, ?array $radius = null
    ): array {
        $spec = [
            'class' => Arc::class,
            'start' => [$x0, $y0], 'end' => [$x1, $y1],
            'rotation' => $rotation, 'large_arc' => $largeArc, 'sweep' => $sweep,
        ];
        if ($radius !== null) {
            $spec['radius'] = $radius;
        }

        return $spec;
    }

    /**
     * @param array<array{float, float, float}> $expected
     */
    private function assertMatrixEquals(array $expected, Matrix3 $actual, string $message = '', float $delta = 1e-12): void
    {
        self::assertCount(3, $actual->rows(), $message);
        foreach ($expected as $row => $values) {
            foreach ($values as $column => $value) {
                self::assertEqualsWithDelta($value, $actual->get($row, $column), $delta, "{$message} [{$row},{$column}]");
            }
        }
    }

    /** @return array<array{float, float, float}> */
    private static function rotationMatrix(float $degrees, float $x, float $y): array
    {
        $angle = deg2rad($degrees);
        $c = cos($angle);
        $s = sin($angle);

        return [
            [$c, -$s, $x - $x * $c + $y * $s],
            [$s, $c, $y - $x * $s - $y * $c],
            [0.0, 0.0, 1.0],
        ];
    }
}
