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
}
