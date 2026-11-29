<?php

declare(strict_types=1);

namespace SvgPathTools\Io;

use DOMDocument;
use RuntimeException;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Math\Matrix3;
use SvgPathTools\Parser\TransformParser;
use SvgPathTools\Tools\Misctools;
use XMLReader;
use Throwable;

/**
 * Port of svgpathtools/svg_io_sax.py.  Uses XMLReader to stream over an SVG
 * file, keeping the inherited attribute/transform stack while collecting the
 * drawable elements.
 */
class SaxDocument
{
    public const NAME_SVG = 'svg';
    public const ATTR_VERSION = 'version';
    public const VALUE_SVG_VERSION = '1.1';
    public const ATTR_XMLNS = 'xmlns';
    public const VALUE_XMLNS = 'http://www.w3.org/2000/svg';
    public const ATTR_XMLNS_LINK = 'xmlns:xlink';
    public const VALUE_XLINK = 'http://www.w3.org/1999/xlink';
    public const ATTR_XMLNS_EV = 'xmlns:ev';
    public const VALUE_XMLNS_EV = 'http://www.w3.org/2001/xml-events';
    public const ATTR_WIDTH = 'width';
    public const ATTR_HEIGHT = 'height';
    public const ATTR_VIEWBOX = 'viewBox';
    public const NAME_PATH = 'path';
    public const ATTR_DATA = 'd';
    public const ATTR_FILL = 'fill';
    public const ATTR_STROKE = 'stroke';
    public const ATTR_STROKE_WIDTH = 'stroke-width';
    public const ATTR_TRANSFORM = 'transform';
    public const VALUE_NONE = 'none';

    /** @var array<string, string> */
    public array $rootValues = [];

    /** @var list<array<string, mixed>> */
    public array $tree = [];

    public ?string $originalFilename = null;
    public bool $strictTransformParsing = false;

    public function __construct(string $filename, bool $strictTransformParsing = false)
    {
        $this->strictTransformParsing = $strictTransformParsing;
        $this->originalFilename = $filename === '' ? null : $filename;
        if ($filename !== '' && !str_contains(ltrim($filename), '<')) {
            $this->saxParse($filename);
        }
    }

    /** Stream the file and build the light tree of drawable elements. */
    public function saxParse(string $filename): void
    {
        $this->rootValues = [];
        $this->tree = [];
        $stack = [];
        $values = [];
        $matrix = null;

        $reader = new XMLReader();
        $previous = libxml_use_internal_errors(true);
        if (!$reader->open($filename, null, LIBXML_NONET)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            throw new RuntimeException("Unable to open SVG file: {$filename}");
        }

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $isEmpty = $reader->isEmptyElement;
                    $attributes = [];
                    if ($reader->hasAttributes) {
                        while ($reader->moveToNextAttribute()) {
                            $attributes[$reader->name] = $reader->value;
                        }
                        $reader->moveToElement();
                    }

                    $stack[] = [$values, $matrix];
                    if ($matrix !== null) {
                        $matrix = clone $matrix;
                    }
                    // PHP arrays are copy-on-write, so this is a copy.
                    $values = array_merge($values, $attributes);
                    $name = $reader->localName;

                    if (isset($attributes['style'])) {
                        foreach (explode(';', $attributes['style']) as $equate) {
                            $parts = explode(':', $equate, 2);
                            if (count($parts) === 2) {
                                $values[trim($parts[0])] = trim($parts[1]);
                            }
                        }
                    }
                    if (isset($attributes['transform'])) {
                        $transform = TransformParser::parse(
                            $attributes['transform'],
                            $this->strictTransformParsing
                        );
                        $matrix = $matrix ?? Matrix3::identity();
                        // Upstream: transform_matrix.dot(matrix).
                        $matrix = $transform->multiply($matrix);
                    }

                    if ($name === self::NAME_SVG) {
                        $this->rootValues = $values;
                    } elseif ($name === 'g') {
                        // Groups only contribute inherited attributes/transforms.
                    } else {
                        $d = match ($name) {
                            'path' => SvgToPaths::path2pathd($values),
                            'circle', 'ellipse' => SvgToPaths::ellipse2pathd($values),
                            'line' => SvgToPaths::line2pathd($values),
                            'polyline' => SvgToPaths::polyline2pathd($values),
                            'polygon' => SvgToPaths::polygon2pathd($values),
                            'rect' => SvgToPaths::rect2pathd($values),
                            default => null,
                        };
                        if ($d !== null) {
                            $values['d'] = $d;
                            $values['matrix'] = $matrix;
                            $values['name'] = $name;
                            $this->tree[] = $values;
                        }
                    }

                    // XMLReader emits no end event for self-closing tags.
                    if ($isEmpty) {
                        [$values, $matrix] = array_pop($stack) ?? [$values, $matrix];
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    [$values, $matrix] = array_pop($stack) ?? [$values, $matrix];
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<Path> */
    public function flattenAllPaths(): array
    {
        $flat = [];
        foreach ($this->tree as $values) {
            $path = Path::parse((string) ($values['d'] ?? ''), null, $values);
            $matrix = $values['matrix'] ?? null;
            if ($matrix instanceof Matrix3) {
                $path = SvgToPaths::transformPath($path, $matrix);
            }
            $flat[] = $path;
        }

        return $flat;
    }

    /**
     * @return list<array{0: string, 1: Matrix3|null}>
     */
    public function getPathdAndMatrix(): array
    {
        $flat = [];
        foreach ($this->tree as $values) {
            $flat[] = [(string) ($values['d'] ?? ''), $values['matrix'] ?? null];
        }

        return $flat;
    }

    /** Build a flat SVG DOM document from the collected elements. */
    public function generateDom(): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS(self::VALUE_XMLNS, self::NAME_SVG);
        $root->setAttribute(self::ATTR_VERSION, self::VALUE_SVG_VERSION);
        $dom->appendChild($root);

        $root->setAttribute(self::ATTR_XMLNS_LINK, self::VALUE_XLINK);
        $root->setAttribute(self::ATTR_XMLNS_EV, self::VALUE_XMLNS_EV);

        foreach ([self::ATTR_WIDTH, self::ATTR_HEIGHT, self::ATTR_VIEWBOX] as $name) {
            if (isset($this->rootValues[$name])) {
                $root->setAttribute($name, (string) $this->rootValues[$name]);
            }
        }

        foreach ($this->tree as $values) {
            $element = $dom->createElementNS(self::VALUE_XMLNS, self::NAME_PATH);
            $matrix = $values['matrix'] ?? null;
            if ($matrix instanceof Matrix3 && !$matrix->isIdentity()) {
                $rows = $matrix->rows();
                $element->setAttribute(self::ATTR_TRANSFORM, sprintf(
                    'matrix(%s %s %s %s %s %s)',
                    self::format($rows[0][0]),
                    self::format($rows[1][0]),
                    self::format($rows[0][1]),
                    self::format($rows[1][1]),
                    self::format($rows[0][2]),
                    self::format($rows[1][2])
                ));
            }
            foreach ([self::ATTR_DATA, self::ATTR_FILL, self::ATTR_STROKE] as $name) {
                if (isset($values[$name])) {
                    $element->setAttribute($name, (string) $values[$name]);
                }
            }
            $root->appendChild($element);
        }

        return $dom;
    }

    public function save(string $filename): void
    {
        $this->generateDom()->save($filename);
    }

    public function display(?string $filename = null): void
    {
        $filename ??= 'display_temp.svg';
        $this->save($filename);
        try {
            Misctools::openInBrowser($filename);
        } catch (Throwable $exception) {
            error_log('Failed to open output SVG in browser: ' . $exception->getMessage());
        }
    }

    private static function format(float $value): string
    {
        return SvgToPaths::formatNumber($value);
    }
}
