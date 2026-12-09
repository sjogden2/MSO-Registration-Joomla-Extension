<?php
/**
 * com_regforms install/update script (Joomla runs it from the package root; scripts/package.php packs it).
 *
 * After every install or update it converts email recipients stored as field codes (before 1.16.0) to field
 * ids: RecipientFields::migrateDatabase(). Safe to repeat. A recipient that matches no field stays in the
 * template as a flagged row and is listed in the installer messages and the Joomla log.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

class Com_regformsInstallerScript
{
    public function postflight(string $type, $parent): bool
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        // The class is read from the files the installer has just copied (the namespace map may not know them yet)
        $file = JPATH_ROOT . '/components/com_regforms/src/Service/RecipientFields.php';
        if (!is_file($file)) {
            return true;
        }
        require_once $file;

        $app = Factory::getApplication();
        try {
            $result = \Joomla\Component\Regforms\Site\Service\RecipientFields::migrateDatabase(Factory::getContainer()->get(DatabaseInterface::class));
        } catch (\Throwable $e) {
            $app->enqueueMessage('com_regforms: converting email recipients to field ids failed: ' . $e->getMessage(), 'error');

            return false;
        }

        if ($result['templates'] > 0) {
            $app->enqueueMessage('com_regforms: ' . $result['templates'] . ' email template(s) now send to their recipients by field instead of by field code.', 'message');
        }
        if ($result['missing']) {
            $lines = array_map(fn ($m) => 'template #' . $m['template'] . ': "' . $m['code'] . '"', $result['missing']);
            $app->enqueueMessage('com_regforms: these email recipients match no field and are kept flagged; open the template and choose a field - ' . implode('; ', $lines), 'warning');
            Log::add('Recipients matching no field after the 1.16.0 conversion: ' . implode('; ', $lines), Log::WARNING, 'com_regforms');
        }

        return true;
    }
}
