<?php

declare(strict_types=1);

namespace SvgPathTools\Parser;

use InvalidArgumentException;
use SvgPathTools\Exception\WarningCollector;
use SvgPathTools\Math\Matrix3;

/** Port of svgpathtools/parser.py transform parsing. */
final class TransformParser
{
    private const NUMBER_PATTERN = '/^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?[0-9]+)?$/';

    public static function parse(?string $transformString, bool $strict = false): Matrix3
    {
        if ($transformString === null || $transformString === '') {
            return Matrix3::identity();
        }
        if (trim($transformString) === 'none') {
            return Matrix3::identity();
        }

        $substrings = explode(')', $transformString);
        $trailing = array_pop($substrings);
        if (trim($trailing, " \t\n\r,") !== '') {
            $message = "Skipping invalid SVG transform substring: '{$trailing}'";
            if ($strict) {
                throw new InvalidArgumentException("Invalid SVG transform substring: '{$trailing}'");
            }
            WarningCollector::emit($message);
        }

        $total = Matrix3::identity();
        foreach ($substrings as $substring) {
            try {
                $total = $total->multiply(self::parseSubstring($substring));
            } catch (InvalidArgumentException $exception) {
                if ($strict) {
                    throw $exception;
                }
                WarningCollector::emit("Skipping invalid SVG transform substring '{$substring}': " . $exception->getMessage());
            }
        }

        return $total;
    }

    public static function parseSubstring(string $substring): Matrix3
    {
        if (substr_count($substring, '(') !== 1) {
            throw new InvalidArgumentException("Invalid SVG transform substring: '{$substring}'");
        }

        [$type, $valueString] = explode('(', $substring, 2);
        $type = trim($type, ", \t\n\r");
        $tokens = preg_split('/[\s,]+/', trim($valueString), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            $tokens = [];
        }
        foreach ($tokens as $token) {
            if (preg_match(self::NUMBER_PATTERN, $token) !== 1) {
                throw new InvalidArgumentException("Invalid SVG transform substring: '{$substring}'");
            }
        }
        $values = array_map('floatval', $tokens);
        foreach ($values as $value) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException("Non-finite value in SVG transform substring: '{$substring}'");
            }
        }

        $transform = Matrix3::identity();
        switch ($type) {
            case 'matrix':
                self::checkCount($values, [6], $substring);
                $transform->set(0, 0, $values[0]);
                $transform->set(1, 0, $values[1]);
                $transform->set(0, 1, $values[2]);
                $transform->set(1, 1, $values[3]);
                $transform->set(0, 2, $values[4]);
                $transform->set(1, 2, $values[5]);
                break;

            case 'translate':
                self::checkCount($values, [1, 2], $substring);
                $transform->set(0, 2, $values[0]);
                if (count($values) > 1) {
                    $transform->set(1, 2, $values[1]);
                }
                break;

            case 'scale':
                self::checkCount($values, [1, 2], $substring);
                $xScale = $values[0];
                $yScale = count($values) > 1 ? $values[1] : $xScale;
                $transform->set(0, 0, $xScale);
                $transform->set(1, 1, $yScale);
                break;

            case 'rotate':
                self::checkCount($values, [1, 3], $substring);
                $angle = deg2rad($values[0]);
                $offsetX = count($values) === 3 ? $values[1] : 0.0;
                $offsetY = count($values) === 3 ? $values[2] : 0.0;
                $transform = Matrix3::translation($offsetX, $offsetY)
                    ->multiply(Matrix3::rotation($angle))
                    ->multiply(Matrix3::translation(-$offsetX, -$offsetY));
                break;

            case 'skewX':
                self::checkCount($values, [1], $substring);
                $transform->set(0, 1, tan(deg2rad($values[0])));
                break;

            case 'skewY':
                self::checkCount($values, [1], $substring);
                $transform->set(1, 0, tan(deg2rad($values[0])));
                break;

            default:
                throw new InvalidArgumentException("Unknown SVG transform type: '{$type}'");
        }

        return $transform;
    }

    /** @param array<float> $values @param array<int> $allowed */
    private static function checkCount(array $values, array $allowed, string $substring): void
    {
        if (in_array(count($values), $allowed, true)) {
            return;
        }
        throw new InvalidArgumentException(
            'Expected ' . implode(' or ', array_map(static fn (int $n): string => (string) $n, $allowed))
            . ' values in ' . $substring . ', found ' . count($values)
        );
    }
}
