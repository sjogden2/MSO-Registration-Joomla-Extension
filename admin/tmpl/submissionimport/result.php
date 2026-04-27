<?php

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/** @var \Joomla\Component\Regforms\Administrator\View\Submissionimport\HtmlView $this */

$result = $this->stash['result'] ?? ['created' => 0, 'updated' => 0, 'skipped' => 0, 'unchanged' => 0, 'emailsSent' => 0];
$filename = $this->stash['filename'] ?? '';
$dryRun = !empty($this->stash['dryRun']);
$sendEmails = !empty($this->stash['sendEmails']);
$emailsSent = (int) ($result['emailsSent'] ?? 0);
$skippedExport = $this->stash['skippedExport'] ?? null;
$hasSkipped = !empty($skippedExport) && !empty($skippedExport['dataRows']);
?>

<div class="row">
    <div class="col-md-12">
        <div id="j-main-container" class="j-main-container">

            <?php if ($dryRun) : ?>
                <div class="alert alert-info">
                    <strong>Dry run complete.</strong> No data was committed.
                    The counts below show what <em>would</em> have happened if you ran a real import.
                    File: <?php echo $this->escape($filename); ?>
                </div>
            <?php else : ?>
                <div class="alert alert-success">
                    <strong>Import complete.</strong> File: <?php echo $this->escape($filename); ?>
                </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-body">
                    <ul class="list-inline mb-0">
                        <li class="list-inline-item"><span class="badge bg-success"><?php echo (int) $result['created']; ?></span> created</li>
                        <li class="list-inline-item"><span class="badge bg-primary"><?php echo (int) $result['updated']; ?></span> updated</li>
                        <li class="list-inline-item"><span class="badge bg-secondary"><?php echo (int) $result['skipped']; ?></span> skipped</li>
                        <li class="list-inline-item"><span class="badge bg-light text-dark"><?php echo (int) ($result['unchanged'] ?? 0); ?></span> unchanged</li>
                        <?php if ($sendEmails || $emailsSent > 0) : ?>
                            <li class="list-inline-item"><span class="badge bg-info text-dark"><?php echo $emailsSent; ?></span> emails sent</li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>

            <?php if ($hasSkipped) : ?>
                <div class="card mb-3">
                    <div class="card-body">
                        <p class="mb-2">
                            <strong><?php echo count($skippedExport['dataRows']); ?> CSV row<?php echo count($skippedExport['dataRows']) === 1 ? '' : 's'; ?></strong>
                            contained at least one skipped submission. Download them to fix and re-import.
                        </p>
                        <form method="post" action="index.php" class="d-inline">
                            <input type="hidden" name="option" value="com_regforms">
                            <input type="hidden" name="task" value="submissions.importDownloadSkipped">
                            <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                            <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">
                            <button type="submit" class="btn btn-outline-secondary">
                                <span class="icon-download" aria-hidden="true"></span> Download skipped rows (CSV)
                            </button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($dryRun) : ?>
                <a class="btn btn-primary"
                   href="index.php?option=com_regforms&amp;view=submissionimport&amp;stage=preview&amp;tournament_id=<?php echo (int) $this->tournamentId; ?>">
                    Back to preview (commit for real)
                </a>
                <form method="post" action="index.php" class="d-inline ms-2">
                    <input type="hidden" name="option" value="com_regforms">
                    <input type="hidden" name="task" value="submissions.importCancel">
                    <input type="hidden" name="tournament_id" value="<?php echo (int) $this->tournamentId; ?>">
                    <input type="hidden" name="<?php echo Session::getFormToken(); ?>" value="1">
                    <button type="submit" class="btn btn-outline-secondary">Cancel import</button>
                </form>
            <?php else : ?>
                <a class="btn btn-primary"
                   href="<?php echo Route::_('index.php?option=com_regforms&view=submissions&tournament_id=' . (int) $this->tournamentId); ?>">
                    Back to Submissions
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
