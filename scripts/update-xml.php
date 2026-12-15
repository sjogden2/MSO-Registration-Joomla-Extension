<?php
/**
 * Write the Joomla update server file for the built package: updates.xml next to the zip.
 *
 * Usage: php scripts/update-xml.php <download-url> <info-url> [<zip>]
 * Run scripts/package.php first; <zip> defaults to build/com_regforms-<version>.zip.
 * Release flow: tech_docs/MAINTENANCE.md "Releasing".
 */

$root = dirname(__DIR__);
[$downloadUrl, $infoUrl] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!preg_match('#^https://#', $downloadUrl) || !preg_match('#^https://#', $infoUrl)) {
    fwrite(STDERR, "Usage: php scripts/update-xml.php <https download-url> <https info-url> [<zip>]\n");
    exit(1);
}

$manifest = simplexml_load_file($root . '/regforms.xml');
if (!$manifest) {
    fwrite(STDERR, "Cannot read regforms.xml\n");
    exit(1);
}
$version = (string) $manifest->version;
$zip = $argv[3] ?? $root . '/build/com_regforms-' . $version . '.zip';
if (!is_file($zip)) {
    fwrite(STDERR, "Package not found: $zip (run php scripts/package.php first)\n");
    exit(1);
}

$doc = new DOMDocument('1.0', 'utf-8');
$doc->formatOutput = true;
$update = $doc->appendChild($doc->createElement('updates'))->appendChild($doc->createElement('update'));
$add = function (DOMElement $parent, string $name, string $text = '', array $attrs = []) use ($doc): DOMElement {
    $el = $parent->appendChild($doc->createElement($name));
    if ($text !== '') {
        $el->appendChild($doc->createTextNode($text));
    }
    foreach ($attrs as $k => $v) {
        $el->setAttribute($k, $v);
    }
    return $el;
};

// Joomla matches an update to the installed extension by element + type + client.
$add($update, 'name', 'Registration Forms');
$add($update, 'description', 'Registration Forms ' . $version);
$add($update, 'element', 'com_regforms');
$add($update, 'type', 'component');
$add($update, 'client', 'administrator');
$add($update, 'version', $version);
$add($update, 'infourl', $infoUrl, ['title' => 'Release notes']);
$downloads = $add($update, 'downloads');
$add($downloads, 'downloadurl', $downloadUrl, ['type' => 'full', 'format' => 'zip']);
$add($update, 'sha256', hash_file('sha256', $zip));
$tags = $add($update, 'tags');
$add($tags, 'tag', 'stable');
// A regex on the Joomla version: other majors are not offered this update.
$add($update, 'targetplatform', '', ['name' => 'joomla', 'version' => '5\.']);

$out = dirname($zip) . '/updates.xml';
if (file_put_contents($out, $doc->saveXML()) === false) {
    fwrite(STDERR, "Cannot write $out\n");
    exit(1);
}
echo "Wrote $out ($version)\n";
