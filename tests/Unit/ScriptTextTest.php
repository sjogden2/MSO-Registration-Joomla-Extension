<?php

use Joomla\Component\Regforms\Site\Service\ScriptText;
use PHPUnit\Framework\TestCase;

/**
 * The language keys of the public side: ScriptText's lists match what the scripts read, and every key the site code
 * names is in a language file (the public pages load the site file only). tech_docs/FRONTEND.md.
 */
class ScriptTextTest extends TestCase
{
    private static function ini(string $side): array
    {
        return parse_ini_file(__DIR__ . '/../../' . $side . '/language/en-GB/com_regforms.ini') ?: [];
    }

    private static function keysIn(string $file, bool $scriptOnly = false): array
    {
        preg_match_all($scriptOnly ? "/RegForms\\.tn?\\('(COM_REGFORMS_[A-Z0-9_]+)'/" : "/'(COM_REGFORMS_[A-Z0-9_]+)'/", file_get_contents($file), $m);

        return array_values(array_unique($m[1]));
    }

    private static function fileOf(string $script): string
    {
        return __DIR__ . '/../../' . ($script === 'summary' ? 'site/tmpl/form/default_summary.php' : 'media/js/' . $script . '.js');
    }

    public function testEveryListedKeyIsInTheSiteFile(): void
    {
        $site = self::ini('site');
        foreach (ScriptText::KEYS as $script => $keys) {
            $this->assertSame([], array_values(array_diff($keys, array_keys($site))), $script . ': listed but not in the site language file');
        }
    }

    public function testEachScriptListsTheSiteKeysItReads(): void
    {
        $site = self::ini('site');
        $admin = self::ini('admin');
        foreach (ScriptText::KEYS as $script => $keys) {
            foreach (self::keysIn(self::fileOf($script), $script === 'summary') as $key) {
                if (isset($site[$key])) {
                    $this->assertContains($key, $keys, $script . ' reads ' . $key . ' but ScriptText does not list it');
                } elseif (!isset($admin[$key])) {
                    // A prefix a script completes (pair-rule: _MAIN / _ALTERNATE) names listed keys
                    $this->assertNotEmpty(array_filter($keys, fn ($k) => str_starts_with($k, $key . '_')), $script . ': ' . $key . ' is in no language file');
                }
            }
        }
    }

    public function testEveryScriptThatReadsKeysHasAList(): void
    {
        foreach (glob(__DIR__ . '/../../media/js/*.js') as $file) {
            if (str_contains(file_get_contents($file), 'RegForms.t(') || str_contains(file_get_contents($file), 'RegForms.tn(')) {
                $script = basename($file, '.js');
                $this->assertTrue($script === 'text' || isset(ScriptText::KEYS[$script]), $script . ' reads language keys but has no ScriptText list');
            }
        }
    }

    public function testEachScriptThatReadsKeysLoadsTextJsFirst(): void
    {
        $assets = json_decode(file_get_contents(__DIR__ . '/../../media/joomla.asset.json'), true)['assets'];
        foreach ($assets as $a) {
            $deps = $a['dependencies'] ?? [];
            // A style cannot depend on a script (Joomla refuses the whole page)
            $this->assertTrue($a['type'] === 'script' || !in_array('com_regforms.text', $deps, true), $a['name'] . ' (' . $a['type'] . ') depends on com_regforms.text');
            if ($a['type'] === 'script' && str_starts_with($a['uri'], 'com_regforms/')) {
                $src = file_get_contents(__DIR__ . '/../../media/js/' . substr($a['uri'], strlen('com_regforms/')));
                if (preg_match('/RegForms\\.tn?\\(/', $src) && $a['name'] !== 'com_regforms.text') {
                    $this->assertContains('com_regforms.text', $deps, $a['name'] . ' calls RegForms.t without depending on com_regforms.text');
                }
            }
        }
    }

    public function testTheSiteCodeNamesOnlyKeysThatExist(): void
    {
        $site = self::ini('site');
        $admin = self::ini('admin');
        $files = array_merge(glob(__DIR__ . '/../../site/src/*/*.php'), glob(__DIR__ . '/../../site/src/*/*/*.php'),
            glob(__DIR__ . '/../../site/tmpl/form/*.php'), glob(__DIR__ . '/../../site/tmpl/form/fields/*.php'));
        foreach ($files as $file) {
            // Pages and requests of the public site load the site file only; services run in the admin too
            $publicOnly = !str_contains($file, '/site/src/Service/');
            foreach (self::keysIn($file) as $key) {
                if (str_ends_with($key, '_')) {
                    continue;   // a prefix the code completes
                }
                $this->assertTrue(isset($site[$key]) || (!$publicOnly && isset($admin[$key])), basename($file) . ' names ' . $key . ', which is in no language file it can read');
            }
        }
    }
}
