<?php

namespace Joomla\Component\Regforms\Site\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Factory;
use Joomla\CMS\Response\JsonResponse;

class FormController extends BaseController
{
    private const RESEND_COOLDOWN_SECONDS = 60;
    /**
     * Get form structure as JSON for the frontend renderer.
     * Called via AJAX: index.php?option=com_regforms&task=form.getStructure&format=json
     */
    public function getStructure(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();

        $formDefId = $input->getInt('form_definition_id', 0);
        $fkValue = $input->getString('fk_value', '');
        $submissionUuid = $input->getString('submission_uuid', '');

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        $result = $model->getFormStructure($formDefId, $fkValue ?: null, $submissionUuid ?: null);

        echo new JsonResponse($result);
        $app->close();
    }

    /**
     * Submit form data.
     * Called via AJAX: index.php?option=com_regforms&task=form.submit&format=json
     */
    public function submit(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();

        $payload = $input->json->getRaw();
        $data = json_decode($payload, true);

        if (empty($data)) {
            echo new JsonResponse(null, 'Invalid payload.', true);
            $app->close();
            return;
        }

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        try {
            $result = $model->submitForm($data);
            echo new JsonResponse($result);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * Update an existing submission.
     * Called via AJAX: index.php?option=com_regforms&task=form.update&format=json
     */
    public function update(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $payload = $app->getInput()->json->getRaw();
        $data = json_decode($payload, true);

        if (empty($data) || empty($data['submission_uuid'])) {
            echo new JsonResponse(null, 'Invalid payload or missing submission UUID.', true);
            $app->close();
            return;
        }

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        try {
            $result = $model->updateSubmission($data);
            echo new JsonResponse($result);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * Get schedule context data for a SCHEDULE field.
     * Called via AJAX: index.php?option=com_regforms&task=form.getScheduleData&format=json
     */
    public function getScheduleData(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $input = $app->getInput();

        $fieldId = $input->getInt('field_id', 0);
        $parentUuid = $input->getString('parent_uuid', '');
        $editUuid = $input->getString('edit_uuid', '');

        if (!$fieldId || !$parentUuid) {
            echo new JsonResponse(null, 'Missing field_id or parent_uuid.', true);
            $app->close();
            return;
        }

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        try {
            $result = $model->getScheduleContext($fieldId, $parentUuid, $editUuid ?: null);
            echo new JsonResponse($result);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * Delete a submission and its descendants.
     * Called via AJAX: index.php?option=com_regforms&task=form.delete&format=json
     */
    public function delete(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        $submissionUuid = $app->getInput()->getString('submission_uuid', '');

        if (empty($submissionUuid)) {
            echo new JsonResponse(null, 'Missing submission UUID.', true);
            $app->close();
            return;
        }

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        try {
            $model->deleteSubmission($submissionUuid);
            echo new JsonResponse(['status' => 'OK']);
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }

    /**
     * Resend on_submit emails for a submission.
     */
    public function resendEmail(): void
    {
        $app = Factory::getApplication();
        header('Cache-Control: no-cache, no-store, must-revalidate');

        // Rate limit: one resend per cooldown period
        $session = $app->getSession();
        $lastResend = $session->get('com_regforms.last_resend', 0);
        $now = time();
        if ($now - $lastResend < self::RESEND_COOLDOWN_SECONDS) {
            $remaining = self::RESEND_COOLDOWN_SECONDS - ($now - $lastResend);
            echo new JsonResponse(null, "Please wait {$remaining} seconds before resending.", true);
            $app->close();
            return;
        }

        $submissionUuid = $app->getInput()->getString('submission_uuid', '');

        if (empty($submissionUuid)) {
            echo new JsonResponse(null, 'Missing submission UUID.', true);
            $app->close();
            return;
        }

        /** @var \Joomla\Component\Regforms\Site\Model\FormModel $model */
        $model = $this->getModel('Form');

        try {
            $model->resendSubmissionEmail($submissionUuid);
            $session->set('com_regforms.last_resend', $now);
            echo new JsonResponse(null, 'Email sent successfully.');
        } catch (\Exception $e) {
            echo new JsonResponse(null, $e->getMessage(), true);
        }

        $app->close();
    }
}
