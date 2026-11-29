<?php

declare(strict_types=1);

namespace SvgPathTools\Io;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use SvgPathTools\Exception\WarningCollector;
use SvgPathTools\Geometry\Path;
use SvgPathTools\Geometry\SegmentInterface;
use SvgPathTools\Math\Matrix3;
use SvgPathTools\Parser\TransformParser;
use SvgPathTools\Tools\Misctools;

/**
 * Port of svgpathtools/document.py: a DOM-style SVG document with helpers
 * for extracting transformed Paths and for editing groups/paths.
 */
class Document
{
    public const SVG_NAMESPACE_URI = 'http://www.w3.org/2000/svg';

    /** @var array<string, string> */
    public const SVG_NAMESPACE = ['svg' => self::SVG_NAMESPACE_URI];

    /** @var array<string, array{class-string, string}> */
    public const CONVERSIONS = [
        'path' => [SvgToPaths::class, 'path2pathd'],
        'circle' => [SvgToPaths::class, 'ellipse2pathd'],
        'ellipse' => [SvgToPaths::class, 'ellipse2pathd'],
        'line' => [SvgToPaths::class, 'line2pathd'],
        'polyline' => [SvgToPaths::class, 'polyline2pathd'],
        'polygon' => [SvgToPaths::class, 'polygon2pathd'],
        'rect' => [SvgToPaths::class, 'rect2pathd'],
    ];

    /** @var array<string, array{class-string, string}> */
    public const CONVERT_ONLY_PATHS = [
        'path' => [SvgToPaths::class, 'path2pathd'],
    ];

    public const SVG_GROUP_TAG = 'svg:g';

    public DOMDocument $tree;
    public DOMElement $root;
    public bool $strictTransformParsing;
    public ?string $originalFilepath = null;

    public function __construct(?string $filepath = null, bool $strictTransformParsing = false)
    {
        $this->strictTransformParsing = $strictTransformParsing;
        $this->tree = new DOMDocument('1.0', 'UTF-8');
        $this->tree->preserveWhiteSpace = false;

        if ($filepath === null) {
            $this->originalFilepath = null;
            $this->root = $this->tree->createElementNS(self::SVG_NAMESPACE_URI, 'svg');
            $this->tree->appendChild($this->root);

            return;
        }

        if (str_contains(ltrim($filepath), '<')) {
            $this->loadXmlString($filepath);
            $this->originalFilepath = null;

            return;
        }

        $previous = libxml_use_internal_errors(true);
        $loaded = $this->tree->load($filepath, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $this->tree->documentElement === null) {
            throw new InvalidArgumentException("Unable to parse SVG file: {$filepath}");
        }
        $this->root = $this->tree->documentElement;
        $this->originalFilepath = $filepath;
    }

    /** Build a Document directly from SVG markup. */
    public static function fromSvgString(string $svgString, bool $strictTransformParsing = false): static
    {
        $document = new static(null, $strictTransformParsing);
        $document->loadXmlString($svgString);

        return $document;
    }

    /**
     * All Paths in the document, with ancestor transforms applied.
     *
     * @param null|callable(DOMElement): bool       $groupFilter
     * @param null|callable(DOMElement): bool       $pathFilter
     * @param null|array<string, callable>          $pathConversions
     * @return list<Path>
     */
    public function paths(
        ?callable $groupFilter = null,
        ?callable $pathFilter = null,
        ?array $pathConversions = null
    ): array {
        return self::flattenedPaths(
            $this->root,
            $groupFilter,
            $pathFilter,
            $pathConversions ?? self::CONVERSIONS,
            self::SVG_GROUP_TAG,
            $this->strictTransformParsing
        );
    }

    /**
     * Flatten the Paths of one group into the root coordinate frame.
     *
     * @param DOMElement|list<string>               $group
     * @param null|callable(DOMElement): bool       $groupFilter
     * @param null|callable(DOMElement): bool       $pathFilter
     * @param null|array<string, callable>          $pathConversions
     * @return list<Path>
     */
    public function pathsFromGroup(
        DOMElement|array $group,
        bool $recursive = true,
        ?callable $groupFilter = null,
        ?callable $pathFilter = null,
        ?array $pathConversions = null
    ): array {
        if (is_array($group)) {
            $resolved = $this->getGroup($group);
            if ($resolved === null) {
                WarningCollector::emit('Could not find the requested group!');

                return [];
            }
            $group = $resolved;
        }

        return self::flattenedPathsFromGroup(
            $group,
            $this->root,
            $recursive,
            $groupFilter,
            $pathFilter,
            $pathConversions ?? self::CONVERSIONS,
            self::SVG_GROUP_TAG,
            $this->strictTransformParsing
        );
    }

    /**
     * Return all Paths inside a group (recursively), in base coordinates.
     * Parent groups of $group are not taken into account; use
     * flattenedPathsFromGroup() when a specific nested group is wanted.
     *
     * @param null|callable(DOMElement): bool  $groupFilter
     * @param null|callable(DOMElement): bool  $pathFilter
     * @param null|array<string, callable>     $pathConversions
     * @return list<Path>
     */
    public static function flattenedPaths(
        DOMElement $group,
        ?callable $groupFilter = null,
        ?callable $pathFilter = null,
        ?array $pathConversions = null,
        string $groupSearchXpath = self::SVG_GROUP_TAG,
        bool $strictTransformParsing = false
    ): array {
        $groupFilter ??= static fn (DOMElement $element): bool => true;
        $pathFilter ??= static fn (DOMElement $element): bool => true;
        $pathConversions ??= self::CONVERSIONS;

        if (!$groupFilter($group)) {
            WarningCollector::emit(
                'The input group [' . self::describe($group) . '] (id attribute: '
                . $group->getAttribute('id') . ') was rejected by the group filter'
            );

            return [];
        }

        $xpath = self::xpathFor($group);
        $groupTag = $groupSearchXpath === self::SVG_GROUP_TAG ? 'g' : trim(str_replace('svg:', '', $groupSearchXpath), '/');

        $initial = TransformParser::parse(
            $group->hasAttribute('transform') ? $group->getAttribute('transform') : null,
            $strictTransformParsing
        );
        /** @var list<array{DOMElement, Matrix3}> $stack */
        $stack = [[$group, $initial]];
        $paths = [];

        while ($stack !== []) {
            [$current, $matrix] = array_pop($stack);

            foreach ($pathConversions as $tag => $converter) {
                foreach (self::directChildren($xpath, $current, (string) $tag) as $element) {
                    if (!$pathFilter($element)) {
                        continue;
                    }
                    $pathMatrix = $matrix->multiply(TransformParser::parse(
                        $element->hasAttribute('transform') ? $element->getAttribute('transform') : null,
                        $strictTransformParsing
                    ));
                    $path = Path::parse((string) $converter($element), null, $element);
                    $path = SvgToPaths::transformPath($path, $pathMatrix);
                    $path->element = $element;
                    $path->transform = $pathMatrix;
                    $paths[] = $path;
                }
            }

            foreach (self::directChildren($xpath, $current, $groupTag) as $child) {
                if (!$groupFilter($child)) {
                    WarningCollector::emit(
                        'The group [' . self::describe($child) . '] was rejected by the group filter'
                    );
                    continue;
                }
                $childMatrix = $matrix->multiply(TransformParser::parse(
                    $child->hasAttribute('transform') ? $child->getAttribute('transform') : null,
                    $strictTransformParsing
                ));
                $stack[] = [$child, $childMatrix];
            }
        }

        return $paths;
    }

    /**
     * Flatten the Paths of a particular group into the root frame.
     *
     * @param null|callable(DOMElement): bool  $groupFilter
     * @param null|callable(DOMElement): bool  $pathFilter
     * @param null|array<string, callable>     $pathConversions
     * @return list<Path>
     */
    public static function flattenedPathsFromGroup(
        DOMElement $groupToFlatten,
        DOMElement $root,
        bool $recursive = true,
        ?callable $groupFilter = null,
        ?callable $pathFilter = null,
        ?array $pathConversions = null,
        string $groupSearchXpath = self::SVG_GROUP_TAG,
        bool $strictTransformParsing = false
    ): array {
        $groupFilter ??= static fn (DOMElement $element): bool => true;
        $pathFilter ??= static fn (DOMElement $element): bool => true;
        $pathConversions ??= self::CONVERSIONS;

        if (!self::isDescendantOrSelf($groupToFlatten, $root)) {
            WarningCollector::emit('The requested group_to_flatten is not a descendant of root');

            return [];
        }

        $xpath = self::xpathFor($root);
        $groupTag = $groupSearchXpath === self::SVG_GROUP_TAG ? 'g' : trim(str_replace('svg:', '', $groupSearchXpath), '/');

        // PHP DOM creates a fresh PHP wrapper per retrieval, so object ids are
        // not stable; node paths are used as identity keys instead.
        $desiredGroups = [self::nodeKey($groupToFlatten) => true];
        if ($recursive) {
            foreach ($xpath->query('.//svg:g | .//g', $groupToFlatten) ?: [] as $node) {
                if ($node instanceof DOMElement) {
                    $desiredGroups[self::nodeKey($node)] = true;
                }
            }
        }

        $ignorePaths = [];
        if (!$root->isSameNode($groupToFlatten)) {
            // Breadth-first search for the route from root to the group.
            /** @var list<list<DOMElement>> $search */
            $search = [[$root]];
            $route = null;
            while ($search !== []) {
                $top = array_shift($search);
                $frontier = $top[count($top) - 1];
                foreach (self::directChildren($xpath, $frontier, $groupTag) as $child) {
                    if ($child->isSameNode($groupToFlatten)) {
                        $route = $top;
                        break 2;
                    }
                    $future = $top;
                    $future[] = $child;
                    $search[] = $future;
                }
            }
            if ($route === null) {
                throw new InvalidArgumentException('The group_to_flatten is not a descendant of the root!');
            }
            foreach ($route as $ancestorGroup) {
                $desiredGroups[self::nodeKey($ancestorGroup)] = true;
                foreach ($pathConversions as $tag => $_converter) {
                    foreach (self::directChildren($xpath, $ancestorGroup, (string) $tag) as $pathElement) {
                        $ignorePaths[self::nodeKey($pathElement)] = true;
                    }
                }
            }
        }

        $desiredGroupFilter = static function (DOMElement $element) use ($desiredGroups, $groupFilter): bool {
            return isset($desiredGroups[self::nodeKey($element)]) && $groupFilter($element);
        };
        $desiredPathFilter = static function (DOMElement $element) use ($ignorePaths, $pathFilter): bool {
            return !isset($ignorePaths[self::nodeKey($element)]) && $pathFilter($element);
        };

        return self::flattenedPaths(
            $root,
            $desiredGroupFilter,
            $desiredPathFilter,
            $pathConversions,
            $groupSearchXpath,
            $strictTransformParsing
        );
    }

    /** Add a new path element to the document, optionally inside a group. */
    public function addPath(Path|SegmentInterface|string $path, ?array $attribs = null, DOMElement|array|null $group = null): DOMElement
    {
        if ($group === null || $group === []) {
            $group = $this->root;
        } elseif (is_array($group)) {
            $group = $this->getOrAddGroup($group);
        } elseif (!$this->containsGroup($group)) {
            WarningCollector::emit('The requested group does not belong to this Document');
        }

        if ($path instanceof Path) {
            $pathSvg = $path->d();
        } elseif ($path instanceof SegmentInterface) {
            $pathSvg = (new Path([$path]))->d();
        } elseif (is_string($path)) {
            $pathSvg = $path;
        } else {
            throw new InvalidArgumentException(
                'Must provide a Path, a path segment type, or a valid SVG path d-string.'
            );
        }

        $attributes = $attribs ?? [];
        $attributes['d'] = $pathSvg;

        $element = $this->tree->createElementNS(self::SVG_NAMESPACE_URI, 'path');
        foreach ($attributes as $key => $value) {
            $element->setAttribute((string) $key, (string) $value);
        }
        $group->appendChild($element);

        return $element;
    }

    public function containsGroup(DOMElement $group): bool
    {
        for ($node = $group; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->isSameNode($this->root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find a group by its nested names; return null when it does not exist.
     *
     * @param list<string> $nestedNames
     */
    public function getGroup(array $nestedNames, string $nameAttr = 'id'): ?DOMElement
    {
        $group = $this->root;
        $names = array_values($nestedNames);
        while ($names !== []) {
            $previous = $group;
            $name = array_shift($names);
            foreach (self::directChildren(self::xpathFor($group), $group, 'g') as $child) {
                if ($child->getAttribute($nameAttr) === $name) {
                    $group = $child;
                    break;
                }
            }
            if ($previous->isSameNode($group)) {
                return null;
            }
        }

        return $group;
    }

    /**
     * Find a group, creating any missing groups along the way.
     *
     * @param list<string> $nestedNames
     */
    public function getOrAddGroup(array $nestedNames, string $nameAttr = 'id'): DOMElement
    {
        $group = $this->root;
        $names = array_values($nestedNames);
        while ($names !== []) {
            $previous = $group;
            $name = array_shift($names);
            foreach (self::directChildren(self::xpathFor($group), $group, 'g') as $child) {
                if ($child->getAttribute($nameAttr) === $name) {
                    $group = $child;
                    break;
                }
            }
            if ($previous->isSameNode($group)) {
                $group = $this->addGroup([$nameAttr => $name], $group);
            }
        }

        return $group;
    }

    /** Add an empty group element. */
    public function addGroup(?array $groupAttribs = null, ?DOMElement $parent = null): DOMElement
    {
        if ($parent === null) {
            $parent = $this->root;
        } elseif (!$this->containsGroup($parent)) {
            WarningCollector::emit('The requested group does not belong to this Document');
        }
        $group = $this->tree->createElementNS(self::SVG_NAMESPACE_URI, 'g');
        foreach ($groupAttribs ?? [] as $key => $value) {
            $group->setAttribute((string) $key, (string) $value);
        }
        $parent->appendChild($group);

        return $group;
    }

    /** Serialize the document with indentation. */
    public function pretty(): string
    {
        $xml = $this->tree->saveXML($this->root) ?: '';
        $pretty = new DOMDocument('1.0', 'UTF-8');
        $pretty->preserveWhiteSpace = false;
        $pretty->formatOutput = true;
        $previous = libxml_use_internal_errors(true);
        $loaded = $pretty->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $xml;
        }

        return $pretty->saveXML() ?: $xml;
    }

    public function save(string $filepath, bool $prettify = false): void
    {
        file_put_contents($filepath, $prettify ? $this->pretty() : (string) $this);
    }

    /** Write to a temporary file and open it in the default browser. */
    public function display(?string $filepath = null): void
    {
        if ($filepath === null) {
            if ($this->originalFilepath === null) {
                $name = 'unnamed';
                $extension = '.svg';
            } else {
                $name = pathinfo($this->originalFilepath, PATHINFO_FILENAME);
                $extension = '.' . pathinfo($this->originalFilepath, PATHINFO_EXTENSION);
            }
            $timestamp = str_replace('.', '-', (string) microtime(true));
            $filepath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name . '_' . $timestamp . $extension;
        }
        $this->save($filepath);
        Misctools::openInBrowser($filepath);
    }

    public function __toString(): string
    {
        return $this->tree->saveXML($this->root) ?: '';
    }

    private function loadXmlString(string $svgString): void
    {
        $previous = libxml_use_internal_errors(true);
        $loaded = $this->tree->loadXML($svgString, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $this->tree->documentElement === null) {
            throw new InvalidArgumentException('Unable to parse SVG string.');
        }
        $this->root = $this->tree->documentElement;
    }

    private static function xpathFor(DOMElement $context): DOMXPath
    {
        $document = $context->ownerDocument ?? new DOMDocument('1.0', 'UTF-8');
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('svg', self::SVG_NAMESPACE_URI);

        return $xpath;
    }

    /**
     * ElementTree's iterfind('svg:tag') / iterfind('tag') only matches direct
     * children; mirror that with a namespaced-or-plain union query.
     *
     * @return list<DOMElement>
     */
    private static function directChildren(DOMXPath $xpath, DOMElement $parent, string $tag): array
    {
        $nodes = $xpath->query('svg:' . $tag . ' | ' . $tag, $parent);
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

    private static function isDescendantOrSelf(DOMElement $element, DOMElement $root): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->isSameNode($root)) {
                return true;
            }
        }

        return false;
    }

    private static function nodeKey(DOMElement $element): string
    {
        $path = $element->getNodePath();

        return $path !== null && $path !== '' ? $path : 'obj:' . spl_object_id($element);
    }

    private static function describe(DOMElement $element): string
    {
        return $element->tagName . (($id = $element->getAttribute('id')) !== '' ? '#' . $id : '');
    }
}
