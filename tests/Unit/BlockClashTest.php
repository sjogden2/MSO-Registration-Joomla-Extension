<?php

use Joomla\Component\Regforms\Site\Service\BlockClash;
use PHPUnit\Framework\TestCase;

/** Block-event clashes on the events question (N8): site/src/Service/BlockClash.php, held to the cases media/js/block-clash.js also runs (browser suite). */
class BlockClashTest extends TestCase
{
    private static function cases(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/block-clash-cases.json'), true);
    }

    public function testBlocksForCases(): void
    {
        foreach (self::cases()['blocksFor'] as $case) {
            $this->assertSame($case['blocks'], BlockClash::blocksFor($case['blockEvents'], $case['team']), $case['name']);
        }
    }

    public function testFindCases(): void
    {
        foreach (self::cases()['find'] as $case) {
            $this->assertSame($case['clashes'], BlockClash::find($case['blocks'], $case['events']), $case['name']);
        }
    }

    public function testMessageCases(): void
    {
        foreach (self::cases()['message'] as $case) {
            $this->assertSame($case['message'], BlockClash::message($case['clashes'], $case['team']));
        }
    }
}
