<?php
require_once __DIR__ . '/../Parsedown.php';

header('Content-Type: text/html; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guidance'])) {
    $guidance = $_POST['guidance'];

    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);

    echo $parsedown->text($guidance);
} else {
    echo '<p class="text-body-secondary">No content to preview.</p>';
}
?>