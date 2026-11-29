<?php

declare(strict_types=1);

/**
 * Compare PHP results against golden values produced by tools/oracle.py.
 * Usage: php tools/differential.php tools/cases.json tools/golden.json
 */

require __DIR__ . '/../vendor/autoload.php';

use SvgPathTools\Facade;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Math\Complex;

$cases = json_decode((string) file_get_contents($argv[1] ?? __DIR__ . '/cases.json'), true, 512, JSON_THROW_ON_ERROR);
$golden = json_decode((string) file_get_contents($argv[2] ?? __DIR__ . '/golden.json'), true, 512, JSON_THROW_ON_ERROR);

$failures = 0;
$checks = 0;

function compare(string $name, float $expected, float $actual, float $tolerance, int &$failures, int &$checks): void
{
    ++$checks;
    $difference = abs($expected - $actual);
    if ($difference > $tolerance) {
        ++$failures;
        printf("FAIL %-50s expected %.12g actual %.12g (diff %.3g)\n", $name, $expected, $actual, $difference);
    }
}

foreach ($cases as $case) {
    $name = $case['name'];
    $expected = $golden[$name];
    $path = Facade::parsePath($case['d']);

    compare("$name length", $expected['length'], $path->length(), 1e-6, $failures, $checks);
    foreach ($expected['bbox'] as $index => $value) {
        compare("$name bbox[$index]", $value, $path->bbox()[$index], 1e-6, $failures, $checks);
    }
    if ((int) $expected['segment_count'] !== count($path)) {
        ++$failures;
        echo "FAIL $name segment_count\n";
    }
    ++$checks;
    $tValues = $case['t_values'] ?? [0.0, 0.25, 0.5, 0.75, 1.0];
    foreach ($expected['points'] as $index => [$x, $y]) {
        $point = $path->point($tValues[$index]);
        compare("$name point[$index].x", $x, $point->real, 1e-6, $failures, $checks);
        compare("$name point[$index].y", $y, $point->imag, 1e-6, $failures, $checks);
    }
    foreach ($expected['segment_lengths'] as $index => $value) {
        compare("$name segment[$index].length", $value, $path[$index]->length(), 1e-6, $failures, $checks);
    }
    foreach ($expected['segments'] ?? [] as $index => $properties) {
        $segment = $path[$index];
        foreach ($properties['bbox'] as $boxIndex => $value) {
            compare("$name segment[$index].bbox[$boxIndex]", $value, $segment->bbox()[$boxIndex], 1e-6, $failures, $checks);
        }
        foreach ([0.0, 0.5, 1.0] as $t) {
            $key = $t === 0.0 ? '0.0' : ($t === 0.5 ? '0.5' : '1.0');
            $point = $segment->point($t);
            $derivative = $segment->derivative($t);
            $tangent = $segment->unitTangent($t);
            compare("$name segment[$index].point[$key].x", $properties["point_$key"][0], $point->real, 1e-6, $failures, $checks);
            compare("$name segment[$index].point[$key].y", $properties["point_$key"][1], $point->imag, 1e-6, $failures, $checks);
            compare("$name segment[$index].derivative[$key].x", $properties["derivative_$key"][0], $derivative->real, 1e-6, $failures, $checks);
            compare("$name segment[$index].derivative[$key].y", $properties["derivative_$key"][1], $derivative->imag, 1e-6, $failures, $checks);
            compare("$name segment[$index].tangent[$key].x", $properties["tangent_$key"][0], $tangent->real, 1e-6, $failures, $checks);
            compare("$name segment[$index].tangent[$key].y", $properties["tangent_$key"][1], $tangent->imag, 1e-6, $failures, $checks);
            compare("$name segment[$index].curvature[$key]", $properties["curvature_$key"], $segment->curvature($t), 1e-6, $failures, $checks);
        }
    }
    if (isset($expected['area'])) {
        compare("$name area", $expected['area'], $path->area(), 1e-4, $failures, $checks);
    }
    if (isset($expected['intersections'])) {
        [$xmin, $xmax, $ymin, $ymax] = $path->bbox();
        $y = ($ymin + $ymax) / 2;
        $testPath = new Path([new \SvgPathTools\Geometry\Line(new Complex($xmin - 1, $y), new Complex($xmax + 1, $y))]);
        $intersections = array_map(
            static fn (array $intersection): float => $intersection[0][0],
            $path->intersect($testPath)
        );
        sort($intersections);
        if (count($intersections) !== count($expected['intersections'])) {
            ++$failures;
            printf("FAIL %-50s expected %d intersections, got %d\n", "$name intersections", count($expected['intersections']), count($intersections));
        }
        ++$checks;
        foreach ($expected['intersections'] as $index => $value) {
            compare("$name intersection[$index]", $value, $intersections[$index] ?? NAN, 1e-5, $failures, $checks);
        }
    }
    foreach ($expected['ilength'] as $index => $value) {
        compare("$name ilength[$index]", $value, $path->ilength($path->length() * [0.25, 0.5, 0.75][$index]), 1e-4, $failures, $checks);
    }
    foreach ($expected['radialrange'] ?? [] as $index => [$distance, $t, $segmentIndex]) {
        [$actualDistance, $actualT, $actualSegment] = $path->radialrange(new Complex($xmin - 1, $ymin - 1))[$index];
        compare("$name radialrange[$index].distance", $distance, $actualDistance, 1e-5, $failures, $checks);
        compare("$name radialrange[$index].t", $t, $actualT, 1e-4, $failures, $checks);
        compare("$name radialrange[$index].segment", $segmentIndex, $actualSegment, 1e-9, $failures, $checks);
    }
    if (isset($expected['cropped_length'])) {
        compare("$name cropped_length", $expected['cropped_length'], $path->cropped(0.25, 0.75)->length(), 1e-4, $failures, $checks);
    }
}

printf("%d checks, %d failures\n", $checks, $failures);
exit($failures === 0 ? 0 : 1);
