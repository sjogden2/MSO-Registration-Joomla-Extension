<?php

use Joomla\CMS\Version;
use PHPUnit\Framework\TestCase;

/**
 * The Joomla update server: the manifest's <updateservers> and scripts/update-xml.php (tech_docs/MAINTENANCE.md "Releasing").
 */
class UpdateServerTest extends TestCase
{
    private string $root;
    private string $dir;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir() . '/regforms-update-xml-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    /** @return array{0: int, 1: string} exit code, stderr+stdout */
    private function script(array $args): array
    {
        $cmd = array_merge([PHP_BINARY, $this->root . '/scripts/update-xml.php'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($proc), $out];
    }

    public function testManifestPointsAtTheLatestReleaseAsset(): void
    {
        $manifest = simplexml_load_file($this->root . '/regforms.xml');
        $servers = $manifest->updateservers->server;
        $this->assertCount(1, $servers);
        $this->assertSame('extension', (string) $servers[0]['type']);
        $this->assertSame(
            'https://github.com/sjogden2/MSO-Registration-Joomla-Extension/releases/latest/download/updates.xml',
            trim((string) $servers[0])
        );
    }

    public function testWritesAnUpdateJoomlaMatchesToThisComponent(): void
    {
        $zip = $this->dir . '/pkg.zip';
        file_put_contents($zip, 'package bytes');
        [$code, $out] = $this->script(['https://example.org/pkg.zip', 'https://example.org/notes', $zip]);
        $this->assertSame(0, $code, $out);

        $xml = simplexml_load_file($this->dir . '/updates.xml');
        $u = $xml->update;
        $version = (string) simplexml_load_file($this->root . '/regforms.xml')->version;
        $this->assertSame('com_regforms', (string) $u->element);
        $this->assertSame('component', (string) $u->type);
        $this->assertSame('administrator', (string) $u->client);
        $this->assertSame($version, (string) $u->version);
        $this->assertSame('https://example.org/pkg.zip', (string) $u->downloads->downloadurl);
        $this->assertSame('full', (string) $u->downloads->downloadurl['type']);
        $this->assertSame('zip', (string) $u->downloads->downloadurl['format']);
        $this->assertSame(hash('sha256', 'package bytes'), (string) $u->sha256);
        $this->assertSame('stable', (string) $u->tags->tag);
        $this->assertSame('joomla', (string) $u->targetplatform['name']);

        // Joomla's ExtensionAdapter tests this regex against JVERSION; an update for another major is silently not offered.
        $this->assertSame(1, preg_match('/^' . $u->targetplatform['version'] . '/', Version::MAJOR_VERSION . '.' . Version::MINOR_VERSION . '.' . Version::PATCH_VERSION),
            'targetplatform must match the Joomla the tests run on');
        $this->assertSame(0, preg_match('/^' . $u->targetplatform['version'] . '/', '50.0.0'));
    }

    public function testRefusesAMissingPackageOrUrls(): void
    {
        [$code, $out] = $this->script(['https://example.org/pkg.zip', 'https://example.org/notes', $this->dir . '/missing.zip']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Package not found', $out);

        [$code, $out] = $this->script(['http://example.org/pkg.zip', 'https://example.org/notes']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage', $out);
        $this->assertFileDoesNotExist($this->dir . '/updates.xml');
    }
}
