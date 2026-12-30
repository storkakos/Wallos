<?php
/*
  Einnahmen (Patch-Stapel): Kostenrechnungen sehen nur Ausgaben, type wird
  gespeichert, dupliziert, exportiert und importiert, Saldo wird gerechnet.
*/

require_once WALLOS_ROOT . '/includes/i18n/languages.php';
require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
require_once WALLOS_ROOT . '/includes/subscription_actions.php';
require_once WALLOS_ROOT . '/includes/user_data_transfer.php';
require_once WALLOS_ROOT . '/includes/budget_period_calculations.php';

function fork_income_fixture()
{
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    $eur = wallos_test_currency_id(1, 0);
    $next = (new DateTime('first day of next month'))->format('Y-m-d');
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, auto_renew, start_date)
        VALUES (700, 1, 'Rent', 800, $eur, '$next', 3, 1, 0, 1, '2020-01-01')");
    $db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, next_payment, cycle, frequency, inactive, auto_renew, start_date, type)
        VALUES (701, 1, 'Salary', 3000, $eur, '$next', 3, 1, 0, 1, '2020-01-01', 'income')");
    return $db;
}

wallos_test('a fresh database stores every entry as an expense unless told otherwise', function () {
    $db = fork_income_fixture();
    try {
        assert_same('expense', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'default is expense');
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 701'), 'income is kept');
    } finally {
        $db->close();
    }
});

wallos_test('cost calculations only see expenses, with or without a type column in the rows', function () {
    $db = fork_income_fixture();
    try {
        // Mit type-Spalte (SELECT *)
        $rows = [];
        $result = $db->query('SELECT * FROM subscriptions WHERE user_id = 1 ORDER BY id');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        $expenses = fork_filter('expenses.rows', $rows, $db, 1);
        assert_same([700], array_map(fn($r) => (int) $r['id'], $expenses), 'only the expense is left');
        assert_same([701], array_map(fn($r) => (int) $r['id'], fork_stashed_income()), 'the income is set aside');

        // Ohne type-Spalte, wie in stats_calculations.php
        $rows = [];
        $result = $db->query('SELECT id, price, cycle, frequency, currency_id, inactive FROM subscriptions WHERE user_id = 1 ORDER BY id');
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        $expenses = fork_filter('expenses.rows', $rows, $db, 1);
        assert_same([700], array_map(fn($r) => (int) $r['id'], $expenses), 'the id lookup finds the income');
    } finally {
        $db->close();
    }
});

wallos_test('saving sets a valid type, ignores anything else and never touches another account', function () {
    $db = fork_income_fixture();
    try {
        fork_hook('subscription.saved', $db, 700, ['type' => 'income'], 1);
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'switched to income');
        fork_hook('subscription.saved', $db, 700, ['type' => 'bogus'], 1);
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'an invalid value changes nothing');
        fork_hook('subscription.saved', $db, 700, [], 1);
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'an edit without type keeps it (API)');
        fork_hook('subscription.saved', $db, 700, ['type' => 'expense'], 2);
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'another account cannot change it');
        assert_true(isset(fork_income_ids($db, 1)[700]), 'the cached id list follows the change');
    } finally {
        $db->close();
    }
});

wallos_test('a cloned income stays income', function () {
    $db = fork_income_fixture();
    try {
        $copy = wallos_clone_subscription($db, 1, 701);
        assert_true($copy !== false, 'cloned');
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = ' . (int) $copy), 'copy keeps the type');
    } finally {
        $db->close();
    }
});

wallos_test('export carries the type, and an import without it means expense', function () {
    $db = fork_income_fixture();
    $dir = WALLOS_TEST_TMP . '/fork-income-' . uniqid('', true);
    mkdir($dir, 0700, true);
    try {
        $data = wallos_export_user_data($db, 1, $dir, false);
        $types = array_column($data['subscriptions'], 'type', 'name');
        assert_same('income', $types['Salary'] ?? null, 'income exported');
        assert_same('expense', $types['Rent'] ?? null, 'expense exported');

        wallos_import_user_data($db, 2, json_encode($data), $dir);
        assert_same('income', $db->querySingle("SELECT type FROM subscriptions WHERE user_id = 2 AND name = 'Salary'"), 'income imported');

        foreach ($data['subscriptions'] as &$record) {
            unset($record['type']);
        }
        unset($record);
        wallos_import_user_data($db, 2, json_encode($data), $dir);
        assert_same(0, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE user_id = 2 AND type = 'income'"), 'an upstream export imports as expenses');
    } finally {
        $db->close();
        @rmdir($dir);
    }
});

wallos_test('payments in a range are summed per type, and the start date is respected', function () {
    $db = fork_income_fixture();
    try {
        [$expenses, $income] = fork_split_by_type([
            $db->querySingle('SELECT * FROM subscriptions WHERE id = 700', true),
            $db->querySingle('SELECT * FROM subscriptions WHERE id = 701', true),
        ]);
        $start = new DateTime('first day of next month');
        $end = new DateTime('last day of next month');
        assert_equals(3000, fork_total_in_range($income, $start, $end, $db), 'one salary next month');
        assert_equals(800, fork_total_in_range($expenses, $start, $end, $db), 'one rent next month');
        assert_equals(3000, fork_monthly_total($income, $db), 'monthly income');

        $income[0]['start_date'] = (new DateTime('first day of next month'))->modify('+1 day')->format('Y-m-d');
        assert_equals(0, fork_total_in_range($income, $start, $end, $db), 'nothing before the start date');
    } finally {
        $db->close();
    }
});

wallos_test('the calendar totals leave income out and keep it for its own tile', function () {
    $db = fork_income_fixture();
    try {
        $rows = [
            $db->querySingle('SELECT * FROM subscriptions WHERE id = 700', true),
            $db->querySingle('SELECT * FROM subscriptions WHERE id = 701', true),
        ];
        $start = new DateTime('first day of next month');
        $end = new DateTime('last day of next month');
        // Upstream hat beide gezählt: 3800, 2 Zahlungen, alles noch fällig.
        [$total, $count, $due] = fork_filter('calendar.totals', [3800, 2, 3800], $rows, $start, $end, time(), $db, 1);
        assert_equals(800, $total, 'total is expenses only');
        assert_same(1, $count, 'one payment left');
        assert_equals(800, $due, 'due is expenses only');
        assert_equals(3000, $GLOBALS['wallos_fork_calendar']['income'], 'income kept for the tile');
    } finally {
        $db->close();
    }
});

wallos_test('the statistics page counts only expenses as costs', function () {
    $db = fork_income_fixture();
    $path = $db->querySingle('PRAGMA database_list', true)['file'];
    $db->close();

    $runner = WALLOS_TEST_TMP . '/fork-stats-runner.php';
    file_put_contents($runner, <<<'RUNNER'
<?php
$db = new SQLite3($argv[1]);
$db->busyTimeout(5000);
$userId = 1;
$userData = $db->querySingle('SELECT * FROM user WHERE id = 1', true);
$i18n = [];
function translate($text, $translations) { return $text; }
require $argv[2] . '/includes/stats_calculations.php';
echo json_encode([
    'activeSubscriptions' => $activeSubscriptions,
    'totalCostPerMonth' => round($totalCostPerMonth, 2),
    'income' => array_map(fn($r) => (int) $r['id'], fork_stashed_income()),
]);
RUNNER);
    $out = json_decode(shell_exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' '
        . escapeshellarg($path) . ' ' . escapeshellarg(WALLOS_ROOT) . ' 2>&1'), true);
    assert_same(1, $out['activeSubscriptions'] ?? null, 'one active expense');
    assert_equals(800, $out['totalCostPerMonth'] ?? null, 'monthly cost without the salary');
    assert_same([701], $out['income'] ?? null, 'salary set aside for the income tiles');
});

wallos_test('the balance uses the pay period only when one is switched on, otherwise the calendar month', function () {
    $saved = [];
    foreach (['periodScopesStatistics', 'budgetPeriodStart', 'budgetPeriodEnd', 'budgetPeriodLabel', 'calendarMonthStart', 'calendarMonthEnd', 'lang'] as $name) {
        $saved[$name] = $GLOBALS[$name] ?? null;
    }
    try {
        $GLOBALS['budgetPeriodStart'] = new DateTime('2027-01-15');
        $GLOBALS['budgetPeriodEnd'] = new DateTime('2027-02-14');
        $GLOBALS['budgetPeriodLabel'] = '15.01. - 14.02.';
        $GLOBALS['calendarMonthStart'] = new DateTime('2027-01-01');
        $GLOBALS['calendarMonthEnd'] = new DateTime('2027-01-31');
        $GLOBALS['lang'] = 'de';

        $GLOBALS['periodScopesStatistics'] = false;
        [$start, $end, $label] = fork_balance_period();
        assert_same('2027-01-01', $start->format('Y-m-d'), 'calendar month start');
        assert_same('2027-01-31', $end->format('Y-m-d'), 'calendar month end');
        assert_contains('2027', $label, 'month label');

        $GLOBALS['periodScopesStatistics'] = true;
        [$start, $end, $label] = fork_balance_period();
        assert_same('2027-01-15', $start->format('Y-m-d'), 'pay period start');
        assert_same('15.01. - 14.02.', $label, 'upstream label');
    } finally {
        foreach ($saved as $name => $value) {
            $GLOBALS[$name] = $value;
        }
    }
});

wallos_test('the list can show only one type, and sorting by type puts income first', function () {
    $rows = [
        ['id' => 1, 'type' => 'expense', 'inactive' => 0],
        ['id' => 2, 'type' => 'income', 'inactive' => 0],
        ['id' => 3, 'type' => 'expense', 'inactive' => 1],
        ['id' => 4, 'type' => 'income', 'inactive' => 1],
    ];
    $ids = fn($list) => array_map(fn($r) => $r['id'], $list);
    $savedCookie = $_COOKIE['sortOrder'] ?? null;
    try {
        unset($_COOKIE['sortOrder']);
        assert_same([2, 4], $ids(fork_filter('subscriptions.list_rows', $rows, ['entryType' => 'income'], [])), 'only income');
        assert_same([1, 3], $ids(fork_filter('subscriptions.list_rows', $rows, ['entryType' => 'expense'], [])), 'only expenses');
        assert_same([1, 2, 3, 4], $ids(fork_filter('subscriptions.list_rows', $rows, ['entryType' => 'bogus'], [])), 'an unknown type filters nothing');

        $_COOKIE['sortOrder'] = 'entry_type';
        assert_same([2, 4, 1, 3], $ids(fork_filter('subscriptions.list_rows', $rows, [], [])), 'income first, order kept within each type');
        assert_same([2, 1, 4, 3], $ids(fork_filter('subscriptions.list_rows', $rows, [], ['disabledToBottom' => 'true'])), 'disabled entries stay at the bottom');
    } finally {
        if ($savedCookie === null) {
            unset($_COOKIE['sortOrder']);
        } else {
            $_COOKIE['sortOrder'] = $savedCookie;
        }
    }
});

wallos_test('bulk edit switches the type, only for the account\'s own entries', function () {
    $db = fork_income_fixture();
    try {
        assert_same(2, wallos_bulk_edit_subscriptions($db, 1, [700, 701], 'fork_set_income', null, WALLOS_TEST_TMP), 'two changed');
        assert_same(2, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE user_id = 1 AND type = 'income'"), 'both are income');
        assert_same(1, wallos_bulk_edit_subscriptions($db, 1, [700], 'fork_set_expense', null, WALLOS_TEST_TMP), 'one changed back');
        assert_same('expense', $db->querySingle('SELECT type FROM subscriptions WHERE id = 700'), 'rent is an expense again');
        assert_same(false, wallos_bulk_edit_subscriptions($db, 2, [701], 'fork_set_expense', null, WALLOS_TEST_TMP), 'another account is refused');
        assert_same('income', $db->querySingle('SELECT type FROM subscriptions WHERE id = 701'), 'and changes nothing');
    } finally {
        $db->close();
    }
});
