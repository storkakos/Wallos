<?php
/*
  Grundgerüst des Patch-Stapels: Hooks, Übersetzungs-Overlay und der eigene
  Migrations-Namensraum (docs/adr/0002).
*/

require_once WALLOS_ROOT . '/includes/i18n/languages.php';
require_once WALLOS_ROOT . '/includes/i18n/getlang.php';

function fork_test_with_overlay(array $overlays, $lang, callable $body)
{
    $savedCache = $GLOBALS['wallos_fork_i18n'] ?? null;
    $savedLang = $GLOBALS['lang'] ?? null;
    $GLOBALS['wallos_fork_i18n'] = $overlays;
    $GLOBALS['lang'] = $lang;
    try {
        $body();
    } finally {
        $GLOBALS['wallos_fork_i18n'] = $savedCache;
        $GLOBALS['lang'] = $savedLang;
    }
}

wallos_test('fork hooks run in registration order and filters chain', function () {
    $out = [];
    fork_on('test.fork.hook', function ($x) use (&$out) { $out[] = 'a' . $x; });
    fork_on('test.fork.hook', function ($x) use (&$out) { $out[] = 'b' . $x; });
    fork_hook('test.fork.hook', 1);
    assert_same(['a1', 'b1'], $out, 'both handlers ran in order');

    fork_on('test.fork.filter', fn($v) => $v + 1);
    fork_on('test.fork.filter', fn($v, $factor) => $v * $factor);
    assert_same(8, fork_filter('test.fork.filter', 3, 2), '(3 + 1) * 2');
    assert_same('x', fork_filter('test.fork.unused', 'x'), 'a filter without handlers passes the value through');
});

function fork_test_upstream($lang)
{
    $i18n = [];
    require WALLOS_ROOT . '/includes/i18n/' . $lang . '.php';
    return $i18n;
}

wallos_test('the overlay of the table\'s own language wins over upstream', function () {
    $overlays = [
        'de' => ['php' => ['subscriptions' => 'Einträge'], 'js' => []],
        'en' => ['php' => ['subscriptions' => 'Entries'], 'js' => []],
    ];
    fork_test_with_overlay($overlays, 'de', function () {
        assert_same('Einträge', translate('subscriptions', fork_test_upstream('de')), 'German overlay');
        assert_same('Entries', translate('subscriptions', fork_test_upstream('en')), 'English overlay');
    });
});

wallos_test('a German notification from cron gets the German overlay although $lang is en', function () {
    $overlays = [
        'de' => ['php' => ['subscriptions' => 'Einträge'], 'js' => []],
        'en' => ['php' => ['subscriptions' => 'Entries'], 'js' => []],
    ];
    // Der Cronjob hat kein Cookie: $lang bleibt "en", $i18n ist Deutsch.
    fork_test_with_overlay($overlays, 'en', function () {
        assert_same('Einträge', translate('subscriptions', fork_test_upstream('de')), 'language comes from the table, not from $lang');
    });
});

wallos_test('the English overlay never replaces another language, it only fills gaps', function () {
    $overlays = [
        'en' => ['php' => ['subscriptions' => 'Entries', 'fork_only_key' => 'Income'], 'js' => []],
    ];
    fork_test_with_overlay($overlays, 'fr', function () {
        $fr = fork_test_upstream('fr');
        assert_same($fr['subscriptions'], translate('subscriptions', $fr), 'French upstream text stays');
        assert_same('Income', translate('fork_only_key', $fr), 'a key only the overlay knows falls back to English');
        assert_same('[i18n String Missing]', translate('fork_unknown_key_' . uniqid(), $fr), 'unknown keys stay missing');
    });
});

wallos_test('the JS overlay is escaped and fills gaps without overriding', function () {
    $overlays = [
        'de' => ['php' => [], 'js' => ['a' => '</script><b>']],
        'en' => ['php' => [], 'js' => ['b' => 'B']],
    ];
    fork_test_with_overlay($overlays, 'de', function () {
        $tag = fork_i18n_js_tag('de');
        assert_not_contains('</script><b>', $tag, 'overlay text cannot close the script tag');
        assert_contains('Object.assign(i18n, {"a":', $tag, 'own overlay overrides');
        assert_contains('if (!(k in i18n))', $tag, 'English overlay only fills gaps');
    });
});

wallos_test('every overlay file parses and has the expected shape', function () {
    foreach (glob(WALLOS_ROOT . '/includes/i18n/fork/*.php') as $file) {
        $overlay = require $file;
        assert_true(is_array($overlay['php'] ?? null) && is_array($overlay['js'] ?? null), basename($file) . ' has php and js arrays');
    }
});

wallos_test('fork migrations live in their own namespace and can run twice', function () {
    foreach (glob(WALLOS_ROOT . '/migrations/*.php') as $file) {
        $name = basename($file, '.php');
        assert_true(preg_match('/^(0\d{5}|9\d{5})$/', $name) === 1, $name . ' is an upstream (0xxxxx) or fork (9xxxxx) migration');
    }
    // wallos_test_open_database() hat alle Migrationen schon einmal ausgeführt.
    $db = wallos_test_open_database();
    try {
        foreach (glob(WALLOS_ROOT . '/migrations/9*.php') ?: [] as $file) {
            require $file;
            assert_true(true, basename($file) . ' ran a second time without error');
        }
    } finally {
        $db->close();
    }
});

wallos_test('every overlay key exists upstream or is listed as a fork-only key', function () {
    // Ein Tippfehler im Schlüssel würde sonst still nichts übersetzen.
    foreach (glob(WALLOS_ROOT . '/includes/i18n/fork/*.php') as $file) {
        $lang = basename($file, '.php');
        $overlay = require $file;
        $upstream = fork_test_upstream($lang);
        $forkOnly = $overlay['fork_only'] ?? [];
        foreach (array_keys($overlay['php']) as $key) {
            assert_true(array_key_exists($key, $upstream) || in_array($key, $forkOnly, true), $lang . ': ' . $key . ' exists upstream');
        }
        $js = file_get_contents(WALLOS_ROOT . '/scripts/i18n/' . $lang . '.js');
        foreach (array_keys($overlay['js']) as $key) {
            assert_true(preg_match('/^\s*' . preg_quote($key, '/') . '\s*:/m', $js) === 1 || in_array($key, $forkOnly, true), $lang . ' js: ' . $key . ' exists upstream');
        }
    }
});
