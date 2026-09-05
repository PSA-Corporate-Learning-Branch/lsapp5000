<?php
require_once __DIR__ . '/includes/auth.php';
require_once hubIncludesDir() . '/Parsedown.php';

$page_title = 'CLP Admin Guide';
$hubBase = LEARNINGHUB_BASE_PATH;
$guide = file_get_contents(dirname(hubIncludesDir()) . '/docs/guides/clp-admin-guide.md');
$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

include __DIR__ . '/includes/header.php';
?>
<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-lg-9">
            <p><a href="<?= $hubBase ?>/">Back to partner dashboards</a></p>
            <article class="card card-body bg-body-tertiary">
                <?= $parsedown->text($guide === false ? '# CLP Admin Guide' : $guide) ?>
            </article>
        </div>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
