<?php

use Joomla\Component\Regforms\Administrator\Service\ListOrder;
use PHPUnit\Framework\TestCase;

/** The order of questions and forms, saved with the editor's Save (N25): admin/src/Service/ListOrder.php. */
class ListOrderTest extends TestCase
{
    private const CHANGED = 'Nothing was saved: the list of questions changed since this page was opened (one was added or deleted elsewhere). Reload the page and change the order again.';

    public function testTreeOrderListsEachFormUnderItsParentInSortOrder(): void
    {
        // [id, parent] in sort order: 4 (under 1) sorts before 2's child 3, but is listed after 2's subtree
        $rows = [[1, 0], [2, 1], [4, 1], [3, 2], [5, 0], [6, 99]];
        $this->assertSame([1, 2, 3, 4, 5, 6], ListOrder::treeOrder($rows), 'parents first, depth first; a missing parent counts as none');
        $this->assertSame([], ListOrder::treeOrder([]));
    }

    public function testPlan(): void
    {
        $this->assertNull(ListOrder::plan([1, 2, 3], [1, 2, 3], 'questions'), 'unchanged');
        $this->assertSame([3, 1, 2], ListOrder::plan([1, 2, 3], [3, 1, 2], 'questions'), 'moved');
        $this->assertSame([3, 1, 2], ListOrder::plan([1, 2, 3], ['3', '1', '2'], 'questions'), 'ids as posted (text)');
        $this->assertNull(ListOrder::plan([1, 2, 3, 4], [1, 2, 4], 'questions'), 'one added elsewhere, the order untouched here: nothing to write, the rest of the save goes on');
        $this->assertSame(self::CHANGED, ListOrder::plan([1, 2, 3, 4], [2, 1, 4], 'questions'), 'one added elsewhere and the order changed here');
        $this->assertSame(self::CHANGED, ListOrder::plan([1, 2], [2, 1, 3], 'questions'), 'one deleted elsewhere (or another form\'s)');
        $this->assertSame(self::CHANGED, ListOrder::plan([1, 2], [1, 1, 2], 'questions'), 'twice');
        $this->assertSame(str_replace('questions', 'forms', self::CHANGED), ListOrder::plan([1, 2], [3], 'forms'));
        $this->assertNull(ListOrder::plan([], [], 'forms'));
    }
}
