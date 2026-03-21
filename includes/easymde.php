<?php

/**
 * EasyMDE Markdown Editor — opt-in include.
 *
 * Include this file on any page that has textareas you want to enhance
 * with the EasyMDE Markdown editor. Then add data-easymde to those textareas:
 *
 *   <textarea name="description" data-easymde>...</textarea>
 *
 * Include AFTER the form HTML, BEFORE the footer:
 *
 *   <?php include __DIR__ . '/includes/easymde.php'; ?>
 *   <?php include 'includes/footer.php'; ?>
 *
 * Options via data attributes:
 *   data-easymde-min-height="200px"  (default: 150px)
 *   data-easymde-max-height="500px"  (default: none)
 */

$easymdeBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '/lsapp';
?>
<link href="<?= $easymdeBase ?>/assets/vendor/easymde/easymde.min.css" rel="stylesheet">
<link href="<?= $easymdeBase ?>/assets/css/easymde-theme.css" rel="stylesheet">
<script src="<?= $easymdeBase ?>/assets/vendor/easymde/easymde.min.js"></script>
<script src="<?= $easymdeBase ?>/assets/js/easymde-init.js"></script>
