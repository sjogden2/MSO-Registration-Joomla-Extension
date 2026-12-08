<?php

namespace Joomla\Component\Regforms\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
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
            $this->throttle('write', $this->clientIp(), self::WRITE_LIMIT, self::WRITE_WINDOW);

            return $this->getFormModel()->submitForm($this->jsonPayload());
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
            $this->throttle('write', $this->clientIp(), self::WRITE_LIMIT, self::WRITE_WINDOW);

            return $this->getFormModel()->updateSubmission($this->jsonPayload());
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
                throw new ValidationException('Missing field_id or parent_uuid.');
            }

            // Managers also get draft tournaments' data, for the draft preview
            $isManager = (bool) Factory::getApplication()->getIdentity()->authorise('core.manage', 'com_regforms');

            return $this->getFormModel()->getScheduleContext($fieldId, $parentUuid, $editUuid ?: null, $isManager);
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
            $this->throttle('write', $this->clientIp(), self::WRITE_LIMIT, self::WRITE_WINDOW);

            $uuid = Factory::getApplication()->getInput()->getString('submission_uuid', '');
            if ($uuid === '') {
                throw new ValidationException('Missing submission UUID.');
            }

            $this->getFormModel()->deleteSubmission($uuid);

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
                throw new ValidationException('Missing submission UUID.');
            }

            $this->throttle('resend-ip', $this->clientIp(), self::RESEND_IP_LIMIT, self::RESEND_IP_WINDOW);
            $this->throttle('resend-submission', $uuid, 1, self::RESEND_COOLDOWN_SECONDS);

            $sent = $this->getFormModel()->resendSubmissionEmail($uuid);

            return ['status' => 'OK', 'sent' => $sent];
        }, 'Email sent successfully.');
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
                'Something went wrong while processing your request. Please try again, or contact the organisers and quote reference ' . $ref . '.',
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

    private function requirePost(): void
    {
        if (Factory::getApplication()->getInput()->getMethod() !== 'POST') {
            throw new ValidationException('This request must be sent with POST.');
        }
    }

    private function jsonPayload(): array
    {
        $data = json_decode(Factory::getApplication()->getInput()->json->getRaw(), true);
        if (!is_array($data) || empty($data)) {
            throw new ValidationException('Invalid payload.');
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
            throw new ValidationException('Too many requests. Please wait ' . $this->humanSeconds($retryAfter) . ' and try again.');
        }
    }

    private function humanSeconds(int $seconds): string
    {
        return $seconds < 90 ? $seconds . ' seconds' : (int) ceil($seconds / 60) . ' minutes';
    }
}
