<?php
/*
  Monats-Checkliste (Patch-Stapel): alle Zahlungen aktiver Einträge in einem
  Kalendermonat, Einnahmen und Ausgaben in einer Liste, mit Summen und einem
  Rechner für den Kontostand am Monatsende.

  Bezahlt markieren gilt nur für die aktuelle Fälligkeit und nutzt Upstreams
  subscriptions.paid_at, ohne eigene Tabelle. Damit eine Markierung vor dem
  Fälligkeitstag nicht verloren geht, wenn Upstream die Fälligkeit am Stichtag
  weiterrückt, wird paid_at auf das Datum der Fälligkeit gesetzt, nicht auf
  heute: dann liegt es vor und nach dem Weiterrücken in der Abrechnungsperiode.
*/

function fork_checklist_load_helpers()
{
    require_once __DIR__ . '/../../budget_period_calculations.php';
    require_once __DIR__ . '/../../payment_schedule.php';
}

/**
 * Kalendermonat aus "YYYY-MM", sonst der Monat von $today.
 *
 * @return DateTime[] [erster Tag, letzter Tag]
 */
function fork_checklist_month($param, DateTime $today)
{
    $start = null;
    if (is_string($param) && preg_match('/^(\d{4})-(\d{2})$/', $param, $m)
        && (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[1] >= 1970 && (int) $m[1] <= 2200) {
        $start = DateTime::createFromFormat('!Y-m-d', $m[1] . '-' . $m[2] . '-01');
    }
    if (!$start) {
        $start = DateTime::createFromFormat('!Y-m-d', $today->format('Y-m-01'));
    }
    $end = (clone $start)->modify('last day of this month');
    return [$start, $end];
}

/**
 * Die Fälligkeit, die "Bezahlt markieren" für einen Eintrag gerade meint, oder
 * null. Das ist die Zahlung der laufenden Abrechnungsperiode im Monat von
 * $today: ihr Beginn, wenn er in diesem Monat liegt (schon fällig gewesen),
 * sonst die nächste Fälligkeit. Überfällige Einträge ohne automatische
 * Verlängerung meinen ihre verpasste Fälligkeit.
 */
function fork_checklist_current_due(array $row, DateTime $today)
{
    fork_checklist_load_helpers();
    if ((int) ($row['inactive'] ?? 0) !== 0 || (int) ($row['cycle'] ?? 0) === 5) {
        return null;
    }
    $period = wallos_billing_period($row['next_payment'] ?? '', $row['cycle'], $row['frequency'], $row['anchor_date'] ?? null, $today);
    if ($period === null) {
        return null;
    }
    $next = DateTime::createFromFormat('!Y-m-d', trim($row['next_payment']));
    $month = $today->format('Y-m');
    if ($today > $next) {
        return $next;
    }
    if ($period[0]->format('Y-m') === $month && $period[0] <= $today) {
        return DateTime::createFromFormat('!Y-m-d', $period[0]->format('Y-m-d'));
    }
    return $next->format('Y-m') === $month ? $next : null;
}

/**
 * Ob die aktuelle Fälligkeit eines Eintrags als bezahlt markiert ist. Dieselbe
 * Regel wie Upstreams isPaidThisCycle(), aber mit $today als Parameter statt
 * der Uhr, damit Seite, Endpoint und Tests mit demselben Tag rechnen.
 */
function fork_checklist_is_paid(array $row, DateTime $today)
{
    fork_checklist_load_helpers();
    $paidAt = $row['paid_at'] ?? null;
    if (!$paidAt) {
        return false;
    }
    $period = wallos_billing_period($row['next_payment'] ?? '', $row['cycle'], $row['frequency'], $row['anchor_date'] ?? null, $today);
    if ($period === null) {
        return false;
    }
    $paid = new DateTime($paidAt);
    $next = new DateTime($row['next_payment']);
    if ($today > $next) {
        return $paid >= $next && $paid <= wallos_shift_cycles($next, 1, $row['cycle'], $row['frequency'], $row['anchor_date'] ?? null);
    }
    return $paid >= $period[0] && $paid <= $next;
}

/**
 * Alle Zahlungen aktiver Einträge im Monat, nach Datum (Einnahmen zuerst).
 * Beträge in der Hauptwährung. Markierbar ist nur die aktuelle Fälligkeit.
 */
function fork_checklist_rows($db, $userId, DateTime $start, DateTime $end, DateTime $today)
{
    fork_checklist_load_helpers();
    $stmt = $db->prepare('SELECT * FROM subscriptions WHERE user_id = :userId AND inactive = 0');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $rows = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $begins = !empty($row['start_date']) ? DateTime::createFromFormat('!Y-m-d', trim($row['start_date'])) : null;
        $due = fork_checklist_current_due($row, $today);
        $dueKey = $due ? $due->format('Y-m-d') : null;
        $price = null;
        foreach (getSubscriptionOccurrencesInRange($row, $start, $end) as $occurrence) {
            if ($begins instanceof DateTime && $occurrence < $begins) {
                continue;
            }
            $price ??= wallos_convert_price((float) $row['price'], $row['currency_id'], $db);
            $date = $occurrence->format('Y-m-d');
            $markable = $date === $dueKey;
            $paid = $markable && fork_checklist_is_paid($row, $today);
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'date' => $date,
                'income' => fork_is_income($row, $db, $userId),
                'amount' => (float) $price,
                'markable' => $markable,
                'paid' => $paid,
                'overdue' => $markable && !$paid && $date < $today->format('Y-m-d'),
            ];
        }
    }
    usort($rows, function ($a, $b) {
        return [$a['date'], $a['income'] ? 0 : 1, $a['name']] <=> [$b['date'], $b['income'] ? 0 : 1, $b['name']];
    });
    return $rows;
}

/** Summen einer Monatsliste: gesamt, Saldo und was noch offen ist. */
function fork_checklist_totals(array $rows)
{
    $t = ['income' => 0.0, 'expenses' => 0.0, 'open_income' => 0.0, 'open_expenses' => 0.0, 'paid' => 0];
    foreach ($rows as $row) {
        $kind = $row['income'] ? 'income' : 'expenses';
        $t[$kind] += $row['amount'];
        if ($row['paid']) {
            $t['paid']++;
        } else {
            $t['open_' . $kind] += $row['amount'];
        }
    }
    $t['balance'] = $t['income'] - $t['expenses'];
    return $t;
}

/**
 * Markiert die aktuelle Fälligkeit eines Eintrags als bezahlt oder nimmt das
 * zurück. Gibt false zurück, wenn der Eintrag nicht dem Benutzer gehört oder
 * in diesem Monat keine markierbare Fälligkeit hat.
 */
function fork_checklist_set_paid($db, $userId, $subscriptionId, $paid, DateTime $today)
{
    $stmt = $db->prepare('SELECT * FROM subscriptions WHERE id = :id AND user_id = :userId');
    $stmt->bindValue(':id', (int) $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) {
        return false;
    }
    $due = fork_checklist_current_due($row, $today);
    if ($due === null) {
        return false;
    }
    $update = $db->prepare('UPDATE subscriptions SET paid_at = :paidAt WHERE id = :id AND user_id = :userId');
    if ($paid) {
        $update->bindValue(':paidAt', $due->format('Y-m-d'), SQLITE3_TEXT);
    } else {
        $update->bindValue(':paidAt', null, SQLITE3_NULL);
    }
    $update->bindValue(':id', (int) $subscriptionId, SQLITE3_INTEGER);
    $update->bindValue(':userId', $userId, SQLITE3_INTEGER);
    return $update->execute() !== false;
}

/** Nimmt alle Markierungen im Monat von $today zurück; gibt die Anzahl zurück. */
function fork_checklist_clear($db, $userId, DateTime $today)
{
    [$start, $end] = fork_checklist_month(null, $today);
    $count = 0;
    $seen = [];
    foreach (fork_checklist_rows($db, $userId, $start, $end, $today) as $row) {
        if ($row['paid'] && !isset($seen[$row['id']])) {
            $seen[$row['id']] = true;
            if (fork_checklist_set_paid($db, $userId, $row['id'], false, $today)) {
                $count++;
            }
        }
    }
    return $count;
}

// --- Menü ----------------------------------------------------------------------

function fork_checklist_icon()
{
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M9 6h11M9 12h11M9 18h11"/><path d="M3.5 6l1.5 1.5L7.5 5"/><path d="M3.5 12l1.5 1.5L7.5 11"/><path d="M3.5 18l1.5 1.5L7.5 17"/></svg>';
}

fork_on('nav.dropdown', function ($i18n) {
    echo '<a href="checklist.php" class="mobileNavigationHideOnMobile">' . fork_checklist_icon()
        . htmlspecialchars(translate('fork_checklist', $i18n), ENT_QUOTES, 'UTF-8') . '</a>';
});

fork_on('nav.mobile', function ($i18n, $page) {
    $label = htmlspecialchars(translate('fork_checklist', $i18n), ENT_QUOTES, 'UTF-8');
    echo '<a href="checklist.php" class="nav-link' . ($page === 'checklist.php' ? ' active' : '') . '" title="' . $label . '">'
        . fork_checklist_icon() . $label . '</a>';
});
