<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Io;

use PHPUnit\Framework\TestCase;
use SvgPathTools\Facade;
use SvgPathTools\Geometry\Arc;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Io\SvgToPaths;

/**
 * Port of python-svgpathtools/test/test_svg2paths.py.
 *
 * Python's file objects / StringIO / pathlib.Path inputs are adapted to the
 * PHP API: file names go to svg2paths() and file contents to svgstr2paths().
 */
final class SvgToPathsTest extends TestCase
{
    private const DELTA = 1e-9;

    public function testSvg2PathsPolygons(): void
    {
        [$paths] = Facade::svg2paths(self::fixture('polygons.svg'));
        self::assertCount(2, $paths);

        $triangle = $paths[0];
        self::assertTrue($triangle->isClosed());
        $this->assertPath($triangle, [
            self::line(55.5, 0, 55.5, 50),
            self::line(55.5, 50, 105.5, 50),
            self::line(105.5, 50, 55.5, 0),
        ]);

        $quadrilateral = $paths[1];
        self::assertTrue($quadrilateral->isClosed());
        $this->assertPath($quadrilateral, [
            self::line(0, 0, 0, -100),
            self::line(0, -100, 0.1, -100),
            self::line(0.1, -100, 0, 0),
            self::line(0, 0, 0, 0), // redundant closure point
        ]);
    }

    public function testSvg2PathsEllipses(): void
    {
        $expected = [
            self::arc(50, 100, 150, 100, 50, 50),
            self::arc(150, 100, 50, 100, 50, 50),
        ];
        foreach (['ellipse.svg', 'circle.svg'] as $fixture) {
            [$paths] = Facade::svg2paths(self::fixture($fixture));
            self::assertCount(1, $paths, $fixture);
            $path = $paths[0];
            self::assertCount(2, $path, $fixture);
            self::assertTrue($path->isClosed(), $fixture);
            $this->assertPath($path, $expected, $fixture);
        }
    }

    public function testCirclesAreClosed(): void
    {
        // Regression test for upstream issue #198.
        $svg = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" width="40mm" height="40mm" '
            . 'viewBox="0 0 40 40" version="1.1"><g id="layer">'
            . '<circle id="c1" cx="20.000" cy="20.000" r="11.000" />'
            . '<circle id="c2" cx="20.000" cy="20.000" r="5.15" />'
            . '</g></svg>';

        $filename = sys_get_temp_dir() . '/svgpathtools-' . bin2hex(random_bytes(8)) . '.svg';
        try {
            file_put_contents($filename, $svg);
            [$paths] = Facade::svg2paths($filename);
            self::assertCount(2, $paths);
            self::assertTrue($paths[0]->isClosed());
            self::assertTrue($paths[1]->isClosed());
        } finally {
            @unlink($filename);
        }
    }

    public function testRect2Pathd(): void
    {
        $nonRounded = ['x' => '10', 'y' => '10', 'width' => '100', 'height' => '100'];
        self::assertSame(
            'M10.0 10.0 L 110.0 10.0 L 110.0 110.0 L 10.0 110.0 z',
            SvgToPaths::rect2pathd($nonRounded)
        );

        $rounded = $nonRounded + ['rx' => '15', 'ry' => '12'];
        self::assertSame(
            'M 25.0 10.0 L 95.0 10.0 A 15.0 12.0 0 0 1 110.0 22.0 '
            . 'L 110.0 98.0 A 15.0 12.0 0 0 1 95.0 110.0 '
            . 'L 25.0 110.0 A 15.0 12.0 0 0 1 10.0 98.0 '
            . 'L 10.0 22.0 A 15.0 12.0 0 0 1 25.0 10.0 z',
            SvgToPaths::rect2pathd($rounded)
        );
    }

    public function testRectFromSvgString(): void
    {
        $nonRoundedSvg = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:svg="http://www.w3.org/2000/svg" '
            . 'width="200mm" height="200mm" version="1.1">'
            . '<rect id="non_rounded" x="10" y="10" width="100" height="100" /></svg>';
        [$paths] = Facade::svgstr2paths($nonRoundedSvg);
        self::assertCount(1, $paths);
        self::assertTrue($paths[0]->isClosed());
        $this->assertDStringsAlmostEqual(
            'M 10.0,10.0 L 110.0,10.0 L 110.0,110.0 L 10.0,110.0 Z',
            $paths[0]->d(false, true)
        );
        $this->assertDStringsAlmostEqual(
            'M 10.0,10.0 L 110.0,10.0 L 110.0,110.0 L 10.0,110.0 L 10.0,10.0',
            $paths[0]->d(false, false)
        );

        $roundedSvg = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:svg="http://www.w3.org/2000/svg" '
            . 'width="200mm" height="200mm" version="1.1">'
            . '<rect id="rounded" x="10" y="10" width="100" height="100" rx="15" ry="12" /></svg>';
        [$paths] = Facade::svgstr2paths($roundedSvg);
        self::assertCount(1, $paths);
        self::assertTrue($paths[0]->isClosed());
        $this->assertDStringsAlmostEqual(
            'M 25.0,10.0 L 95.0,10.0 A 15.0,12.0 0.0 0,1 110.0,22.0 '
            . 'L 110.0,98.0 A 15.0,12.0 0.0 0,1 95.0,110.0 '
            . 'L 25.0,110.0 A 15.0,12.0 0.0 0,1 10.0,98.0 '
            . 'L 10.0,22.0 A 15.0,12.0 0.0 0,1 25.0,10.0',
            $paths[0]->d()
        );
    }

    public function testFromFileObject(): void
    {
        // Python opens a file object and passes it to svg2paths; PHP reads the
        // contents and uses svgstr2paths() instead.
        $contents = file_get_contents(self::fixture('polygons.svg'));
        self::assertIsString($contents);
        [$paths] = Facade::svgstr2paths($contents);
        self::assertCount(2, $paths);
    }

    public function testFromStringIo(): void
    {
        $contents = file_get_contents(self::fixture('polygons.svg'));
        self::assertIsString($contents);
        [$paths] = Facade::svgstr2paths($contents);
        self::assertCount(2, $paths);
    }

    public function testFromFileString(): void
    {
        [$paths] = Facade::svg2paths(self::fixture('polygons.svg'));
        self::assertCount(2, $paths);
    }

    public function testFromString(): void
    {
        $contents = file_get_contents(self::fixture('polygons.svg'));
        self::assertIsString($contents);
        [$paths] = Facade::svgstr2paths($contents);
        self::assertCount(2, $paths);
    }

    public function testSvg2PathsPolygonNoPoints(): void
    {
        [$paths] = Facade::svg2paths(self::fixture('polygons_no_points.svg'));
        self::assertCount(2, $paths);
        foreach ($paths as $index => $path) {
            self::assertCount(0, $path, "path {$index}");
            self::assertTrue($path->equals(new Path()), "path {$index}");
        }
    }

    public function testSvg2PathsPathWithoutD(): void
    {
        [$paths, $attributes] = Facade::svgstr2paths('<svg><path class="placeholder"/></svg>');
        self::assertCount(1, $paths);
        self::assertCount(0, $paths[0]);
        self::assertTrue($paths[0]->equals(new Path()));
        self::assertCount(1, $attributes);
        self::assertSame('placeholder', $attributes[0]['class'] ?? null);
    }

    public function testSvg2PathsPolylineTests(): void
    {
        [$paths] = Facade::svg2paths(self::fixture('polyline.svg'));
        self::assertCount(2, $paths);

        $first = $paths[0];
        self::assertFalse($first->isClosed());
        $this->assertPath($first, [
            self::line(59, 185, 98, 203),
            self::line(98, 203, 108, 245),
            self::line(108, 245, 82, 279),
            self::line(82, 279, 39, 280),
            self::line(39, 280, 11, 247),
            self::line(11, 247, 19, 205),
        ]);

        $second = $paths[1];
        self::assertTrue($second->isClosed());
        $this->assertPath($second, [
            self::line(220, 50, 267, 84),
            self::line(267, 84, 249, 140),
            self::line(249, 140, 190, 140),
            self::line(190, 140, 172, 84),
            self::line(172, 84, 220, 50),
        ]);
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/python-svgpathtools/test/' . $name;
    }

    /** @return array<string, mixed> */
    private static function line(float $x0, float $y0, float $x1, float $y1): array
    {
        return ['class' => Line::class, 'start' => [$x0, $y0], 'end' => [$x1, $y1]];
    }

    /** @return array<string, mixed> */
    private static function arc(float $x0, float $y0, float $x1, float $y1, float $rx, float $ry): array
    {
        return [
            'class' => Arc::class,
            'start' => [$x0, $y0], 'end' => [$x1, $y1],
            'radius' => [$rx, $ry], 'rotation' => 0.0,
            'large_arc' => true, 'sweep' => false,
        ];
    }

    /**
     * @param list<array<string, mixed>> $specs
     */
    private function assertPath(Path $path, array $specs, string $message = ''): void
    {
        self::assertCount(count($specs), $path, $message);
        foreach ($specs as $index => $spec) {
            $segment = $path[$index];
            self::assertInstanceOf($spec['class'], $segment, "{$message} segment {$index}");
            foreach (['start', 'end', 'control', 'control1', 'control2'] as $property) {
                if (!isset($spec[$property])) {
                    continue;
                }
                $point = $segment->$property;
                self::assertEqualsWithDelta($spec[$property][0], $point->real, self::DELTA, "{$message} {$property}.real #{$index}");
                self::assertEqualsWithDelta($spec[$property][1], $point->imag, self::DELTA, "{$message} {$property}.imag #{$index}");
            }
            if (isset($spec['radius'])) {
                self::assertEqualsWithDelta($spec['radius'][0], $segment->radius->real, self::DELTA, "{$message} radius.real #{$index}");
                self::assertEqualsWithDelta($spec['radius'][1], $segment->radius->imag, self::DELTA, "{$message} radius.imag #{$index}");
            }
            foreach (['rotation', 'large_arc', 'sweep'] as $property) {
                if (!isset($spec[$property])) {
                    continue;
                }
                if (is_bool($spec[$property])) {
                    self::assertSame($spec[$property], $segment->$property, "{$message} {$property} #{$index}");
                } else {
                    self::assertEqualsWithDelta($spec[$property], $segment->$property, self::DELTA, "{$message} {$property} #{$index}");
                }
            }
        }
    }

    private function assertDStringsAlmostEqual(string $expected, string $actual, float $delta = 1e-9): void
    {
        $split = static fn (string $value): array => array_values(array_filter(
            preg_split('/[,\s]+/', $value) ?: [],
            static fn (string $part): bool => $part !== ''
        ));

        $actualParts = $split($actual);
        $expectedParts = $split($expected);
        self::assertCount(count($expectedParts), $actualParts, "Expected '{$expected}', got '{$actual}'");

        foreach ($expectedParts as $index => $part) {
            $other = $actualParts[$index];
            if (ctype_alpha($part)) {
                self::assertSame($part, $other);
            } else {
                self::assertEqualsWithDelta((float) $part, (float) $other, $delta, "Token {$index}");
            }
        }
    }
}
