<?php

use PHPUnit\Framework\TestCase;

/**
 * Component CSS custom properties are namespaced --rf-* (tech_docs/MAINTENANCE.md, "Colour tokens").
 * Host templates (Atum, Cassiopeia) read unprefixed names such as --success and --border.
 */
class CssTokensTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** Foreign namespaces our files may declare or read: DayPilot's theme variables and Bootstrap's. */
    private const FOREIGN = '/^--(dp|bs)-/';

    /**
     * Data properties: set per element by a template (style="--rf-depth: N"), read by CSS with a fallback.
     * They carry data, not colours, so they are not vars.css tokens (tech_docs/MAINTENANCE.md, "Styling").
     */
    private const DATA = ['--rf-depth'];

    /** Atum theme variables the --rf-admin-* tokens alias; read in vars.css only, so admin CSS goes through tokens. */
    private const ATUM = [
        '--body-color', '--body-bg', '--secondary-color', '--secondary-bg', '--tertiary-bg', '--border-color',
        '--link-color', '--danger', '--danger-bg-subtle', '--danger-text-emphasis', '--success', '--warning',
        '--warning-bg-subtle', '--warning-text-emphasis',
        '--white', '--gray-300', '--gray-700', '--gray-900',
    ];

    private static function declaredIn(string $css): array
    {
        preg_match_all('/(?<![A-Za-z0-9_-])(--[A-Za-z][A-Za-z0-9-]*)\s*:/', $css, $m);
        return array_unique($m[1]);
    }

    /** Our stylesheets, scripts and templates (vendored DayPilot builds excluded). */
    private static function sources(): array
    {
        $files = array_merge(
            glob(self::ROOT . '/media/css/*.css'),
            glob(self::ROOT . '/media/js/*.js'),
            glob(self::ROOT . '/admin/tmpl/*/*.php'),
            glob(self::ROOT . '/site/tmpl/*/*.php')
        );
        return array_values(array_filter($files, fn ($f) => !str_contains($f, '.min.')));
    }

    public function testVarsCssDeclaresOnlyRfTokens(): void
    {
        $names = self::declaredIn(file_get_contents(self::ROOT . '/media/css/vars.css'));
        $this->assertNotEmpty($names);
        $bad = array_filter($names, fn ($n) => !str_starts_with($n, '--rf-'));
        $this->assertSame([], array_values($bad), 'vars.css declares tokens outside the --rf- namespace');
    }

    public function testNoOtherFileDeclaresUnprefixedProperties(): void
    {
        $bad = [];
        foreach (self::sources() as $f) {
            if (str_ends_with($f, '/vars.css')) {
                continue;
            }
            foreach (self::declaredIn(file_get_contents($f)) as $n) {
                if (!preg_match(self::FOREIGN, $n) && !in_array($n, self::DATA, true)) {
                    $bad[] = basename($f) . ': ' . $n;
                }
            }
        }
        $this->assertSame([], $bad, 'custom properties belong in vars.css as --rf-* tokens');
    }

    public function testEveryTokenReadIsDeclared(): void
    {
        $declared = array_flip(self::declaredIn(file_get_contents(self::ROOT . '/media/css/vars.css')));
        $bad = [];
        foreach (self::sources() as $f) {
            // var(--x) in CSS / inline styles, and '--x' strings passed to getPropertyValue() in JS
            preg_match_all('/var\(\s*(--[A-Za-z][A-Za-z0-9-]*)|[\'"`](--[A-Za-z][A-Za-z0-9-]*)[\'"`]/', file_get_contents($f), $m);
            $host = str_ends_with($f, '/vars.css') ? self::ATUM : [];
            foreach (array_filter(array_merge($m[1], $m[2])) as $n) {
                if (!isset($declared[$n]) && !preg_match(self::FOREIGN, $n) && !in_array($n, $host, true) && !in_array($n, self::DATA, true)) {
                    $bad[] = basename($f) . ': ' . $n;
                }
            }
        }
        $this->assertSame([], array_values(array_unique($bad)), 'reads a token vars.css does not declare');
    }

    /** Each slot state's legend swatch (schedule-timeline.css) uses the state's background token in SLOT_CONFIG. */
    public function testLegendSwatchesMatchSlotConfig(): void
    {
        preg_match('/const SLOT_CONFIG = \{(.*?)\n\s*\};/s', file_get_contents(self::ROOT . '/media/js/schedule-timeline.js'), $block);
        preg_match_all("/^\s*(\w+):\s*\{.*tokens: \['(--[\w-]+)'/m", $block[1] ?? '', $js, PREG_SET_ORDER);
        preg_match_all('/\.dp-schedule-legend-swatch--(\w+)\s*\{\s*background:\s*var\((--[\w-]+)\);\s*\}/', file_get_contents(self::ROOT . '/media/css/schedule-timeline.css'), $css, PREG_SET_ORDER);
        $fromJs = array_column($js, 2, 1);
        $fromCss = array_column($css, 2, 1);
        ksort($fromJs);
        ksort($fromCss);
        $this->assertCount(10, $fromJs, 'SLOT_CONFIG states not found');
        $this->assertSame($fromJs, $fromCss, 'legend swatch classes differ from SLOT_CONFIG background tokens');
    }
}
