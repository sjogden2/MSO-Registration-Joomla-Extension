<?php

namespace Joomla\Component\Regforms\Tests;

use Joomla\Component\Regforms\Site\Service\PairRule;
use PHPUnit\Framework\TestCase;

/** The pair rule (plan Phase 13a). The cases are shared with its JS twin (media/js/pair-rule.js). */
final class PairRuleTest extends TestCase
{
    private function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/pair-rule-cases.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testEachCaseMakesItsCombination(): void
    {
        foreach ($this->cases()['scenarios'] as $c) {
            $this->assertSame($c['scenario'], PairRule::scenario($c['main'][0], $c['main'][1], $c['alt'][0], $c['alt'][1], $c['length']), $c['name']);
        }
    }

    public function testEachTickedSetAllowsExactlyItsCombinations(): void
    {
        $cases = $this->cases();
        foreach ($cases['sets'] as $set => $ticked) {
            $allow = array_fill_keys(PairRule::KEYS, false);
            foreach ($ticked as $k) {
                $allow[$k] = true;
            }
            foreach ($cases['scenarios'] as $c) {
                $this->assertSame(in_array($c['scenario'], $ticked, true),
                    PairRule::allowed($c['main'][0], $c['main'][1], $c['alt'][0], $c['alt'][1], $c['length'], $allow), "{$c['name']} with set $set");
            }
            $this->assertSame($ticked === [], PairRule::noneAllowed($allow), "none allowed in set $set");
        }
    }

    public function testTheFourthCombinationIsNeverAllowed(): void
    {
        $all = array_fill_keys(PairRule::KEYS, true);
        $this->assertFalse(PairRule::allowed(600, 640, 560, 600, 40, $all));
        $this->assertTrue(PairRule::allowed(600, 640, 600, 640, 40, $all));
    }

    public function testAStoredSettingIsReadAsThreeBooleans(): void
    {
        foreach ($this->cases()['allow'] as $c) {
            $this->assertSame($c['allow'], PairRule::allow($c['stored']), json_encode($c['stored']));
        }
    }
}
