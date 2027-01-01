<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$options = $question['options'] ?? [];

// If editing, restore the saved order
if (isset($question['answer']) && $question['answer'] !== '') {
    $saved = array_map('trim', explode('|', $question['answer']));
    // Put saved items first in their saved order, then any new options not in the saved list
    $ordered = [];
    foreach ($saved as $s) {
        if (in_array($s, $options)) {
            $ordered[] = $s;
        }
    }
    foreach ($options as $o) {
        if (!in_array($o, $ordered)) {
            $ordered[] = $o;
        }
    }
    $options = $ordered;
}
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="RANK">
    <label class="questionTitle<?= $required ? ' required' : '' ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="rankHint"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_RANK_HINT') ?></p>
    <ol class="rankList" id="<?= $qId ?>-rankList">
        <?php foreach ($options as $i => $option) :
            $escaped = htmlspecialchars($option, ENT_QUOTES, 'UTF-8');
        ?>
            <li class="rankItem" data-value="<?= $escaped ?>" draggable="true">
                <span class="rankHandle" aria-hidden="true">&#x2630;</span>
                <span class="rankLabel"><?= $escaped ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
    <p class="questionError"><?= \Joomla\CMS\Language\Text::_('COM_REGFORMS_FIELD_ERROR') ?></p>
</div>
<script>
(function() {
    const list = document.getElementById('<?= $qId ?>-rankList');
    if (!list) return;
    // Read-only page (closed tournament): the order is shown, not changeable
    if (list.closest('fieldset[disabled]')) {
        list.querySelectorAll('.rankItem').forEach((item) => { item.draggable = false; });
        return;
    }
    let dragged = null;

    list.addEventListener('dragstart', function(e) {
        const item = e.target.closest('.rankItem');
        if (!item) return;
        dragged = item;
        item.classList.add('rankDragging');
        e.dataTransfer.effectAllowed = 'move';
    });

    list.addEventListener('dragend', function(e) {
        if (dragged) dragged.classList.remove('rankDragging');
        dragged = null;
    });

    list.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        const target = e.target.closest('.rankItem');
        if (!target || target === dragged) return;
        const rect = target.getBoundingClientRect();
        const midY = rect.top + rect.height / 2;
        if (e.clientY < midY) {
            list.insertBefore(dragged, target);
        } else {
            list.insertBefore(dragged, target.nextSibling);
        }
    });

    list.addEventListener('drop', function(e) {
        e.preventDefault();
    });

    // Touch support for mobile
    let touchItem = null;
    let touchClone = null;
    let touchOffsetY = 0;

    list.addEventListener('touchstart', function(e) {
        const item = e.target.closest('.rankItem');
        if (!item) return;
        touchItem = item;
        const rect = item.getBoundingClientRect();
        touchOffsetY = e.touches[0].clientY - rect.top;
        item.classList.add('rankDragging');
    }, { passive: true });

    list.addEventListener('touchmove', function(e) {
        if (!touchItem) return;
        e.preventDefault();
        const y = e.touches[0].clientY;
        const items = Array.from(list.querySelectorAll('.rankItem:not(.rankDragging)'));
        for (const target of items) {
            const rect = target.getBoundingClientRect();
            const midY = rect.top + rect.height / 2;
            if (y < midY) {
                list.insertBefore(touchItem, target);
                return;
            }
        }
        // If past all items, move to end
        list.appendChild(touchItem);
    }, { passive: false });

    list.addEventListener('touchend', function(e) {
        if (touchItem) touchItem.classList.remove('rankDragging');
        touchItem = null;
    });
})();
</script>
