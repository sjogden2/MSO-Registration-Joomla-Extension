<?php

namespace Joomla\Component\Regforms\Administrator\Table;

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Factory;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\Component\Regforms\Administrator\Service\ListOrder;
use Joomla\Component\Regforms\Site\Service\TournamentLock;
use Joomla\Component\Regforms\Site\Service\TournamentSender;
use Joomla\Component\Regforms\Site\Service\TournamentStatus;
use Joomla\Database\DatabaseDriver;

class TournamentTable extends Table
{
    /** The form order the editor posted (N25), and the order check() planned to write in store(). */
    private ?array $postedOrder = null;
    private ?array $orderPlan = null;

    public function setPostedOrder(?array $ids): void
    {
        $this->postedOrder = $ids;
    }

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__regforms_tournaments', 'id', $db);
    }

    public function check(): bool
    {
        if (empty($this->title)) {
            $this->setError(Text::_('COM_REGFORMS_ERR_TOURNAMENT_NO_TITLE'));
            return false;
        }

        $this->slug = self::cleanSlug((string) $this->slug, (string) $this->title);

        // A digits-only slug would be read as a tournament ID by the site (FormModel::getTournament)
        if (ctype_digit((string) $this->slug)) {
            $this->setError(Text::_('COM_REGFORMS_ERR_TOURNAMENT_SLUG_DIGITS'));
            return false;
        }

        $db = $this->getDbo();
        $clash = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__regforms_tournaments'))
                ->where($db->quoteName('slug') . ' = ' . $db->quote($this->slug))
                ->where($db->quoteName('id') . ' != ' . (int) $this->id)
        )->loadResult();
        if ($clash) {
            $this->setError(Text::sprintf('COM_REGFORMS_ERR_TOURNAMENT_SLUG_TAKEN', $this->slug));
            return false;
        }

        if (empty($this->status)) {
            $this->status = 'draft';
        }

        $this->track_history = (int) ($this->track_history ?? 1) ? 1 : 0;
        $this->setup_check = (int) ($this->setup_check ?? 1) ? 1 : 0;

        // Sender (#30): line breaks never reach a mail header; a From must be on a domain the site sends for
        foreach (['email_from', 'email_from_name', 'email_reply_to'] as $col) {
            $this->{$col} = trim(preg_replace('/[\r\n]+/', ' ', (string) ($this->{$col} ?? '')));
        }
        $error = TournamentSender::nameError($this->email_from_name)
            ?? TournamentSender::replyToError($this->email_reply_to)
            ?? TournamentSender::fromError($this->email_from, self::senderDomains());
        if ($error !== null) {
            $this->setError($error);
            return false;
        }

        // The form order (N25), as the editor lists the forms: refused when the list changed elsewhere meanwhile
        $this->orderPlan = null;
        if ((int) $this->id && $this->postedOrder !== null) {
            $plan = ListOrder::formsPlan($db, (int) $this->id, $this->postedOrder);
            if (is_string($plan)) {
                $this->setError($plan);
                return false;
            }
            $this->orderPlan = $plan;
        }

        return true;
    }

    /** Domains a tournament From address may use on this site (component option, else the site's From domain). */
    public static function senderDomains(): array
    {
        return TournamentSender::allowedDomains(
            (string) ComponentHelper::getParams('com_regforms')->get('sender_domains', ''),
            (string) Factory::getApplication()->get('mailfrom', '')
        );
    }

    /** The slug as stored: the site reads it with the CMD filter, so anything outside it is made URL-safe. */
    public static function cleanSlug(string $slug, string $title): string
    {
        if ($slug === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
            return OutputFilter::stringURLSafe($slug !== '' ? $slug : $title);
        }

        return $slug;
    }

    /** Columns a save may not change while the tournament is hidden, with the language keys of their names. */
    private const LOCKED_COLUMNS = ['title' => 'COM_REGFORMS_LOCKED_TITLE', 'slug' => 'COM_REGFORMS_LOCKED_SLUG', 'notes' => 'COM_REGFORMS_LOCKED_NOTES',
        'bcc_emails' => 'COM_REGFORMS_LOCKED_BCC', 'email_from_name' => 'COM_REGFORMS_LOCKED_FROM_NAME', 'email_reply_to' => 'COM_REGFORMS_LOCKED_REPLY_TO',
        'email_from' => 'COM_REGFORMS_LOCKED_FROM', 'track_history' => 'COM_REGFORMS_LOCKED_HISTORY', 'setup_check' => 'COM_REGFORMS_LOCKED_SETUP_CHECK'];

    public function store($updateNulls = false): bool
    {
        // A hidden tournament is locked; the one save allowed changes only its status, away from hidden
        if ((int) $this->id) {
            $stored = $this->getDbo()->setQuery($this->getDbo()->getQuery(true)
                ->select('*')->from($this->getDbo()->quoteName($this->_tbl))->where('id = ' . (int) $this->id))->loadAssoc();
            if ($stored && $stored['status'] === TournamentStatus::HIDDEN) {
                if ($this->status === TournamentStatus::HIDDEN) {
                    $this->setError(Text::_(TournamentLock::MESSAGE_KEY));
                    return false;
                }
                // Compared as the editor posts them (textarea line breaks, surrounding blanks)
                $norm = fn ($v) => trim(str_replace("\r\n", "\n", (string) $v));
                $changed = array_map(fn ($key) => Text::_($key),
                    array_values(array_filter(self::LOCKED_COLUMNS, fn ($label, $col) => $norm($this->{$col}) !== $norm($stored[$col]), ARRAY_FILTER_USE_BOTH)));
                if ($this->orderPlan) {
                    $changed[] = Text::_('COM_REGFORMS_LOCKED_FORM_ORDER');
                }
                if ($changed) {
                    $this->setError(Text::sprintf('COM_REGFORMS_ERR_TOURNAMENT_HIDDEN_CHANGES', implode(', ', $changed)));
                    return false;
                }
            }
        }

        $date = Factory::getDate()->toSql();

        if (empty($this->id)) {
            $this->created = $date;
        }

        $this->modified = $date;

        if (!$this->orderPlan) {
            return parent::store($updateNulls);
        }
        $db = $this->getDbo();
        $db->transactionStart();
        try {
            if (!parent::store($updateNulls)) {
                $db->transactionRollback();
                return false;
            }
            ListOrder::write($db, '#__regforms_form_definitions', $this->orderPlan);
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
        $this->orderPlan = null;

        return true;
    }

    public function delete($pk = null): bool
    {
        $lock = TournamentLock::lockError($this->getDbo(), (int) ($pk ?? $this->id));
        if ($lock !== null) {
            $this->setError($lock);
            return false;
        }

        return parent::delete($pk);
    }
}
