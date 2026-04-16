<?php defined('_JEXEC') or die;
// Timestamp fields are not rendered in the DOM — the value is generated
// client-side at submission time. We just need a marker for collectResponses().
?>
<div class="question" data-field-type="TIMESTAMP" style="display: none;"></div>
