<?php

namespace Joomla\Component\Regforms\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Site\Exception\ValidationException;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\Throttle;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\IpHelper;

/**
 * Public AJAX endpoints. Access is by submission UUID (capability links) — see tech_docs/SECURITY.md.
 */
class FormController extends BaseController
{
    /** Per-IP limit on submit / update / delete requests. */
    private const WRITE_LIMIT = 60;
    private const WRITE_WINDOW = 3600;

    /** Per-IP limit on resend requests, and minimum gap between resends of the same submission. */
    private const RESEND_IP_LIMIT = 20;
    private const RESEND_IP_WINDOW = 3600;
    private const RESEND_COOLDOWN_SECONDS = 60;

    /**
     * Submit form data.
     * Called via AJAX: index.php?option=com_regforms&task=form.submit&format=json
     */
    public function submit(): void
    {
        $this->respond(function () {
            $this->requirePost();
            $this->throttleWrite();

            return $this->getFormModel()->submitForm($this->jsonPayload(), $this->isManagerWrite());
        });
    }

    /**
     * Update an existing submission.
     * Called via AJAX: index.php?option=com_regforms&task=form.update&format=json
     */
    public function update(): void
    {
        $this->respond(function () {
            $this->requirePost();
            $this->throttleWrite();

            return $this->getFormModel()->updateSubmission($this->jsonPayload(), $this->isManagerWrite());
        });
    }

    /**
     * Get schedule context data for a SCHEDULE field.
     * Called via AJAX: index.php?option=com_regforms&task=form.getScheduleData&format=json
     *
     * Edit pages pass edit_uuid (the parent is resolved server-side); new linked forms pass parent_uuid.
     */
    public function getScheduleData(): void
    {
        $this->respond(function () {
            $input = Factory::getApplication()->getInput();
            $fieldId = $input->getInt('field_id', 0);
            $parentUuid = $input->getString('parent_uuid', '');
            $editUuid = $input->getString('edit_uuid', '');

            if (!$fieldId || (!$parentUuid && !$editUuid)) {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
            }

            // Managers also get draft tournaments' data (test mode); a read, so no token needed
            return $this->getFormModel()->getScheduleContext($fieldId, $parentUuid, $editUuid ?: null, $this->isManager());
        });
    }

    /**
     * Delete a sub-form entry and its descendants.
     * Called via AJAX: index.php?option=com_regforms&task=form.delete&format=json
     */
    public function delete(): void
    {
        $this->respond(function () {
            $this->requirePost();
            $this->throttleWrite();

            $uuid = Factory::getApplication()->getInput()->getString('submission_uuid', '');
            if ($uuid === '') {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
            }

            $this->getFormModel()->deleteSubmission($uuid, $this->isManagerWrite());

            return ['status' => 'OK'];
        });
    }

    /**
     * Resend on_submit emails for a submission.
     * Called via AJAX: index.php?option=com_regforms&task=form.resendEmail&format=json
     */
    public function resendEmail(): void
    {
        $this->respond(function () {
            $this->requirePost();

            $uuid = Factory::getApplication()->getInput()->getString('submission_uuid', '');
            if ($uuid === '') {
                throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
            }

            $this->throttle('resend-ip', $this->clientIp(), self::RESEND_IP_LIMIT, self::RESEND_IP_WINDOW);
            $this->throttle('resend-submission', $uuid, 1, self::RESEND_COOLDOWN_SECONDS);

            $sent = $this->getFormModel()->resendSubmissionEmail($uuid, $this->isManagerWrite());

            return ['status' => 'OK', 'sent' => $sent];
        }, Text::_('COM_REGFORMS_EMAIL_RESENT'));
    }

    /**
     * Run an endpoint body and emit a JSON response.
     * ValidationException messages are shown to the user; anything else is logged and replaced
     * by a generic message carrying a log reference.
     */
    private function respond(callable $body, ?string $successMessage = null): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate', true);
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);

        try {
            $response = new JsonResponse($body(), $successMessage);
        } catch (ValidationException $e) {
            $response = new JsonResponse(null, $e->getMessage(), true);
        } catch (\Throwable $e) {
            $ref = ErrorLog::error('Unhandled error in ' . $this->getTask(), $e);
            $response = new JsonResponse(
                null,
                Text::sprintf('COM_REGFORMS_ERR_UNEXPECTED', $ref),
                true
            );
        }

        $app->sendHeaders();
        echo $response;
        $app->close();
    }

    /**
     * @return \Joomla\Component\Regforms\Site\Model\FormModel
     */
    private function getFormModel()
    {
        return $this->getModel('Form');
    }

    /** The visitor has core.manage on com_regforms (sees draft tournaments in test mode). */
    private function isManager(): bool
    {
        return (bool) Factory::getApplication()->getIdentity()->authorise('core.manage', 'com_regforms');
    }

    /**
     * A manager write: core.manage AND the session's CSRF token (X-CSRF-Token header). Only these may
     * write to draft tournaments; without the token, another site could make an admin's browser do it.
     */
    private function isManagerWrite(): bool
    {
        return $this->isManager() && Session::checkToken('post');
    }

    /** Per-IP write limit; managers are exempt (they test many submissions from one address). */
    private function throttleWrite(): void
    {
        if (!$this->isManager()) {
            $this->throttle('write', $this->clientIp(), self::WRITE_LIMIT, self::WRITE_WINDOW);
        }
    }

    private function requirePost(): void
    {
        if (Factory::getApplication()->getInput()->getMethod() !== 'POST') {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }
    }

    private function jsonPayload(): array
    {
        $data = json_decode(Factory::getApplication()->getInput()->json->getRaw(), true);
        if (!is_array($data) || empty($data)) {
            throw new ValidationException(Text::_('COM_REGFORMS_ERR_BAD_REQUEST'));
        }

        return $data;
    }

    private function clientIp(): string
    {
        return (string) (IpHelper::getIp() ?: 'unknown');
    }

    private function throttle(string $bucket, string $key, int $limit, int $window): void
    {
        $retryAfter = (new Throttle(Factory::getContainer()->get(DatabaseInterface::class)))
            ->hit($bucket, $key, $limit, $window);

        if ($retryAfter > 0) {
            throw new ValidationException(Text::sprintf('COM_REGFORMS_ERR_THROTTLED', $this->humanSeconds($retryAfter)));
        }
    }

    private function humanSeconds(int $seconds): string
    {
        return $seconds < 90 ? Text::plural('COM_REGFORMS_N_SECONDS', $seconds) : Text::plural('COM_REGFORMS_N_MINUTES', (int) ceil($seconds / 60));
    }
}
