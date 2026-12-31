<?php

namespace Joomla\Component\Regforms\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Document\Document;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Component\Regforms\Site\Service\ErrorLog;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Database\DatabaseInterface;

/**
 * Helper class for the Regforms component.
 */
class RegformsHelper
{
    /**
     * Sanitize a column/field name (mirrors the GAS sanitizeColumnName function).
     */
    public static function sanitizeFieldName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name));
    }

    /** Tooltip of the tournament editor's Save while the tournament is hidden and the status unchanged. */
    public const LOCKED_SAVE_REASON = 'Hidden tournament: only the status can change';

    /**
     * Editors of a hidden tournament are read-only (TournamentLock; tech_docs/ADMIN.md, "Hidden tournaments").
     * When $tournamentId is hidden: every field of $form except $keep becomes read-only (text and textarea
     * `readonly`, so the tournament editor still posts them unchanged; the rest `disabled`), the notice is
     * queued, and true is returned so the view drops its write controls.
     */
    /** Statuses whose public page does more for a manager: draft (test mode) and closed (add, edit, delete; N28). */
    public const MANAGER_VIEW_STATUSES = [TournamentStatus::DRAFT, TournamentStatus::CLOSED];

    /**
     * Whether a backend login is also a login on the public site: Joomla's Shared Sessions with the session name Global
     * Configuration generates when it is switched on (without one, each side keeps its own cookie). $config: the site
     * configuration (JConfig), read directly because the admin application fills in its own session name.
     */
    public static function sharedSessions(?object $config = null): bool
    {
        $config ??= new \JConfig();

        return !empty($config->shared_session) && trim((string) ($config->session_name ?? '')) !== '';
    }

    /**
     * "Show hidden tournaments" (N29): one per-user setting for the Tournaments list and the Submissions landing,
     * off by default; ?show_hidden=1|0 changes it.
     */
    public static function showHidden(): bool
    {
        return (int) Factory::getApplication()->getUserStateFromRequest('com_regforms.show_hidden', 'show_hidden', 0, 'int') === 1;
    }

    /** Number of hidden tournaments (the switch shows it, and is left out when there are none). */
    public static function hiddenCount(): int
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        return (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__regforms_tournaments'))
            ->where($db->quoteName('status') . ' = ' . $db->quote(\Joomla\Component\Regforms\Site\Service\TournamentStatus::HIDDEN)))->loadResult();
    }

    /**
     * The "Show hidden tournaments (N)" switch for a list page ($pageUrl without show_hidden); empty when none is
     * hidden and the switch is off. Changing it reloads the page (media/js/admin-list-switch.js).
     */
    public static function hiddenSwitch(string $pageUrl): string
    {
        $on = self::showHidden();
        $count = self::hiddenCount();
        if ($count === 0 && !$on) {
            return '';
        }
        Factory::getApplication()->getDocument()->getWebAssetManager()->useScript('com_regforms.admin-list-switch');
        $href = \Joomla\CMS\Router\Route::_($pageUrl . '&show_hidden=' . ($on ? 0 : 1), false);

        return '<div class="form-check form-switch mb-2">'
            . '<input class="form-check-input" type="checkbox" role="switch" id="showHiddenTournaments" data-href="'
            . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . ($on ? ' checked' : '') . '>'
            . '<label class="form-check-label small" for="showHiddenTournaments">Show hidden tournaments (' . $count . ')</label>'
            . '</div>';
    }

    /**
     * Why an admin cannot use the public page of a tournament with $status as a manager (N27), or null: the public
     * site decides "manager" from its own login, which a backend login is only with Shared Sessions.
     */
    public static function managerViewHint(string $status, ?object $config = null): ?string
    {
        if (!in_array($status, self::MANAGER_VIEW_STATUSES, true) || self::sharedSessions($config)) {
            return null;
        }

        $fix = 'turn on Shared Sessions (System → Global Configuration → System → Session), or log in on the public site as well.';

        return $status === TournamentStatus::CLOSED
            ? 'Closed: managers can still add, change and delete entries on its public page, but your administrator login does '
                . 'not count there on this site. To do that, ' . $fix . ' Until then the page is read-only for you too.'
            : 'Draft: only managers can open its public page (in test mode), and your administrator login does not count '
                . 'there on this site. To use it, ' . $fix . ' Until then the page is “not found” for you too.';
    }

    /**
     * The manager-view hint (managerViewHint) as a one-line notice for an editor (P2): a short line, the full
     * instructions behind "How", and a dismiss button. Hidden until media/js/admin-editor.js has checked that this
     * admin has not dismissed it for this status in this browser; empty when there is nothing to say.
     */
    public static function managerViewAlert(string $status): string
    {
        $hint = self::managerViewHint($status);
        if ($hint === null) {
            return '';
        }
        $e = fn (string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $key = 'regforms.managerHint.' . $status . '.' . (int) Factory::getApplication()->getIdentity()->id;

        return '<div class="alert alert-warning rf-dismissible regforms-hidden" role="alert" id="managerViewHint" data-dismiss-key="' . $e($key) . '">'
            . '<span class="icon-warning" aria-hidden="true"></span>'
            . '<div class="rf-dismissible-text">' . $e(Text::_('COM_REGFORMS_MANAGER_HINT_' . strtoupper($status)))
            . ' <details class="rf-inline-details"><summary>' . $e(Text::_('COM_REGFORMS_MANAGER_HINT_HOW')) . '</summary> ' . $e($hint) . '</details></div>'
            . '<button type="button" class="btn-close" data-dismiss aria-label="' . $e(Text::_('COM_REGFORMS_MANAGER_HINT_DISMISS')) . '"></button></div>';
    }

    public static function lockEditor(Form $form, int $tournamentId, array $keep = []): bool
    {
        if (!$tournamentId || TournamentLock::lockError(Factory::getContainer()->get(DatabaseInterface::class), $tournamentId) === null) {
            return false;
        }
        foreach ($form->getFieldset() as $field) {
            $type = strtolower($field->type);
            if (in_array($field->fieldname, $keep, true) || $type === 'hidden') {
                continue;
            }
            $form->setFieldAttribute($field->fieldname, in_array($type, ['text', 'textarea', 'number', 'email'], true) ? 'readonly' : 'disabled', 'true', $field->group);
        }
        Factory::getApplication()->enqueueMessage($keep
            ? 'This tournament is hidden, so it is locked: only its status can change. Save a new status to edit anything else.'
            : 'This tournament is hidden, so it is locked: nothing in it can be changed or deleted. To edit it, change the tournament\'s status first.', 'warning');

        return true;
    }

    /**
     * Load the editor save state (media/js/dirty-form.js) on an edit page. $controller is the editor's
     * controller (its toolbar tasks are "<controller>.apply" …); $impactTask, if given, is the AJAX task
     * that previews what a save changes; $stayTasks are toolbar tasks that do not leave the page. The form
     * starts dirty when it was redisplayed after a rejected save (the posted data is in the user state).
     * $cleanReason replaces the disabled Save's tooltip (default "No changes to save").
     */
    public static function useDirtyForm(Document $document, string $controller, ?string $impactTask = null, array $stayTasks = [], ?string $cleanReason = null): void
    {
        $restored = Factory::getApplication()->getUserState('com_regforms.edit.' . $controller . '.data');
        $document->getWebAssetManager()->useScript('com_regforms.dirty-form');
        self::useAdminDialog($document);
        $document->addScriptOptions('com_regforms.dirtyForm', [
            'controller' => $controller,
            'startDirty' => !empty($restored),
            'impactUrl'  => $impactTask ? Route::_('index.php?option=com_regforms&task=' . $impactTask . '&format=json', false) : null,
            'stayTasks'  => $stayTasks,
            'cleanReason' => $cleanReason,
        ]);
    }

    /** The words of the message dialog (media/js/admin-dialog.js) and of the editors' save and leave messages. */
    public const DIALOG_KEYS = [
        'COM_REGFORMS_DIALOG_CLOSE', 'COM_REGFORMS_DIALOG_CANCEL', 'COM_REGFORMS_ERR_RELOAD',
        'COM_REGFORMS_LEAVE_TITLE', 'COM_REGFORMS_LEAVE_TEXT', 'COM_REGFORMS_LEAVE_OK', 'COM_REGFORMS_LEAVE_STAY',
        'COM_REGFORMS_SAVE_NO_CHANGES', 'COM_REGFORMS_SAVE_PROBLEMS_TITLE', 'COM_REGFORMS_SAVE_PROBLEMS_AFTER',
        'COM_REGFORMS_SAVE_REFUSED_TITLE', 'COM_REGFORMS_SAVE_IMPACT_TITLE', 'COM_REGFORMS_SAVE_ANYWAY', 'COM_REGFORMS_SAVE_CHECK_FAILED',
        'COM_REGFORMS_NOT_DELETED_TITLE', 'COM_REGFORMS_NOT_DUPLICATED_TITLE',
    ];

    /**
     * Load the message dialog (P48: every admin message, refusal and confirmation in one <dialog>, never alert() or
     * confirm()) with its words. Pages that load an admin script using it call this (useDirtyForm does).
     */
    public static function useAdminDialog(Document $document): void
    {
        $document->getWebAssetManager()->useScript('com_regforms.admin-dialog');
        foreach (self::DIALOG_KEYS as $key) {
            Text::script($key);
        }
    }

    /**
     * A JSON task's form token check: an invalid or expired token ends the request with Joomla's message, which says
     * to reload the page (one wording for every task; the page's script shows it in the message dialog).
     */
    public static function requireJsonToken(string $method = 'post'): void
    {
        if (Session::checkToken($method)) {
            return;
        }
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo new JsonResponse(null, Text::_('JINVALID_TOKEN'), true);
        Factory::getApplication()->close();
    }

    /**
     * An unexpected failure for the admin: what failed ($whatKey), then what to do and the error log's reference.
     */
    public static function failure(string $whatKey, string $logTitle, \Throwable $e): string
    {
        return Text::_($whatKey) . ' ' . Text::sprintf('COM_REGFORMS_ERR_REFERENCE', ErrorLog::error($logTitle, $e));
    }

    /**
     * Email template event => label (On Submit, On Edit), read from the editor's event field
     * (admin/forms/emailtemplate.xml) so the list and the editor use the same words.
     */
    public static function getEmailEventLabels(): array
    {
        static $labels = null;
        if ($labels === null) {
            $labels = [];
            $xml = simplexml_load_file(__DIR__ . '/../../forms/emailtemplate.xml');
            foreach ($xml->xpath('//field[@name="event"]/option') as $option) {
                $labels[(string) $option['value']] = Text::_(trim((string) $option));
            }
        }

        return $labels;
    }

    /**
     * Get entity type labels.
     */
    public static function getEntityTypes(): array
    {
        return [
            'team' => 'Team',
            'student' => 'Student',
            'parent' => 'Parent',
        ];
    }

    /**
     * Tournament status => translated label, in workflow order.
     */
    public static function getStatusLabels(): array
    {
        $labels = [];
        foreach (TournamentStatus::ALL as $status) {
            $labels[$status] = Text::_('COM_REGFORMS_STATUS_' . strtoupper($status));
        }

        return $labels;
    }

    /**
     * Tournament status => translated one-line description of what it means on the public site.
     */
    public static function getStatusDescriptions(): array
    {
        $descriptions = [];
        foreach (TournamentStatus::ALL as $status) {
            $descriptions[$status] = Text::_('COM_REGFORMS_STATUS_' . strtoupper($status) . '_DESC');
        }

        return $descriptions;
    }

    /**
     * Status field help text: every status with its description, as an HTML list.
     */
    public static function getStatusHelpHtml(): string
    {
        $labels = self::getStatusLabels();
        $items = '';
        foreach (self::getStatusDescriptions() as $status => $description) {
            $items .= '<li><strong>' . htmlspecialchars($labels[$status], ENT_QUOTES, 'UTF-8') . '</strong>: '
                . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        return '<ul class="mb-0 ps-3" id="statusHelp">' . $items . '</ul>';
    }

    /**
     * Chip classes for a tournament status (tech_docs/ADMIN.md, "Colours and actions").
     */
    public static function getStatusBadgeClass(string $status): string
    {
        return 'badge rf-chip ' . match ($status) {
            TournamentStatus::OPEN => 'rf-done',
            TournamentStatus::CLOSED => 'rf-neutral',
            TournamentStatus::HIDDEN => 'rf-hidden',
            default => 'rf-pending',
        };
    }
}
