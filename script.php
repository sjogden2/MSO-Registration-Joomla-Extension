<?php
/**
 * com_regforms install/update script (Joomla runs it from the package root; scripts/package.php packs it).
 *
 * After every install or update it converts, safe to repeat:
 * - email recipients stored as field codes (before 1.16.0) to field ids: RecipientFields::migrateDatabase(). A recipient
 *   that matches no field stays in the template as a flagged row;
 * - the code-matching autofill of linked forms (before 1.26.0) to Fill from (Starting value): FillFrom::migrateDatabase().
 *   A pair of different types gets a flagged Fill from.
 * What did not convert is listed in the installer messages and the Joomla log.
 *
 * Before an update it widens relationship_type to take 'division' (N50, 1.69.0), so 1.69.0.sql can convert 'root'
 * rows and narrow the column; the widening is here because Joomla's database checker flags any MODIFY that is not
 * the column's final type.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

class Com_regformsInstallerScript
{
    public function preflight(string $type, $parent): bool
    {
        if ($type !== 'update') {
            return true;
        }
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $table = $db->quoteName('#__regforms_form_definitions');
            $column = $db->setQuery('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $db->quote('relationship_type'))->loadAssoc();
            $columnType = (string) ($column['Type'] ?? '');
            if (str_contains($columnType, "'root'") && !str_contains($columnType, "'division'")) {
                $db->setQuery('ALTER TABLE ' . $table . " MODIFY `relationship_type` ENUM('root','division','sub_form','linked') NOT NULL DEFAULT 'root'")->execute();
            }
        } catch (\Throwable $e) {
            Factory::getApplication()->enqueueMessage('com_regforms: preparing the division rename (relationship_type) failed: ' . $e->getMessage(), 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, $parent): bool
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        // The classes are read from the files the installer has just copied (the namespace map may not know them yet)
        $dir = JPATH_ROOT . '/components/com_regforms/src/Service/';
        foreach (['SubmissionValidator', 'RecipientFields', 'FillFrom', 'PairRule', 'PairConfig'] as $class) {
            if (class_exists('Joomla\\Component\\Regforms\\Site\\Service\\' . $class, false)) {
                continue;
            }
            if (!is_file($dir . $class . '.php')) {
                return true;
            }
            require_once $dir . $class . '.php';
        }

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

        try {
            $fill = \Joomla\Component\Regforms\Site\Service\FillFrom::migrateDatabase(Factory::getContainer()->get(DatabaseInterface::class));
        } catch (\Throwable $e) {
            $app->enqueueMessage('com_regforms: converting linked-form autofill to Fill from failed: ' . $e->getMessage(), 'error');

            return false;
        }
        if ($fill['set'] > 0) {
            $app->enqueueMessage('com_regforms: ' . $fill['set'] . ' question(s) of linked forms now fill from the question they matched by code (Fill from, Starting value).', 'message');
        }
        if ($fill['mismatch']) {
            $app->enqueueMessage('com_regforms: ' . implode(' ', $fill['mismatch']), 'warning');
            Log::add('Fill from conversion (1.26.0): ' . implode(' ', $fill['mismatch']), Log::WARNING, 'com_regforms');
        }

        try {
            $pairs = \Joomla\Component\Regforms\Site\Service\PairConfig::migrateDatabase(Factory::getContainer()->get(DatabaseInterface::class));
        } catch (\Throwable $e) {
            $app->enqueueMessage('com_regforms: converting the solver pairings to pair settings failed: ' . $e->getMessage(), 'error');

            return false;
        }
        if ($pairs['converted'] > 0) {
            $app->enqueueMessage('com_regforms: ' . $pairs['converted'] . ' schedule configuration(s) now keep their paired teams in the pair settings (main and alternate team, the paired events, the allowed combinations of times; today\'s rule: overlap in either order).', 'message');
        }
        if ($pairs['dropped']) {
            $app->enqueueMessage('com_regforms: ' . implode(' ', $pairs['dropped']), 'warning');
            Log::add('Pair settings conversion (1.59.0): ' . implode(' ', $pairs['dropped']), Log::WARNING, 'com_regforms');
        }

        return true;
    }
}
