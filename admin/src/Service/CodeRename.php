<?php

namespace Joomla\Component\Regforms\Administrator\Service;

defined('_JEXEC') or die;

use Joomla\Component\Regforms\Site\Service\Placeholders;
use Joomla\Database\DatabaseInterface;

/**
 * Renaming a field code or a form code rewrites the email placeholders that use it, in
 * every template of the tournament (tech_docs/EMAIL_SYSTEM.md, "Renaming codes"; decided rules in the
 * N19 notes). Resolution follows EmailService (DefinitionSnapshot::resolutionPath):
 *  - field x of form F renamed to y: [[F:x]] everywhere; a bare [[x]] where F is the
 *    only form on that token's path with a field x. Where another form on the path also has an x, the
 *    token is listed for review and not changed.
 *  - form code renamed: [[old:…]] and [[#list|#table|#each|#linkedFormURL:old]].
 *  - refused when an existing placeholder already uses the new code where it would then start to mean the
 *    renamed field or form.
 * Email recipients are not rewritten: they are stored as field ids (RecipientFields).
 */
class CodeRename
{
    public function __construct(private DefinitionSnapshot $def)
    {
    }

    /**
     * What renaming field $fieldId to $newCode does:
     * ['refusals' => [string], 'templates' => [id => ['subject', 'body', 'changes' => [[old, new]…]]],
     *  'ambiguous' => [string], 'from' => old code, 'to' => new code]
     */
    public function fieldRename(int $fieldId, string $newCode): array
    {
        $def = $this->def;
        $formId = 0;
        foreach ($def->fields as $fid => $fields) {
            if (isset($fields[$fieldId])) {
                $formId = $fid;
            }
        }
        $field = $def->fields[$formId][$fieldId] ?? null;
        $plan = ['refusals' => [], 'templates' => [], 'ambiguous' => [], 'from' => $field->name ?? '', 'to' => $newCode];
        if (!$field || $field->name === $newCode) {
            return $plan;
        }
        $old = $field->name;
        $fc = $def->forms[$formId]->code;

        // How a bare code resolves on a path: 'here' (only F), 'ambiguous' (F and another form), null (not F)
        $bare = function (array $path, string $code) use ($def, $formId): ?string {
            $holders = $def->formsWithField($path, $code);
            if (!in_array($formId, $holders, true)) {
                return null;
            }
            return count($holders) === 1 ? 'here' : 'ambiguous';
        };

        foreach ($def->templates as $tpl) {
            $tf = $tpl->form_definition_id;
            $label = $def->templateLabel($tpl);
            foreach ($def->templateTokens($tpl) as $t) {
                if ($t['kind'] !== 'simple') {
                    continue;
                }
                $path = $def->resolutionPath($tf, $t['each']);
                if ($t['key'] === "$fc:$newCode" || ($t['key'] === $newCode && in_array($formId, $path, true))) {
                    $plan['refusals'][] = 'The ' . $label . ' already uses [[' . $t['key'] . ']]; after the rename it would show this field '
                        . 'instead of what it shows now. Change that placeholder first, or choose another code.';
                }
            }
            $ambiguous = [];
            $rewrite = function (array $t) use ($def, $tf, $fc, $old, $newCode, $bare, &$ambiguous): ?string {
                if ($t['kind'] !== 'simple') {
                    return null;
                }
                if ($t['key'] === "$fc:$old") {
                    return "$fc:$newCode";
                }
                if ($t['key'] !== $old) {
                    return null;
                }
                $how = $bare($def->resolutionPath($tf, $t['each']), $old);
                if ($how === 'ambiguous') {
                    $ambiguous['[[' . $old . ']]' . ($t['each'] !== null ? ' inside [[#each:' . $t['each'] . ']]' : '')] = true;
                }
                return $how === 'here' ? $newCode : null;
            };
            [$subject, $c1] = Placeholders::rewrite((string) $tpl->subject, $rewrite);
            [$body, $c2] = Placeholders::rewrite((string) $tpl->body, $rewrite);

            $this->collect($plan, $tpl, $subject, $c1, $body, $c2);
            foreach (array_keys($ambiguous) as $what) {
                $plan['ambiguous'][] = $what . ' in the ' . $label . ' (another form on its path also has a field "' . $old . '")';
            }
        }


        return $plan;
    }

    /** What renaming form $formId's code to $newCode does (same shape as fieldRename()). */
    public function formRename(int $formId, string $newCode): array
    {
        $def = $this->def;
        $old = $def->forms[$formId]->code ?? '';
        $plan = ['refusals' => [], 'templates' => [], 'ambiguous' => [], 'from' => $old, 'to' => $newCode];
        if ($old === '' || $old === $newCode) {
            return $plan;
        }
        if (($other = $def->formByCode($newCode)) && $other !== $formId) {
            $plan['refusals'][] = 'The form "' . $def->forms[$other]->title . '" already uses the code "' . $newCode . '". Form codes must be unique within a tournament.';
        }
        $prefix = fn (string $key, string $code) => str_starts_with($key, $code . ':');

        foreach ($def->templates as $tpl) {
            $label = $def->templateLabel($tpl);
            foreach ($def->templateTokens($tpl) as $t) {
                if (($t['kind'] === 'simple' && $prefix($t['key'], $newCode)) || ($t['kind'] === 'block' && $t['code'] === $newCode)) {
                    $plan['refusals'][] = 'The ' . $label . ' already uses [[' . ($t['kind'] === 'simple' ? $t['key'] : '#' . $t['block'] . ':' . $t['code'])
                        . ']]; after the rename it would refer to this form. Change that placeholder first, or choose another code.';
                }
            }
            $rewrite = function (array $t) use ($old, $newCode, $prefix): ?string {
                if ($t['kind'] === 'simple' && $prefix($t['key'], $old)) {
                    return $newCode . substr($t['key'], strlen($old));
                }
                return $t['kind'] === 'block' && $t['code'] === $old ? $newCode : null;
            };
            [$subject, $c1] = Placeholders::rewrite((string) $tpl->subject, $rewrite);
            [$body, $c2] = Placeholders::rewrite((string) $tpl->body, $rewrite);

            $this->collect($plan, $tpl, $subject, $c1, $body, $c2);
        }

        return $plan;
    }

    /** Write the rewritten templates of a plan (call inside the transaction that stores the rename). */
    public static function apply(DatabaseInterface $db, array $plan): void
    {
        foreach ($plan['templates'] as $id => $tpl) {
            $set = [
                $db->quoteName('subject') . ' = ' . $db->quote($tpl['subject']),
                $db->quoteName('body') . ' = ' . $db->quote($tpl['body']),
            ];
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__regforms_email_templates'))
                ->set($set)
                ->where($db->quoteName('id') . ' = ' . (int) $id))->execute();
        }
    }

    /** The plan as dialog groups: [['title' => …, 'lines' => […]], …] (empty when the rename touches nothing). */
    public static function impactGroups(array $plan, string $what): array
    {
        $groups = [];
        if ($plan['templates']) {
            $lines = [];
            foreach ($plan['templates'] as $tpl) {
                $counts = [];
                foreach ($tpl['changes'] as [$from, $to]) {
                    $counts["$from → $to"] = ($counts["$from → $to"] ?? 0) + 1;
                }
                $lines[] = $tpl['label'] . ': ' . implode(', ', array_map(fn ($k, $n) => $k . ($n > 1 ? " ($n×)" : ''), array_keys($counts), $counts));
            }
            $groups[] = ['title' => 'Renaming the ' . $what . ' "' . $plan['from'] . '" to "' . $plan['to'] . '" rewrites these email placeholders:', 'lines' => $lines];
        }
        if ($plan['ambiguous']) {
            $groups[] = ['title' => 'Not changed — check these by hand (they could mean more than one field):', 'lines' => $plan['ambiguous']];
        }

        return $groups;
    }

    private function collect(array &$plan, object $tpl, string $subject, array $c1, string $body, array $c2): void
    {
        if (!$c1 && !$c2) {
            return;
        }
        $plan['templates'][$tpl->id] = [
            'label'            => $this->def->templateLabel($tpl),
            'subject'          => $subject,
            'body'             => $body,
            'changes'          => array_merge($c1, $c2),
        ];
    }
}
