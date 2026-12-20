<?php

use Joomla\Component\Regforms\Site\Service\RecipientFields;
use PHPUnit\Framework\TestCase;

/** Email recipients point at a field by id (site/src/Service/RecipientFields.php; plan Phase 4, N19/R1). */
class RecipientFieldsTest extends TestCase
{
    /** Forms nearest first: Permission (student's linked form) → Student → Team */
    private function chain(): array
    {
        return [
            ['code' => 'permission', 'fields' => ['guardian-email' => 31]],
            ['code' => 'student', 'fields' => ['student-email' => 21, 'team-number' => 22]],
            ['code' => 'team', 'fields' => ['head-coach-email' => 11, 'team-number' => 12]],
        ];
    }

    public function testDecodeNormalisesEveryStoredShape(): void
    {
        $rows = RecipientFields::decode('[{"field_id": 5}, {"field_id": 0, "field_name": "gone"}, {"field_name": "old"}, {"entity_type": "x", "field_name": "older", "field_id": "7"}, "junk", {}, {"field_id": 8, "bcc": true}]');

        $this->assertSame([
            ['field_id' => 5, 'field_name' => '', 'legacy' => false, 'bcc' => false],
            ['field_id' => 0, 'field_name' => 'gone', 'legacy' => false, 'bcc' => false],
            ['field_id' => 0, 'field_name' => 'old', 'legacy' => true, 'bcc' => false],
            ['field_id' => 7, 'field_name' => 'older', 'legacy' => false, 'bcc' => false],
            ['field_id' => 8, 'field_name' => '', 'legacy' => false, 'bcc' => true],
        ], $rows);
        $this->assertSame([], RecipientFields::decode(null));
        $this->assertSame([], RecipientFields::decode(''));
        $this->assertSame([], RecipientFields::decode('not json'));
    }

    public function testEncodeKeepsOnlyWhatIsStored(): void
    {
        $this->assertSame('[{"field_id":5},{"field_id":0,"field_name":"gone"}]', RecipientFields::encode([
            ['field_id' => 5, 'field_name' => 'ignored when the id resolves', 'legacy' => false],
            ['field_id' => 0, 'field_name' => 'gone', 'legacy' => false],
        ]));
        $this->assertNull(RecipientFields::encode([]));
    }

    public function testBccIsStoredOnlyWhenSetAndSurvivesRemap(): void
    {
        $json = '[{"field_id":5},{"field_id":6,"bcc":true},{"field_id":0,"field_name":"gone","bcc":true}]';
        $this->assertSame($json, RecipientFields::encode(RecipientFields::decode($json)));
        [$rows] = RecipientFields::remap(RecipientFields::decode($json), [5 => 50, 6 => 60]);
        $this->assertSame('[{"field_id":50},{"field_id":60,"bcc":true},{"field_id":0,"field_name":"gone","bcc":true}]', RecipientFields::encode($rows));
    }

    public function testARowNotYetMigratedStaysAsItWas(): void
    {
        $rows = RecipientFields::decode('[{"entity_type": "root", "field_name": "head-coach-email"}]');

        $this->assertSame('[{"field_name":"head-coach-email"}]', RecipientFields::encode($rows));
        $this->assertSame($rows, RecipientFields::decode(RecipientFields::encode($rows)));
    }

    public function testRowsWithoutAFieldAreNotStored(): void
    {
        // an empty selection in the editor is no recipient, not a flagged one
        $this->assertNull(RecipientFields::encode([['field_id' => 0, 'field_name' => '', 'legacy' => false]]));
    }

    public function testBareCodeResolvesToTheNearestForm(): void
    {
        [$rows, $missing] = RecipientFields::migrateRows(RecipientFields::decode('[{"field_name": "team-number"}, {"field_name": "head-coach-email"}]'), $this->chain());

        $this->assertSame([22, 11], array_column($rows, 'field_id'), 'team-number is Student\'s (nearest), the coach email Team\'s');
        $this->assertSame([], $missing);
    }

    public function testPrefixedCodeResolvesInTheNamedForm(): void
    {
        [$rows] = RecipientFields::migrateRows(RecipientFields::decode('[{"field_name": "team:team-number"}, {"field_name": "student:student-email"}]'), $this->chain());

        $this->assertSame([12, 21], array_column($rows, 'field_id'));
    }

    public function testUnresolvableRowsStayVisibleAndAreReported(): void
    {
        [$rows, $missing] = RecipientFields::migrateRows(
            RecipientFields::decode('[{"field_name": "nope"}, {"field_name": "team:guardian-email"}, {"field_name": "other:head-coach-email"}, {"field_name": "head-coach-email"}]'),
            $this->chain()
        );

        $this->assertSame([0, 0, 0, 11], array_column($rows, 'field_id'));
        $this->assertSame(['nope', 'team:guardian-email', 'other:head-coach-email'], array_column(array_slice($rows, 0, 3), 'field_name'));
        $this->assertSame(['nope', 'team:guardian-email', 'other:head-coach-email'], $missing);
        $this->assertFalse($rows[0]['legacy'], 'a flagged row is not migrated again');
        $this->assertSame('[{"field_id":0,"field_name":"nope"}]', RecipientFields::encode([$rows[0]]));
    }

    public function testRowsThatAlreadyHaveAnIdAreLeftAlone(): void
    {
        $in = RecipientFields::decode('[{"field_id": 99}, {"field_id": 0, "field_name": "head-coach-email"}]');
        [$rows, $missing] = RecipientFields::migrateRows($in, $this->chain());

        $this->assertSame($in, $rows, 'neither a stored id nor a flagged row is resolved by name again');
        $this->assertSame([], $missing);
    }

    public function testRemapFollowsTheFieldIdMap(): void
    {
        $rows = RecipientFields::decode('[{"field_id": 11}, {"field_id": 12}, {"field_id": 0, "field_name": "gone"}, {"field_id": 404}]');
        [$mapped, $unmapped] = RecipientFields::remap($rows, [11 => 111, 12 => 112]);

        $this->assertSame([111, 112, 0, 0], array_column($mapped, 'field_id'));
        $this->assertSame(1, $unmapped, 'an id that is not in the map is flagged and counted (the flagged row already was)');
        $this->assertSame('field #404', $mapped[3]['field_name'], 'the flagged row still says what it was');
    }

    public function testFieldIdsListsTheResolvedOnes(): void
    {
        $this->assertSame([5, 9], RecipientFields::fieldIds(RecipientFields::decode('[{"field_id": 5}, {"field_id": 0, "field_name": "x"}, {"field_id": 9}]')));
    }
}
