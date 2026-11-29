<?php

declare(strict_types=1);

namespace SvgPathTools\Io;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use SvgPathTools\Geometry\Arc;
use SvgPathTools\Geometry\Line;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\SegmentInterface;
use SvgPathTools\Geometry\Transform;
use SvgPathTools\Math\Complex;
use SvgPathTools\Math\Matrix3;
use SvgPathTools\Parser\TransformParser;

/**
 * Port of svgpathtools/svg_to_paths.py.
 *
 * Converts SVG shape elements (path, line, polyline, polygon, circle,
 * ellipse and rect) into path d-strings and Path objects.  Unlike the
 * upstream implementation the DOM backend lets us also fold the transform
 * chain of every element into the resulting Path, which is required when
 * shapes live inside transformed groups.
 */
final class SvgToPaths
{
    public const SVG_NAMESPACE_URI = 'http://www.w3.org/2000/svg';

    private const COORD_PAIR_PATTERN =
        '/([+-]?\d*[\.\d]\d*[eE][+-]?\d+|[+-]?\d*[\.\d]\d*)'
        . '(?:\s*,\s*|\s+|(?=-))'
        . '([+-]?\d*[\.\d]\d*[eE][+-]?\d+|[+-]?\d*[\.\d]\d*)/';

    /** Approximation used by the useCubics variant of ellipse2pathd(). */
    private const PATH_KAPPA = 0.552284;

    /**
     * Upstream signature: convert a Path object into a d-string. For internal
     * convenience this also accepts a DOM element or attribute dictionary and
     * returns its `d` attribute.
     */
    public static function path2pathd(Path|SegmentInterface|DOMElement|array $path): string
    {
        if ($path instanceof Path) {
            return $path->d();
        }
        if ($path instanceof SegmentInterface) {
            return (new Path([$path]))->d();
        }
        $d = self::attributeValue($path, 'd', '');

        return $d === null ? '' : (string) $d;
    }

    /**
     * Convert an <ellipse> or <circle> element into a path d-string.
     *
     * @param DOMElement|array<string, mixed> $ellipse
     */
    public static function ellipse2pathd(DOMElement|array $ellipse, bool $useCubics = false): string
    {
        $cx = (float) self::attributeValue($ellipse, 'cx', 0);
        $cy = (float) self::attributeValue($ellipse, 'cy', 0);
        $r = self::attributeValue($ellipse, 'r', null);
        if ($r !== null && $r !== '') {
            $rx = $ry = (float) $r;
        } else {
            $rx = (float) self::attributeValue($ellipse, 'rx', null);
            $ry = (float) self::attributeValue($ellipse, 'ry', null);
        }

        if ($useCubics) {
            $rxKappa = $rx * self::PATH_KAPPA;
            $ryKappa = $ry * self::PATH_KAPPA;
            $fmt = [self::class, 'formatNumber'];

            // The SVG spec starts an ellipse at the 3 o'clock point and
            // proceeds clockwise through the bottom half first.
            $d = 'M' . $fmt($cx + $rx) . ' ' . $fmt($cy);
            $d .= 'C' . $fmt($cx + $rx) . ' ' . $fmt($cy + $ryKappa) . ' '
                . $fmt($cx + $rxKappa) . ' ' . $fmt($cy + $ry) . ' '
                . $fmt($cx) . ' ' . $fmt($cy + $ry);
            $d .= 'C' . $fmt($cx - $rxKappa) . ' ' . $fmt($cy + $ry) . ' '
                . $fmt($cx - $rx) . ' ' . $fmt($cy + $ryKappa) . ' '
                . $fmt($cx - $rx) . ' ' . $fmt($cy);
            $d .= 'C' . $fmt($cx - $rx) . ' ' . $fmt($cy - $ryKappa) . ' '
                . $fmt($cx - $rxKappa) . ' ' . $fmt($cy - $ry) . ' '
                . $fmt($cx) . ' ' . $fmt($cy - $ry);
            $d .= 'C' . $fmt($cx + $rxKappa) . ' ' . $fmt($cy - $ry) . ' '
                . $fmt($cx + $rx) . ' ' . $fmt($cy - $ryKappa) . ' '
                . $fmt($cx + $rx) . ' ' . $fmt($cy);
        } else {
            $fmt = [self::class, 'formatNumber'];
            $d = 'M' . $fmt($cx - $rx) . ',' . $fmt($cy);
            $d .= 'a' . $fmt($rx) . ',' . $fmt($ry) . ' 0 1,0 ' . $fmt(2 * $rx) . ',0';
            $d .= 'a' . $fmt($rx) . ',' . $fmt($ry) . ' 0 1,0 ' . $fmt(-2 * $rx) . ',0';
        }

        return $d . 'z';
    }

    /**
     * Convert the points of a <polyline>/<polygon> into a path d-string.
     *
     * @param DOMElement|array<string, mixed>|string $polyline
     */
    public static function polyline2pathd(DOMElement|array|string $polyline, bool $isPolygon = false): string
    {
        $pointsString = is_string($polyline)
            ? $polyline
            : (string) self::attributeValue($polyline, 'points', '');

        /** @var list<array{0: string|float|int, 1: string|float|int}> $points */
        $points = [];
        if ($pointsString !== '') {
            if (preg_match_all(self::COORD_PAIR_PATTERN, $pointsString, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $points[] = [$match[1], $match[2]];
                }
            }
        } elseif (is_array($polyline)) {
            $raw = self::attributeValue($polyline, 'points', []);
            if (is_array($raw)) {
                foreach ($raw as $point) {
                    if (is_array($point) && count($point) >= 2) {
                        $points[] = [$point[0], $point[1]];
                    } elseif (is_string($point)) {
                        if (preg_match(self::COORD_PAIR_PATTERN, $point, $match) === 1) {
                            $points[] = [$match[1], $match[2]];
                        }
                    }
                }
            }
        }

        if ($points === []) {
            return '';
        }

        $first = $points[0];
        $last = $points[count($points) - 1];
        $closed = (float) $first[0] === (float) $last[0] && (float) $first[1] === (float) $last[1];

        // parse_path() ignores redundant z (closure) commands; appending the
        // first point keeps an n-point polygon as an n-Line path.
        if ($isPolygon && $closed) {
            $points[] = $first;
        }

        $parts = [];
        foreach ($points as $point) {
            $parts[] = self::formatPoint($point[0], $point[1]);
        }
        $d = 'M' . implode('L', $parts);
        if ($isPolygon || $closed) {
            $d .= 'z';
        }

        return $d;
    }

    /**
     * @param DOMElement|array<string, mixed>|string $polygon
     */
    public static function polygon2pathd(DOMElement|array|string $polygon, bool $isPolygon = true): string
    {
        return self::polyline2pathd($polygon, $isPolygon);
    }

    /**
     * Convert an SVG <rect> element into a path d-string, proceeding
     * counter-clockwise from the top left corner.
     *
     * @param DOMElement|array<string, mixed> $rect
     */
    public static function rect2pathd(DOMElement|array $rect): string
    {
        $fmt = [self::class, 'formatNumber'];
        $x = (float) self::attributeValue($rect, 'x', 0);
        $y = (float) self::attributeValue($rect, 'y', 0);
        $w = (float) self::attributeValue($rect, 'width', 0);
        $h = (float) self::attributeValue($rect, 'height', 0);

        if (self::hasAttribute($rect, 'rx') || self::hasAttribute($rect, 'ry')) {
            $rx = self::attributeValue($rect, 'rx', null);
            $ry = self::attributeValue($rect, 'ry', null);
            if ($rx === null) {
                $rx = $ry ?: 0.0;
            }
            if ($ry === null) {
                $ry = $rx ?: 0.0;
            }
            $rx = (float) $rx;
            $ry = (float) $ry;

            $d = 'M ' . $fmt($x + $rx) . ' ' . $fmt($y) . ' ';
            $d .= 'L ' . $fmt($x + $w - $rx) . ' ' . $fmt($y) . ' ';
            $d .= 'A ' . $fmt($rx) . ' ' . $fmt($ry) . ' 0 0 1 ' . $fmt($x + $w) . ' ' . $fmt($y + $ry) . ' ';
            $d .= 'L ' . $fmt($x + $w) . ' ' . $fmt($y + $h - $ry) . ' ';
            $d .= 'A ' . $fmt($rx) . ' ' . $fmt($ry) . ' 0 0 1 ' . $fmt($x + $w - $rx) . ' ' . $fmt($y + $h) . ' ';
            $d .= 'L ' . $fmt($x + $rx) . ' ' . $fmt($y + $h) . ' ';
            $d .= 'A ' . $fmt($rx) . ' ' . $fmt($ry) . ' 0 0 1 ' . $fmt($x) . ' ' . $fmt($y + $h - $ry) . ' ';
            $d .= 'L ' . $fmt($x) . ' ' . $fmt($y + $ry) . ' ';
            $d .= 'A ' . $fmt($rx) . ' ' . $fmt($ry) . ' 0 0 1 ' . $fmt($x + $rx) . ' ' . $fmt($y) . ' z';

            return $d;
        }

        $x0 = $x;
        $y0 = $y;
        $x1 = $x + $w;
        $y1 = $y;
        $x2 = $x + $w;
        $y2 = $y + $h;
        $x3 = $x;
        $y3 = $y + $h;

        return 'M' . $fmt($x0) . ' ' . $fmt($y0)
            . ' L ' . $fmt($x1) . ' ' . $fmt($y1)
            . ' L ' . $fmt($x2) . ' ' . $fmt($y2)
            . ' L ' . $fmt($x3) . ' ' . $fmt($y3) . ' z';
    }

    /**
     * Convert an SVG <line> element into a path d-string.  Raw attribute
     * strings are preserved, just like the upstream implementation.
     *
     * @param DOMElement|array<string, mixed> $line
     */
    public static function line2pathd(DOMElement|array $line): string
    {
        return 'M' . self::attributeValue($line, 'x1', '0')
            . ' ' . self::attributeValue($line, 'y1', '0')
            . 'L' . self::attributeValue($line, 'x2', '0')
            . ' ' . self::attributeValue($line, 'y2', '0');
    }

    /** Convert a DOM element's attributes into an associative array. */
    public static function dom2dict(DOMElement $element): array
    {
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }

    /**
     * Convert an SVG file into a list of Paths and a list of attribute dicts.
     *
     * When $returnAttributeDicts is true a third element holding the root
     * <svg> attributes is appended (this is what svg2paths2() uses).  The
     * optional $pathatributes_parser callback receives each attribute array
     * and may return a modified array (used for the path conversion) or a
     * string (used directly as the path d-string).
     *
     * @return array{0: list<Path>, 1: list<array<string, string>>}|array{0: list<Path>, 1: list<array<string, string>>, 2: array<string, string>}
     */
    public static function svg2paths(
        string $file,
        bool $returnAttributeDicts = false,
        mixed $pathatributes_parser = null,
        bool $strict_transform_parsing = false,
        bool $convert_circles_to_paths = true,
        bool $convert_ellipses_to_paths = true,
        bool $convert_lines_to_paths = true,
        bool $convert_polylines_to_paths = true,
        bool $convert_polygons_to_paths = true,
        bool $convert_rectangles_to_paths = true
    ): array {
        // Upstream accepts a boolean third positional argument for
        // convert_circles_to_paths; keep that working alongside the callable.
        if (is_bool($pathatributes_parser)) {
            $convert_circles_to_paths = $pathatributes_parser;
            $pathatributes_parser = null;
        }

        return self::convert(
            $file,
            false,
            $returnAttributeDicts,
            is_callable($pathatributes_parser) ? $pathatributes_parser : null,
            $strict_transform_parsing,
            $convert_circles_to_paths,
            $convert_ellipses_to_paths,
            $convert_lines_to_paths,
            $convert_polylines_to_paths,
            $convert_polygons_to_paths,
            $convert_rectangles_to_paths
        );
    }

    /**
     * Convenience wrapper with the SVG attributes included by default.
     *
     * @return array{0: list<Path>, 1: list<array<string, string>>, 2: array<string, string>}
     */
    public static function svg2paths2(
        string $file,
        bool $returnAttributeDicts = true,
        mixed $pathatributes_parser = null,
        bool $strict_transform_parsing = false,
        bool $convert_circles_to_paths = true,
        bool $convert_ellipses_to_paths = true,
        bool $convert_lines_to_paths = true,
        bool $convert_polylines_to_paths = true,
        bool $convert_polygons_to_paths = true,
        bool $convert_rectangles_to_paths = true
    ): array {
        /** @var array{0: list<Path>, 1: list<array<string, string>>, 2: array<string, string>} $result */
        $result = self::svg2paths(
            $file,
            $returnAttributeDicts,
            $pathatributes_parser,
            $strict_transform_parsing,
            $convert_circles_to_paths,
            $convert_ellipses_to_paths,
            $convert_lines_to_paths,
            $convert_polylines_to_paths,
            $convert_polygons_to_paths,
            $convert_rectangles_to_paths
        );

        return $result;
    }

    /**
     * Convenience wrapper taking SVG markup instead of a file name.
     *
     * @return array{0: list<Path>, 1: list<array<string, string>>}|array{0: list<Path>, 1: list<array<string, string>>, 2: array<string, string>}
     */
    public static function svgstr2paths(
        string $svgString,
        bool $returnAttributeDicts = false,
        mixed $pathatributes_parser = null,
        bool $strict_transform_parsing = false,
        bool $convert_circles_to_paths = true,
        bool $convert_ellipses_to_paths = true,
        bool $convert_lines_to_paths = true,
        bool $convert_polylines_to_paths = true,
        bool $convert_polygons_to_paths = true,
        bool $convert_rectangles_to_paths = true
    ): array {
        if (is_bool($pathatributes_parser)) {
            $convert_circles_to_paths = $pathatributes_parser;
            $pathatributes_parser = null;
        }

        return self::convert(
            $svgString,
            true,
            $returnAttributeDicts,
            is_callable($pathatributes_parser) ? $pathatributes_parser : null,
            $strict_transform_parsing,
            $convert_circles_to_paths,
            $convert_ellipses_to_paths,
            $convert_lines_to_paths,
            $convert_polylines_to_paths,
            $convert_polygons_to_paths,
            $convert_rectangles_to_paths
        );
    }

    /** Camel-case aliases for callers following the PHP naming convention. */
    public static function pathToPathd(DOMElement|array $path): string
    {
        return self::path2pathd($path);
    }

    public static function ellipseToPathd(DOMElement|array $ellipse, bool $useCubics = false): string
    {
        return self::ellipse2pathd($ellipse, $useCubics);
    }

    public static function polylineToPathd(DOMElement|array|string $polyline, bool $isPolygon = false): string
    {
        return self::polyline2pathd($polyline, $isPolygon);
    }

    public static function polygonToPathd(DOMElement|array|string $polygon, bool $isPolygon = true): string
    {
        return self::polygon2pathd($polygon, $isPolygon);
    }

    public static function rectToPathd(DOMElement|array $rect): string
    {
        return self::rect2pathd($rect);
    }

    public static function lineToPathd(DOMElement|array $line): string
    {
        return self::line2pathd($line);
    }

    public static function domToDict(DOMElement $element): array
    {
        return self::dom2dict($element);
    }

    public static function svgToPaths(
        string $file,
        bool $returnAttributeDicts = false,
        mixed $pathatributes_parser = null,
        bool $strict_transform_parsing = false
    ): array {
        return self::svg2paths($file, $returnAttributeDicts, $pathatributes_parser, $strict_transform_parsing);
    }

    public static function svgStrToPaths(
        string $svgString,
        bool $returnAttributeDicts = false,
        mixed $pathatributes_parser = null,
        bool $strict_transform_parsing = false
    ): array {
        return self::svgstr2paths($svgString, $returnAttributeDicts, $pathatributes_parser, $strict_transform_parsing);
    }

    /**
     * Python-like str(float) formatting: keeps a trailing ".0" on integral
     * values and normalises scientific notation (1e-07, 1e+20).  Used by the
     * d-string converters so their output matches the upstream tests.
     */
    public static function formatNumber(mixed $value): string
    {
        if (is_string($value)) {
            if (!is_numeric($value)) {
                return $value;
            }
            $value = (float) $value;
        } elseif (!is_int($value) && !is_float($value)) {
            $value = (float) $value;
        }
        $float = (float) $value;
        if (is_nan($float)) {
            return 'nan';
        }
        if ($float === INF) {
            return 'inf';
        }
        if ($float === -INF) {
            return '-inf';
        }
        $encoded = json_encode($float, JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === false) {
            return (string) $float;
        }
        if (preg_match('/^(.+?)(?:\.0)?[eE]([+-])(\d+)$/', $encoded, $matches) === 1) {
            return $matches[1] . 'e' . $matches[2] . str_pad($matches[3], 2, '0', STR_PAD_LEFT);
        }

        return $encoded;
    }

    /**
     * Shared implementation for svg2paths(), svg2paths2() and svgstr2paths().
     */
    private static function convert(
        string $source,
        bool $fromString,
        bool $returnSvgAttributes,
        ?callable $attributeParser,
        bool $strictTransformParsing,
        bool $convertCircles,
        bool $convertEllipses,
        bool $convertLines,
        bool $convertPolylines,
        bool $convertPolygons,
        bool $convertRectangles
    ): array {
        $dom = self::loadDocument($source, $fromString);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('svg', self::SVG_NAMESPACE_URI);

        $paths = [];
        $attributeDictionaries = [];

        // Keep upstream element ordering: paths, polylines, polygons, lines,
        // ellipses, circles, rectangles.
        $conversions = [
            ['path', true, [self::class, 'path2pathd']],
            ['polyline', $convertPolylines, [self::class, 'polyline2pathd']],
            ['polygon', $convertPolygons, [self::class, 'polygon2pathd']],
            ['line', $convertLines, [self::class, 'line2pathd']],
            ['ellipse', $convertEllipses, [self::class, 'ellipse2pathd']],
            ['circle', $convertCircles, [self::class, 'ellipse2pathd']],
            ['rect', $convertRectangles, [self::class, 'rect2pathd']],
        ];

        foreach ($conversions as [$tag, $enabled, $converter]) {
            if (!$enabled) {
                continue;
            }
            foreach (self::elementsByTag($xpath, (string) $tag) as $element) {
                $attributes = self::dom2dict($element);
                $override = null;
                if ($attributeParser !== null) {
                    $parsed = $attributeParser($attributes, $element);
                    if (is_array($parsed)) {
                        $attributes = $parsed;
                    } elseif (is_string($parsed)) {
                        $override = $parsed;
                    }
                }

                $d = $override ?? (string) $converter($attributes);
                $path = Path::parse($d, null, $element);
                $matrix = self::transformFor($element, $strictTransformParsing);
                if (!$matrix->isIdentity()) {
                    $path = self::transformPath($path, $matrix);
                }
                $path->element = $element;
                $path->transform = $matrix;

                $paths[] = $path;
                $attributeDictionaries[] = $attributes;
            }
        }

        if (!$returnSvgAttributes) {
            return [$paths, $attributeDictionaries];
        }

        $rootElements = self::elementsByTag($xpath, 'svg');
        $svgAttributes = $rootElements === [] ? [] : self::dom2dict($rootElements[0]);

        return [$paths, $attributeDictionaries, $svgAttributes];
    }

    /** @return list<DOMElement> */
    private static function elementsByTag(DOMXPath $xpath, string $tag): array
    {
        $query = '//svg:' . $tag . ' | //' . $tag;
        $nodes = $xpath->query($query);
        if ($nodes === false) {
            return [];
        }
        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /** Compose the transforms of an element and all its ancestors. */
    private static function transformFor(DOMElement $element, bool $strict): Matrix3
    {
        $ancestors = [];
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $ancestors[] = $node;
        }
        $ancestors = array_reverse($ancestors);

        $matrix = Matrix3::identity();
        foreach ($ancestors as $ancestor) {
            $transform = $ancestor->hasAttribute('transform')
                ? $ancestor->getAttribute('transform')
                : null;
            $matrix = $matrix->multiply(TransformParser::parse($transform, $strict));
        }

        return $matrix;
    }

    private static function loadDocument(string $source, bool $fromString): DOMDocument
    {
        // svg2paths() takes a filename, but accepting markup here makes the
        // wrapper forgiving without changing the documented signature.
        if (!$fromString && str_contains(ltrim($source), '<')) {
            $fromString = true;
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $previous = libxml_use_internal_errors(true);
        $loaded = $fromString
            ? $dom->loadXML($source, LIBXML_NONET)
            : $dom->load($source, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $dom->documentElement === null) {
            throw new InvalidArgumentException('Unable to parse SVG input.');
        }

        return $dom;
    }

    private static function attributeValue(DOMElement|array $element, string $name, mixed $default = null): mixed
    {
        if ($element instanceof DOMElement) {
            return $element->hasAttribute($name) ? $element->getAttribute($name) : $default;
        }

        return array_key_exists($name, $element) ? $element[$name] : $default;
    }

    private static function hasAttribute(DOMElement|array $element, string $name): bool
    {
        if ($element instanceof DOMElement) {
            return $element->hasAttribute($name);
        }

        return array_key_exists($name, $element);
    }

    /**
     * Apply a composed transform to a Path.
     *
     * For paths without arcs this simply forwards to Transform::transformPath().
     * Arc transformations need the large-arc flag; the foundation's
     * Transform::transformArc() currently reads a misspelled property
     * ($largeArc instead of $large_arc), so arc-containing paths are handled
     * by the local equivalent below.  No foundation file is modified.
     */
    public static function transformPath(Path $path, Matrix3 $matrix): Path
    {
        if ($matrix->isIdentity()) {
            return $path;
        }
        foreach ($path as $segment) {
            if ($segment instanceof Arc) {
                return self::transformPathWithArcs($path, $matrix);
            }
        }

        return Transform::transformPath($path, $matrix);
    }

    private static function transformPathWithArcs(Path $path, Matrix3 $matrix): Path
    {
        return Transform::transformSegmentsTogether(
            $path,
            static function (SegmentInterface $segment) use ($matrix): SegmentInterface {
                return $segment instanceof Arc
                    ? self::transformArc($segment, $matrix)
                    : Transform::transformSegment($segment, $matrix);
            }
        );
    }

    /** Local copy of Transform::transformArc() using the correct flag name. */
    private static function transformArc(Arc $arc, Matrix3 $matrix): SegmentInterface
    {
        $newStart = $matrix->applyToPoint($arc->start);
        $newEnd = $matrix->applyToPoint($arc->point(1.0));
        $rxSquared = $arc->radius->real ** 2;
        $rySquared = $arc->radius->imag ** 2;
        if ($rxSquared == 0.0 || $rySquared == 0.0) {
            return new Line($newStart, $newEnd);
        }

        $a = $matrix->get(0, 0);
        $b = $matrix->get(0, 1);
        $c = $matrix->get(1, 0);
        $d = $matrix->get(1, 1);
        $determinant = $a * $d - $b * $c;
        if ($determinant == 0.0) {
            return new Line($newStart, $newEnd);
        }

        $invA = $d / $determinant;
        $invB = -$b / $determinant;
        $invC = -$c / $determinant;
        $invD = $a / $determinant;
        $q11 = 1.0 / $rxSquared;
        $q22 = 1.0 / $rySquared;
        $d11 = $invA * $q11 * $invA + $invC * $q22 * $invC;
        $d12 = $invA * $q11 * $invB + $invC * $q22 * $invD;
        $d22 = $invB * $q11 * $invB + $invD * $q22 * $invD;
        $trace = $d11 + $d22;
        $difference = sqrt(($d11 - $d22) ** 2 + 4.0 * $d12 * $d12);
        $lambda1 = ($trace + $difference) / 2.0;
        $lambda2 = ($trace - $difference) / 2.0;
        if ($lambda1 <= 0.0 || $lambda2 <= 0.0) {
            return new Line($newStart, $newEnd);
        }
        $newRadius = new Complex(1.0 / sqrt($lambda1), 1.0 / sqrt($lambda2));
        if ($newRadius->real == 0.0 || $newRadius->imag == 0.0) {
            return new Line($newStart, $newEnd);
        }
        $eigenvectorX = $d12;
        $eigenvectorY = $lambda1 - $d11;
        if (abs($eigenvectorX) < 1e-15 && abs($eigenvectorY) < 1e-15) {
            $eigenvectorX = 1.0;
            $eigenvectorY = 0.0;
        }
        $rotation = rad2deg(atan2($eigenvectorY, $eigenvectorX));
        $newSweep = $a * $d >= 0.0 ? $arc->sweep : !$arc->sweep;

        return new Arc(
            $newStart,
            $newRadius,
            $arc->rotation + $rotation,
            $arc->large_arc,
            $newSweep,
            $newEnd,
            true
        );
    }

    private static function formatPoint(mixed $x, mixed $y): string
    {
        return (is_string($x) ? $x : self::formatNumber($x))
            . ' '
            . (is_string($y) ? $y : self::formatNumber($y));
    }
}
