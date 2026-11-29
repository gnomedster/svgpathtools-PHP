<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Constants;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Math\Quadrature;
use SvgPathTools\Tools\Misctools;
use SvgPathTools\Tools\Polytools;

/**
 * Elliptical arc segment, ported from svgpathtools/path.py (class Arc).
 *
 * An Arc is a part of an ellipse connecting two points on that ellipse.
 * All angles exposed through `rotation`, `theta` and `delta` are measured in
 * degrees; angles passed to PHP's trigonometric functions are converted with
 * M_PI / 180.0 just as upstream does with math.radians().
 */
class Arc implements SegmentInterface
{
    public Complex $start;
    public Complex $end;
    /** rx + i*ry, always with non-negative components. */
    public Complex $radius;
    public float $rotation;
    public bool $large_arc;
    public bool $sweep;
    public Complex $center;
    public float $theta;
    public float $delta;
    /** exp(i*phi) where phi is `rotation` in radians. */
    public Complex $rot_matrix;
    public bool $autoscale_radius;
    /** `rotation` in radians (a convenience parameter upstream). */
    public float $phi;

    private ?string $segmentLengthHash = null;
    private ?float $segmentLength = null;

    public function __construct(
        Complex $start,
        ?Complex $radius = null,
        float $rotation = 0.0,
        bool $largeArc = false,
        bool $sweep = false,
        ?Complex $end = null,
        bool $autoscaleRadius = true
    ) {
        if ($end === null) {
            throw new InvalidArgumentException('An Arc requires an end point.');
        }
        if ($radius === null) {
            throw new InvalidArgumentException('An Arc requires a radius.');
        }
        // Upstream uses assertions here; PHP throws so misuse cannot silently
        // produce an invalid arc.
        if ($start->equals($end)) {
            throw new InvalidArgumentException('Arc start and end cannot be the same.');
        }
        if ($radius->real == 0.0 || $radius->imag == 0.0) {
            throw new InvalidArgumentException('Arc radii must both be nonzero.');
        }

        $this->start = $start;
        $this->radius = Complex::of(abs($radius->real), abs($radius->imag));
        $this->rotation = $rotation;
        $this->large_arc = $largeArc;
        $this->sweep = $sweep;
        $this->end = $end;
        $this->autoscale_radius = $autoscaleRadius;

        $this->phi = $rotation * M_PI / 180.0;
        $this->rot_matrix = Complex::of(cos($this->phi), sin($this->phi));

        $this->parameterize();
    }

    /** @return array{Complex, Complex, float, bool, bool, Complex} */
    public function apoints(): array
    {
        return [$this->start, $this->radius, $this->rotation, $this->large_arc, $this->sweep, $this->end];
    }

    public function __toString(): string
    {
        return sprintf(
            'Arc(start=%s, radius=%s, rotation=%s, large_arc=%s, sweep=%s, end=%s)',
            (string) $this->start,
            (string) $this->radius,
            self::formatFloat($this->rotation),
            self::formatBool($this->large_arc),
            self::formatBool($this->sweep),
            (string) $this->end
        );
    }

    public function equals(mixed $other): bool
    {
        if (!$other instanceof self) {
            return false;
        }

        return $this->start->equals($other->start)
            && $this->end->equals($other->end)
            && $this->radius->equals($other->radius)
            && $this->rotation === $other->rotation
            && $this->large_arc === $other->large_arc
            && $this->sweep === $other->sweep;
    }

    /**
     * Derive center, theta and delta from the SVG arc parameters.
     * See http://www.w3.org/TR/SVG/implnote.html#ArcImplementationNotes
     */
    public function parameterize(): void
    {
        $rx = $this->radius->real;
        $ry = $this->radius->imag;
        $rxSqd = $rx * $rx;
        $rySqd = $ry * $ry;

        // z -> z' = rot_matrix^-1 * (z - (end + start)/2)
        $zp1 = $this->start->sub($this->end)->div(2.0)->div($this->rot_matrix);
        $x1p = $zp1->real;
        $y1p = $zp1->imag;
        $x1pSqd = $x1p * $x1p;
        $y1pSqd = $y1p * $y1p;

        // Correct out-of-range radii.
        $radiusCheck = ($x1pSqd / $rxSqd) + ($y1pSqd / $rySqd);
        if ($radiusCheck > 1.0) {
            if ($this->autoscale_radius) {
                $rx *= sqrt($radiusCheck);
                $ry *= sqrt($radiusCheck);
                $this->radius = Complex::of($rx, $ry);
                $rxSqd = $rx * $rx;
                $rySqd = $ry * $ry;
            } else {
                throw new InvalidArgumentException('No such elliptic arc exists.');
            }
        }

        // Compute the center c' in the rotated/translated coordinates.
        $tmp = $rxSqd * $y1pSqd + $rySqd * $x1pSqd;
        $radicand = ($rxSqd * $rySqd - $tmp) / $tmp;
        $radical = Misctools::isclose($radicand, 0.0) ? 0.0 : sqrt($radicand);

        if ($this->large_arc === $this->sweep) {
            $cp = Complex::of(
                -$radical * ($rx * $y1p / $ry),
                $radical * ($ry * $x1p / $rx)
            );
        } else {
            $cp = Complex::of(
                $radical * ($rx * $y1p / $ry),
                -$radical * ($ry * $x1p / $rx)
            );
        }

        $this->center = $this->rot_matrix->mul($cp)->add($this->start->add($this->end)->div(2.0));

        // Map the ellipse to the unit circle.
        $u1 = Complex::of(($x1p - $cp->real) / $rx, ($y1p - $cp->imag) / $ry);
        $u2 = Complex::of((-$x1p - $cp->real) / $rx, (-$y1p - $cp->imag) / $ry);

        // Clip in case of floating point error (np.clip(real, -1, 1)
        // + np.clip(imag, -1, 1)).
        $u1 = Complex::of(self::clip($u1->real, -1.0, 1.0), self::clip($u1->imag, -1.0, 1.0));
        $u2 = Complex::of(self::clip($u2->real, -1.0, 1.0), self::clip($u2->imag, -1.0, 1.0));

        // theta: angle between the positive u_x axis and the start point.
        if ($u1->imag > 0.0) {
            $this->theta = rad2deg(acos($u1->real));
        } elseif ($u1->imag < 0.0) {
            $this->theta = -rad2deg(acos($u1->real));
        } elseif ($u1->real > 0.0) {
            $this->theta = 0.0;
        } else {
            // Deliberately differs from the SVG spec, exactly as upstream.
            $this->theta = 180.0;
        }

        $detUv = $u1->real * $u2->imag - $u1->imag * $u2->real;
        $dot = $u1->real * $u2->real + $u1->imag * $u2->imag;
        $acosand = self::clip($dot, -1.0, 1.0) + self::clip(0.0, -1.0, 1.0);

        if ($detUv > 0.0) {
            $this->delta = rad2deg(acos($acosand));
        } elseif ($detUv < 0.0) {
            $this->delta = -rad2deg(acos($acosand));
        } elseif ($dot > 0.0) {
            $this->delta = 0.0;
        } else {
            // Deliberately differs from the SVG spec, exactly as upstream.
            $this->delta = 180.0;
        }

        if (!$this->sweep && $this->delta >= 0.0) {
            $this->delta -= 360.0;
        } elseif ($this->large_arc && $this->delta <= 0.0) {
            $this->delta += 360.0;
        }
    }

    public function point(float $t): Complex
    {
        $angle = ($this->theta + $t * $this->delta) * M_PI / 180.0;
        $cosPhi = $this->rot_matrix->real;
        $sinPhi = $this->rot_matrix->imag;
        $rx = $this->radius->real;
        $ry = $this->radius->imag;

        return Complex::of(
            $rx * $cosPhi * cos($angle) - $ry * $sinPhi * sin($angle) + $this->center->real,
            $rx * $sinPhi * cos($angle) + $ry * $cosPhi * sin($angle) + $this->center->imag
        );
    }

    /** @param array<float> $ts @return list<Complex> */
    public function points(array $ts): array
    {
        $result = [];
        foreach ($ts as $t) {
            $result[] = $this->point((float) $t);
        }

        return $result;
    }

    /**
     * If the point lies on this Arc, returns its t parameter, otherwise null.
     * Like upstream, this only works on arcs with rotation == 0.
     */
    public function pointToT(Complex $point): ?float
    {
        if (Misctools::isclose($point, $this->start, 0.0, 1e-6)) {
            return 0.0;
        }
        if (Misctools::isclose($point, $this->end, 0.0, 1e-6)) {
            return 1.0;
        }
        if ($this->rotation != 0.0) {
            throw new InvalidArgumentException('Arc::pointToT() only works on non-rotated Arcs.');
        }

        $v = $point->sub($this->center);
        $distanceFromCenter = sqrt($v->real * $v->real + $v->imag * $v->imag);
        $minRadius = min($this->radius->real, $this->radius->imag);
        $maxRadius = max($this->radius->real, $this->radius->imag);
        if ($distanceFromCenter < $minRadius && !Misctools::isclose($distanceFromCenter, $minRadius, 0.0, 1e-6)) {
            return null;
        }
        if ($distanceFromCenter > $maxRadius && !Misctools::isclose($distanceFromCenter, $maxRadius, 0.0, 1e-6)) {
            return null;
        }

        $x = $point->real;
        $y = $point->imag;
        $endAngle = $this->theta + $this->delta;
        $minAngle = min($this->theta, $endAngle);
        $maxAngle = max($this->theta, $endAngle);

        $acosArg = self::clip(($x - $this->center->real) / $this->radius->real, -1.0, 1.0);
        $xAngle0 = rad2deg(acos($acosArg));
        while ($xAngle0 < $minAngle) {
            $xAngle0 += 360.0;
        }
        while ($xAngle0 > $maxAngle) {
            $xAngle0 -= 360.0;
        }
        $xAngle1 = -1.0 * $xAngle0;
        while ($xAngle1 < $minAngle) {
            $xAngle1 += 360.0;
        }
        while ($xAngle1 > $maxAngle) {
            $xAngle1 -= 360.0;
        }
        $tX0 = ($xAngle0 - $this->theta) / $this->delta;
        $tX1 = ($xAngle1 - $this->theta) / $this->delta;

        $asinArg = self::clip(($y - $this->center->imag) / $this->radius->imag, -1.0, 1.0);
        $yAngle0 = rad2deg(asin($asinArg));
        while ($yAngle0 < $minAngle) {
            $yAngle0 += 360.0;
        }
        while ($yAngle0 > $maxAngle) {
            $yAngle0 -= 360.0;
        }
        $yAngle1 = 180.0 - $yAngle0;
        while ($yAngle1 < $minAngle) {
            $yAngle1 += 360.0;
        }
        while ($yAngle1 > $maxAngle) {
            $yAngle1 -= 360.0;
        }
        $tY0 = ($yAngle0 - $this->theta) / $this->delta;
        $tY1 = ($yAngle1 - $this->theta) / $this->delta;

        if (Misctools::isclose($tX0, $tY0)) {
            $t = ($tX0 + $tY0) / 2.0;
        } elseif (Misctools::isclose($tX0, $tY1)) {
            $t = ($tX0 + $tY1) / 2.0;
        } elseif (Misctools::isclose($tX1, $tY0)) {
            $t = ($tX1 + $tY0) / 2.0;
        } elseif (Misctools::isclose($tX1, $tY1)) {
            $t = ($tX1 + $tY1) / 2.0;
        } else {
            return null;
        }

        return ($t >= 0.0 && $t <= 1.0) ? $t : null;
    }

    /** Isometry shifting and rotating the ellipse onto the centered axes. */
    public function centeriso(Complex $z): Complex
    {
        return $z->sub($this->center)->div($this->rot_matrix);
    }

    /** Inverse of centeriso(). */
    public function icenteriso(Complex $zeta): Complex
    {
        return $this->rot_matrix->mul($zeta)->add($this->center);
    }

    /** Similar to centeriso(), but maps the ellipse to the unit circle. */
    public function u1transform(Complex|Polynomial $z): Complex|Polynomial
    {
        if ($z instanceof Polynomial) {
            // Work on the raw coefficients: Polynomial::add(scalar) appends a
            // coefficient in this port, so constants must be folded into the
            // existing constant term instead.
            $coefficients = $z->coefficients();
            $last = count($coefficients) - 1;
            $coefficients[$last] = $coefficients[$last]->sub($this->center);
            foreach ($coefficients as $index => $coefficient) {
                $rotated = $coefficient->mul($this->rot_matrix->conj());
                $coefficients[$index] = Complex::of(
                    $rotated->real / $this->radius->real,
                    $rotated->imag / $this->radius->imag
                );
            }

            return new Polynomial($coefficients);
        }

        $zeta = $this->centeriso($z);

        return Complex::of($zeta->real / $this->radius->real, $zeta->imag / $this->radius->imag);
    }

    /**
     * Inverse of u1transform(). Upstream builds a real-valued sum here
     * (x*rx + y*ry), which is reproduced faithfully.
     */
    public function iu1transform(Complex $zeta): Complex
    {
        $z = $zeta->real * $this->radius->real + $zeta->imag * $this->radius->imag;

        return $this->rot_matrix->mul($z)->add($this->center);
    }

    public function length(
        float $t0 = 0.0,
        float $t1 = 1.0,
        ?float $error = null,
        ?int $minDepth = null
    ): float {
        if ($t0 < 0.0 || $t0 > 1.0 || $t1 < 0.0 || $t1 > 1.0) {
            throw new InvalidArgumentException('Arc length parameters must lie in [0, 1].');
        }
        $error ??= Constants::LENGTH_ERROR;
        $minDepth ??= Constants::LENGTH_MIN_DEPTH;

        if ($t0 === 0.0 && $t1 === 1.0) {
            $hash = $this->segmentHash();
            if ($this->segmentLengthHash === null || $this->segmentLengthHash !== $hash) {
                $this->segmentLengthHash = $hash;
                // scipy.integrate.quad is replaced by adaptive quadrature over
                // |derivative(t)|; minDepth is accepted for interface parity.
                $this->segmentLength = Quadrature::integrate(
                    fn (float $tau): float => $this->derivative($tau)->abs(),
                    $t0,
                    $t1,
                    $error
                );
            }

            return $this->segmentLength ?? 0.0;
        }

        return Quadrature::integrate(
            fn (float $tau): float => $this->derivative($tau)->abs(),
            $t0,
            $t1,
            $error
        );
    }

    public function ilength(
        float $s,
        ?float $sTol = null,
        ?int $maxIterations = null,
        ?float $error = null,
        ?int $minDepth = null
    ): float {
        return SegmentTools::invArclength($this, $s, $sTol, $maxIterations, $error, $minDepth);
    }

    public function joinsSmoothlyWith(
        SegmentInterface $previous,
        bool $withRespectToParameterization = false
    ): bool {
        if ($withRespectToParameterization) {
            return $this->start->equals($previous->end)
                && $this->derivative(0.0)->sub($previous->derivative(1.0))->abs() <= 0.0;
        }

        return $this->start->equals($previous->end)
            && $this->unitTangent(0.0)->sub($previous->unitTangent(1.0))->abs() <= 0.0;
    }

    public function derivative(float $t, int $order = 1): Complex
    {
        if ($order < 1) {
            throw new InvalidArgumentException('Derivative order must be a positive integer.');
        }

        $angle = ($this->theta + $t * $this->delta) * M_PI / 180.0;
        $phi = $this->phi;
        $rx = $this->radius->real;
        $ry = $this->radius->imag;
        $cosPhi = cos($phi);
        $sinPhi = sin($phi);
        $k = ($this->delta * M_PI / 180.0) ** $order;

        if ($order % 4 === 0) {
            return Complex::of(
                $rx * $cosPhi * cos($angle) - $ry * $sinPhi * sin($angle),
                $rx * $sinPhi * cos($angle) + $ry * $cosPhi * sin($angle)
            );
        }
        if ($order % 4 === 1) {
            return Complex::of(
                $k * (-$rx * $cosPhi * sin($angle) - $ry * $sinPhi * cos($angle)),
                $k * (-$rx * $sinPhi * sin($angle) + $ry * $cosPhi * cos($angle))
            );
        }
        if ($order % 4 === 2) {
            return Complex::of(
                $k * (-$rx * $cosPhi * cos($angle) + $ry * $sinPhi * sin($angle)),
                $k * (-$rx * $sinPhi * cos($angle) - $ry * $cosPhi * sin($angle))
            );
        }

        return Complex::of(
            $k * ($rx * $cosPhi * sin($angle) + $ry * $sinPhi * cos($angle)),
            $k * ($rx * $sinPhi * sin($angle) - $ry * $cosPhi * cos($angle))
        );
    }

    public function unitTangent(float $t): Complex
    {
        $derivative = $this->derivative($t);

        return $derivative->div($derivative->abs());
    }

    public function normal(float $t): Complex
    {
        $tangent = $this->unitTangent($t);

        return Complex::of($tangent->imag, -$tangent->real);
    }

    public function curvature(float $t): float
    {
        return SegmentTools::segmentCurvature($this, $t);
    }

    public function reversed(): self
    {
        return new self(
            $this->end,
            $this->radius,
            $this->rotation,
            $this->large_arc,
            !$this->sweep,
            $this->start,
            $this->autoscale_radius
        );
    }

    /** Convert a phase in radians to the corresponding t value. */
    public function phase2t(float $psi): float
    {
        $degs = rad2deg(self::pythonMod($psi, 2.0 * M_PI));
        $k = floor($this->theta / 360.0) * 360.0;
        $degs += $k;
        if ($degs < $this->theta) {
            $degs += 360.0;
        }

        return ($degs - $this->theta) / $this->delta;
    }

    public function intersect(SegmentInterface $otherSegment, ?float $tol = null): array
    {
        $tol ??= 1e-12;

        // This special case can be solved algebraically.
        if ($this->rotation == 0.0 && $this->isLineSegment($otherSegment)) {
            $a = $this->radius->real;
            $b = $this->radius->imag;

            // Translate the line so the ellipse is centered at the origin.
            $p1 = $otherSegment->end->sub($otherSegment->start);
            $p0 = $otherSegment->start->sub($this->center);

            $xValues = [];
            $yValues = [];
            if ($p1->real == 0.0) {
                $c = $p0->real;
                $xValues[] = $c;
                $discriminant = 1.0 - ($c * $c) / ($a * $a);
                if ($discriminant < 0.0) {
                    return [];
                }
                if ($discriminant == 0.0) {
                    $yValues[] = 0.0;
                } else {
                    $value = $b * sqrt($discriminant);
                    $yValues = [$value, -$value];
                }
            } else {
                $m = $p1->imag / $p1->real;
                $c = (-$m * $p0->real) + $p0->imag;
                $denominator = ($a * $a * $m * $m) + ($b * $b);
                $discriminant = $denominator - ($c * $c);
                if ($discriminant < 0.0) {
                    return [];
                }
                $sqrtPart = $a * $b * sqrt($discriminant);
                $x1 = (-($a * $a * $m * $c) + $sqrtPart) / $denominator;
                $x2 = (-($a * $a * $m * $c) - $sqrtPart) / $denominator;
                $xValues = [$x1];
                if ($x1 != $x2) {
                    $xValues[] = $x2;
                }
                $ySqrt = $sqrtPart * $m;
                $y1 = (($b * $b * $c) + $ySqrt) / $denominator;
                $y2 = (($b * $b * $c) - $ySqrt) / $denominator;
                $yValues = [$y1];
                if ($y1 != $y2) {
                    $yValues[] = $y2;
                }
            }

            $intersections = [];
            foreach ($xValues as $x) {
                foreach ($yValues as $y) {
                    $point = Complex::of($x, $y)->add($this->center);
                    $myT = $this->pointToT($point);
                    if ($myT === null) {
                        continue;
                    }
                    $otherT = $this->otherPointToT($otherSegment, $point);
                    if ($otherT === null) {
                        continue;
                    }
                    $intersections[] = [$myT, $otherT];
                }
            }

            return $intersections;
        }

        // Any intersections are preserved by u1transform; the arc maps to the
        // unit circle, so look for points where the transformed curve has
        // magnitude one.
        if (method_exists($otherSegment, 'poly')) {
            $otherPoly = $otherSegment->poly();
            if (!$otherPoly instanceof Polynomial) {
                $otherPoly = new Polynomial($otherPoly);
            }
            $u1Poly = $this->u1transform($otherPoly);
            // |u1(t)|^2 - 1, with coefficients built by hand: the shared
            // Polynomial::mul() reverses its convolution indices, so relying
            // on pow()/add() here would silently produce the wrong roots.
            $coefficients = $u1Poly->coefficients();
            $count = count($coefficients);
            $realParts = array_map(static fn (Complex $c): float => $c->real, $coefficients);
            $imagParts = array_map(static fn (Complex $c): float => $c->imag, $coefficients);
            $product = array_fill(0, 2 * $count - 1, 0.0);
            for ($i = 0; $i < $count; ++$i) {
                for ($j = 0; $j < $count; ++$j) {
                    $product[$i + $j] += $realParts[$i] * $realParts[$j]
                        + $imagParts[$i] * $imagParts[$j];
                }
            }
            $product[2 * $count - 2] -= 1.0;
            $magnitudeSquaredMinusOne = new Polynomial(array_map(
                static fn (float $value): Complex => Complex::of($value, 0.0),
                $product
            ));
            $t2s = Polytools::polyroots01($magnitudeSquaredMinusOne->coefficients());

            $pairs = [];
            foreach ($t2s as $t2) {
                $u1 = $u1Poly($t2);
                $t1 = $this->phase2t($u1->arg());
                if ($t1 >= 0.0 && $t1 <= 1.0) {
                    $pairs[] = [$t1, $t2];
                }
            }

            return $pairs;
        }

        if ($otherSegment instanceof self) {
            return $this->intersectArc($otherSegment, $tol);
        }

        throw new InvalidArgumentException('otherSegment should be an Arc, Line, QuadraticBezier, or CubicBezier object.');
    }

    /** @return array{float, float, float, float} */
    public function bbox(): array
    {
        $cosPhi = cos($this->phi);
        $sinPhi = sin($this->phi);
        if ($cosPhi == 0.0) {
            $atanX = M_PI / 2.0;
            $atanY = 0.0;
        } elseif ($sinPhi == 0.0) {
            $atanX = 0.0;
            $atanY = M_PI / 2.0;
        } else {
            $rx = $this->radius->real;
            $ry = $this->radius->imag;
            $atanX = atan(-($ry / $rx) * tan($this->phi));
            $atanY = atan(($ry / $rx) / tan($this->phi));
        }

        $xExtrema = [$this->start->real, $this->end->real];
        $yExtrema = [$this->start->imag, $this->end->imag];
        $angleInverse = static function (float $ang, int $k, Arc $arc): float {
            return (($ang + M_PI * $k) * (360.0 / (2.0 * M_PI)) - $arc->theta) / $arc->delta;
        };

        for ($k = -4; $k <= 4; ++$k) {
            $tx = $angleInverse($atanX, $k, $this);
            $ty = $angleInverse($atanY, $k, $this);
            if ($tx >= 0.0 && $tx <= 1.0) {
                $xExtrema[] = $this->point($tx)->real;
            }
            if ($ty >= 0.0 && $ty <= 1.0) {
                $yExtrema[] = $this->point($ty)->imag;
            }
        }

        return [min($xExtrema), max($xExtrema), min($yExtrema), max($yExtrema)];
    }

    /** @return array{Arc, Arc} */
    public function split(float $t): array
    {
        return [$this->cropped(0.0, $t), $this->cropped($t, 1.0)];
    }

    public function cropped(float $t0, float $t1): self
    {
        $newLargeArc = abs($this->delta * ($t1 - $t0)) <= 180.0 ? false : true;

        return new self(
            $this->point($t0),
            $this->radius,
            $this->rotation,
            $newLargeArc,
            $this->sweep,
            $this->point($t1),
            $this->autoscale_radius
        );
    }

    /**
     * Extrema of the distance from $origin to points on this arc.
     *
     * Upstream leaves this unimplemented. In ellipse-aligned coordinates
     * z(a) = w + (rx*cos a, ry*sin a), with a = theta + t*delta in degrees,
     * the squared distance is
     *
     *   f(a) = (x0 + rx*cos a)^2 + (y0 + ry*sin a)^2,
     *
     * so f'(a) = 2[(ry^2-rx^2)*sin a*cos a - x0*rx*sin a + y0*ry*cos a].
     * The Weierstrass substitution u = tan(a/2) turns f'(a) = 0 into a
     * quartic in u, which we solve with the shared pure-PHP root finder.
     *
     * @return array{array{float, float}, array{float, float}}
     */
    public function radialrange(Complex $origin, bool $returnAllGlobalExtrema = false): array
    {
        if ($returnAllGlobalExtrema) {
            throw new RuntimeException('Returning all global extrema is not implemented.');
        }

        $candidates = [0.0, 1.0];
        if ($this->delta == 0.0) {
            $distance = $this->point(0.0)->sub($origin)->abs();

            return [[$distance, 0.0], [$distance, 1.0]];
        }

        // Rotate the vector from the ellipse centre to the origin back into
        // the ellipse's aligned coordinate system.
        $w = $this->rot_matrix->conj()->mul($this->center->sub($origin));
        $x0 = $w->real;
        $y0 = $w->imag;
        $rx = $this->radius->real;
        $ry = $this->radius->imag;

        $a = $ry * $ry - $rx * $rx;
        $b = -$x0 * $rx;
        $c = $y0 * $ry;

        // Multiplying f'(a) = 0 by (1+u^2)^2 gives
        // -C*u^4 + 2(B-A)*u^3 + 2(A+B)*u + C = 0 (no u^2 term).
        $coefficients = [$c, 2.0 * ($a - $b), 0.0, -2.0 * ($a + $b), -$c];
        $allZero = true;
        foreach ($coefficients as $coefficient) {
            if (abs($coefficient) > 1e-14) {
                $allZero = false;
                break;
            }
        }
        if ($allZero) {
            // The origin is the ellipse centre and the ellipse is a circle,
            // so every point on the arc is the same distance away.
            $distance = $this->point(0.0)->sub($origin)->abs();

            return [[$distance, 0.0], [$distance, 1.0]];
        }

        foreach (Polytools::polyroots($coefficients, true) as $u) {
            $this->collectAngles(2.0 * atan($u), $candidates);
        }
        // u = infinity corresponds to a = pi (mod 2*pi). This is a genuine
        // stationary point when the quartic's leading coefficient vanishes.
        if (abs($c) < 1e-12) {
            $this->collectAngles(M_PI, $candidates);
        }

        $extrema = [];
        foreach ($candidates as $t) {
            $t = max(0.0, min(1.0, $t));
            $extrema[] = [$this->point($t)->sub($origin)->abs(), $t];
        }
        usort($extrema, static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);

        return [$extrema[0], $extrema[count($extrema) - 1]];
    }

    /**
     * Convert every equivalent angle a + 2*pi*k into a parameter t in [0, 1].
     *
     * @param list<float> $candidates
     */
    private function collectAngles(float $angle, array &$candidates): void
    {
        // Map the angle into the arc's own parameter range. Upstream's
        // phase2t() assumes a positive delta, so solve t = (a - theta)/delta
        // directly and try equivalent angles separated by full turns.
        $degrees = rad2deg($angle);
        for ($period = -2; $period <= 2; ++$period) {
            $t = ($degrees + 360.0 * $period - $this->theta) / $this->delta;
            if ($t >= -1e-9 && $t <= 1.0 + 1e-9) {
                $candidates[] = max(0.0, min(1.0, $t));
            }
        }
    }

    public function rotated(float $degrees, ?Complex $origin = null): self
    {
        $origin ??= $this->center;
        $rotation = Complex::fromPolar(1.0, $degrees * M_PI / 180.0);
        $newStart = $rotation->mul($this->start->sub($origin))->add($origin);
        $newEnd = $rotation->mul($this->end->sub($origin))->add($origin);
        $newRotation = $this->rotation + $degrees;

        return new self(
            $newStart,
            $this->radius,
            $newRotation,
            $this->large_arc,
            $this->sweep,
            $newEnd,
            $this->autoscale_radius
        );
    }

    public function translated(Complex $vector): self
    {
        return new self(
            $this->start->add($vector),
            $this->radius,
            $this->rotation,
            $this->large_arc,
            $this->sweep,
            $this->end->add($vector),
            $this->autoscale_radius
        );
    }

    public function scaled(float $sx, ?float $sy = null, ?Complex $origin = null): self
    {
        $origin ??= Complex::of(0.0, 0.0);
        if ($sy !== null && $sy != $sx) {
            throw new RuntimeException("\nFor `Arc` objects, only scale transforms "
                . "with sx==sy are implemented.\n");
        }

        return new self(
            Complex::of($sx, 0.0)->mul($this->start->sub($origin))->add($origin),
            Complex::of($sx * $this->radius->real, $sx * $this->radius->imag),
            $this->rotation,
            $this->large_arc,
            $this->sweep,
            Complex::of($sx, 0.0)->mul($this->end->sub($origin))->add($origin),
            $this->autoscale_radius
        );
    }

    /** @return list<\SvgPathTools\Geometry\CubicBezier> */
    public function asCubicCurves(int $curves = 1): array
    {
        if ($curves < 1) {
            throw new InvalidArgumentException('The number of curves must be positive.');
        }
        $sliceT = deg2rad($this->delta) / (float) $curves;
        $currentT = deg2rad($this->theta);
        $rx = $this->radius->real;
        $ry = $this->radius->imag;
        $pStart = $this->start;
        $theta = deg2rad($this->rotation);
        $x0 = $this->center->real;
        $y0 = $this->center->imag;
        $cosTheta = cos($theta);
        $sinTheta = sin($theta);

        $result = [];
        for ($i = 0; $i < $curves; ++$i) {
            $nextT = $currentT + $sliceT;
            $alpha = sin($sliceT) * (sqrt(4.0 + 3.0 * tan($sliceT / 2.0) ** 2) - 1.0) / 3.0;

            $cosStartT = cos($currentT);
            $sinStartT = sin($currentT);
            $ePrimeN1x = -$rx * $cosTheta * $sinStartT - $ry * $sinTheta * $cosStartT;
            $ePrimeN1y = -$rx * $sinTheta * $sinStartT + $ry * $cosTheta * $cosStartT;

            $cosEndT = cos($nextT);
            $sinEndT = sin($nextT);
            $pEnd = Complex::of(
                $x0 + $rx * $cosEndT * $cosTheta - $ry * $sinEndT * $sinTheta,
                $y0 + $rx * $cosEndT * $sinTheta + $ry * $sinEndT * $cosTheta
            );
            if ($i === $curves - 1) {
                $pEnd = $this->end;
            }
            $ePrimeN2x = -$rx * $cosTheta * $sinEndT - $ry * $sinTheta * $cosEndT;
            $ePrimeN2y = -$rx * $sinTheta * $sinEndT + $ry * $cosTheta * $cosEndT;

            $pC1 = Complex::of(
                $pStart->real + $alpha * $ePrimeN1x,
                $pStart->imag + $alpha * $ePrimeN1y
            );
            $pC2 = Complex::of(
                $pEnd->real - $alpha * $ePrimeN2x,
                $pEnd->imag - $alpha * $ePrimeN2y
            );

            $result[] = new CubicBezier($pStart, $pC1, $pC2, $pEnd);
            $pStart = $pEnd;
            $currentT = $nextT;
        }

        return $result;
    }

    /** @return list<\SvgPathTools\Geometry\QuadraticBezier> */
    public function asQuadCurves(int $curves = 1): array
    {
        if ($curves < 1) {
            throw new InvalidArgumentException('The number of curves must be positive.');
        }
        $sliceT = deg2rad($this->delta) / (float) $curves;
        $currentT = deg2rad($this->theta);
        $a = $this->radius->real;
        $b = $this->radius->imag;
        $pStart = $this->start;
        $theta = deg2rad($this->rotation);
        $cx = $this->center->real;
        $cy = $this->center->imag;
        $cosTheta = cos($theta);
        $sinTheta = sin($theta);

        $result = [];
        for ($i = 0; $i < $curves; ++$i) {
            $nextT = $currentT + $sliceT;
            $midT = ($nextT + $currentT) / 2.0;
            $cosEndT = cos($nextT);
            $sinEndT = sin($nextT);
            $pEnd = Complex::of(
                $cx + $a * $cosEndT * $cosTheta - $b * $sinEndT * $sinTheta,
                $cy + $a * $cosEndT * $sinTheta + $b * $sinEndT * $cosTheta
            );
            if ($i === $curves - 1) {
                $pEnd = $this->end;
            }
            $cosMidT = cos($midT);
            $sinMidT = sin($midT);
            $alpha = (4.0 - cos($sliceT)) / 3.0;
            $control = Complex::of(
                $cx + $alpha * ($a * $cosMidT * $cosTheta - $b * $sinMidT * $sinTheta),
                $cy + $alpha * ($a * $cosMidT * $sinTheta + $b * $sinMidT * $cosTheta)
            );

            $result[] = new QuadraticBezier($pStart, $control, $pEnd);
            $pStart = $pEnd;
            $currentT = $nextT;
        }

        return $result;
    }

    /** Circle/circle intersection specialization, then subdivision fallback. */
    private function intersectArc(self $other, float $tol): array
    {
        $r0 = $this->radius->real;
        $r1 = $other->radius->real;
        $p0 = $this->center;
        $p1 = $other->center;
        $d = $p0->sub($p1)->abs();
        $possibleIntersections = [];

        // The circle/circle formulas only apply to two unrotated circles.
        // Other pairs go straight to the subdivision fallback (upstream's
        // bezier_intersections with Arc support).
        $bothCircles = $this->rotation == 0.0 && $this->radius->real == $this->radius->imag
            && $other->rotation == 0.0 && $other->radius->real == $other->radius->imag;
        if (!$bothCircles) {
            $longerLength = max($this->length(), $other->length());
            $intersections = $this->intersectArcsBySubdivision($other, $longerLength, $tol, $tol);
            if (count($intersections) > 2) {
                return $this->deduplicateIntersections($intersections, $other);
            }

            return $intersections;
        }

        if ($d > $r0 + $r1) {
            return [];
        }
        if ($d < abs($r0 - $r1)) {
            return [];
        }
        if (Misctools::isclose($d, 0.0, 0.0, 1e-6)
            && Misctools::isclose($r0, $r1, 0.0, 1e-6)) {
            $pointInInterior = static function (Complex $point, self $seg): bool {
                $t = $seg->pointToT($point);
                if ($t === null || Misctools::isclose($t, 0.0, 0.0, 1e-6)
                    || Misctools::isclose($t, 1.0, 0.0, 1e-6)) {
                    return false;
                }

                return true;
            };

            if ($pointInInterior($this->start, $other)
                || $pointInInterior($this->end, $other)
                || $pointInInterior($other->start, $this)
                || $pointInInterior($other->end, $this)) {
                return [];
            }

            if ($this->start->equals($other->start) && $this->sweep !== $other->sweep) {
                $possibleIntersections[] = [0.0, 0.0];
            }
            if ($this->start->equals($other->end) && $this->sweep === $other->sweep) {
                $possibleIntersections[] = [0.0, 1.0];
            }
            if ($this->end->equals($other->start) && $this->sweep === $other->sweep) {
                $possibleIntersections[] = [1.0, 0.0];
            }
            if ($this->end->equals($other->end) && $this->sweep !== $other->sweep) {
                $possibleIntersections[] = [1.0, 1.0];
            }
        } elseif (Misctools::isclose($d, $r0 + $r1, 0.0, 1e-6)) {
            $point = $p0->add($p1->sub($p0)->mul($r0 / $d));
            $possibleIntersections[] = [$this->pointToT($point), $other->pointToT($point)];
        } elseif (Misctools::isclose($d, abs($r0 - $r1), 0.0, 1e-6)) {
            $lineStart = $p0;
            $lineEnd = $p1;
            $littleRadius = $r0;
            if ($r0 > $r1) {
                $lineStart = $p1;
                $lineEnd = $p0;
                $littleRadius = $r1;
            }
            $point = $lineStart->add($lineEnd->sub($lineStart)->mul(-$littleRadius / $d));
            $possibleIntersections[] = [$this->pointToT($point), $other->pointToT($point)];
        } else {
            $a = (($r0 ** 2.0) - ($r1 ** 2.0) + ($d ** 2.0)) / (2.0 * $d);
            $h = sqrt(($r0 ** 2.0) - ($a ** 2.0));
            $p2 = $p0->add($p1->sub($p0)->mul($a / $d));
            $x30 = $p2->real + ($h * ($p1->imag - $p0->imag) / $d);
            $x31 = $p2->real - ($h * ($p1->imag - $p0->imag) / $d);
            $y30 = $p2->imag - ($h * ($p1->real - $p0->real) / $d);
            $y31 = $p2->imag + ($h * ($p1->real - $p0->real) / $d);
            $p30 = Complex::of($x30, $y30);
            $p31 = Complex::of($x31, $y31);
            $possibleIntersections[] = [$this->pointToT($p30), $other->pointToT($p30)];
            $possibleIntersections[] = [$this->pointToT($p31), $other->pointToT($p31)];
        }

        $intersections = [];
        foreach ($possibleIntersections as $pair) {
            [$selfT, $otherT] = $pair;
            if ($selfT === null || $selfT < 0.0 || $selfT > 1.0) {
                continue;
            }
            if ($otherT === null || $otherT < 0.0 || $otherT > 1.0) {
                continue;
            }
            if (!Misctools::isclose($this->point($selfT), $other->point($otherT), 0.0, 1e-6)) {
                continue;
            }
            $intersections[] = [$selfT, $otherT];
        }

        return $intersections;
    }

    /** Upstream's ad hoc fix for redundant subdivision solutions. */
    private function deduplicateIntersections(array $intersections, self $other): array
    {
        usort($intersections, function (array $left, array $right) use ($other): int {
            $distanceLeft = $this->point($left[0])->sub($other->point($left[1]))->abs();
            $distanceRight = $this->point($right[0])->sub($other->point($right[1]))->abs();

            return $distanceLeft <=> $distanceRight;
        });
        $count = count($intersections);
        for ($index = 1; $index < $count - 1; ++$index) {
            if (abs($intersections[$index][0] - $intersections[$index + 1][0])
                < abs($intersections[$index][0] - $intersections[0][0])) {
                return [$intersections[0], $intersections[$index]];
            }
        }

        return [$intersections[0], $intersections[$count - 1]];
    }

    /**
     * Direct port of bezier_intersections() with Arc support (split/bbox),
     * used for the general arc-vs-arc fallback.
     *
     * @return list<array{float, float}>
     */
    private function intersectArcsBySubdivision(self $other, float $longerLength, float $tol, float $tolDeC): array
    {
        $maxIterations = (int) ceil(1.0 - log($tolDeC / $longerLength) / log(2.0));
        $pairList = [[$this, $other, 0.5, 0.5]];
        $intersections = [];
        $approximatePoints = new ApproxSolutionSet($tol);
        $iteration = 0;

        while ($pairList !== [] && $iteration < $maxIterations) {
            $newPairs = [];
            $delta = 0.5 ** ($iteration + 2);
            foreach ($pairList as $pair) {
                [$segment1, $segment2, $t1, $t2] = $pair;
                $box1 = $segment1->bbox();
                $box2 = $segment2->bbox();
                if (!Bezier::boxesIntersect($box1, $box2)) {
                    continue;
                }
                if (Bezier::boxArea(...$box1) < $tolDeC && Bezier::boxArea(...$box2) < $tolDeC) {
                    $point = $this->point($t1);
                    if (!$approximatePoints->contains($point)) {
                        $approximatePoints->appadd($point);
                        $intersections[] = [$t1, $t2];
                    }
                    foreach ($pairList as $otherIndex => $otherPair) {
                        if ($segment1 === $otherPair[0] || $segment2 === $otherPair[1]
                            || $segment1 === $otherPair[1] || $segment2 === $otherPair[0]) {
                            unset($pairList[$otherIndex]);
                        }
                    }
                } else {
                    [$first1, $second1] = $segment1->split(0.5);
                    [$first2, $second2] = $segment2->split(0.5);
                    $newPairs[] = [$first1, $first2, $t1 - $delta, $t2 - $delta];
                    $newPairs[] = [$first1, $second2, $t1 - $delta, $t2 + $delta];
                    $newPairs[] = [$second1, $first2, $t1 + $delta, $t2 - $delta];
                    $newPairs[] = [$second1, $second2, $t1 + $delta, $t2 + $delta];
                }
            }
            $pairList = array_values($newPairs);
            ++$iteration;
        }

        return $intersections;
    }

    private function isLineSegment(SegmentInterface $segment): bool
    {
        try {
            $shortName = (new ReflectionClass($segment))->getShortName();
        } catch (ReflectionException) {
            return false;
        }
        if ($shortName === 'Line') {
            return true;
        }

        return property_exists($segment, 'start') && property_exists($segment, 'end')
            && method_exists($segment, 'bpoints') && count($segment->bpoints()) === 2;
    }

    private function otherPointToT(SegmentInterface $segment, Complex $point): ?float
    {
        if (method_exists($segment, 'pointToT')) {
            $t = $segment->pointToT($point);

            return $t === null ? null : (float) $t;
        }
        if (method_exists($segment, 'poly')) {
            $poly = $segment->poly();
            if (!$poly instanceof Polynomial) {
                $poly = new Polynomial($poly);
            }
            $coefficients = $poly->coefficients();
            $last = count($coefficients) - 1;
            $p0 = $coefficients[$last] ?? Complex::of(0.0);
            $p1 = $coefficients[$last - 1] ?? Complex::of(1.0);
            $t = $point->sub($p0)->div($p1);
            if (Misctools::isclose($t->imag, 0.0) && $t->real >= 0.0 && $t->real <= 1.0) {
                return $t->real;
            }
        }

        return null;
    }

    private function segmentHash(): string
    {
        return md5(serialize([
            $this->start->toArray(),
            $this->radius->toArray(),
            $this->rotation,
            $this->large_arc,
            $this->sweep,
            $this->end->toArray(),
            $this->center->toArray(),
            $this->theta,
            $this->delta,
            $this->autoscale_radius,
        ]));
    }

    private static function clip(float $value, float $lower, float $upper): float
    {
        return max($lower, min($upper, $value));
    }

    /** Python's float % operator (fmod adjusted to the divisor's sign). */
    private static function pythonMod(float $value, float $divisor): float
    {
        $remainder = fmod($value, $divisor);

        return $remainder < 0.0 ? $remainder + $divisor : $remainder;
    }

    private static function formatBool(bool $value): string
    {
        return $value ? 'True' : 'False';
    }

    private static function formatFloat(float $value): string
    {
        $formatted = sprintf('%.15g', $value);

        return $formatted === '-0' ? '0' : $formatted;
    }
}
