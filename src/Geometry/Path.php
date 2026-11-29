<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

use ArrayAccess;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use RuntimeException;
use SvgPathTools\Exception\BugException;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Constants;
use SvgPathTools\Math\Polynomial;
use SvgPathTools\Tools\Misctools;
use Traversable;

/**
 * Ordered collection of path segments, ported from svgpathtools/path.py.
 * Implements ArrayAccess / IteratorAggregate / Countable to mirror Python's
 * MutableSequence behaviour.
 */
final class Path implements ArrayAccess, IteratorAggregate, Countable
{
    private const COMMANDS = 'MmZzLlHhVvCcSsQqTtAa';
    private const UPPERCASE = 'MZLHVCSQTA';
    private const COMMAND_NUM_ARGS = ['M' => 2, 'L' => 2, 'H' => 1, 'V' => 1, 'C' => 6, 'S' => 4, 'Q' => 4, 'T' => 2, 'A' => 7, 'Z' => 0];
    private const FLOAT_PATTERN = '[-+]?[0-9]*\.?[0-9]+(?:[eE][-+]?[0-9]+)?';
    private const ARC_FLAG_PATTERN = '[01]';

    /** @var list<SegmentInterface> */
    private array $segments = [];
    private ?float $length = null;
    /** @var list<float>|null */
    private ?array $normalizedLengths = null;
    private bool $closed = false;
    private ?Complex $start = null;
    private ?Complex $end = null;

    public mixed $element = null;
    public mixed $transform = null;
    public mixed $meta = null;
    public mixed $treeElement = null;

    /**
     * @param iterable<SegmentInterface> $segments
     */
    public function __construct(iterable $segments = [], ?Complex $currentPosition = null, mixed $treeElement = null, ?bool $closed = null)
    {
        foreach ($segments as $segment) {
            if (!$segment instanceof SegmentInterface) {
                throw new InvalidArgumentException('A Path may only contain path segments.');
            }
            $this->segments[] = $segment;
        }
        if ($treeElement !== null) {
            $this->treeElement = $treeElement;
        }
        if ($closed !== null) {
            $this->setClosed($closed);
        }
        $this->refreshEndpoints();
    }

    public static function parse(string $pathDefinition, ?Complex $currentPosition = null, mixed $treeElement = null): self
    {
        $path = new self([], $currentPosition, $treeElement);
        $path->parsePathDefinition($pathDefinition, $currentPosition ?? new Complex());

        return $path;
    }

    public static function fromSegments(SegmentInterface ...$segments): self
    {
        return new self($segments);
    }

    public function getStart(): ?Complex
    {
        return $this->start ?? ($this->segments === [] ? null : $this->segments[0]->start);
    }

    public function setStart(Complex $point): void
    {
        $this->start = $point;
        if ($this->segments !== []) {
            $this->segments[0]->start = $point;
        }
        $this->length = null;
    }

    public function getEnd(): ?Complex
    {
        return $this->end ?? ($this->segments === [] ? null : $this->segments[count($this->segments) - 1]->end);
    }

    public function setEnd(Complex $point): void
    {
        $this->end = $point;
        if ($this->segments !== []) {
            $this->segments[count($this->segments) - 1]->end = $point;
        }
        $this->length = null;
    }

    public function getClosed(): bool
    {
        return $this->closed && $this->isClosable();
    }

    public function setClosed(bool $value): void
    {
        if ($value && !$this->isClosable()) {
            throw new InvalidArgumentException('End does not coincide with a segment start.');
        }
        $this->closed = $value;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'start' => $this->getStart(),
            'end' => $this->getEnd(),
            'closed' => $this->getClosed(),
            default => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'start' => $this->setStart(Complex::coerce($value)),
            'end' => $this->setEnd(Complex::coerce($value)),
            'closed' => $this->setClosed((bool) $value),
            default => null,
        };
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->segments[$offset]);
    }

    public function offsetGet(mixed $offset): SegmentInterface
    {
        return $this->segments[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (!$value instanceof SegmentInterface) {
            throw new InvalidArgumentException('A Path may only contain path segments.');
        }
        if ($offset === null) {
            $this->segments[] = $value;
        } else {
            $this->segments[$offset] = $value;
        }
        $this->invalidateLength();
        $this->refreshEndpoints();
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->segments[$offset]);
        $this->segments = array_values($this->segments);
        $this->invalidateLength();
        $this->refreshEndpoints();
    }

    public function getIterator(): Traversable
    {
        return new \ArrayIterator($this->segments);
    }

    public function count(): int
    {
        return count($this->segments);
    }

    /** @return list<SegmentInterface> */
    public function segments(): array
    {
        return $this->segments;
    }

    public function reversed(): self
    {
        $segments = array_map(static fn (SegmentInterface $segment): SegmentInterface => $segment->reversed(), $this->segments);
        $segments = array_reverse($segments);

        return new self($segments);
    }

    public function __toString(): string
    {
        $parts = array_map(static fn (SegmentInterface $segment): string => (string) $segment, $this->segments);

        return 'Path(' . implode(",\n     ", $parts) . ')';
    }

    public function equals(self $other): bool
    {
        if (count($this->segments) !== count($other->segments)) {
            return false;
        }
        foreach ($this->segments as $index => $segment) {
            if (!$segment->equals($other->segments[$index])) {
                return false;
            }
        }

        return true;
    }

    private function calculateLengths(?float $error = null, ?int $minDepth = null): void
    {
        if ($this->length !== null) {
            return;
        }
        $error ??= Constants::LENGTH_ERROR;
        $minDepth ??= Constants::LENGTH_MIN_DEPTH;
        $lengths = [];
        foreach ($this->segments as $segment) {
            $lengths[] = $segment->length(error: $error, minDepth: $minDepth);
        }
        $total = array_sum($lengths);
        $this->length = $total;
        $this->normalizedLengths = $total === 0.0
            ? $lengths
            : array_map(static fn (float $length): float => $length / $total, $lengths);
    }

    public function point(float $position): Complex
    {
        if ($this->segments === []) {
            throw new RuntimeException('This path contains no segments!');
        }
        if ($position === 0.0) {
            return $this->segments[0]->start;
        }
        if ($position === 1.0) {
            return $this->segments[count($this->segments) - 1]->end;
        }

        $this->calculateLengths();
        $segmentStart = 0.0;
        foreach ($this->segments as $index => $segment) {
            $segmentEnd = $segmentStart + $this->normalizedLengths[$index];
            if ($segmentEnd >= $position) {
                $denominator = $segmentEnd - $segmentStart;

                return $segment->point($denominator > 0.0 ? ($position - $segmentStart) / $denominator : 0.0);
            }
            $segmentStart = $segmentEnd;
        }

        throw new RuntimeException("Could not compute Path.point({$position}).");
    }

    public function length(float $t0 = 0.0, float $t1 = 1.0, ?float $error = null, ?int $minDepth = null): float
    {
        $this->calculateLengths($error, $minDepth);
        if ($t0 === 0.0 && $t1 === 1.0) {
            return $this->length;
        }
        if (count($this->segments) === 1) {
            return $this->segments[0]->length($t0, $t1, $error, $minDepth);
        }

        [$index0, $local0] = $this->tToSegment($t0);
        [$index1, $local1] = $this->tToSegment($t1);
        if ($index0 === $index1) {
            return $this->segments[$index0]->length($local0, $local1, $error, $minDepth);
        }

        $total = $this->segments[$index0]->length($local0, 1.0, $error, $minDepth);
        for ($index = $index0 + 1; $index < $index1; ++$index) {
            $total += $this->segments[$index]->length(error: $error, minDepth: $minDepth);
        }

        return $total + $this->segments[$index1]->length(0.0, $local1, $error, $minDepth);
    }

    public function ilength(float $s, ?float $sTolerance = null, ?int $maxIterations = null, ?float $error = null, ?int $minDepth = null): float
    {
        return SegmentTools::invArclength($this, $s, $sTolerance, $maxIterations, $error, $minDepth);
    }

    public function isContinuous(): bool
    {
        for ($index = 0; $index < count($this->segments) - 1; ++$index) {
            if (!$this->segments[$index]->end->equals($this->segments[$index + 1]->start)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<self> */
    public function continuousSubpaths(): array
    {
        $subpaths = [];
        $start = 0;
        $count = count($this->segments);
        for ($index = 0; $index < $count - 1; ++$index) {
            if (!$this->segments[$index]->end->equals($this->segments[($index + 1) % $count]->start)) {
                $subpaths[] = new self(array_slice($this->segments, $start, $index + 1 - $start));
                $start = $index + 1;
            }
        }
        $subpaths[] = new self(array_slice($this->segments, $start));

        return $subpaths;
    }

    public function isClosed(): bool
    {
        if ($this->segments === [] || !$this->isContinuous()) {
            return false;
        }

        return $this->getStart()?->equals($this->getEnd() ?? new Complex(INF, INF)) ?? false;
    }

    public function isClosedAc(): bool
    {
        return $this->segments !== [] && $this->getStart()?->equals($this->getEnd() ?? new Complex(INF, INF)) === true;
    }

    public function isClosable(): bool
    {
        if ($this->segments === []) {
            return true;
        }
        $end = $this->segments[count($this->segments) - 1]->end;
        foreach ($this->segments as $segment) {
            if ($segment->start->equals($end)) {
                return true;
            }
        }

        return false;
    }

    public function d(bool $useSmoothCommands = false, bool $useClosedAttribute = false, bool $relative = false): string
    {
        if ($this->segments === []) {
            return '';
        }
        if ($useClosedAttribute) {
            $selfClosed = $this->isContinuous() && $this->isClosed();
            $segments = $selfClosed ? array_slice($this->segments, 0, -1) : $this->segments;
        } else {
            $selfClosed = false;
            $segments = $this->segments;
        }

        $currentPosition = null;
        $parts = [];
        $previousSegment = null;
        $end = $this->segments[count($this->segments) - 1]->end;

        foreach ($segments as $segment) {
            $segmentStart = $segment->start;
            if ($currentPosition === null || !$currentPosition->equals($segmentStart)
                || ($selfClosed && $segmentStart->equals($end) && $useClosedAttribute)
            ) {
                $mapped = $relative && $currentPosition !== null ? $segmentStart->sub($currentPosition) : $segmentStart;
                $parts[] = 'M ' . self::formatNumber($mapped->real) . ',' . self::formatNumber($mapped->imag);
            }

            if ($segment instanceof Line) {
                $mapped = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                $parts[] = 'L ' . self::formatNumber($mapped->real) . ',' . self::formatNumber($mapped->imag);
            } elseif ($segment instanceof CubicBezier) {
                if ($useSmoothCommands && method_exists($segment, 'isSmoothFrom') && $segment->isSmoothFrom($previousSegment, false)) {
                    $control2 = $relative ? $segment->control2->sub($segmentStart) : $segment->control2;
                    $mappedEnd = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                    $parts[] = sprintf(
                        'S %s,%s %s,%s',
                        self::formatNumber($control2->real), self::formatNumber($control2->imag),
                        self::formatNumber($mappedEnd->real), self::formatNumber($mappedEnd->imag)
                    );
                } else {
                    $control1 = $relative ? $segment->control1->sub($segmentStart) : $segment->control1;
                    $control2 = $relative ? $segment->control2->sub($segmentStart) : $segment->control2;
                    $mappedEnd = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                    $parts[] = sprintf(
                        'C %s,%s %s,%s %s,%s',
                        self::formatNumber($control1->real), self::formatNumber($control1->imag),
                        self::formatNumber($control2->real), self::formatNumber($control2->imag),
                        self::formatNumber($mappedEnd->real), self::formatNumber($mappedEnd->imag)
                    );
                }
            } elseif ($segment instanceof QuadraticBezier) {
                if ($useSmoothCommands && method_exists($segment, 'isSmoothFrom') && $segment->isSmoothFrom($previousSegment, false)) {
                    $mappedEnd = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                    $parts[] = 'T ' . self::formatNumber($mappedEnd->real) . ',' . self::formatNumber($mappedEnd->imag);
                } else {
                    $control = $relative ? $segment->control->sub($segmentStart) : $segment->control;
                    $mappedEnd = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                    $parts[] = sprintf(
                        'Q %s,%s %s,%s',
                        self::formatNumber($control->real), self::formatNumber($control->imag),
                        self::formatNumber($mappedEnd->real), self::formatNumber($mappedEnd->imag)
                    );
                }
            } elseif ($segment instanceof Arc) {
                $mappedEnd = $relative ? $segment->end->sub($segmentStart) : $segment->end;
                $parts[] = sprintf(
                    'A %s,%s %s %d,%d %s,%s',
                    self::formatNumber($segment->radius->real), self::formatNumber($segment->radius->imag),
                    self::formatNumber($segment->rotation), (int) $segment->large_arc, (int) $segment->sweep,
                    self::formatNumber($mappedEnd->real), self::formatNumber($mappedEnd->imag)
                );
            }

            $currentPosition = $segment->end;
            $previousSegment = $segment;
        }

        if ($selfClosed) {
            $parts[] = 'Z';
        }

        $result = implode(' ', $parts);

        return $relative ? strtolower($result) : $result;
    }

    /** @return array{int, float} */
    public function tToSegment(float $position): array
    {
        if ($position === 1.0) {
            return [count($this->segments) - 1, 1.0];
        }
        if ($position === 0.0) {
            return [0, 0.0];
        }
        $this->calculateLengths();
        $start = 0.0;
        foreach ($this->normalizedLengths as $index => $length) {
            $end = $start + $length;
            if ($end >= $position) {
                return [$index, $length > 0.0 ? ($position - $start) / $length : 0.0];
            }
            $start = $end;
        }

        if ($position < 0.0 || $position > 1.0) {
            throw new InvalidArgumentException('T must be in [0, 1].');
        }
        throw new BugException();
    }

    public function segmentToT(SegmentInterface|int $segment, float $t): float
    {
        $this->calculateLengths();
        if (is_int($segment)) {
            $index = $segment;
        } else {
            $index = array_search($segment, $this->segments, true);
            if ($index === false) {
                throw new InvalidArgumentException('Segment is not part of this path.');
            }
        }
        $start = array_sum(array_slice($this->normalizedLengths, 0, $index));
        $end = $start + $this->normalizedLengths[$index];

        return ($end - $start) * $t + $start;
    }

    public function derivative(float $position, int $order = 1): Complex
    {
        [$index, $t] = $this->tToSegment($position);
        $segment = $this->segments[$index];

        return $segment->derivative($t, $order)->div($segment->length() ** $order);
    }

    public function unitTangent(float $position): Complex
    {
        [$index, $t] = $this->tToSegment($position);

        return $this->segments[$index]->unitTangent($t);
    }

    public function normal(float $position): Complex
    {
        return $this->unitTangent($position)->mul(new Complex(0.0, -1.0));
    }

    public function curvature(float $position): float
    {
        [$index, $t] = $this->tToSegment($position);
        $segment = $this->segments[$index];
        $count = count($this->segments);
        if (Misctools::isclose($t, 0.0) && ($index !== 0 || $this->isClosed())) {
            $previous = $this->segments[(($index - 1) + $count) % $count];
            if (!$segment->joinsSmoothlyWith($previous)) {
                return INF;
            }
        } elseif (Misctools::isclose($t, 1.0) && ($index !== $count - 1 || $this->isClosed())) {
            $next = $this->segments[($index + 1) % $count];
            if (!$next->joinsSmoothlyWith($segment)) {
                return INF;
            }
        }
        $first = $this->derivative($position);
        $second = $this->derivative($position, 2);
        $denominator = $first->abs() ** 3;

        return $denominator > 0.0 ? abs($first->real * $second->imag - $first->imag * $second->real) / $denominator : INF;
    }

    public function area(float $chordLength = 1e-4): float
    {
        if (!$this->isClosed()) {
            throw new RuntimeException('Area requires a closed path.');
        }
        $approximation = [];
        foreach ($this->segments as $segment) {
            if ($segment instanceof Arc) {
                $numberOfLines = max(1, (int) ceil($segment->length() / $chordLength));
                $points = [];
                for ($index = 0; $index <= $numberOfLines; ++$index) {
                    $points[] = $segment->point($index / $numberOfLines);
                }
                for ($index = 0; $index < $numberOfLines; ++$index) {
                    $approximation[] = new Line($points[$index], $points[$index + 1]);
                }
            } else {
                $approximation[] = $segment;
            }
        }

        $area = 0.0;
        foreach ($approximation as $segment) {
            if (!method_exists($segment, 'poly')) {
                continue;
            }
            $polynomial = $segment->poly();
            $integral = $polynomial->realPart()->mul($polynomial->imagPart()->derivative())->integral();
            $area += ($integral(new Complex(1.0)))->sub($integral(new Complex(0.0)))->real;
        }

        return $area;
    }

    public function intersect(Path|SegmentInterface $otherCurve, bool $justOneMode = false, float $tol = 1e-12): array
    {
        $other = $otherCurve instanceof self ? $otherCurve : new self([$otherCurve]);
        if ($this->equals($other)) {
            throw new RuntimeException('Cannot intersect a path with itself.');
        }

        $intersections = [];
        foreach ($this->segments as $segment1) {
            foreach ($other->segments as $segment2) {
                if ($justOneMode && $intersections !== []) {
                    return $intersections[0];
                }
                foreach ($segment1->intersect($segment2, $tol) as [$t1, $t2]) {
                    $intersections[] = [
                        [$this->segmentToT($segment1, $t1), $segment1, $t1],
                        [$other->segmentToT($segment2, $t2), $segment2, $t2],
                    ];
                }
            }
        }

        if ($justOneMode && $intersections !== []) {
            return $intersections[0];
        }

        if ($intersections !== []) {
            $points = [];
            foreach ($intersections as $intersection) {
                $points[] = $intersection[0][1]->point($intersection[0][2]);
            }
            $remove = [];
            for ($first = 0; $first < count($points); ++$first) {
                for ($second = $first + 1; $second < count($points); ++$second) {
                    if ($points[$first]->sub($points[$second])->abs() < $tol) {
                        $remove[$second] = true;
                    }
                }
            }
            $intersections = array_values(array_filter(
                $intersections,
                static fn (array $intersection, int $index): bool => !isset($remove[$index]),
                ARRAY_FILTER_USE_BOTH
            ));
        }

        return $intersections;
    }

    /** @return array{float, float, float, float} */
    public function bbox(): array
    {
        if ($this->segments === []) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $boxes = array_map(static fn (SegmentInterface $segment): array => $segment->bbox(), $this->segments);

        return [
            min(array_column($boxes, 0)),
            max(array_column($boxes, 1)),
            min(array_column($boxes, 2)),
            max(array_column($boxes, 3)),
        ];
    }

    public function cropped(float $t0, float $t1): self
    {
        if ($t0 < 0.0 || $t0 > 1.0 || $t1 < 0.0 || $t1 > 1.0 || $t0 === $t1 || ($t0 === 1.0 && $t1 === 0.0)) {
            throw new InvalidArgumentException('Invalid crop parameters.');
        }
        if ($t0 === 1.0 && $t1 > 0.0 && $t1 < 1.0 && $this->isClosed()) {
            return $this->cropped(0.0, $t1);
        }

        $count = count($this->segments);
        if ($t1 === 1.0) {
            $segment1 = $this->segments[$count - 1];
            $local1 = 1.0;
            $index1 = $count - 1;
        } else {
            [$index1, $local1] = $this->tToSegment($t1);
            $segment1 = $this->segments[$index1];
            if (Misctools::isclose($local1, 0.0)) {
                $index1 = (($index1 - 1) + $count) % $count;
                $segment1 = $this->segments[$index1];
                $local1 = 1.0;
            }
        }
        if ($t0 === 0.0) {
            $segment0 = $this->segments[0];
            $local0 = 0.0;
            $index0 = 0;
        } else {
            [$index0, $local0] = $this->tToSegment($t0);
            $segment0 = $this->segments[$index0];
            if (Misctools::isclose($local0, 1.0)) {
                $index0 = ($index0 + 1) % $count;
                $segment0 = $this->segments[$index0];
                $local0 = 0.0;
            }
        }

        if ($t0 < $t1 && $index0 === $index1) {
            return new self([$segment0->cropped($local0, $local1)]);
        }

        $segments = [$segment0->cropped($local0, 1.0)];
        if ($t1 < $t0) {
            if (!$this->isClosed()) {
                throw new InvalidArgumentException('This path is not closed, thus T0 must be less than T1.');
            }
            for ($index = $index0 + 1; $index < $count; ++$index) {
                $segments[] = $this->segments[$index];
            }
            for ($index = 0; $index < $index1; ++$index) {
                $segments[] = $this->segments[$index];
            }
        } else {
            for ($index = $index0 + 1; $index < $index1; ++$index) {
                $segments[] = $this->segments[$index];
            }
        }
        if ($local1 !== 0.0) {
            $segments[] = $segment1->cropped(0.0, $local1);
        }

        return new self($segments);
    }

    /** @return array{array{float, ?float, ?int}, array{float, ?float, ?int}} */
    public function radialrange(Complex $origin, bool $returnAllGlobalExtrema = false): array
    {
        if ($returnAllGlobalExtrema) {
            throw new RuntimeException('Returning all global extrema is not implemented.');
        }
        $minimum = [INF, null, null];
        $maximum = [0.0, null, null];
        foreach ($this->segments as $index => $segment) {
            [$segmentMin, $segmentMax] = $segment->radialrange($origin);
            if ($segmentMin[0] < $minimum[0]) {
                $minimum = [$segmentMin[0], $segmentMin[1], $index];
            }
            if ($segmentMax[0] > $maximum[0]) {
                $maximum = [$segmentMax[0], $segmentMax[1], $index];
            }
        }

        return [$minimum, $maximum];
    }

    public function rotated(float $degrees, ?Complex $origin = null): self
    {
        return Transform::rotatePath($this, $degrees, $origin);
    }

    public function translated(Complex $vector): self
    {
        return Transform::translatePath($this, $vector);
    }

    public function scaled(float $sx, ?float $sy = null, ?Complex $origin = null): self
    {
        return Transform::scalePath($this, $sx, $sy, $origin ?? new Complex());
    }

    public function transformed(\SvgPathTools\Math\Matrix3 $matrix): self
    {
        return Transform::transformPath($this, $matrix);
    }

    /**
     * @return list<array{SegmentInterface, SegmentInterface}>
     */
    public function joints(): array
    {
        $joints = [];
        $count = count($this->segments);
        for ($index = 0; $index < $count; ++$index) {
            $joints[] = [$this->segments[$index], $this->segments[($index + 1) % $count]];
        }

        return $joints;
    }

    public function isContainedBy(self $other): bool
    {
        if (!$other->isClosed() || $this->equals($other)) {
            throw new InvalidArgumentException('Other must be a different closed path.');
        }
        if ($this->intersect($other, true) !== []) {
            return false;
        }
        $point = $this->point(0.0);
        [$xmin, $xmax, $ymin, $ymax] = $other->bbox();
        if ($point->real < $xmin || $point->real > $xmax || $point->imag < $ymin || $point->imag > $ymax) {
            return false;
        }
        $outside = new Complex($xmin - 1.0, $ymin - 1.0);

        return PathTools::pathEnclosesPoint($point, $outside, $other);
    }

    public function approximateArcsWithCubics(float $error = 0.1): void
    {
        $this->replaceArcs($error, true);
    }

    public function approximateArcsWithQuads(float $error = 0.1): void
    {
        $this->replaceArcs($error, false);
    }

    private function replaceArcs(float $error, bool $cubic): void
    {
        $sweepLimit = rad2deg(2.0 * M_PI * $error);
        for ($index = count($this->segments) - 1; $index >= 0; --$index) {
            $segment = $this->segments[$index];
            if (!$segment instanceof Arc) {
                continue;
            }
            $required = (int) ceil(abs($segment->delta) / $sweepLimit);
            $replacements = $cubic ? $segment->asCubicCurves($required) : $segment->asQuadCurves($required);
            array_splice($this->segments, $index, 1, $replacements);
        }
        $this->invalidateLength();
        $this->refreshEndpoints();
    }

    private function invalidateLength(): void
    {
        $this->length = null;
        $this->normalizedLengths = null;
    }

    private function refreshEndpoints(): void
    {
        if ($this->segments === []) {
            $this->start = null;
            $this->end = null;

            return;
        }
        $this->start = $this->segments[0]->start;
        $this->end = $this->segments[count($this->segments) - 1]->end;
    }

    /** @param list<string> $elements */
    private function parsePathDefinition(string $pathDefinition, Complex $currentPosition): void
    {
        $elements = $this->tokenizePath($pathDefinition);
        $elements = array_reverse($elements);
        $startPosition = null;
        $command = null;

        while ($elements !== []) {
            if (str_contains(self::COMMANDS, (string) $elements[count($elements) - 1])) {
                $lastCommand = $command;
                $command = array_pop($elements);
                $absolute = str_contains(self::UPPERCASE, $command);
                $command = strtoupper($command);
            } else {
                if ($command === null) {
                    throw new InvalidArgumentException('Unallowed implicit command in ' . $pathDefinition);
                }
                $lastCommand = $command;
            }

            if (count($elements) < self::COMMAND_NUM_ARGS[$command]) {
                throw new InvalidArgumentException("Invalid path string: command '{$command}' expects "
                    . self::COMMAND_NUM_ARGS[$command] . ' values but fewer remain in ' . $pathDefinition);
            }

            if ($command === 'M') {
                $position = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $currentPosition = $absolute ? $position : $currentPosition->add($position);
                $startPosition = $currentPosition;
                $command = 'L';
            } elseif ($command === 'Z') {
                if (!$currentPosition->equals($startPosition ?? $currentPosition)) {
                    $this->segments[] = new Line($currentPosition, $startPosition ?? $currentPosition);
                }
                $this->closed = true;
                $currentPosition = $startPosition ?? $currentPosition;
                $command = null;
            } elseif ($command === 'L') {
                $position = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $position = $position->add($currentPosition);
                }
                $this->segments[] = new Line($currentPosition, $position);
                $currentPosition = $position;
            } elseif ($command === 'H') {
                $x = (float) array_pop($elements);
                $position = new Complex($absolute ? $x : $currentPosition->real + $x, $currentPosition->imag);
                $this->segments[] = new Line($currentPosition, $position);
                $currentPosition = $position;
            } elseif ($command === 'V') {
                $y = (float) array_pop($elements);
                $position = new Complex($currentPosition->real, $absolute ? $y : $currentPosition->imag + $y);
                $this->segments[] = new Line($currentPosition, $position);
                $currentPosition = $position;
            } elseif ($command === 'C') {
                $control1 = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $control2 = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $end = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $control1 = $control1->add($currentPosition);
                    $control2 = $control2->add($currentPosition);
                    $end = $end->add($currentPosition);
                }
                $this->segments[] = new CubicBezier($currentPosition, $control1, $control2, $end);
                $currentPosition = $end;
            } elseif ($command === 'S') {
                if (!in_array($lastCommand, ['C', 'S'], true)) {
                    $control1 = $currentPosition;
                } else {
                    $previous = $this->segments[count($this->segments) - 1];
                    $control1 = $currentPosition->add($currentPosition)->sub($previous->control2);
                }
                $control2 = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $end = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $control2 = $control2->add($currentPosition);
                    $end = $end->add($currentPosition);
                }
                $this->segments[] = new CubicBezier($currentPosition, $control1, $control2, $end);
                $currentPosition = $end;
            } elseif ($command === 'Q') {
                $control = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $end = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $control = $control->add($currentPosition);
                    $end = $end->add($currentPosition);
                }
                $this->segments[] = new QuadraticBezier($currentPosition, $control, $end);
                $currentPosition = $end;
            } elseif ($command === 'T') {
                if (!in_array($lastCommand, ['Q', 'T'], true) || $this->segments === []) {
                    $control = $currentPosition;
                } else {
                    $previous = $this->segments[count($this->segments) - 1];
                    $control = $currentPosition->add($currentPosition)->sub($previous->control);
                }
                $end = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $end = $end->add($currentPosition);
                }
                $this->segments[] = new QuadraticBezier($currentPosition, $control, $end);
                $currentPosition = $end;
            } elseif ($command === 'A') {
                $radius = new Complex((float) array_pop($elements), (float) array_pop($elements));
                $rotation = (float) array_pop($elements);
                $largeArc = (bool) (float) array_pop($elements);
                $sweep = (bool) (float) array_pop($elements);
                $end = new Complex((float) array_pop($elements), (float) array_pop($elements));
                if (!$absolute) {
                    $end = $end->add($currentPosition);
                }
                if ($radius->real == 0.0 || $radius->imag == 0.0) {
                    trigger_error('Replacing degenerate (zero radius) Arc with a Line.', E_USER_WARNING);
                    $this->segments[] = new Line($currentPosition, $end);
                } else {
                    $this->segments[] = new Arc($currentPosition, $radius, $rotation, $largeArc, $sweep, $end);
                }
                $currentPosition = $end;
            }
        }
        $this->refreshEndpoints();
    }

    /** @return list<string> */
    private function tokenizePath(string $pathDefinition): array
    {
        $parts = preg_split('/([MmZzLlHhVvCcSsQqTtAa])/', $pathDefinition, -1, PREG_SPLIT_DELIM_CAPTURE);
        $command = null;
        $tokens = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (strlen($part) === 1 && str_contains(self::COMMANDS, $part)) {
                $command = $part;
                $tokens[] = $part;
                continue;
            }
            if ($command !== null && strtoupper($command) === 'A') {
                foreach (self::tokenizeArcArguments($part) as $token) {
                    $tokens[] = $token;
                }
            } elseif (preg_match_all('/' . self::FLOAT_PATTERN . '/', $part, $matches) > 0) {
                foreach ($matches[0] as $token) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    /** @return list<string> */
    private static function tokenizeArcArguments(string $chunk): array
    {
        $tokens = [];
        $position = 0;
        $field = 0;
        $length = strlen($chunk);
        $whiteSpace = ' \t\n\r\f\v,';

        while (true) {
            while ($position < $length && str_contains($whiteSpace, $chunk[$position])) {
                ++$position;
            }
            if ($position >= $length) {
                return $tokens;
            }
            $token = null;
            if ($field % 7 === 3 || $field % 7 === 4) {
                if ($chunk[$position] === '0' || $chunk[$position] === '1') {
                    $token = $chunk[$position];
                }
            }
            if ($token === null && preg_match('/' . self::FLOAT_PATTERN . '/A', $chunk, $matches, 0, $position) === 1) {
                $token = $matches[0];
            }
            if ($token === null) {
                return $tokens;
            }
            $tokens[] = $token;
            $position += strlen($token);
            ++$field;
        }
    }

    private static function formatNumber(float $value): string
    {
        $encoded = json_encode($value);

        return $encoded === false ? (string) $value : $encoded;
    }
}
