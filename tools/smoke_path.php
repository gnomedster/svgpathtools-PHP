<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SvgPathTools\Facade;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Math\Complex;
use SvgPathTools\Parser\TransformParser;

$failures = 0;
function check(string $name, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "PASS {$name}\n";
    } else {
        ++$failures;
        echo "FAIL {$name} {$detail}\n";
    }
}

$path = Facade::parsePath('M 100,100 L 300,100 L 200,300 Z');
check('parse line count', count($path) === 3, (string) count($path));
check('round trip d', $path->d() === 'M 100,100 L 300,100 L 200,300 L 100,100', $path->d());
check('is closed', $path->isClosed());
check('length', abs($path->length() - (200 + 2 * sqrt(50000))) < 1e-6, (string) $path->length());

$curves = Facade::parsePath('M 100,200 C 100,100 250,100 250,200 S 400,300 400,200');
check('smooth cubic count', count($curves) === 2, (string) count($curves));
check('smooth cubic d', $curves->d() === 'M 100,200 C 100,100 250,100 250,200 C 250,300 400,300 400,200', $curves->d());

$quadratics = Facade::parsePath('M 200,300 Q 400,50 600,300 T 1000,300');
check('smooth quad count', count($quadratics) === 2, (string) count($quadratics));
check('smooth quad d', $quadratics->d() === 'M 200,300 Q 400,50 600,300 Q 800,550 1000,300', $quadratics->d());

$relative = Facade::parsePath('M0 0L3.4E2-10L100.0,100M100,100l100,-100');
check('relative normalization', in_array($relative->d(), ['M 0,0 L 340,-10 L 100,100 L 200,0', 'M 0.0,0.0 L 340.0,-10.0 L 100.0,100.0 L 200.0,0.0'], true), $relative->d());

$stable = Facade::parsePath('M 70.63,10.42 C 0.11,0.33 -0.89,2.09 -1.54,2.45 C -4.95,2.73 -17.52,7.24 -39.46,11.04');
check('float stability', $stable->d() === 'M 70.63,10.42 C 0.11,0.33 -0.89,2.09 -1.54,2.45 C -4.95,2.73 -17.52,7.24 -39.46,11.04', $stable->d());

$arc = Facade::parsePath('M 600,350 L 650,325 A 25,25 -30 0,1 700,300 L 750,275');
check('arc parse count', count($arc) === 3, (string) count($arc));
check('arc serialization', str_contains($arc->d(), ' A ') && count(Facade::parsePath($arc->d())) === 3, $arc->d());
check('arc transformed d', str_contains($arc->transformed(TransformParser::parse('translate(1,2)'))->d(), ' A '));

$matrix = TransformParser::parse('translate(10, 20) rotate(30)');
$point = $matrix->applyToPoint(new Complex(1.0, 1.0));
check('transform parse', abs($point->real - (1 * cos(M_PI / 6) - 1 * sin(M_PI / 6) + 10)) < 1e-12, (string) $point);

$bbox = $path->bbox();
check('bbox', $bbox === [100.0, 300.0, 100.0, 300.0], json_encode($bbox));

echo $failures === 0 ? "ALL PATH SMOKE TESTS PASSED\n" : "{$failures} PATH SMOKE TEST(S) FAILED\n";
exit($failures === 0 ? 0 : 1);
