<?php
// Patch-Stapel: Ein Eintrag ist eine Ausgabe oder eine Einnahme (GLOSSARY.md).
// Alles Bestehende ist eine Ausgabe, das liefert der Standardwert.
// Idempotent, siehe docs/adr/0002.

$columnQuery = $db->query("SELECT 1 FROM pragma_table_info('subscriptions') WHERE name = 'type'");
if ($columnQuery->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("ALTER TABLE subscriptions ADD COLUMN type TEXT NOT NULL DEFAULT 'expense'");
}
