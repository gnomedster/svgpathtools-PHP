<?php

declare(strict_types=1);

namespace SvgPathTools\Geometry;

/** Pair of Bezier sub-curves used by the recursive intersection search. */
final class BPair
{
    /**
     * @param list<Complex> $bezier1
     * @param list<Complex> $bezier2
     */
    public function __construct(
        public readonly array $bezier1,
        public readonly array $bezier2,
        public readonly float $t1,
        public readonly float $t2
    ) {
    }
}
