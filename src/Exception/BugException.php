<?php

declare(strict_types=1);

namespace SvgPathTools\Exception;

use RuntimeException;

/** Mirrors the upstream BugException sentinel. */
final class BugException extends RuntimeException
{
    public function __construct(string $message = '')
    {
        parent::__construct($message !== '' ? $message : "This code should never be reached. You've found a bug. "
            . 'Please submit an issue to https://github.com/mathandy/svgpathtools/issues '
            . 'with an easily reproducible example.');
    }
}
