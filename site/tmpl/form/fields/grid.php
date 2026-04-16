<?php defined('_JEXEC') or die;
$required = !empty($question['required']);
$rows = $question['rows'] ?? [];
$columns = $question['columns'] ?? [];
$inputType = ($type === 'CHECKBOX_GRID') ? 'checkbox' : 'radio';
?>
<div class="question" data-field-id="<?= (int) ($question['fieldId'] ?? 0) ?>" data-field-type="<?= $type ?>">
    <label class="questionTitle<?= $required ? ' required' : '' ?>"><?= htmlspecialchars($question['title'], ENT_QUOTES, 'UTF-8') ?></label>
    <?php if (!empty($question['helpText'])) : ?>
        <p class="helpText"><?= htmlspecialchars($question['helpText'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <table>
        <tr>
            <th></th>
            <?php foreach ($columns as $col) : ?>
                <th><?= htmlspecialchars($col, ENT_QUOTES, 'UTF-8') ?></th>
            <?php endforeach; ?>
        </tr>
        <?php foreach ($rows as $i => $row) :
            $rowId = $qId . '-r' . $i;
        ?>
            <tr id="<?= $rowId ?>">
                <td><?= htmlspecialchars($row, ENT_QUOTES, 'UTF-8') ?></td>
                <?php foreach ($columns as $col) : ?>
                    <td><input type="<?= $inputType ?>" name="<?= $rowId ?>" value="<?= htmlspecialchars($col, ENT_QUOTES, 'UTF-8') ?>"></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    <p class="questionError">Something went wrong.</p>
</div>
