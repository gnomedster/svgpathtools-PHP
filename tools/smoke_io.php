<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SvgPathTools\Geometry\Path;
use SvgPathTools\Io\Document;
use SvgPathTools\Io\Paths2Svg;
use SvgPathTools\Io\SaxDocument;
use SvgPathTools\Io\SvgToPaths;

$failures = 0;
function check(string $name, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "PASS {$name}\n";
    } else {
        ++$failures;
        echo "FAIL {$name} {$detail}\n";
    }
}

$svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100">
  <path d="M 10,10 L 90,10 L 90,90 Z" stroke="red"/>
  <rect x="20" y="20" width="30" height="40"/>
  <circle cx="50" cy="50" r="10"/>
  <g id="group1"><path d="M 0,0 L 5,5"/></g>
</svg>
SVG;

[$paths, $attributes] = SvgToPaths::svgstr2paths($svg, true);
check('svgstr2paths count', count($paths) === 4, (string) count($paths));
check('first path segments', count($paths[0]) === 3, (string) count($paths[0]));
check('attributes captured', isset($attributes[0]['stroke']) && $attributes[0]['stroke'] === 'red', json_encode($attributes[0] ?? null));

$document = Document::fromSvgString($svg);
$documentPaths = $document->paths();
check('document paths', count($documentPaths) >= 2, (string) count($documentPaths));
check('document xml', str_contains((string) $document, '<svg'), (string) $document);

$drawing = Paths2Svg::paths2Drawing([$paths[0]], text: 'label');
$output = $drawing?->saveXML() ?? '';
check('paths2Drawing output', str_contains($output, '<svg'), substr($output, 0, 80));

$svgFile = tempnam(sys_get_temp_dir(), 'wsvg') . '.svg';
Paths2Svg::wsvg([$paths[0]], filename: $svgFile, text: 'label');
check('wsvg writes file', is_file($svgFile) && str_contains((string) file_get_contents($svgFile), '<svg'));
unlink($svgFile);

$saxFile = tempnam(sys_get_temp_dir(), 'svg') . '.svg';
file_put_contents($saxFile, $svg);
$sax = new SaxDocument($saxFile);
$saxPaths = $sax->flattenAllPaths();
check('sax paths', count($saxPaths) >= 1, (string) count($saxPaths));
unlink($saxFile);

check('path2pathd', SvgToPaths::path2pathd(Path::parse('M 0,0 L 10,0')) === 'M 0,0 L 10,0', SvgToPaths::path2pathd(Path::parse('M 0,0 L 10,0')));

echo $failures === 0 ? "ALL I/O SMOKE TESTS PASSED\n" : "{$failures} I/O SMOKE TEST(S) FAILED\n";
exit($failures === 0 ? 0 : 1);
