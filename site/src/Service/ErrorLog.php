<?php

namespace Joomla\Component\Regforms\Site\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Log\Log;

/**
 * Writes component errors to administrator/logs/com_regforms.php (Joomla log path).
 */
class ErrorLog
{
    private static bool $registered = false;

    /**
     * Log an error and return a short reference that can be shown to the user.
     */
    public static function error(string $message, ?\Throwable $e = null): string
    {
        self::register();

        $ref = bin2hex(random_bytes(4));
        $line = '[ref ' . $ref . '] ' . $message;
        if ($e) {
            $line .= ' — ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
        }

        Log::add($line, Log::ERROR, 'com_regforms');

        return $ref;
    }

    public static function warning(string $message): void
    {
        self::register();
        Log::add($message, Log::WARNING, 'com_regforms');
    }

    private static function register(): void
    {
        if (!self::$registered) {
            Log::addLogger(['text_file' => 'com_regforms.php'], Log::ALL, ['com_regforms']);
            self::$registered = true;
        }
    }
}
