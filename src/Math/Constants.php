<?php

declare(strict_types=1);

namespace SvgPathTools\Math;

/**
 * Numeric constants mirrored from svgpathtools/constants.py and path.py.
 */
final class Constants
{
    public const FLOAT_EPSILON = 1e-12;

    public const LENGTH_MIN_DEPTH = 5;
    public const LENGTH_ERROR = 1e-12;

    public const ILENGTH_MIN_DEPTH = 5;
    public const ILENGTH_ERROR = 1e-12;
    public const ILENGTH_S_TOL = 1e-12;
    public const ILENGTH_MAXITS = 10000;

    public const CLOSED_WARNING_ON = true;
}
