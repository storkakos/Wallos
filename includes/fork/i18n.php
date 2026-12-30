<?php
/*
  Übersetzungs-Overlay.

  includes/i18n/fork/<lang>.php liefert ['php' => [...], 'js' => [...]] und
  optional 'fork_only' => [...] für Schlüssel, die Upstream nicht kennt.
  Ein Overlay-Eintrag gewinnt gegen Upstream (so werden z.B. "Abos" zu
  "Einträgen"). Für Sprachen ohne eigenes Overlay füllt das englische nur
  Schlüssel auf, die Upstream nicht kennt, und überschreibt nichts.
*/

function fork_i18n_overlay($lang)
{
    // Global statt static, damit Tests ein Overlay vorgeben können.
    $cache = &$GLOBALS['wallos_fork_i18n'];
    if (!isset($cache[$lang])) {
        $file = __DIR__ . '/../i18n/fork/' . basename((string) $lang) . '.php';
        $overlay = is_file($file) ? require $file : [];
        $cache[$lang] = [
            'php' => $overlay['php'] ?? [],
            'js' => $overlay['js'] ?? [],
        ];
    }
    return $cache[$lang];
}

/** Upstream-Übersetzungstabelle einer Sprache, einmal pro Request geladen. */
function fork_i18n_upstream($lang)
{
    static $cache = [];
    if (!array_key_exists($lang, $cache)) {
        $i18n = [];
        $file = __DIR__ . '/../i18n/' . basename((string) $lang) . '.php';
        if (is_file($file)) {
            require $file;
        }
        $cache[$lang] = $i18n;
    }
    return $cache[$lang];
}

/**
 * Sprache einer Upstream-Übersetzungstabelle, sofern es dafür ein Overlay gibt.
 *
 * Bewusst nicht $GLOBALS['lang']: Der Benachrichtigungs-Cronjob lädt pro
 * Empfänger dessen Sprache in $i18n, während $lang dort mangels Cookie "en"
 * bleibt. Erkannt wird die Tabelle an einigen Ankertexten.
 */
function fork_i18n_language_of(array $translations)
{
    $anchors = ['subscriptions', 'settings', 'calendar', 'profile'];
    $probe = [];
    foreach ($anchors as $anchor) {
        $probe[$anchor] = $translations[$anchor] ?? null;
    }
    static $known = [];
    $signature = serialize($probe);
    if (!array_key_exists($signature, $known)) {
        $known[$signature] = null;
        foreach (glob(__DIR__ . '/../i18n/fork/*.php') ?: [] as $file) {
            $lang = basename($file, '.php');
            $upstream = fork_i18n_upstream($lang);
            $matches = true;
            foreach ($anchors as $anchor) {
                if (($upstream[$anchor] ?? null) !== $probe[$anchor]) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                $known[$signature] = $lang;
                break;
            }
        }
    }
    return $known[$signature];
}

/**
 * Overlay-Text, der Upstream übersteuert, oder null.
 */
function fork_translation_override($key, array $translations)
{
    $lang = fork_i18n_language_of($translations);
    return $lang === null ? null : (fork_i18n_overlay($lang)['php'][$key] ?? null);
}

/**
 * Englischer Overlay-Text als letzter Ausweg vor "[i18n String Missing]", oder null.
 */
function fork_translation_fallback($key)
{
    return fork_i18n_overlay('en')['php'][$key] ?? null;
}

/**
 * <script>, das das JS-Overlay in das globale i18n-Objekt von Upstream mischt.
 */
function fork_i18n_js_tag($lang)
{
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
    $own = json_encode((object) fork_i18n_overlay($lang)['js'], $flags);
    $fallback = json_encode((object) fork_i18n_overlay('en')['js'], $flags);
    return '<script type="text/javascript">'
        . 'Object.assign(i18n, ' . $own . ');'
        . '(function (f) { for (var k in f) { if (!(k in i18n)) { i18n[k] = f[k]; } } })(' . $fallback . ');'
        . '</script>';
}
