<?php

use Joomla\Component\Regforms\Site\Service\ShowRules;
use PHPUnit\Framework\TestCase;

/** Show rules (#6): site/src/Service/ShowRules.php, held to the cases media/js/show-rules.js also runs (browser suite). */
class ShowRulesTest extends TestCase
{
    private static function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/show-rule-cases.json'), true);
    }

    public function testRuleCases(): void
    {
        foreach (self::cases()['rule'] as $case) {
            $this->assertSame($case['rule'], ShowRules::rule($case['config']), $case['name']);
            $this->assertSame($case['rule'], ShowRules::rule($case['config'] === null ? null : json_encode($case['config'])), $case['name'] . ' (JSON)');
        }
    }

    public function testMatchesCases(): void
    {
        foreach (self::cases()['matches'] as $case) {
            $this->assertSame($case['shown'], ShowRules::matches($case['rule'], $case['answer']), json_encode($case));
        }
    }

    public function testVisibilityCases(): void
    {
        foreach (self::cases()['visibility'] as $case) {
            $want = [];
            foreach ($case['shown'] as $id => $shown) {
                $want[(int) $id] = $shown;
            }
            $this->assertSame($want, ShowRules::visibility($case['fields'], $case['answers']), $case['name']);
        }
    }

    public function testOperatorsForSourceTypes(): void
    {
        $this->assertSame(['is', 'is_not'], ShowRules::opsFor('MULTIPLE_CHOICE'));
        $this->assertSame(['is', 'is_not'], ShowRules::opsFor('LIST'));
        $this->assertSame(['includes', 'excludes', 'matches', 'not_matches'], ShowRules::opsFor('CHECKBOX'));
        $this->assertSame([], ShowRules::opsFor('TEXT'));
        $this->assertSame([], ShowRules::opsFor('RANK'));
    }

    public function testDescribe(): void
    {
        $this->assertSame('Shown when "Student Grade" is "5th grade"', ShowRules::describe(['fieldId' => 1, 'op' => 'is', 'value' => '5th grade'], 'Student Grade'));
        $this->assertSame('Shown when "Events" does not include "Rocks"', ShowRules::describe(['fieldId' => 1, 'op' => 'excludes', 'value' => 'Rocks'], 'Events'));
        $this->assertSame('Shown when "Events" matches exactly "Rocks" + "Birds"', ShowRules::describe(['fieldId' => 1, 'op' => 'matches', 'value' => ['Rocks', 'Birds']], 'Events'));
    }


    public function testPlannedVisibilityAssumesShownWhereTheDecidingAnswerIsMissing(): void
    {
        $rule = fn (int $source, string $value = 'Yes') => ['fieldId' => $source, 'op' => 'is', 'value' => $value];
        // 1 (no rule) -> 2 when 1 is Yes -> 3 when 2 is Yes; 4 when 1 is No
        $fields = [[1, null], [2, $rule(1)], [3, $rule(2)], [4, $rule(1, 'No')]];
        $plan = function (array $answers, array $above = []) use ($fields): array {
            $unknown = [];
            $s = ShowRules::plannedVisibility($fields, $answers, $above, $unknown);
            return [$s, $unknown];
        };
        [$s, $u] = $plan([]);
        $this->assertSame([1 => 'shown', 2 => 'assumed', 3 => 'assumed', 4 => 'assumed'], $s, 'nothing answered: every ruled question assumed shown');
        $this->assertSame([2 => 1, 3 => 2, 4 => 1], $u);
        [$s, $u] = $plan([1 => 'Yes', 2 => 'Yes']);
        $this->assertSame([1 => 'shown', 2 => 'shown', 3 => 'shown', 4 => 'hidden'], $s);
        $this->assertSame([], $u);
        [$s] = $plan([1 => 'No', 2 => 'Yes']);
        $this->assertSame([1 => 'shown', 2 => 'hidden', 3 => 'hidden', 4 => 'shown'], $s, 'a hidden source hides for certain, whatever its stored answer');
        [$s, $u] = $plan([2 => 'Yes'], [1 => 'assumed']);
        $this->assertSame('assumed', $s[3], 'answered, but its source is only assumed shown');
        [$s] = $plan([2 => 'No']);
        $this->assertSame('hidden', $s[3], 'hidden whether or not 2 is shown');
        // Sources on a form above (9): its states come in as $above
        $below = [[5, $rule(9)], [6, $rule(9, 'No')]];
        $this->assertSame([5 => 'hidden', 6 => 'hidden'], ShowRules::plannedVisibility($below, [9 => 'Yes'], [9 => 'hidden']), 'a source hidden on a form above');
        $unknown = [];
        $this->assertSame([5 => 'assumed', 6 => 'hidden'], ShowRules::plannedVisibility($below, [9 => 'Yes'], [9 => 'assumed'], $unknown));
        $this->assertSame([5 => 9], $unknown, 'without the unknowns of the form above, its assumed source is named');
    }

    public function testPlannedVisibilityFollowsTheRulesNotTheFormOrder(): void
    {
        $rule = fn (int $source, string $value = 'Yes') => ['fieldId' => $source, 'op' => 'is', 'value' => $value];
        // The same rules as above, each question before the one it depends on (N26); keyed in form order
        $fields = [[3, $rule(2)], [4, $rule(1, 'No')], [2, $rule(1)], [1, null]];
        $unknown = [];
        $this->assertSame([3 => 'hidden', 4 => 'shown', 2 => 'hidden', 1 => 'shown'], ShowRules::plannedVisibility($fields, [1 => 'No', 2 => 'Yes'], [], $unknown),
            'a later hidden source hides for certain');
        $this->assertSame([], $unknown);
        $this->assertSame([3 => 'assumed', 4 => 'assumed', 2 => 'assumed', 1 => 'shown'], ShowRules::plannedVisibility($fields, [2 => 'Yes'], [], $unknown));
        $this->assertSame([2 => 1, 3 => 1, 4 => 1], $unknown, 'the unanswered question an assumption rests on, through a later source');
        // A cycle (refused by the admin): its questions are shown, a question depending on one is evaluated
        $cycle = [[1, $rule(2, 'A')], [2, $rule(1, 'B')], [3, $rule(1, 'B')]];
        $this->assertSame([1 => 'shown', 2 => 'shown', 3 => 'hidden'], ShowRules::plannedVisibility($cycle, [1 => 'X', 2 => 'A']));
    }

    public function testEvaluationOrderPutsEachQuestionAfterItsSource(): void
    {
        $rule = fn (int $source) => ['fieldId' => $source, 'op' => 'is', 'value' => 'Yes'];
        $ids = fn (array $fields) => array_column(ShowRules::evaluationOrder($fields), 0);
        $this->assertSame([1, 2, 3], $ids([[1, null], [2, $rule(1)], [3, $rule(2)]]), 'form order when every source is earlier');
        $this->assertSame([3, 2, 1], $ids([[1, $rule(2)], [2, $rule(3)], [3, null]]));
        $this->assertSame([1, 9, 2], $ids([[1, null], [9, $rule(77)], [2, $rule(9)]]), 'a source on a form above is not in the list');
        $order = ShowRules::evaluationOrder([[1, $rule(2)], [2, $rule(1)], [3, $rule(1)]]);
        $this->assertSame([[1, null], [2, null], [3, $rule(1)]], $order, 'the rules on a cycle are left out');
    }
}
