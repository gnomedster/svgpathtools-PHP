<?php

declare(strict_types=1);

namespace SvgPathTools\Tools;

use InvalidArgumentException;
use RuntimeException;
use SvgPathTools\Geometry\CubicBezier;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\SegmentInterface;

/** Path smoothing tools ported from svgpathtools/smoothing.py. */
final class Smoothing
{
    public static function isDifferentiable(Path $path, float $tolerance = 1e-8): bool
    {
        $count = count($path);
        if ($count === 0) {
            return true;
        }
        for ($index = 0; $index < $count; ++$index) {
            $u = $path[(($index - 1) + $count) % $count]->unitTangent(1.0);
            $v = $path[$index]->unitTangent(0.0);
            $dot = $u->real * $v->real + $u->imag * $v->imag;
            if (abs($dot - 1.0) > $tolerance) {
                return false;
            }
        }

        return true;
    }

    /** @return list<int> */
    public static function kinks(Path $path, float $tolerance = 1e-8): array
    {
        $kinks = [];
        $count = count($path);
        for ($index = 0; $index < $count; ++$index) {
            if ($index === 0 && !$path->isClosed()) {
                continue;
            }
            $flag = false;
            try {
                $u = $path[(($index - 1) + $count) % $count]->unitTangent(1.0);
                $v = $path[$index]->unitTangent(0.0);
                $dot = $u->real * $v->real + $u->imag * $v->imag;
            } catch (\Throwable) {
                $flag = true;
                $dot = 0.0;
            }
            if ($flag || abs($dot - 1.0) > $tolerance) {
                $kinks[] = $index;
            }
        }

        return $kinks;
    }

    /**
     * @return array{SegmentInterface, list<SegmentInterface>, SegmentInterface}
     */
    public static function smoothedJoint(SegmentInterface $segment0, SegmentInterface $segment1, float $maxJointSize = 3.0, float $tightness = 1.99): array
    {
        if (!$segment0->end->equals($segment1->start)) {
            throw new InvalidArgumentException('seg0.end must equal seg1.start.');
        }
        if ($maxJointSize <= 0.0 || $tightness <= 0.0 || $tightness >= 2.0) {
            throw new InvalidArgumentException('Invalid smoothing parameters.');
        }

        $q = $segment0->end;
        try {
            $v = $segment0->unitTangent(1.0);
        } catch (\Throwable) {
            $v = $segment0->unitTangent(1.0 - 1e-4);
        }
        try {
            $w = $segment1->unitTangent(0.0);
        } catch (\Throwable) {
            $w = $segment1->unitTangent(1e-4);
        }

        $maxA = $maxJointSize / 2.0;
        $a = min($maxA, min($segment1->length(), $segment0->length()) / 20.0);

        if ($segment0 instanceof Line && $segment1 instanceof Line) {
            $b = (2.0 - $tightness) * $a;
            $elbow = new CubicBezier(
                $q->sub($v->mul($a)),
                $q->sub($v->mul($a - $b / 3.0)),
                $q->add($w->mul($a - $b / 3.0)),
                $q->add($w->mul($a))
            );

            return [new Line($segment0->start, $elbow->start), [$elbow], new Line($elbow->end, $segment1->end)];
        }

        if ($segment0 instanceof Line) {
            $b = (4.0 - $tightness) * $a;
            $elbow = new CubicBezier(
                $q->sub($v->mul($a)),
                $q->add($v->mul($b / 3.0 - $a)),
                $q->sub($w->mul($b / 3.0)),
                $q
            );

            return [new Line($segment0->start, $elbow->start), [$elbow], $segment1];
        }

        if ($segment1 instanceof Line) {
            [$reversed1Trimmed, $reversedElbow, $reversed0] = self::smoothedJoint(
                $segment1->reversed(),
                $segment0->reversed(),
                $maxJointSize,
                $tightness
            );

            return [$segment0, [$reversedElbow[0]->reversed()], $reversed1Trimmed->reversed()];
        }

        $t0 = $segment0->ilength($segment0->length() - $a / 2.0);
        $t1 = $segment1->ilength($a / 2.0);
        $segment0Trimmed = $segment0->cropped(0.0, $t0);
        $segment1Trimmed = $segment1->cropped($t1, 1.0);
        $segment0Line = new Line($segment0Trimmed->end, $q);
        $segment1Line = new Line($q, $segment1Trimmed->start);

        [, $elbow0, $segment0LineTrimmed] = self::smoothedJoint($segment0Trimmed, $segment0Line, $maxJointSize, $tightness);
        [$segment1LineTrimmed, $elbow1] = self::smoothedJoint($segment1Line, $segment1Trimmed, $maxJointSize, $tightness);
        [, $elbowQ, $segment1LineTrimmed] = self::smoothedJoint($segment0LineTrimmed, $segment1LineTrimmed, $maxJointSize, $tightness);

        $elbow = array_merge($elbow0, [$segment0LineTrimmed], $elbowQ, [$segment1LineTrimmed], $elbow1);

        return [$segment0Trimmed, $elbow, $segment1Trimmed];
    }

    public static function smoothedPath(Path $path, float $maxJointSize = 3.0, float $tightness = 1.99, bool $ignoreUnfixableKinks = false): Path
    {
        $count = count($path);
        if ($count === 1) {
            return $path;
        }
        if (!$path->isContinuous()) {
            throw new RuntimeException('Path must be continuous.');
        }

        $sharpKinks = [];
        $newPath = [$path[0]];
        for ($index = 0; $index < $count; ++$index) {
            if ($index === $count - 1) {
                if (!$path->isClosed()) {
                    continue;
                }
                $segment1 = $newPath[0];
            } else {
                $segment1 = $path[$index + 1];
            }
            $segment0 = $newPath[count($newPath) - 1];

            $flag = false;
            try {
                $tangent0 = $segment0->unitTangent(1.0);
                $tangent1 = $segment1->unitTangent(0.0);
            } catch (\Throwable) {
                $flag = true;
                $tangent0 = null;
                $tangent1 = null;
            }

            if (!$flag && Misctools::isclose($tangent0, $tangent1)) {
                if ($index !== $count - 1) {
                    $newPath[] = $segment1;
                }
                continue;
            }

            $kinkIndex = ($index + 1) % $count;
            if (!$flag && Misctools::isclose($tangent0->neg(), $tangent1)) {
                $newPath[] = $segment1;
                $sharpKinks[] = $kinkIndex;
            } else {
                [$newSegment0, $elbowSegments, $newSegment1] = self::smoothedJoint($segment0, $segment1, $maxJointSize, $tightness);
                $newPath[count($newPath) - 1] = $newSegment0;
                foreach ($elbowSegments as $elbow) {
                    $newPath[] = $elbow;
                }
                if ($index === $count - 1) {
                    $newPath[0] = $newSegment1;
                } else {
                    $newPath[] = $newSegment1;
                }
            }
        }

        if ($sharpKinks !== [] && !$ignoreUnfixableKinks) {
            $nodes = array_map(static fn (int $kinkIndex) => $path[$kinkIndex]->start, $sharpKinks);
            $message = sprintf(
                "\n%d kinks have been detected that cannot be smoothed. "
                . "To ignore these kinks and fix all others, run this function again with "
                . "the third argument 'ignoreUnfixableKinks=true'. The locations of the "
                . "unfixable kinks are at the beginnings of segments: %s",
                count($sharpKinks),
                implode(', ', $sharpKinks)
            );
            if (class_exists(\SvgPathTools\Io\Paths2Svg::class)) {
                \SvgPathTools\Io\Paths2Svg::disvg($path, nodes: $nodes);
            }
            throw new RuntimeException($message);
        }

        return new Path($newPath);
    }
}
