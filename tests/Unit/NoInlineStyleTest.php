<?php

use PHPUnit\Framework\TestCase;

/**
 * Styling lives in stylesheets (tech_docs/MAINTENANCE.md, "Styling"): templates and scripts use classes,
 * the .regforms-hidden class, or a style attribute that only carries data as --rf-* custom properties.
 */
class NoInlineStyleTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** Files allowed to write styles, with the reason. */
    private const ALLOWED_FILES = [
        // HTML email markup: mail clients drop stylesheets
        'site/src/Service/EmailService.php',
    ];

    /** style="…" in markup, in PHP strings and in JS strings (also an escaped \"). */
    private const STYLE_ATTR = '/(?<![\w-])style\s*=\s*\\\\?(["\'])((?:<\?(?:php|=).*?\?>|(?!\\\\?\1).)*)\\\\?\1/';

    /** Style writes from JS. */
    private const STYLE_JS = '/\.style\b|\bcssText\b|setAttribute\(\s*[\'"]style[\'"]/';

    private static function sources(): array
    {
        $files = [];
        foreach (['admin/tmpl', 'admin/src', 'site/tmpl', 'site/src'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $dir));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getExtension() === 'php') {
                    $files[] = $f->getPathname();
                }
            }
        }
        foreach (glob(self::ROOT . '/media/js/*.js') as $f) {
            if (!str_contains($f, '.min.')) {
                $files[] = $f;
            }
        }
        sort($files);
        return $files;
    }

    /** True when a style attribute's content is only custom-property declarations (data, not presentation). */
    private static function onlyDataProperties(string $content): bool
    {
        $content = preg_replace('/<\?(?:php|=).*?\?>/s', 'X', $content);
        foreach (array_filter(array_map('trim', explode(';', $content)), 'strlen') as $decl) {
            if (!preg_match('/^--rf-[a-z0-9-]+\s*:/', $decl)) {
                return false;
            }
        }
        return true;
    }

    /** @return string[] "file:line  text" for every inline style outside the allow-list */
    public static function violations(array $files): array
    {
        $bad = [];
        foreach ($files as $f) {
            $rel = ltrim(str_replace(realpath(self::ROOT), '', realpath($f)), '/');
            if (in_array($rel, self::ALLOWED_FILES, true)) {
                continue;
            }
            foreach (file($f) as $n => $line) {
                $hit = preg_match(self::STYLE_JS, $line);
                if (!$hit && preg_match_all(self::STYLE_ATTR, $line, $m)) {
                    foreach ($m[2] as $content) {
                        $hit = $hit || !self::onlyDataProperties($content);
                    }
                }
                if ($hit) {
                    $bad[] = $rel . ':' . ($n + 1) . '  ' . trim($line);
                }
            }
        }
        return $bad;
    }

    public function testNoInlineStyles(): void
    {
        $this->assertSame([], self::violations(self::sources()), 'inline styles: use a class in a stylesheet (tech_docs/MAINTENANCE.md, "Styling")');
    }

    /** The gate must catch each kind of violation and let the allowed forms through. */
    public function testGateCatchesSeededViolations(): void
    {
        $dir = sys_get_temp_dir() . '/rf-style-gate-' . getmypid();
        @mkdir($dir);
        $seeded = [
            'a.php' => '<div style="display:none;">',
            'b.php' => '<input class="x" value="<?php echo $v; ?>" style="width:140px;">',
            'c.js'  => 'el.style.display = "none";',
            'd.js'  => 'input.style.cssText = "width:90px";',
            'e.js'  => "row.setAttribute('style', 'opacity:.5');",
            'f.js'  => 'html += `<span style="background:${c};"></span>`;',
            'g.php' => '<div style="--rf-depth: 2; margin-left: 2rem">',
            'h.js'  => 'html += "<td style=\"width:80px\">";',
        ];
        $allowed = [
            'ok1.php' => '<div class="row" style="--rf-depth: <?php echo (int) $depth; ?>;">',
            'ok2.js'  => 'const style = getComputedStyle(el); style.getPropertyValue("--rf-x");',
            'ok3.js'  => 'document.styleSheets.length; el.classList.toggle("regforms-hidden", !on);',
        ];
        foreach ($seeded + $allowed as $name => $code) {
            file_put_contents("$dir/$name", $code . "\n");
        }
        try {
            $hits = array_map(fn ($v) => basename(explode(':', $v)[0]), self::violations(glob("$dir/*")));
            sort($hits);
            $this->assertSame(array_keys($seeded), $hits);
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }
}
