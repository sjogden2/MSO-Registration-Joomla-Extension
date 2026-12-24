<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

/**
 * The order of a form's questions and a tournament's forms, saved with the editor's Save (N25): the editor posts
 * the ids in the order its list shows them, and sort_order becomes each one's position. Joomla-free apart from write().
 * Rules: tech_docs/ADMIN.md, "Saving".
 */
final class ListOrder
{
    /**
     * The order the tournament editor lists forms in: each form under its parent, depth first.
     *
     * @param array $rows [[id, parent id], ...] in sort order; a parent not among them counts as none
     * @return int[]
     */
    public static function treeOrder(array $rows): array
    {
        $ids = array_map(fn ($r) => (int) $r[0], $rows);
        $children = [];
        foreach ($rows as [$id, $parent]) {
            $parent = in_array((int) $parent, $ids, true) ? (int) $parent : 0;
            $children[$parent][] = (int) $id;
        }
        $out = [];
        $walk = function (int $parent) use (&$walk, &$out, $children): void {
            foreach ($children[$parent] ?? [] as $id) {
                if (!in_array($id, $out, true)) {
                    $out[] = $id;
                    $walk($id);
                }
            }
        };
        $walk(0);

        return $out;
    }

    /**
     * What a save does with the posted order.
     *
     * @param int[] $stored  the ids as the editor lists them now (stored order)
     * @param array $posted  the ids as the page showed them on Save
     * @param string $noun   'questions' or 'forms', for the refusal
     * @return int[]|string|null  null: nothing to write (unchanged, also when one was added elsewhere meanwhile);
     *                            the ids in their new order; or why the save is refused
     */
    public static function plan(array $stored, array $posted, string $noun): array|string|null
    {
        $refused = 'Nothing was saved: the list of ' . $noun . ' changed since this page was opened (one was added or deleted elsewhere). '
            . 'Reload the page and change the order again.';
        $ids = [];
        foreach ($posted as $id) {
            $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
            if (!in_array($id, $stored, true) || in_array($id, $ids, true)) {
                return $refused;
            }
            $ids[] = $id;
        }
        if ($ids === array_values(array_intersect($stored, $ids))) {
            return null;
        }

        return count($ids) === count($stored) ? $ids : $refused;
    }

    /** plan() for the questions of form $formId (the form editor's list: by sort_order, then id). */
    public static function questionsPlan(DatabaseInterface $db, int $formId, array $posted): array|string|null
    {
        $stored = array_map('intval', $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__regforms_form_fields'))
            ->where($db->quoteName('form_definition_id') . ' = ' . $formId)
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadColumn() ?: []);

        return self::plan($stored, $posted, 'questions');
    }

    /** plan() for the forms of tournament $tournamentId (the tournament editor's list: treeOrder()). */
    public static function formsPlan(DatabaseInterface $db, int $tournamentId, array $posted): array|string|null
    {
        $rows = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['id', 'parent_form_id']))
            ->from($db->quoteName('#__regforms_form_definitions'))
            ->where($db->quoteName('tournament_id') . ' = ' . $tournamentId)
            ->order([$db->quoteName('sort_order'), $db->quoteName('id')]))->loadRowList() ?: [];

        return self::plan(self::treeOrder($rows), $posted, 'forms');
    }

    /** sort_order = position, for the ids of $table in this order (inside the caller's transaction). */
    public static function write(DatabaseInterface $db, string $table, array $ids): void
    {
        foreach (array_values($ids) as $sort => $id) {
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName($table))
                ->set($db->quoteName('sort_order') . ' = ' . (int) $sort)
                ->where($db->quoteName('id') . ' = ' . (int) $id))->execute();
        }
    }
}
