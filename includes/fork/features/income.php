<?php
/*
  Einnahmen (GLOSSARY.md: Eintrag, Ausgabe, Einnahme, Saldo, Gehaltszeitraum).

  Spalte subscriptions.type ('expense' | 'income', Migration 900001).
  Alle Upstream-Kostenrechnungen sehen nur Ausgaben: Der Filter
  'expenses.rows' nimmt Einnahmen heraus, direkt nachdem Upstream die Zeilen
  geladen hat. Einnahmen und Saldo rechnet dieses Modul selbst.
*/

const FORK_TYPE_EXPENSE = 'expense';
const FORK_TYPE_INCOME = 'income';

/** Gültiger Typ aus einer Eingabe, oder null. */
function fork_parse_entry_type($value)
{
    return in_array($value, [FORK_TYPE_EXPENSE, FORK_TYPE_INCOME], true) ? $value : null;
}

/** IDs aller Einnahmen eines Kontos (pro Request zwischengespeichert). */
function fork_income_ids($db, $userId, $refresh = false)
{
    static $cache = [];
    $key = spl_object_id($db) . ':' . (int) $userId;
    if ($refresh || !isset($cache[$key])) {
        $ids = [];
        $stmt = $db->prepare("SELECT id FROM subscriptions WHERE user_id = :userId AND type = 'income'");
        $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $ids[(int) $row['id']] = true;
        }
        $cache[$key] = $ids;
    }
    return $cache[$key];
}

/** Ist diese Zeile eine Einnahme? Nutzt die Spalte, sonst die ID-Liste. */
function fork_is_income(array $row, $db = null, $userId = null)
{
    if (array_key_exists('type', $row)) {
        return $row['type'] === FORK_TYPE_INCOME;
    }
    if ($db === null || !isset($row['id'])) {
        return false;
    }
    return isset(fork_income_ids($db, $userId ?? ($row['user_id'] ?? 0))[(int) $row['id']]);
}

/** Teilt Zeilen in [Ausgaben, Einnahmen], Reihenfolge bleibt erhalten. */
function fork_split_by_type(array $rows, $db = null, $userId = null)
{
    $expenses = [];
    $income = [];
    foreach ($rows as $row) {
        if (fork_is_income($row, $db, $userId)) {
            $income[] = $row;
        } else {
            $expenses[] = $row;
        }
    }
    return [$expenses, $income];
}

/** Upstream-Helfer für Währung und Zahlungstermine, erst bei Bedarf geladen. */
function fork_income_load_helpers()
{
    require_once __DIR__ . '/../../budget_period_calculations.php';
}

/** Wie getPricePerMonth() in Upstream; einmalige Zahlungen zählen nicht. */
function fork_price_per_month($cycle, $frequency, $price)
{
    $frequency = max(1, (int) $frequency);
    switch ((int) $cycle) {
        case 1:
            return $price * 30 / $frequency;
        case 2:
            return $price * 4.35 / $frequency;
        case 3:
            return $price / $frequency;
        case 4:
            return $price / (12 * $frequency);
        default:
            return 0;
    }
}

/** Summe pro Monat aktiver Einträge, in der Hauptwährung. */
function fork_monthly_total(array $rows, $db)
{
    fork_income_load_helpers();
    $total = 0;
    foreach ($rows as $row) {
        if ((int) ($row['inactive'] ?? 0) !== 0) {
            continue;
        }
        $price = wallos_convert_price((float) $row['price'], $row['currency_id'], $db);
        $total += fork_price_per_month($row['cycle'], $row['frequency'], $price);
    }
    return $total;
}

/** Summe aller Zahlungen aktiver Einträge in [start, end], in der Hauptwährung. */
function fork_total_in_range(array $rows, DateTime $start, DateTime $end, $db)
{
    fork_income_load_helpers();
    $total = 0;
    foreach ($rows as $row) {
        if ((int) ($row['inactive'] ?? 0) !== 0) {
            continue;
        }
        $begins = !empty($row['start_date']) ? DateTime::createFromFormat('!Y-m-d', trim($row['start_date'])) : null;
        $price = null;
        foreach (getSubscriptionOccurrencesInRange($row, $start, $end) as $occurrence) {
            if ($begins instanceof DateTime && $occurrence < $begins) {
                continue;
            }
            $price ??= wallos_convert_price((float) $row['price'], $row['currency_id'], $db);
            $total += $price;
        }
    }
    return $total;
}

/**
 * Gehaltszeitraum für den Saldo: der in Upstream eingestellte Zeitraum, sonst
 * der Kalendermonat. Liest die Variablen, die stats_calculations.php auf
 * Seitenebene setzt. Gibt [Start, Ende, Bezeichnung] zurück.
 */
function fork_balance_period()
{
    $g = $GLOBALS;
    if (!empty($g['periodScopesStatistics']) && isset($g['budgetPeriodStart'], $g['budgetPeriodEnd'])) {
        return [$g['budgetPeriodStart'], $g['budgetPeriodEnd'], (string) ($g['budgetPeriodLabel'] ?? '')];
    }
    $start = $g['calendarMonthStart'] ?? new DateTime('first day of this month');
    $end = $g['calendarMonthEnd'] ?? new DateTime('last day of this month');
    $locale = $g['lang'] ?? 'en';
    $label = class_exists('IntlDateFormatter')
        ? (new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, null, null, 'LLLL yyyy'))->format($start)
        : $start->format('F Y');
    return [$start, $end, $label];
}

/** Zuletzt herausgefilterte Einnahmen (für Kacheln auf derselben Seite). */
function fork_stashed_income()
{
    return $GLOBALS['wallos_fork_income_rows'] ?? [];
}

function fork_tile($value, $title, $class = '')
{
    $class = trim('statistic ' . $class);
    return '<div class="' . $class . '"><span>' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8')
        . '</span><div class="title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</div></div>';
}

function fork_dashboard_tile($value, $title, $class = '')
{
    return '<div class="subscription-item thin ' . $class . '"><p class="subscription-item-title">'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</p><div class="subscription-item-info"><p class="subscription-item-value">'
        . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</p></div></div>';
}

function fork_balance_class($amount)
{
    return $amount > 0 ? 'fork-positive' : ($amount < 0 ? 'fork-negative' : '');
}

// --- Daten: Kostenrechnungen sehen nur Ausgaben -------------------------------

fork_on('expenses.rows', function (array $rows, $db = null, $userId = null) {
    [$expenses, $income] = fork_split_by_type($rows, $db, $userId);
    $GLOBALS['wallos_fork_income_rows'] = $income;
    return $expenses;
});

fork_on('calendar.totals', function (array $totals, array $rows, DateTime $start, DateTime $end, $today, $db, $userId) {
    fork_income_load_helpers();
    [$total, $count, $due] = $totals;
    [, $income] = fork_split_by_type($rows, $db, $userId);
    $todayDate = (new DateTime())->setTimestamp((int) $today);
    $incomeTotal = 0;
    foreach ($income as $row) {
        $begins = !empty($row['start_date']) ? DateTime::createFromFormat('!Y-m-d', trim($row['start_date'])) : null;
        $price = wallos_convert_price((float) $row['price'], $row['currency_id'], $db);
        foreach (getSubscriptionOccurrencesInRange($row, $start, $end) as $occurrence) {
            if ($begins instanceof DateTime && $occurrence < $begins) {
                continue;
            }
            $total -= $price;
            $count--;
            $incomeTotal += $price;
            if ($occurrence >= $todayDate) {
                $due -= $price;
            }
        }
    }
    $GLOBALS['wallos_fork_calendar'] = ['income' => $incomeTotal, 'expenses' => $total];
    return [$total, $count, $due];
});

// --- Speichern, Abrufen, Export, Import ---------------------------------------

fork_on('subscription.saved', function ($db, $subscriptionId, array $input, $userId) {
    $type = fork_parse_entry_type($input['type'] ?? null);
    if ($type === null) {
        return;
    }
    $stmt = $db->prepare('UPDATE subscriptions SET type = :type WHERE id = :id AND user_id = :userId');
    $stmt->bindValue(':type', $type, SQLITE3_TEXT);
    $stmt->bindValue(':id', (int) $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', (int) $userId, SQLITE3_INTEGER);
    $stmt->execute();
    fork_income_ids($db, $userId, true);
});

fork_on('subscription.get', function (array $data, array $row) {
    $data['type'] = fork_parse_entry_type($row['type'] ?? null) ?? FORK_TYPE_EXPENSE;
    return $data;
});

fork_on('subscriptions.list_items', function (array $items, $db, $userId) {
    $incomeIds = fork_income_ids($db, $userId);
    foreach ($items as &$item) {
        $item['type'] = isset($incomeIds[(int) $item['id']]) ? FORK_TYPE_INCOME : FORK_TYPE_EXPENSE;
    }
    return $items;
});

fork_on('export.subscription', function (array $record, array $row) {
    $record['type'] = fork_parse_entry_type($row['type'] ?? null) ?? FORK_TYPE_EXPENSE;
    return $record;
});

fork_on('import.subscription', function (array $values, array $record) {
    // Ein reiner Upstream-Export kennt kein type: dann Ausgabe.
    $values['type'] = fork_parse_entry_type($record['type'] ?? null) ?? FORK_TYPE_EXPENSE;
    return $values;
});

fork_on('csv.subscription', function (array $line, array $row) {
    $line['Type'] = ($row['type'] ?? FORK_TYPE_EXPENSE) === FORK_TYPE_INCOME ? 'Income' : 'Expense';
    return $line;
});

// --- Ausgabe ------------------------------------------------------------------

fork_on('head', function ($db, $userId) {
    if (!isset($db, $userId)) {
        return;
    }
    echo '<script type="text/javascript">window.wallosForkIncomeIds = '
        . json_encode(array_keys(fork_income_ids($db, $userId))) . ';</script>';
});

fork_on('subscription.form', function ($i18n) {
    ?>
    <div class="form-group fork-entry-type">
      <label for="fork-entry-type"><?= translate('fork_entry_type', $i18n) ?></label>
      <select id="fork-entry-type" name="type">
        <option value="expense"><?= translate('fork_expense', $i18n) ?></option>
        <option value="income"><?= translate('fork_income', $i18n) ?></option>
      </select>
    </div>
    <?php
});

fork_on('dashboard.tiles', function ($db, $code, $totalCostPerMonth, array $expenses, $i18n) {
    [$periodStart, $periodEnd] = fork_balance_period();
    $income = fork_stashed_income();
    $incomePerMonth = fork_monthly_total($income, $db);
    if ($incomePerMonth <= 0) {
        return;
    }
    $balance = $incomePerMonth - $totalCostPerMonth;
    $periodBalance = fork_total_in_range($income, $periodStart, $periodEnd, $db)
        - fork_total_in_range($expenses, $periodStart, $periodEnd, $db);
    echo fork_dashboard_tile(CurrencyFormatter::format($incomePerMonth, $code), translate('fork_monthly_income', $i18n), 'fork-income-tile');
    echo fork_dashboard_tile(CurrencyFormatter::format($balance, $code), translate('fork_monthly_balance', $i18n), fork_balance_class($balance));
    echo fork_dashboard_tile(CurrencyFormatter::format($periodBalance, $code), translate('fork_balance_this_period', $i18n), fork_balance_class($periodBalance));
});

fork_on('stats.after_overview', function ($db, $code, $totalCostPerMonth, array $expenses, $i18n) {
    [$periodStart, $periodEnd, $periodLabel] = fork_balance_period();
    $income = fork_stashed_income();
    $incomePerMonth = fork_monthly_total($income, $db);
    if ($incomePerMonth <= 0) {
        return;
    }
    $balance = $incomePerMonth - $totalCostPerMonth;
    $incomeInPeriod = fork_total_in_range($income, $periodStart, $periodEnd, $db);
    $expensesInPeriod = fork_total_in_range($expenses, $periodStart, $periodEnd, $db);
    $periodBalance = $incomeInPeriod - $expensesInPeriod;
    ?>
    <section class="stats-section fork-income-section">
      <h2><?= translate('fork_income_and_balance', $i18n) ?></h2>
      <div class="statistics">
        <?= fork_tile(CurrencyFormatter::format($incomePerMonth, $code), translate('fork_monthly_income', $i18n), 'fork-income-tile') ?>
        <?= fork_tile(CurrencyFormatter::format($incomePerMonth * 12, $code), translate('fork_yearly_income', $i18n), 'fork-income-tile') ?>
        <?= fork_tile(CurrencyFormatter::format($balance, $code), translate('fork_monthly_balance', $i18n), fork_balance_class($balance)) ?>
        <?= fork_tile(CurrencyFormatter::format($balance * 12, $code), translate('fork_yearly_balance', $i18n), fork_balance_class($balance)) ?>
        <?= fork_tile(CurrencyFormatter::format($incomeInPeriod, $code), translate('fork_income_this_period', $i18n) . ' (' . $periodLabel . ')', 'fork-income-tile') ?>
        <?= fork_tile(CurrencyFormatter::format($expensesInPeriod, $code), translate('fork_expenses_this_period', $i18n) . ' (' . $periodLabel . ')') ?>
        <?= fork_tile(CurrencyFormatter::format($periodBalance, $code), translate('fork_balance_this_period', $i18n) . ' (' . $periodLabel . ')', fork_balance_class($periodBalance)) ?>
      </div>
    </section>
    <?php
});

fork_on('calendar.tiles', function ($code, $i18n) {
    $calendar = $GLOBALS['wallos_fork_calendar'] ?? null;
    if ($calendar === null || $calendar['income'] <= 0) {
        return;
    }
    $balance = $calendar['income'] - $calendar['expenses'];
    echo fork_tile(CurrencyFormatter::format($calendar['income'], $code), translate('fork_income', $i18n), 'fork-income-tile');
    echo fork_tile(CurrencyFormatter::format($balance, $code), translate('fork_balance', $i18n), fork_balance_class($balance));
});

// --- Liste: nach Art filtern, sortieren, Art in Masse ändern ------------------

const FORK_SORT_TYPE = 'entry_type';

/**
 * Zeilen der Liste: optional nur eine Art (?entryType=income|expense) und,
 * bei Sortierung nach Art, Einnahmen zuerst. Die Sortierung ist stabil, die
 * Upstream-Reihenfolge (nächste Zahlung) bleibt innerhalb jeder Art erhalten.
 */
fork_on('subscriptions.list_rows', function (array $rows, array $query, $settings) {
    $only = fork_parse_entry_type($query['entryType'] ?? null);
    if ($only !== null) {
        $rows = array_values(array_filter($rows, fn($row) => (($row['type'] ?? FORK_TYPE_EXPENSE) === FORK_TYPE_INCOME) === ($only === FORK_TYPE_INCOME)));
    }
    if (($_COOKIE['sortOrder'] ?? '') === FORK_SORT_TYPE) {
        $disabledToBottom = ($settings['disabledToBottom'] ?? '') === 'true';
        usort($rows, function ($a, $b) use ($disabledToBottom) {
            if ($disabledToBottom && (int) $a['inactive'] !== (int) $b['inactive']) {
                return (int) $a['inactive'] <=> (int) $b['inactive'];
            }
            return (($b['type'] ?? '') === FORK_TYPE_INCOME) <=> (($a['type'] ?? '') === FORK_TYPE_INCOME);
        });
    }
    return $rows;
});

fork_on('subscriptions.bulk_updates', function (array $updates) {
    $updates['fork_set_income'] = "type = 'income'";
    $updates['fork_set_expense'] = "type = 'expense'";
    return $updates;
});

fork_on('subscriptions.filter_menu', function ($i18n) {
    ?>
  <div class="filtermenu-submenu">
    <div class="filter-title" onClick="toggleSubMenu('entry_type')"><?= translate('fork_entry_type', $i18n) ?></div>
    <div class="filtermenu-submenu-content" id="filter-entry_type">
      <div class="filter-item capitalize" data-entrytype="income"><?= translate('fork_income', $i18n) ?></div>
      <div class="filter-item capitalize" data-entrytype="expense"><?= translate('fork_expense', $i18n) ?></div>
    </div>
  </div>
    <?php
});

fork_on('subscriptions.sort_options', function ($sortOrder, $i18n) {
    ?>
        <li <?= $sortOrder === FORK_SORT_TYPE ? 'class="selected"' : '' ?> onClick="setSortOption('<?= FORK_SORT_TYPE ?>')"
            id="sort-<?= FORK_SORT_TYPE ?>"><?= translate('fork_entry_type', $i18n) ?></li>
    <?php
});

fork_on('subscriptions.bulk_actions', function ($i18n) {
    ?>
      <option value="fork_set_income"><?= translate('fork_bulk_set_income', $i18n) ?></option>
      <option value="fork_set_expense"><?= translate('fork_bulk_set_expense', $i18n) ?></option>
    <?php
});
