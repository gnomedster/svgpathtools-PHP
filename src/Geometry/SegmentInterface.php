<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use SvgPathTools\Math\Complex;

/** Common contract for Line, QuadraticBezier, CubicBezier and Arc. */
interface SegmentInterface
{
    public function point(float $t): Complex;

    /** @param array<float> $ts @return list<Complex> */
    public function points(array $ts): array;

    public function length(float $t0 = 0.0, float $t1 = 1.0, ?float $error = null, ?int $minDepth = null): float;

    public function ilength(float $s, ?float $sTol = null, ?int $maxIterations = null, ?float $error = null, ?int $minDepth = null): float;

    public function derivative(float $t, int $order = 1): Complex;

    public function unitTangent(float $t): Complex;

    public function normal(float $t): Complex;

    public function curvature(float $t): float;

    /** @return list<array{float, float}> */
    public function intersect(SegmentInterface $otherSegment, ?float $tol = null): array;

    /** @return array{float, float, float, float} */
    public function bbox(): array;

    /** @return array{SegmentInterface, SegmentInterface} */
    public function split(float $t): array;

    public function cropped(float $t0, float $t1): self;

    /** @return array{array{float, float}, array{float, float}} */
    public function radialrange(Complex $origin, bool $returnAllGlobalExtrema = false): array;

    public function rotated(float $degrees, ?Complex $origin = null): self;

    public function translated(Complex $vector): self;

    public function scaled(float $sx, ?float $sy = null, ?Complex $origin = null): self;

    public function joinsSmoothlyWith(SegmentInterface $previous, bool $withRespectToParameterization = false): bool;
}
