<?php
/**
 * PHPUnit bootstrap: loads Joomla's class libraries from a Joomla 5 install (JOOMLA_ROOT)
 * and maps the component namespaces to this repository.
 */

$joomlaRoot = getenv('JOOMLA_ROOT');
if (!$joomlaRoot || !is_file($joomlaRoot . '/libraries/vendor/autoload.php')) {
    fwrite(STDERR, "Set JOOMLA_ROOT to a Joomla 5 installation (needs libraries/vendor/autoload.php).\n");
    exit(1);
}

define('_JEXEC', 1);
define('JPATH_BASE', $joomlaRoot);
define('JPATH_ROOT', $joomlaRoot);
define('JPATH_LIBRARIES', $joomlaRoot . '/libraries');
define('JPATH_PLATFORM', JPATH_LIBRARIES);

require $joomlaRoot . '/libraries/vendor/autoload.php';

$repo = dirname(__DIR__);
$map = [
    'Joomla\\CMS\\' => $joomlaRoot . '/libraries/src/',
    'Joomla\\Component\\Regforms\\Site\\' => $repo . '/site/src/',
    'Joomla\\Component\\Regforms\\Administrator\\' => $repo . '/admin/src/',
];

spl_autoload_register(function (string $class) use ($map) {
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

// The component's admin and site language files, so code that names things through Text::_() reads as on the site
$language = new \Joomla\CMS\Language\Language('en-GB');
$language->load('com_regforms', $repo . '/admin', 'en-GB', true, false);
$language->load('com_regforms', $repo . '/site', 'en-GB', true, false);
\Joomla\CMS\Factory::$language = $language;
