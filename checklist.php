<?php
// Monats-Checkliste (Patch-Stapel), siehe includes/fork/features/checklist.php.
require_once 'includes/header.php';
require_once 'includes/currency_rates.php';

$today = new DateTime('today');
[$monthStart, $monthEnd] = fork_checklist_month($_GET['month'] ?? null, $today);
$isCurrentMonth = $monthStart->format('Y-m') === $today->format('Y-m');
$rows = fork_checklist_rows($db, $userId, $monthStart, $monthEnd, $today);
$totals = fork_checklist_totals($rows);

$stmt = $db->prepare('SELECT code FROM currencies WHERE id = :id AND user_id = :userId');
$stmt->bindValue(':id', (int) $userData['main_currency'], SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$code = $stmt->execute()->fetchArray(SQLITE3_ASSOC)['code'] ?? 'EUR';

$h = function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$money = function ($amount) use ($code) {
    return CurrencyFormatter::format($amount, $code);
};
$signed = function ($amount) use ($money) {
    return ($amount < 0 ? '− ' : '+ ') . $money(abs($amount));
};

$monthLabel = $monthStart->format('m/Y');
if (class_exists('IntlDateFormatter')) {
    $formatter = new IntlDateFormatter($lang, IntlDateFormatter::LONG, IntlDateFormatter::NONE, null, null, 'LLLL yyyy');
    $formatted = $formatter->format($monthStart);
    if ($formatted !== false) {
        $monthLabel = mb_convert_case($formatted, MB_CASE_TITLE, 'UTF-8');
    }
}
$prevMonth = (clone $monthStart)->modify('-1 month')->format('Y-m');
$nextMonth = (clone $monthStart)->modify('+1 month')->format('Y-m');
$dayFormat = 'd.m.';
?>

<section class="contain fork-checklist" data-currency="<?= $h($code) ?>"
  data-current="<?= $isCurrentMonth ? '1' : '0' ?>">

  <div class="fork-checklist-head">
    <nav class="fork-checklist-months" aria-label="<?= $h(translate('fork_checklist_change_month', $i18n)) ?>">
      <a class="button secondary-button" href="checklist.php?month=<?= $h($prevMonth) ?>"
        aria-label="<?= $h(translate('fork_checklist_previous_month', $i18n)) ?>">&lsaquo;</a>
      <h1 aria-live="polite"><?= $h($monthLabel) ?></h1>
      <a class="button secondary-button" href="checklist.php?month=<?= $h($nextMonth) ?>"
        aria-label="<?= $h(translate('fork_checklist_next_month', $i18n)) ?>">&rsaquo;</a>
      <?php if (!$isCurrentMonth): ?>
        <a class="button secondary-button" href="checklist.php"><?= $h(translate('fork_checklist_this_month', $i18n)) ?></a>
      <?php endif; ?>
    </nav>
  </div>

  <div class="statistics fork-checklist-tiles">
    <div class="statistic fork-income-tile">
      <span data-total="income"><?= $h($money($totals['income'])) ?></span>
      <div class="title"><?= $h(translate('fork_checklist_income_total', $i18n)) ?></div>
    </div>
    <div class="statistic">
      <span data-total="expenses"><?= $h($money($totals['expenses'])) ?></span>
      <div class="title"><?= $h(translate('fork_checklist_expense_total', $i18n)) ?></div>
    </div>
    <div class="statistic <?= fork_balance_class($totals['balance']) ?>">
      <span data-total="balance"><?= $h($signed($totals['balance'])) ?></span>
      <div class="title"><?= $h(translate('fork_checklist_available', $i18n)) ?></div>
    </div>
  </div>

  <?php if (!$rows): ?>
    <p class="fork-checklist-empty"><?= $h(translate('fork_checklist_empty', $i18n)) ?></p>
  <?php else: ?>
    <?php if ($isCurrentMonth): ?>
    <div class="fork-checklist-bar">
      <span data-paid-count><?= $h(str_replace(['{paid}', '{total}'], [$totals['paid'], count($rows)], translate('fork_checklist_paid_count', $i18n))) ?></span>
      <button type="button" class="button secondary-button" data-clear-all <?= $totals['paid'] ? '' : 'hidden' ?>>
        <?= $h(translate('fork_checklist_clear', $i18n)) ?>
      </button>
    </div>
    <?php endif; ?>

    <div class="fork-checklist-scroll">
      <table class="fork-checklist-table<?= $isCurrentMonth ? '' : ' no-check' ?>">
        <thead>
          <tr>
            <?php if ($isCurrentMonth): ?>
              <th scope="col" class="fork-checklist-check"><span class="sr-only"><?= $h(translate('fork_checklist_paid', $i18n)) ?></span></th>
            <?php endif; ?>
            <th scope="col"><?= $h(translate('fork_checklist_date', $i18n)) ?></th>
            <th scope="col"><?= $h(translate('fork_checklist_entry', $i18n)) ?></th>
            <th scope="col"><?= $h(translate('fork_entry_type', $i18n)) ?></th>
            <th scope="col" class="fork-checklist-amount"><?= $h(translate('fork_checklist_amount', $i18n)) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row):
            $date = DateTime::createFromFormat('!Y-m-d', $row['date']);
            $classes = ['fork-checklist-row', $row['income'] ? 'income' : 'expense'];
            if ($row['paid']) {
                $classes[] = 'paid';
            }
            if ($row['overdue']) {
                $classes[] = 'overdue';
            }
            ?>
            <tr class="<?= implode(' ', $classes) ?>" data-id="<?= $row['id'] ?>"
              data-amount="<?= $h(number_format($row['amount'], 2, '.', '')) ?>" data-income="<?= $row['income'] ? '1' : '0' ?>"
              data-paid="<?= $row['paid'] ? '1' : '0' ?>">
              <?php if ($isCurrentMonth): ?>
              <td class="fork-checklist-check">
                <?php if ($row['markable']): ?>
                  <input type="checkbox" id="fork-paid-<?= $row['id'] ?>-<?= $h($row['date']) ?>" <?= $row['paid'] ? 'checked' : '' ?>
                    aria-label="<?= $h(str_replace('{name}', $row['name'], translate('fork_checklist_mark', $i18n))) ?>">
                <?php else: ?>
                  <span class="fork-checklist-nocheck" title="<?= $h(translate('fork_checklist_only_current', $i18n)) ?>" aria-hidden="true"></span>
                <?php endif; ?>
              </td>
              <?php endif; ?>
              <td class="fork-checklist-date"><?= $h($date->format($dayFormat)) ?></td>
              <th scope="row" class="fork-checklist-name">
                <?= $h($row['name']) ?>
                <?php if ($row['markable'] && $row['date'] < $today->format('Y-m-d')): ?>
                  <span class="fork-checklist-overdue"><?= $h(translate('fork_checklist_overdue', $i18n)) ?></span>
                <?php endif; ?>
              </th>
              <td class="fork-checklist-type"><?= $h(translate($row['income'] ? 'fork_income' : 'fork_expense', $i18n)) ?></td>
              <td class="fork-checklist-amount"><?= $h(($row['income'] ? '+ ' : '− ') . $money($row['amount'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <section class="fork-checklist-calculator" aria-labelledby="fork-calc-title">
      <h2 id="fork-calc-title"><?= $h(translate('fork_checklist_calculator', $i18n)) ?></h2>
      <div class="fork-calc-line">
        <label for="fork-calc-balance"><?= $h(translate('fork_checklist_balance_now', $i18n)) ?></label>
        <input type="text" id="fork-calc-balance" inputmode="decimal" autocomplete="off" placeholder="0,00">
      </div>
      <div class="fork-calc-line">
        <span><?= $h(translate('fork_checklist_open_income', $i18n)) ?> (<span data-open-count="income"></span>)</span>
        <strong class="fork-positive-text" data-open="income"><?= $h('+ ' . $money($totals['open_income'])) ?></strong>
      </div>
      <div class="fork-calc-line">
        <span><?= $h(translate('fork_checklist_open_expenses', $i18n)) ?> (<span data-open-count="expenses"></span>)</span>
        <strong data-open="expenses"><?= $h('− ' . $money($totals['open_expenses'])) ?></strong>
      </div>
      <div class="fork-calc-line fork-calc-result">
        <span><?= $h(translate('fork_checklist_end_of_month', $i18n)) ?></span>
        <strong data-result><?= $h(translate('fork_checklist_enter_balance', $i18n)) ?></strong>
      </div>
      <p class="fork-calc-hint"><?= $h(translate('fork_checklist_calc_hint', $i18n)) ?></p>
    </section>
  <?php endif; ?>
</section>

<script src="scripts/fork-checklist.js?<?= $version ?>-<?= (int) @filemtime(__DIR__ . '/scripts/fork-checklist.js') ?>"></script>
<?php
require_once 'includes/footer.php';
?>
