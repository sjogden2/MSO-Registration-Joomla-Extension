<?php

use Joomla\Component\Regforms\Administrator\Service\SubmissionProblems;
use PHPUnit\Framework\TestCase;

/** The Submissions page's problems per root row (N36): admin/src/Service/SubmissionProblems.php. */
class SubmissionProblemsTest extends TestCase
{
    private static function entry(array $over = []): array
    {
        return $over + ['scheduleConflict' => null, 'blockClash' => null, 'emailFlag' => null];
    }

    public function testNothingWrongIsNoProblem(): void
    {
        $this->assertSame([], SubmissionProblems::of(self::entry(), 'registered', '12', 1));
        $this->assertSame([], SubmissionProblems::of(self::entry(), null));
        // A team nobody registered and a test entry are not problems
        $this->assertSame([], SubmissionProblems::of(null, 'not_registered', '13'));
        $this->assertSame([], SubmissionProblems::of(self::entry(), 'test', '14', 1));
    }

    public function testTeamStatus(): void
    {
        $this->assertSame([['kind' => 'duplicate', 'label' => 'Duplicate', 'class' => 'rf-error', 'text' => '2 entries chose 12; each team needs one. Delete the extra entries or change their team.']],
            SubmissionProblems::of(self::entry(), 'duplicate', '12', 2));
        $this->assertSame([['kind' => 'not-on-list', 'label' => 'Not on the list', 'class' => 'rf-pending', 'text' => '“99” is not one of the team question\'s choices: add it to the choices, or change the entry\'s team.']],
            SubmissionProblems::of(self::entry(), 'not_on_list', '99', 1));
    }

    public function testEveryChipInOrder(): void
    {
        $list = SubmissionProblems::of(self::entry([
            'scheduleConflict' => ['accepted' => false, 'lines' => ['Ann: Birds and Rocks at 9:00 (not allowed)', 'Ben: … (allowed)']],
            'blockClash' => ['Ann: "A" (9:00 AM) and "B" (9:00 AM) overlap for team 12.'],
            'emailFlag' => ['label' => 'Bounced · notified', 'tone' => 'pending', 'title' => "a@x.org: bounced\nb@x.org: bounced", 'tokens' => ['bounced', 'notified']],
        ]), 'duplicate', '12', 3);
        $this->assertSame(['duplicate', 'conflict', 'block-clash', 'email'], array_column($list, 'kind'));
        $this->assertSame('Ann: Birds and Rocks at 9:00 (not allowed); Ben: … (allowed)', $list[1]['text']);
        // An email problem takes its chip's label and tone; its lines are joined
        $this->assertSame(['label' => 'Bounced · notified', 'class' => 'rf-pending', 'text' => 'a@x.org: bounced; b@x.org: bounced'],
            array_intersect_key($list[3], ['label' => 1, 'class' => 1, 'text' => 1]));
    }

    public function testAcceptedConflictIsAWarning(): void
    {
        $list = SubmissionProblems::of(self::entry(['scheduleConflict' => ['accepted' => true, 'lines' => ['x (allowed)']]]), null);
        $this->assertSame([['kind' => 'conflict-accepted', 'label' => 'Conflict accepted', 'class' => 'rf-pending', 'text' => 'x (allowed)']], $list);
    }

    public function testClashLine(): void
    {
        $c = ['first' => 'Rock Hound', 'firstStart' => '11:00', 'second' => 'Amazing Arthropods', 'secondStart' => 'Sat 11:00', 'team' => '23'];
        $this->assertSame('“Rock Hound” (11:00 AM) and “Amazing Arthropods” (Sat 11:00 AM) overlap for team 23.', SubmissionProblems::clashLine($c));
        $this->assertSame('Ann Lee: “Rock Hound” (11:00 AM) and “Amazing Arthropods” (Sat 11:00 AM) overlap for team 23.', SubmissionProblems::clashLine($c, 'Ann Lee'));
    }
}
