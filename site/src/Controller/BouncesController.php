<?php

namespace Joomla\Component\Regforms\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\Component\Regforms\Site\Service\BounceCheck;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\Throttle;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\IpHelper;

/**
 * The bounce check's cron URL (plan Phase 12): `index.php?option=com_regforms&task=bounces.check&format=json` with the
 * Options' Cron Key in an `X-RegForms-Key` header (a header, so the key stays out of access logs). Answers 200 when
 * the check ran or had nothing to do, 403 for a missing or wrong key, 429 after too many wrong keys, 500 when the
 * mailbox could not be read: `curl -f` then fails, and the cron job's mail shows why. tech_docs/SECURITY.md "Bounce check".
 */
class BouncesController extends BaseController
{
    /** The Cron Key's shortest length: shorter keys are refused (the URL is public) */
    public const MIN_KEY_LENGTH = 24;
    private const WRONG_KEY_LIMIT = 10;
    private const WRONG_KEY_WINDOW = 3600;

    public function check(): void
    {
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $params = ComponentHelper::getParams('com_regforms');
        $key = (string) $params->get('bounce_cron_key', '');
        $sent = (string) $app->getInput()->server->getString('HTTP_X_REGFORMS_KEY', '');

        try {
            if (strlen($key) < self::MIN_KEY_LENGTH) {
                $this->send(403, false, 'The bounce check URL is not set up: Options → Bounce Mailbox needs a Cron Key of at least '
                    . self::MIN_KEY_LENGTH . ' characters.');
            }
            // An address over the wrong-key limit is refused before its key is compared, the right key included
            $throttle = new Throttle($db);
            $ip = IpHelper::getIp();
            if ($throttle->blocked('bounce_key', $ip, self::WRONG_KEY_LIMIT, self::WRONG_KEY_WINDOW) > 0) {
                $this->send(429, false, 'Too many requests with a wrong key. Try again later.');
            }
            if (!hash_equals($key, $sent)) {
                if ($throttle->hit('bounce_key', $ip, self::WRONG_KEY_LIMIT, self::WRONG_KEY_WINDOW) > 0) {
                    $this->send(429, false, 'Too many requests with a wrong key. Try again later.');
                }
                $this->send(403, false, 'Missing or wrong X-RegForms-Key header.');
            }
            $result = (new BounceCheck($db, $params))->run();
            $this->send($result['status'] === BounceCheck::ERROR ? 500 : 200, $result['status'] !== BounceCheck::ERROR, $result['message'],
                ['status' => $result['status'], 'counts' => $result['counts']]);
        } catch (\Throwable $e) {
            $this->send(500, false, 'The bounce check failed (ref ' . ErrorLog::error('Bounce check URL failed', $e) . ').');
        }
    }

    /** @return never */
    private function send(int $status, bool $ok, string $message, ?array $data = null): void
    {
        $app = Factory::getApplication();
        $app->setHeader('status', (string) $status, true);
        $app->setHeader('Cache-Control', 'no-store', true);
        $app->mimeType = 'application/json';
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $app->sendHeaders();
        echo new JsonResponse($data, $message, !$ok);
        $app->close();
    }
}
