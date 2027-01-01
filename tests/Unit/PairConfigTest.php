<?php

namespace Joomla\Component\Regforms\Tests;

use Joomla\Component\Regforms\Site\Service\PairConfig;
use Joomla\Component\Regforms\Site\Service\PairRule;
use PHPUnit\Framework\TestCase;

/** The pair settings (plan Phase 13a): reading, the save check, conversion of the pre-1.59.0 settings. */
final class PairConfigTest extends TestCase
{
    public function testAMissingBlockIsNoPairsTodaysRuleAndBothSettingsOn(): void
    {
        $this->assertSame(['pairs' => [], 'fieldIds' => [], 'allow' => PairRule::DEFAULT_ALLOW, 'closerElsewhere' => true, 'coachesMayBreak' => true], PairConfig::of([]));
    }

    public function testASettingIsReadNormalised(): void
    {
        $c = PairConfig::of(['pairing' => ['pairs' => [['main' => ' 29 ', 'alternate' => '30'], 'x', ['main' => '1']], 'fieldIds' => ['5', 5, 'a', 0, 7],
            'allow' => ['apartAfter' => true], 'closerElsewhere' => false, 'coachesMayBreak' => 0]]);
        $this->assertSame([['main' => '29', 'alternate' => '30'], ['main' => '1', 'alternate' => '']], $c['pairs']);
        $this->assertSame([5, 7], $c['fieldIds']);
        $this->assertSame(['overlapAfter' => false, 'apartAfter' => true, 'overlapBefore' => false], $c['allow']);
        $this->assertFalse($c['closerElsewhere']);
        $this->assertFalse($c['coachesMayBreak']);
    }

    public function testTheSaveCheckNamesWhatIsWrong(): void
    {
        $q = [5 => 'Oral', 6 => 'Written'];
        $this->assertSame([], PairConfig::errors(['pairs' => [['main' => '29', 'alternate' => '30']], 'fieldIds' => [5], 'allow' => ['overlapAfter' => true]], $q));
        $this->assertSame(['Pair 1: enter both teams.', 'Pair 2: a team cannot be paired with itself.'],
            PairConfig::errors(['pairs' => [['main' => '12', 'alternate' => ''], ['main' => '012', 'alternate' => '12']]], $q));
        $this->assertSame(['Paired events: question 9 is not a schedule question of this form. Untick it and save again.'], PairConfig::errors(['fieldIds' => [5, 9]], $q));
        $this->assertSame(['Paired events: tick at least one allowed combination of times.'],
            PairConfig::errors(['pairs' => [['main' => '1', 'alternate' => '2']], 'fieldIds' => [5], 'allow' => []], $q));
        // Nothing ticked is fine while there is nothing paired
        $this->assertSame([], PairConfig::errors(['pairs' => [['main' => '1', 'alternate' => '2']], 'fieldIds' => [], 'allow' => []], $q));
        $this->assertSame([], PairConfig::errors(['pairs' => [], 'fieldIds' => [5], 'allow' => []], $q));
        $this->assertSame(['The pair settings could not be read. Reload the page and try again.'], PairConfig::errors(['pairs' => 'x'], $q));
    }

    public function testTheOldSettingsAreConverted(): void
    {
        $old = ['variant' => 'single_select', 'solverConfig' => ['teamCutoffs' => [['maxTeamNumber' => 10, 'latestStartTime' => '12:00']],
            'pairings' => [['teamA' => '29', 'teamB' => '30'], ['teamA' => '1', 'teamB' => ''], ['teamA' => ' 41 ', 'teamB' => '42']],
            'pairingRequiredEvents' => ['Oral', 'Nope', 'Written']]];
        [$new, $changed, $dropped] = PairConfig::migrateConfig($old, ['Oral' => [5, 8], 'Written' => [6]]);
        $this->assertTrue($changed);
        $this->assertSame(['Nope'], $dropped);
        $this->assertSame(['pairs' => [['main' => '29', 'alternate' => '30'], ['main' => '41', 'alternate' => '42']], 'fieldIds' => [5, 8, 6],
            'allow' => ['overlapAfter' => true, 'apartAfter' => false, 'overlapBefore' => true], 'closerElsewhere' => true, 'coachesMayBreak' => true], $new['pairing']);
        $this->assertSame(['teamCutoffs' => [['maxTeamNumber' => 10, 'latestStartTime' => '12:00']]], $new['solverConfig']);
        $this->assertSame('single_select', $new['variant']);
        // Run again: nothing left to convert
        $this->assertSame([$new, false, []], PairConfig::migrateConfig($new, ['Oral' => [5, 8]]));
    }

    public function testAnEmptySolverBlockGoesAndPairsWithoutEventsAreKept(): void
    {
        [$new] = PairConfig::migrateConfig(['solverConfig' => ['pairings' => [['teamA' => '3', 'teamB' => '4']], 'pairingRequiredEvents' => []]], []);
        $this->assertArrayNotHasKey('solverConfig', $new);
        $this->assertSame([['main' => '3', 'alternate' => '4']], $new['pairing']['pairs']);
        $this->assertSame([], $new['pairing']['fieldIds']);
        // The ticked events are kept even with no pairs yet; nothing ticked and nothing paired makes no block
        [$kept, $changed] = PairConfig::migrateConfig(['solverConfig' => ['teamCutoffs' => [['maxTeamNumber' => 5, 'latestStartTime' => '09:00']], 'pairingRequiredEvents' => ['Oral']]], ['Oral' => [5]]);
        $this->assertTrue($changed);
        $this->assertSame([], $kept['pairing']['pairs']);
        $this->assertSame([5], $kept['pairing']['fieldIds']);
        $this->assertArrayHasKey('teamCutoffs', $kept['solverConfig']);
        [$none, $changed] = PairConfig::migrateConfig(['solverConfig' => ['pairings' => [], 'pairingRequiredEvents' => []]], []);
        $this->assertTrue($changed);
        $this->assertSame([], $none);
        // A configuration with no old keys is left alone
        $this->assertSame([[], false, []], PairConfig::migrateConfig([], []));
    }

    public function testAnExistingBlockIsKeptAndTheOldKeysStillGo(): void
    {
        $have = ['pairs' => [['main' => '1', 'alternate' => '2']], 'fieldIds' => [5], 'allow' => ['apartAfter' => true]];
        [$new] = PairConfig::migrateConfig(['pairing' => $have, 'solverConfig' => ['pairings' => [['teamA' => '8', 'teamB' => '9']]]], []);
        $this->assertSame($have, $new['pairing']);
        $this->assertArrayNotHasKey('solverConfig', $new);
    }

    public function testCopiesGetTheirOwnQuestions(): void
    {
        $c = ['pairing' => ['pairs' => [], 'fieldIds' => [5, 6, 7]]];
        [$new, $lost] = PairConfig::remapFieldIds($c, [5 => 105, 7 => 107]);
        $this->assertSame([105, 107], $new['pairing']['fieldIds']);
        $this->assertSame(1, $lost);
        $this->assertSame([['variant' => 'x'], 0], PairConfig::remapFieldIds(['variant' => 'x'], []));
        $this->assertSame([5, 7], PairConfig::withoutField($c, 6)['pairing']['fieldIds']);
    }
}
