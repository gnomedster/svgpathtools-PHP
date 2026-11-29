<?php

declare(strict_types=1);

/**
 * Standalone smoke test for the numeric foundation. No Composer required.
 * Run: php tools/smoke_math.php
 */

require __DIR__ . '/../src/Math/Constants.php';
require __DIR__ . '/../src/Math/Complex.php';
require __DIR__ . '/../src/Math/Polynomial.php';
require __DIR__ . '/../src/Math/Roots.php';
require __DIR__ . '/../src/Math/Quadrature.php';
require __DIR__ . '/../src/Math/Matrix3.php';
require __DIR__ . '/../src/Tools/Misctools.php';
require __DIR__ . '/../src/Tools/Polytools.php';
require __DIR__ . '/../src/Geometry/ApproxSolutionSet.php';
require __DIR__ . '/../src/Geometry/BPair.php';
require __DIR__ . '/../src/Geometry/SegmentInterface.php';
require __DIR__ . '/../src/Geometry/SegmentTools.php';
require __DIR__ . '/../src/Geometry/Bezier.php';

use SvgPathTools\Geometry\Bezier;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Matrix3;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Math\Quadrature;
use SvgPathTools\Math\Roots;
use SvgPathTools\Tools\Misctools;
use SvgPathTools\Tools\Polytools;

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

function closeTo(float $a, float $b, float $tolerance = 1e-9): bool
{
    return abs($a - $b) <= $tolerance;
}

$onePlusI = Complex::of(1, 1);
check('complex addition', $onePlusI->add(Complex::of(2, 3))->equals(Complex::of(3, 4)));
check('complex multiplication', $onePlusI->mul($onePlusI)->equals(Complex::of(0, 2)));
check('complex division', $onePlusI->div(Complex::of(1, -1))->equals(Complex::of(0, 1)));
check('complex abs', closeTo(Complex::of(3, 4)->abs(), 5.0));
check('complex sqrt', closeTo(Complex::of(-4, 0)->sqrt()->imag, 2.0));
check('complex exp', closeTo(Complex::of(0, M_PI)->exp()->real, -1.0));
check('complex isclose', Misctools::isclose(Complex::of(1, 0), Complex::of(1, 1e-10)));

$polynomial = new Polynomial([Complex::of(1), Complex::of(0), Complex::of(-1)]);
check('polynomial evaluation', $polynomial(Complex::of(2))->equals(Complex::of(3)));
check('polynomial derivative', $polynomial->derivative()->equals(new Polynomial([Complex::of(2), Complex::of(0)])));

$roots = Roots::find([1, 0, -1]);
check('roots count', count($roots) === 2, json_encode($roots));
check('roots values', closeTo($roots[0]->real, -1.0, 1e-8) && closeTo($roots[1]->real, 1.0, 1e-8), json_encode($roots));

$cubicRoots = Roots::find([1, -6, 11, -6]);
check('cubic roots', count($cubicRoots) === 3, json_encode($cubicRoots));
foreach ([1.0, 2.0, 3.0] as $expected) {
    $found = false;
    foreach ($cubicRoots as $root) {
        if (closeTo($root->real, $expected, 1e-8)) {
            $found = true;
        }
    }
    check('cubic root ' . $expected, $found);
}

$quadrature = Quadrature::gaussLegendre(5);
$integral = 0.0;
foreach ($quadrature['nodes'] as $index => $node) {
    $integral += $quadrature['weights'][$index] * exp($node);
}
check('gauss-legendre exp', closeTo($integral, exp(1) - exp(-1), 1e-8), (string) $integral);
check('integrate x^2', closeTo(Quadrature::integrate(static fn (float $x): float => $x * $x, 0.0, 1.0), 1.0 / 3.0, 1e-10));

$matrix = Matrix3::translation(2.0, 3.0)->multiply(Matrix3::scaling(2.0, 2.0));
check('matrix transform', $matrix->applyToPoint(Complex::of(1, 1))->equals(Complex::of(4, 5)));

$points = [Complex::of(0, 0), Complex::of(1, 2), Complex::of(2, 0)];
check('bezier midpoint', Bezier::bezierPoint($points, 0.5)->equals(Complex::of(1, 1)));
check('bezier bbox', Bezier::bezierBoundingBox($points) === [0.0, 2.0, 0.0, 1.0], json_encode(Bezier::bezierBoundingBox($points)));
check('bezier roots', count(Polytools::polyroots01([1, -3, 2])) === 1);

echo $failures === 0 ? "ALL SMOKE TESTS PASSED\n" : "{$failures} SMOKE TEST(S) FAILED\n";
exit($failures === 0 ? 0 : 1);
