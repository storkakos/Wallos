<?php
// Wird aus includes/header.php nach den Upstream-Skripten eingebunden.
// Die Fork-Dateien tragen ihr Änderungsdatum in der URL: Der Service Worker
// liefert Dateien mit der reinen ?<version> zuerst aus dem Cache, eine
// geänderte fork.css käme sonst erst nach einem Versionssprung an.
echo fork_i18n_js_tag($lang);
fork_hook('head', $db ?? null, $userId ?? null);
?>
  <link rel="stylesheet" href="styles/fork.css?<?= $version ?>-<?= (int) @filemtime(__DIR__ . '/../../styles/fork.css') ?>">
  <script type="text/javascript" src="scripts/fork.js?<?= $version ?>-<?= (int) @filemtime(__DIR__ . '/../../scripts/fork.js') ?>"></script>
