<?php

declare(strict_types=1);

namespace SvgPathTools\Io;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\SegmentInterface;
use SvgPathTools\Math\Complex;
use SvgPathTools\Tools\Misctools;
use Throwable;
use Traversable;

/**
 * Port of svgpathtools/paths2svg.py.  svgwrite is not available in PHP, so
 * the drawing is assembled directly as an SVG DOM document.
 */
final class Paths2Svg
{
    public const SVG_NAMESPACE_URI = 'http://www.w3.org/2000/svg';
    public const XLINK_NAMESPACE_URI = 'http://www.w3.org/1999/xlink';

    /** Single-character colour shorthand. */
    public const COLOR_DICT = [
        'a' => 'aqua', 'b' => 'blue', 'c' => 'cyan', 'd' => 'darkblue',
        'e' => '', 'f' => '', 'g' => 'green', 'h' => '', 'i' => '', 'j' => '',
        'k' => 'black', 'l' => 'lime', 'm' => 'magenta', 'n' => 'brown',
        'o' => 'orange', 'p' => 'pink', 'q' => 'turquoise', 'r' => 'red',
        's' => 'salmon', 't' => 'tan', 'u' => 'purple', 'v' => 'violet',
        'w' => 'white', 'x' => '', 'y' => 'yellow', 'z' => 'azure',
    ];

    private const RELATIVE_NODE_RADIUS = 5e-3;
    private const RELATIVE_STROKE_WIDTH = 1e-3;
    private const DEFAULT_PATH_COLOR = '#000000';
    private const DEFAULT_NODE_COLOR = '#ff0000';
    private const DEFAULT_FONT_SIZE = 12;

    /**
     * Expand a string of colour shorthand characters into colour names.
     *
     * @return list<string>
     */
    public static function str2colorlist(string $s, ?string $default_color = null): array
    {
        $colors = [];
        foreach (str_split(strtolower($s)) as $character) {
            $colors[] = self::COLOR_DICT[$character] ?? '';
        }
        if ($default_color) {
            foreach ($colors as $index => $color) {
                if ($color === '') {
                    $colors[$index] = $default_color;
                }
            }
        }

        return $colors;
    }

    /** Python's isinstance(c, tuple) and len(c) == 3. */
    public static function is3tuple(mixed $c): bool
    {
        return is_array($c) && array_is_list($c) && count($c) === 3;
    }

    /**
     * Minimal upright bounding box of Paths, path segments and points.
     *
     * @param iterable<mixed> $paths_n_stuff
     * @return array{float, float, float, float} (xmin, xmax, ymin, ymax)
     */
    public static function big_bounding_box(iterable $paths_n_stuff): array
    {
        $boxes = [];
        foreach ($paths_n_stuff as $thing) {
            if ($thing instanceof Path || $thing instanceof SegmentInterface) {
                $boxes[] = $thing->bbox();
            } elseif ($thing instanceof Complex) {
                $boxes[] = [$thing->real, $thing->real, $thing->imag, $thing->imag];
            } elseif (self::is3tuple($thing)) {
                $point = self::toComplex($thing);
                $boxes[] = [$point->real, $point->real, $point->imag, $point->imag];
            } elseif (is_array($thing) && count($thing) >= 2 && is_numeric($thing[0]) && is_numeric($thing[1])) {
                $point = new Complex((float) $thing[0], (float) $thing[1]);
                $boxes[] = [$point->real, $point->real, $point->imag, $point->imag];
            } elseif (is_numeric($thing)) {
                $value = (float) $thing;
                $boxes[] = [$value, $value, 0.0, 0.0];
            } else {
                throw new InvalidArgumentException(
                    'paths_n_stuff can only contain Paths, Line, CubicBezier, '
                    . 'QuadraticBezier, Arc, and complex objects.'
                );
            }
        }
        if ($boxes === []) {
            throw new InvalidArgumentException('paths_n_stuff must not be empty.');
        }

        return [
            min(array_column($boxes, 0)),
            max(array_column($boxes, 1)),
            min(array_column($boxes, 2)),
            max(array_column($boxes, 3)),
        ];
    }

    /**
     * Create (and optionally display) an SVG file from paths and nodes.
     *
     * Returns the DOMDocument when $paths2Drawing is true, mirroring
     * upstream's svgwrite.Drawing return value; otherwise returns null after
     * saving.
     */
    public static function disvg(
        mixed $paths = null,
        mixed $colors = null,
        ?string $filename = null,
        mixed $stroke_widths = null,
        mixed $nodes = null,
        mixed $node_colors = null,
        mixed $node_radii = null,
        bool $openinbrowser = true,
        ?bool $timestamp = null,
        float $margin_size = 0.1,
        int|float|null $mindim = 600,
        mixed $dimensions = null,
        mixed $viewbox = null,
        mixed $text = null,
        mixed $text_path = null,
        mixed $font_size = null,
        ?array $attributes = null,
        ?array $svg_attributes = null,
        bool $svgwrite_debug = false,
        bool $paths2Drawing = false,
        string $baseunit = 'px'
    ): ?DOMDocument {
        if ($filename === null) {
            $timestamp ??= true;
            $filename = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'disvg_output.svg';
        } else {
            $timestamp ??= false;
        }

        $directory = dirname($filename);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        if ($timestamp) {
            $base = pathinfo($filename, PATHINFO_FILENAME);
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $filename = $directory . DIRECTORY_SEPARATOR . $base . '_'
                . str_replace('.', '', (string) microtime(true))
                . ($extension !== '' ? '.' . $extension : '');
        }

        $pathList = self::asList($paths);
        $nodeList = self::asList($nodes);
        if ($pathList === [] && $nodeList === []) {
            throw new InvalidArgumentException('disvg requires paths or nodes.');
        }

        $colorList = self::normalizeColors($colors, count($pathList), self::DEFAULT_PATH_COLOR);
        $nodeColorList = self::normalizeColors($node_colors, count($nodeList), self::DEFAULT_NODE_COLOR);
        $strokeWidths = self::numericList($stroke_widths, count($pathList));
        $nodeRadii = self::numericList($node_radii, count($nodeList));

        // Determine the bounds (also used for the default strokes/radii and
        // for placing text when no explicit text path was given).
        $xmin = 0.0;
        $xmax = 1.0;
        $ymin = 0.0;
        $ymax = 1.0;
        $stuff = array_merge($pathList, $nodeList, self::asList($text_path));
        if ($stuff !== []) {
            [$xmin, $xmax, $ymin, $ymax] = self::big_bounding_box($stuff);
        }
        $dx = $xmax - $xmin;
        $dy = $ymax - $ymin;
        if ($dx == 0.0) {
            $dx = 1.0;
        }
        if ($dy == 0.0) {
            $dy = 1.0;
        }

        if ($strokeWidths === [] && $pathList !== []) {
            $width = max($dx, $dy) * self::RELATIVE_STROKE_WIDTH;
            $strokeWidths = array_fill(0, count($pathList), $width);
        }
        if ($nodeRadii === [] && $nodeList !== []) {
            $radius = max($dx, $dy) * self::RELATIVE_NODE_RADIUS;
            $nodeRadii = array_fill(0, count($nodeList), $radius);
        }

        $viewBoxString = null;
        if ($viewbox !== null && $viewbox !== '') {
            $viewBoxString = is_string($viewbox) ? $viewbox : self::joinNumbers(self::asList($viewbox), 4);
            if ($dimensions === null || $dimensions === '') {
                $parts = preg_split('/\s+/', trim($viewBoxString)) ?: [];
                $dimensions = [$parts[2] ?? self::format($dx), $parts[3] ?? self::format($dy)];
            }
        } elseif ($dimensions !== null && $dimensions !== '') {
            $viewBoxString = '0 0 ' . self::stripUnits($dimensions, 0) . ' ' . self::stripUnits($dimensions, 1);
        } else {
            $maxStrokeWidth = $strokeWidths === [] ? 0.0 : max($strokeWidths);
            $maxNodeDiameter = $nodeRadii === [] ? 0.0 : 2.0 * max($nodeRadii);
            $extraSpace = max($maxStrokeWidth, $maxNodeDiameter);
            $xmin -= $margin_size * $dx + $extraSpace / 2;
            $ymin -= $margin_size * $dy + $extraSpace / 2;
            $dx += 2 * $margin_size * $dx + $extraSpace;
            $dy += 2 * $margin_size * $dy + $extraSpace;
            $viewBoxString = self::joinNumbers([$xmin, $ymin, $dx, $dy], 4);

            if ($mindim === null) {
                $dimensions = [self::format($dx) . $baseunit, self::format($dy) . $baseunit];
            } elseif ($dx > $dy) {
                $dimensions = [
                    self::stringify($mindim) . $baseunit,
                    (string) ((int) ceil((float) $mindim * $dy / $dx)) . $baseunit,
                ];
            } else {
                $dimensions = [
                    (string) ((int) ceil((float) $mindim * $dx / $dy)) . $baseunit,
                    self::stringify($mindim) . $baseunit,
                ];
            }
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS(self::SVG_NAMESPACE_URI, 'svg');
        $dom->appendChild($root);
        $root->setAttribute('xmlns:xlink', self::XLINK_NAMESPACE_URI);

        $dimensionList = self::dimensionStrings($dimensions);
        $width = $dimensionList[0] ?? self::format($dx) . $baseunit;
        $height = $dimensionList[1] ?? self::format($dy) . $baseunit;
        $includeViewBox = $svg_attributes === null || array_key_exists('viewBox', $svg_attributes);
        if ($svg_attributes !== null) {
            $width = $svg_attributes['width'] ?? $width;
            $height = $svg_attributes['height'] ?? $height;
            foreach ($svg_attributes as $key => $value) {
                if (in_array($key, ['width', 'height', 'debug', 'viewBox'], true)) {
                    continue;
                }
                $root->setAttribute((string) $key, self::stringify($value));
            }
        }
        $root->setAttribute('width', self::stringify($width));
        $root->setAttribute('height', self::stringify($height));
        if ($includeViewBox && $viewBoxString !== null) {
            $root->setAttribute('viewBox', $viewBoxString);
        }

        foreach ($pathList as $index => $path) {
            $d = self::pathToD($path);
            if ($attributes !== null && isset($attributes[$index]) && is_array($attributes[$index])) {
                $elementAttributes = ['d' => $d];
                foreach ($attributes[$index] as $key => $value) {
                    if ($key === 'd') {
                        continue;
                    }
                    if (preg_match('/^[A-Za-z_][A-Za-z0-9_:\.\-]*$/', (string) $key) !== 1) {
                        trigger_error('Skipping invalid SVG attribute name: ' . (string) $key, E_USER_WARNING);
                        continue;
                    }
                    $elementAttributes[(string) $key] = $value;
                }
            } else {
                $elementAttributes = [
                    'd' => $d,
                    'stroke' => self::colorToString($colorList[$index] ?? self::DEFAULT_PATH_COLOR),
                    'stroke-width' => self::stringify($strokeWidths[$index] ?? 0.0),
                    'fill' => 'none',
                ];
            }
            $root->appendChild(self::createElement($dom, 'path', $elementAttributes));
        }

        foreach ($nodeList as $index => $node) {
            $point = self::toComplex($node);
            $root->appendChild(self::createElement($dom, 'circle', [
                'cx' => self::format($point->real),
                'cy' => self::format($point->imag),
                'r' => self::stringify($nodeRadii[$index] ?? 0.0),
                'fill' => self::colorToString($nodeColorList[$index] ?? self::DEFAULT_NODE_COLOR),
            ]));
        }

        if ($text !== null && $text !== '') {
            $texts = is_string($text) ? [$text] : self::asList($text);
            $count = count($texts);
            if ($font_size === null || $font_size === '') {
                $fontSizes = array_fill(0, $count, self::DEFAULT_FONT_SIZE);
            } elseif (is_array($font_size)) {
                $fontSizes = array_values($font_size);
                if (count($fontSizes) !== $count) {
                    throw new InvalidArgumentException('text and font_size must have the same length.');
                }
            } else {
                $fontSizes = array_fill(0, $count, $font_size);
            }

            $textPaths = self::asList($text_path);
            if ($textPaths === []) {
                $position = new Complex($xmin + $margin_size * $dx, $ymin + $margin_size * $dy);
                $textPaths = [(new Path([new Line($position, $position->add(1))]))->d()];
            }
            if (count($textPaths) !== $count) {
                throw new InvalidArgumentException('text and text_path must have the same length.');
            }

            $defs = null;
            foreach ($texts as $index => $content) {
                if ($defs === null) {
                    $defs = $dom->createElementNS(self::SVG_NAMESPACE_URI, 'defs');
                    $root->appendChild($defs);
                }
                $pathId = 'tp' . $index;
                $defs->appendChild(self::createElement($dom, 'path', [
                    'd' => self::pathToD($textPaths[$index]),
                    'id' => $pathId,
                ]));
                $textElement = self::createElement($dom, 'text', [
                    'font-size' => self::stringify($fontSizes[$index] ?? self::DEFAULT_FONT_SIZE),
                ]);
                $textPathElement = $dom->createElementNS(self::SVG_NAMESPACE_URI, 'textPath');
                $textPathElement->setAttributeNS(self::XLINK_NAMESPACE_URI, 'xlink:href', '#' . $pathId);
                $textPathElement->setAttribute('href', '#' . $pathId);
                $textPathElement->appendChild($dom->createTextNode(self::stringify($content)));
                $textElement->appendChild($textPathElement);
                $root->appendChild($textElement);
            }
        }

        if ($paths2Drawing) {
            return $dom;
        }

        $dom->save($filename);
        // Re-open and pretty-print, just like upstream does with minidom.
        $pretty = new DOMDocument('1.0', 'UTF-8');
        $pretty->preserveWhiteSpace = false;
        $pretty->formatOutput = true;
        $previous = libxml_use_internal_errors(true);
        if ($pretty->load($filename, LIBXML_NONET)) {
            $pretty->save($filename);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($openinbrowser) {
            try {
                Misctools::openInBrowser($filename);
            } catch (Throwable $exception) {
                fwrite(STDOUT, "Failed to open output SVG in browser.  SVG saved to:\n{$filename}\n");
            }
        }

        return null;
    }

    /** Create an SVG file without opening it in the browser. */
    public static function wsvg(
        mixed $paths = null,
        mixed $colors = null,
        ?string $filename = null,
        mixed $stroke_widths = null,
        mixed $nodes = null,
        mixed $node_colors = null,
        mixed $node_radii = null,
        bool $openinbrowser = false,
        bool $timestamp = false,
        float $margin_size = 0.1,
        int|float|null $mindim = 600,
        mixed $dimensions = null,
        mixed $viewbox = null,
        mixed $text = null,
        mixed $text_path = null,
        mixed $font_size = null,
        ?array $attributes = null,
        ?array $svg_attributes = null,
        bool $svgwrite_debug = false,
        bool $paths2Drawing = false,
        string $baseunit = 'px'
    ): ?DOMDocument {
        if ($filename === null) {
            throw new InvalidArgumentException('wsvg requires a filename.');
        }

        return self::disvg(
            $paths,
            $colors,
            $filename,
            $stroke_widths,
            $nodes,
            $node_colors,
            $node_radii,
            $openinbrowser,
            $timestamp,
            $margin_size,
            $mindim,
            $dimensions,
            $viewbox,
            $text,
            $text_path,
            $font_size,
            $attributes,
            $svg_attributes,
            $svgwrite_debug,
            $paths2Drawing,
            $baseunit
        );
    }

    /** Build and return the SVG DOM document without writing a file. */
    public static function paths2Drawing(
        mixed $paths = null,
        mixed $colors = null,
        ?string $filename = null,
        mixed $stroke_widths = null,
        mixed $nodes = null,
        mixed $node_colors = null,
        mixed $node_radii = null,
        bool $openinbrowser = false,
        bool $timestamp = false,
        float $margin_size = 0.1,
        int|float|null $mindim = 600,
        mixed $dimensions = null,
        mixed $viewbox = null,
        mixed $text = null,
        mixed $text_path = null,
        mixed $font_size = null,
        ?array $attributes = null,
        ?array $svg_attributes = null,
        bool $svgwrite_debug = false,
        bool $paths2Drawing = true,
        string $baseunit = 'px'
    ): DOMDocument {
        $drawing = self::disvg(
            $paths,
            $colors,
            $filename,
            $stroke_widths,
            $nodes,
            $node_colors,
            $node_radii,
            $openinbrowser,
            $timestamp,
            $margin_size,
            $mindim,
            $dimensions,
            $viewbox,
            $text,
            $text_path,
            $font_size,
            $attributes,
            $svg_attributes,
            $svgwrite_debug,
            true,
            $baseunit
        );
        if ($drawing === null) {
            throw new InvalidArgumentException('Unable to create drawing.');
        }

        return $drawing;
    }

    /** @return list<mixed> */
    private static function asList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            return array_values($value);
        }
        if ($value instanceof Traversable) {
            return array_values(iterator_to_array($value, false));
        }

        return [$value];
    }

    /** @return list<string> */
    private static function normalizeColors(mixed $colors, int $count, string $default): array
    {
        if ($colors === null || $colors === '' || $colors === []) {
            return array_fill(0, $count, $default);
        }
        $list = is_string($colors)
            ? self::str2colorlist($colors, $default)
            : array_values(self::asList($colors));
        if (count($list) !== $count) {
            throw new InvalidArgumentException('The number of colors must match the number of elements.');
        }
        foreach ($list as $index => $color) {
            if (self::is3tuple($color)) {
                $list[$index] = self::colorToString($color);
            }
        }

        return array_map(static fn (mixed $color): string => self::colorToString($color), $list);
    }

    /** @return list<float> */
    private static function numericList(mixed $values, int $count): array
    {
        if ($values === null || $values === '' || $values === []) {
            return [];
        }
        $list = array_map('floatval', self::asList($values));
        if (count($list) !== $count) {
            throw new InvalidArgumentException('The number of values must match the number of elements.');
        }

        return $list;
    }

    private static function pathToD(mixed $path): string
    {
        if ($path instanceof Path) {
            return $path->d();
        }
        if ($path instanceof SegmentInterface) {
            return (new Path([$path]))->d();
        }
        if (is_string($path)) {
            return $path;
        }
        if ($path instanceof \Stringable) {
            return (string) $path;
        }

        throw new InvalidArgumentException('Expected a Path, a path segment, or a path d-string.');
    }

    private static function toComplex(mixed $point): Complex
    {
        if ($point instanceof Complex) {
            return $point;
        }
        if (is_array($point)) {
            if (isset($point['real'], $point['imag'])) {
                return new Complex((float) $point['real'], (float) $point['imag']);
            }
            $values = array_values($point);
            if (count($values) >= 2) {
                return new Complex((float) $values[0], (float) $values[1]);
            }
        }
        if (is_numeric($point)) {
            return new Complex((float) $point, 0.0);
        }
        if ($point instanceof SegmentInterface) {
            return $point->start;
        }
        if ($point instanceof Path && $point->count() > 0) {
            return $point->getStart() ?? new Complex();
        }

        throw new InvalidArgumentException('Expected a complex point.');
    }

    private static function colorToString(mixed $color): string
    {
        if (self::is3tuple($color)) {
            return 'rgb(' . implode(', ', array_map(
                static fn (mixed $component): string => self::stringify($component),
                $color
            )) . ')';
        }

        return self::stringify($color);
    }

    /** @param array<string, mixed> $attributes */
    private static function createElement(DOMDocument $dom, string $name, array $attributes): DOMElement
    {
        $element = $dom->createElementNS(self::SVG_NAMESPACE_URI, $name);
        foreach ($attributes as $key => $value) {
            $element->setAttribute((string) $key, self::stringify($value));
        }

        return $element;
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return implode(' ', array_map(static fn (mixed $item): string => self::stringify($item), array_values($value)));
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return (string) $value;
    }

    private static function format(float $value): string
    {
        return SvgToPaths::formatNumber($value);
    }

    /** @return list<string> */
    private static function dimensionStrings(mixed $dimensions): array
    {
        if ($dimensions === null || $dimensions === '') {
            return [];
        }
        if (is_string($dimensions)) {
            return preg_split('/\s+/', trim($dimensions)) ?: [];
        }

        return array_map(static fn (mixed $value): string => self::stringify($value), self::asList($dimensions));
    }

    private static function stripUnits(mixed $dimensions, int $index): string
    {
        $parts = self::dimensionStrings($dimensions);
        $value = $parts[$index] ?? '0';
        preg_match('/\d*\.?\d*/', trim($value), $matches);

        return $matches[0] ?? '0';
    }

    /** @param list<mixed> $values */
    private static function joinNumbers(array $values, int $count): string
    {
        $parts = [];
        for ($index = 0; $index < $count; ++$index) {
            $parts[] = self::format((float) ($values[$index] ?? 0.0));
        }

        return implode(' ', $parts);
    }
}
