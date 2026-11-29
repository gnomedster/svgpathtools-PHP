<?php

declare(strict_types=1);

namespace SvgPathTools\Exception;

/** Collects lenient-parse warnings, analogous to Python's warnings module. */
final class WarningCollector
{
    /** @var list<SvgSyntaxWarning> */
    private static array $warnings = [];
    private static bool $escalate = false;

    public static function emit(string $message): void
    {
        $warning = new SvgSyntaxWarning($message);
        self::$warnings[] = $warning;
        if (self::$escalate) {
            throw $warning;
        }
    }

    /** @return list<SvgSyntaxWarning> */
    public static function all(): array
    {
        return self::$warnings;
    }

    public static function clear(): void
    {
        self::$warnings = [];
    }

    public static function setEscalate(bool $escalate): void
    {
        self::$escalate = $escalate;
    }
}
