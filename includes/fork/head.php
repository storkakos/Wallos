<?php
// Wird aus includes/header.php nach den Upstream-Skripten eingebunden.
echo fork_i18n_js_tag($lang);
fork_hook('head', $db ?? null, $userId ?? null);
?>
  <link rel="stylesheet" href="styles/fork.css?<?= $version ?>">
  <script type="text/javascript" src="scripts/fork.js?<?= $version ?>"></script>
