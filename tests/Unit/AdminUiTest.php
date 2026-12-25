<?php

use PHPUnit\Framework\TestCase;

/**
 * Admin screens use only the agreed colour map (tech_docs/ADMIN.md, "Colours and actions"):
 * component classes (.rf-btn, .rf-btn-danger, .rf-chip …), Atum's .btn-primary / .btn-danger / .btn-link,
 * alerts and .text-muted. No other Bootstrap colour classes, no colour literals in templates or admin JS.
 */
class AdminUiTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** Bootstrap colour classes outside the map (a leading "rf-" or other prefix is a different class). */
    private const FORBIDDEN = '/(?<![\w-])(btn-outline-[a-z]+|btn-(?:secondary|success|warning|info|light|dark)|bg-(?:primary|secondary|success|danger|warning|info|light|dark)|text-(?:primary|secondary|success|danger|warning|info|dark|white|light))(?![\w-])/';

    /** Inline colours: style attributes or JS style assignments that set a colour. */
    private const INLINE_COLOUR = '/(?:style\s*=\s*["\'][^"\']*|\.style\.(?:cssText|color|background\w*)\s*=\s*["\'`][^"\'`]*)(?:#[0-9a-fA-F]{3,8}\b|rgba?\(|(?<![\w-])(?:color|background(?:-color)?)\s*:)/';

    private static function files(): array
    {
        return array_merge(
            glob(self::ROOT . '/admin/tmpl/*/*.php'),
            glob(self::ROOT . '/admin/src/Helper/*.php'),
            array_map(fn ($f) => self::ROOT . '/media/js/' . $f, ['admin-submissions.js', 'form-definition-editor.js', 'form-builder.js', 'formfield-editor.js', 'emailtemplate-editor.js', 'schedulesolver.js', 'multi-column-editor.js'])
        );
    }

    public function testOnlyMappedColourClasses(): void
    {
        $bad = [];
        foreach (self::files() as $f) {
            foreach (file($f) as $n => $line) {
                if (preg_match_all(self::FORBIDDEN, $line, $m)) {
                    $bad[] = basename(dirname($f)) . '/' . basename($f) . ':' . ($n + 1) . ' ' . implode(', ', $m[1]);
                }
            }
        }
        $this->assertSame([], $bad, 'colour classes outside the admin colour map');
    }

    public function testNoInlineColours(): void
    {
        $bad = [];
        foreach (self::files() as $f) {
            foreach (file($f) as $n => $line) {
                if (preg_match(self::INLINE_COLOUR, $line)) {
                    $bad[] = basename(dirname($f)) . '/' . basename($f) . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $bad, 'inline colours: use a class driven by --rf-admin-* tokens');
    }
}
