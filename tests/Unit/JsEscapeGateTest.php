<?php

use PHPUnit\Framework\TestCase;

/**
 * HTML built in JS escapes quotes too: the textContent -> innerHTML trick leaves " and ' as they are, so a value
 * put in an attribute (title="…") ends it early and the rest of the value becomes markup. Students' names and
 * email subjects (answers) reach admin pages that way (found with plan Phase 7, U10).
 */
class JsEscapeGateTest extends TestCase
{
    private const PATTERN = '/textContent\s*=\s*[^;]+;\s*return\s+\w+\.innerHTML/';

    public function testNoScriptEscapesThroughInnerHtml(): void
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 2) . '/media/js/*.js') as $file) {
            if (str_ends_with($file, '.min.js')) {
                continue;
            }
            if (preg_match(self::PATTERN, (string) file_get_contents($file))) {
                $found[] = basename($file);
            }
        }
        $this->assertSame([], $found, 'escape with a replace of & < > " \' instead');
    }

    public function testThePatternFindsBothForms(): void
    {
        $this->assertMatchesRegularExpression(self::PATTERN, "function e(s) { const div = document.createElement('div'); div.textContent = s ?? ''; return div.innerHTML; }");
        $this->assertMatchesRegularExpression(self::PATTERN, "const esc = (s) => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };");
    }
}
