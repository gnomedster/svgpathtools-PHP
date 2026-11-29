<?php

declare(strict_types=1);

namespace SvgPathTools\Tools;

use InvalidArgumentException;
use RuntimeException;
use SvgPathTools\Math\Complex;

/** Miscellaneous helpers ported from svgpathtools/misctools.py. */
final class Misctools
{
    /**
     * Convert a hex colour string to an RGB triple.
     *
     * @return array{int, int, int}
     */
    public static function hex2rgb(string $value): array
    {
        $value = ltrim($value, '#');
        $length = strlen($value);
        if ($length !== 3 && $length !== 6) {
            throw new InvalidArgumentException("Invalid hex colour: {$value}");
        }
        $step = intdiv($length, 3);
        $result = [];
        for ($index = 0; $index < $length; $index += $step) {
            $result[] = (int) hexdec(substr($value, $index, $step));
        }

        /** @var array{int, int, int} $result */
        return $result;
    }

    /**
     * Convert an RGB triple to an uppercase hex colour string.
     *
     * @param array{int, int, int} $rgb
     */
    public static function rgb2hex(array $rgb): string
    {
        if (count($rgb) !== 3) {
            throw new InvalidArgumentException('An RGB colour must have exactly 3 components.');
        }

        return sprintf('#%02X%02X%02X', $rgb[0], $rgb[1], $rgb[2]);
    }

    /**
     * Equivalent of upstream's isclose(): abs(a-b) < (atol + rtol*abs(b)).
     */
    public static function isclose(Complex|float|int $a, Complex|float|int $b, float $rtol = 1e-5, float $atol = 1e-8): bool
    {
        if ($a instanceof Complex || $b instanceof Complex) {
            $left = Complex::coerce($a);
            $right = Complex::coerce($b);

            return $left->sub($right)->abs() < ($atol + $rtol * $right->abs());
        }

        return abs((float) $a - (float) $b) < ($atol + $rtol * abs((float) $b));
    }

    /** Best-effort equivalent of Python's webbrowser.open(). */
    public static function openInBrowser(string $fileLocation): void
    {
        if (!is_file($fileLocation)) {
            $candidate = getcwd() . DIRECTORY_SEPARATOR . $fileLocation;
            if (is_file($candidate)) {
                $fileLocation = $candidate;
            } else {
                throw new RuntimeException('File not found: ' . $fileLocation);
            }
        }

        $path = realpath($fileLocation) ?: $fileLocation;
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" ' . escapeshellarg($path), 'r'));
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            exec('open ' . escapeshellarg($path));
        } else {
            exec('xdg-open ' . escapeshellarg($path));
        }
    }
}
