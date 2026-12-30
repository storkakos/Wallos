<?php
/*
  Einstieg des storkakos-Patch-Stapels (siehe docs/adr/0001).

  Wird aus includes/i18n/getlang.php geladen, das fast jeder Einstiegspunkt
  (Seiten, Endpoints, Cronjobs) ohnehin einbindet. Eigener Code liegt in
  includes/fork/, in Upstream-Dateien stehen nur Aufrufe von fork_hook() und
  fork_filter().
*/

if (defined('WALLOS_FORK')) {
    return;
}
define('WALLOS_FORK', true);

$GLOBALS['wallos_fork_hooks'] = [];

/** Registriert einen Handler für einen Hook-Namen. */
function fork_on($hook, callable $handler)
{
    $GLOBALS['wallos_fork_hooks'][$hook][] = $handler;
}

/** Ruft alle Handler eines Hooks auf, z.B. um an einer Stelle HTML auszugeben. */
function fork_hook($hook, ...$args)
{
    foreach ($GLOBALS['wallos_fork_hooks'][$hook] ?? [] as $handler) {
        $handler(...$args);
    }
}

/** Reicht einen Wert durch alle Handler eines Hooks und gibt das Ergebnis zurück. */
function fork_filter($hook, $value, ...$args)
{
    foreach ($GLOBALS['wallos_fork_hooks'][$hook] ?? [] as $handler) {
        $value = $handler($value, ...$args);
    }
    return $value;
}

require_once __DIR__ . '/i18n.php';

$forkFeatures = glob(__DIR__ . '/features/*.php') ?: [];
sort($forkFeatures);
foreach ($forkFeatures as $forkFeature) {
    require_once $forkFeature;
}
unset($forkFeatures, $forkFeature);
