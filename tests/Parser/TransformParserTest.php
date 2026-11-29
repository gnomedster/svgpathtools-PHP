<?php

declare(strict_types=1);

namespace SvgPathTools\Tests\Parser;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SvgPathTools\Exception\WarningCollector;
use SvgPathTools\Math\Complex;
use SvgPathTools\Parser\TransformParser;

final class TransformParserTest extends TestCase
{
    protected function setUp(): void
    {
        WarningCollector::clear();
        WarningCollector::setEscalate(false);
    }

    public function testIdentityInputs(): void
    {
        self::assertTrue(TransformParser::parse(null)->isIdentity());
        self::assertTrue(TransformParser::parse('')->isIdentity());
        self::assertTrue(TransformParser::parse('none')->isIdentity());
    }

    public function testTranslate(): void
    {
        $matrix = TransformParser::parse('translate(10, 20)');
        self::assertTrue($matrix->applyToPoint(Complex::of(1, 1))->equals(Complex::of(11, 21)));
    }

    public function testScale(): void
    {
        $matrix = TransformParser::parse('scale(2)');
        self::assertTrue($matrix->applyToPoint(Complex::of(3, 4))->equals(Complex::of(6, 8)));
    }

    public function testRotationComposition(): void
    {
        $matrix = TransformParser::parse('translate(10, 20) rotate(90)');
        $point = $matrix->applyToPoint(Complex::of(1, 0));
        self::assertEqualsWithDelta(10.0, $point->real, 1e-12);
        self::assertEqualsWithDelta(21.0, $point->imag, 1e-12);
    }

    public function testStrictInvalidInputThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TransformParser::parse('bogus(1)', true);
    }

    public function testLenientInvalidInputWarns(): void
    {
        $matrix = TransformParser::parse('bogus(1) translate(1, 2)');
        self::assertTrue($matrix->applyToPoint(Complex::of(0, 0))->equals(Complex::of(1, 2)));
        self::assertNotEmpty(WarningCollector::all());
    }
}
