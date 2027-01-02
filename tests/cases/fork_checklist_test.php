<?php
/*
  Monats-Checkliste (Patch-Stapel): Zahlungen eines Monats, Bezahlt markieren
  nur für die aktuelle Fälligkeit, Summen.
*/

require_once WALLOS_ROOT . '/includes/i18n/languages.php';
require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
require_once WALLOS_ROOT . '/includes/budget_period_calculations.php';

function fork_checklist_fixture()
{
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    $eur = wallos_test_currency_id(1, 0);
    $bobEur = wallos_test_currency_id(2, 0);
    $insert = "INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, auto_renew, start_date, type)
        VALUES (%d, %d, '%s', %F, %d, '%s', %d, %d, %d, 1, '2020-01-01', '%s')";
    // Miete: Upstream hat die Fälligkeit am 01.01. schon auf den 01.02. gerückt.
    $db->exec(sprintf($insert, 800, 1, 'Rent', 800, $eur, '2027-02-01', 3, 1, 0, 'expense'));
    $db->exec(sprintf($insert, 801, 1, 'Salary', 3000, $eur, '2027-01-27', 3, 1, 0, 'income'));
    $db->exec(sprintf($insert, 802, 1, 'Insurance', 120, $eur, '2027-01-20', 4, 1, 0, 'expense'));
    $db->exec(sprintf($insert, 803, 1, 'Broadcast fee', 55, $eur, '2027-02-15', 3, 3, 0, 'expense'));
    $db->exec(sprintf($insert, 804, 1, 'Old phone', 30, $eur, '2027-01-10', 3, 1, 1, 'expense'));
    $db->exec(sprintf($insert, 950, 2, 'Bob rent', 500, $bobEur, '2027-01-20', 3, 1, 0, 'expense'));
    return $db;
}

function fork_checklist_day($date)
{
    return DateTime::createFromFormat('!Y-m-d', $date);
}

function fork_checklist_test_rows($db, $month, $today)
{
    $today = fork_checklist_day($today);
    [$start, $end] = fork_checklist_month($month, $today);
    return fork_checklist_rows($db, 1, $start, $end, $today);
}

wallos_test('the month comes from YYYY-MM and falls back to the current one', function () {
    $today = fork_checklist_day('2027-01-15');
    [$start, $end] = fork_checklist_month('2027-02', $today);
    assert_same('2027-02-01', $start->format('Y-m-d'), 'first day');
    assert_same('2027-02-28', $end->format('Y-m-d'), 'last day');
    foreach ([null, '', '2027-13', 'x', '2027-1', '../2027-02'] as $bad) {
        [$start] = fork_checklist_month($bad, $today);
        assert_same('2027-01-01', $start->format('Y-m-d'), 'fallback for ' . var_export($bad, true));
    }
});

wallos_test('a month lists every payment of active own entries by date, income first on a tie', function () {
    $db = fork_checklist_fixture();
    try {
        $rows = fork_checklist_test_rows($db, '2027-01', '2027-01-15');
        $names = array_map(function ($r) { return $r['date'] . ' ' . $r['name']; }, $rows);
        assert_same(['2027-01-01 Rent', '2027-01-20 Insurance', '2027-01-27 Salary'], $names, 'January rows');
        assert_same(true, $rows[2]['income'], 'salary is income');
        assert_same(false, $rows[0]['income'], 'rent is an expense');

        $feb = array_map(function ($r) { return $r['name']; }, fork_checklist_test_rows($db, '2027-02', '2027-01-15'));
        assert_same(['Rent', 'Broadcast fee', 'Salary'], $feb, 'quarterly entry only in its month, yearly one gone');
    } finally {
        $db->close();
    }
});

wallos_test('only the current due date can be marked, and an unpaid past one is overdue', function () {
    $db = fork_checklist_fixture();
    try {
        $rows = fork_checklist_test_rows($db, '2027-01', '2027-01-15');
        foreach ($rows as $row) {
            assert_same(true, $row['markable'], $row['name'] . ' is markable in the current month');
        }
        assert_same(true, $rows[0]['overdue'], 'rent of 1 January is overdue on the 15th');
        assert_same(false, $rows[1]['overdue'], 'insurance on the 20th is not');

        foreach (fork_checklist_test_rows($db, '2027-02', '2027-01-15') as $row) {
            assert_same(false, $row['markable'], $row['name'] . ' is not markable next month');
        }
    } finally {
        $db->close();
    }
});

wallos_test('marking sets paid_at to the due date, unmarking clears it', function () {
    $db = fork_checklist_fixture();
    try {
        $today = fork_checklist_day('2027-01-15');
        assert_true(fork_checklist_set_paid($db, 1, 800, true, $today), 'rent marked');
        assert_same('2027-01-01', $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 800'), 'paid on its due date');
        $rows = fork_checklist_test_rows($db, '2027-01', '2027-01-15');
        assert_same(true, $rows[0]['paid'], 'rent shows as paid');
        assert_same(false, $rows[0]['overdue'] && $rows[0]['paid'], 'a paid row is not reported as open');

        assert_true(fork_checklist_set_paid($db, 1, 800, false, $today), 'rent unmarked');
        assert_same(null, $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 800'), 'paid date cleared');
    } finally {
        $db->close();
    }
});

wallos_test('a payment marked before its due date stays paid when Upstream moves the due date on', function () {
    $db = fork_checklist_fixture();
    try {
        assert_true(fork_checklist_set_paid($db, 1, 801, true, fork_checklist_day('2027-01-15')), 'salary marked early');
        assert_same('2027-01-27', $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 801'), 'paid on its due date');

        $db->exec("UPDATE subscriptions SET next_payment = '2027-02-27' WHERE id = 801");
        $rows = fork_checklist_test_rows($db, '2027-01', '2027-01-28');
        assert_same(true, $rows[2]['paid'], 'still paid after the move');

        $feb = fork_checklist_test_rows($db, '2027-02', '2027-02-28');
        $salary = array_values(array_filter($feb, function ($r) { return $r['name'] === 'Salary'; }))[0];
        assert_same(false, $salary['paid'], 'open again once the next period begins');
    } finally {
        $db->close();
    }
});

wallos_test('marking is refused for entries of other users and without a due date this month', function () {
    $db = fork_checklist_fixture();
    try {
        $today = fork_checklist_day('2027-01-15');
        assert_same(false, fork_checklist_set_paid($db, 1, 950, true, $today), 'bob\'s entry');
        assert_same(false, fork_checklist_set_paid($db, 1, 803, true, $today), 'quarterly entry due in February');
        assert_same(false, fork_checklist_set_paid($db, 1, 804, true, $today), 'inactive entry');
        assert_same(null, $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 950'), 'bob untouched');
        assert_same(null, $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 803'), 'quarterly untouched');
    } finally {
        $db->close();
    }
});

wallos_test('clearing removes every mark of the current month and nothing else', function () {
    $db = fork_checklist_fixture();
    try {
        $today = fork_checklist_day('2027-01-15');
        fork_checklist_set_paid($db, 1, 800, true, $today);
        fork_checklist_set_paid($db, 1, 801, true, $today);
        $db->exec("UPDATE subscriptions SET paid_at = '2027-01-10' WHERE id = 950");
        assert_same(2, fork_checklist_clear($db, 1, $today), 'two marks removed');
        assert_same(0, (int) $db->querySingle('SELECT COUNT(*) FROM subscriptions WHERE user_id = 1 AND paid_at IS NOT NULL'), 'none left');
        assert_same('2027-01-10', $db->querySingle('SELECT paid_at FROM subscriptions WHERE id = 950'), 'other user untouched');
    } finally {
        $db->close();
    }
});

wallos_test('totals give income, expenses, balance and what is still open', function () {
    $db = fork_checklist_fixture();
    try {
        fork_checklist_set_paid($db, 1, 800, true, fork_checklist_day('2027-01-15'));
        $t = fork_checklist_totals(fork_checklist_test_rows($db, '2027-01', '2027-01-15'));
        assert_same(3000.0, round($t['income'], 2), 'income');
        assert_same(920.0, round($t['expenses'], 2), 'expenses');
        assert_same(2080.0, round($t['balance'], 2), 'balance');
        assert_same(3000.0, round($t['open_income'], 2), 'open income');
        assert_same(120.0, round($t['open_expenses'], 2), 'open expenses without the paid rent');
        assert_same(1, $t['paid'], 'one paid');
    } finally {
        $db->close();
    }
});
