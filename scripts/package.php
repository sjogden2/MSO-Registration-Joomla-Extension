<?php
/**
 * Build an installable Joomla package: build/com_regforms-<version>.zip
 *
 * Usage: php scripts/package.php (CI's release job uses this; tech_docs/MAINTENANCE.md "Releasing")
 * Packs the working tree's regforms.xml, script.php, admin/, site/ and media/ (what the manifest installs).
 */

$root = dirname(__DIR__);
$manifest = simplexml_load_file($root . '/regforms.xml');
if (!$manifest) {
    fwrite(STDERR, "Cannot read regforms.xml\n");
    exit(1);
}

$version = (string) $manifest->version;
$outDir = $root . '/build';
$outFile = $outDir . '/com_regforms-' . $version . '.zip';

if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "Cannot create $outDir\n");
    exit(1);
}
@unlink($outFile);

$zip = new ZipArchive();
if ($zip->open($outFile, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Cannot create $outFile\n");
    exit(1);
}

$zip->addFile($root . '/regforms.xml', 'regforms.xml');
$zip->addFile($root . '/script.php', 'script.php');
$count = 2;

foreach (['admin', 'site', 'media'] as $dir) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        $name = $file->getFilename();
        if ($name === '.DS_Store' || $name === 'Thumbs.db') {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $zip->addFile($file->getPathname(), str_replace(DIRECTORY_SEPARATOR, '/', $relative));
        $count++;
    }
}

$zip->close();
echo "Built $outFile ($count files)\n";
