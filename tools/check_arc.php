<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SvgPathTools\Facade;
use SvgPathTools\Math\Complex;

$golden = json_decode((string) file_get_contents(__DIR__ . '/golden_arc.json'), true, 512, JSON_THROW_ON_ERROR);
$failures = 0;
$checks = 0;

foreach ($golden as $name => $case) {
    $arc = Facade::parsePath($case['d'])[$case['index']];
    [$x, $y] = $case['origin'];
    [$minimum, $maximum] = $arc->radialrange(new Complex($x, $y));

    foreach (['min' => $minimum, 'max' => $maximum] as $kind => $actual) {
        ++$checks;
        $expected = $case[$kind];
        if (abs($expected[0] - $actual[0]) > 1e-4 || abs($expected[1] - $actual[1]) > 1e-3) {
            ++$failures;
            printf("FAIL %-12s %s expected d=%.9f t=%.9f actual d=%.9f t=%.9f\n",
                $name, $kind, $expected[0], $expected[1], $actual[0], $actual[1]);
        }
    }
}

printf("%d arc radialrange checks, %d failures\n", $checks, $failures);
exit($failures === 0 ? 0 : 1);
