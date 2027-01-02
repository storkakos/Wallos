// Monats-Checkliste (Patch-Stapel): Bezahlt markieren, Summen und Rechner.
(function () {
  const root = document.querySelector('.fork-checklist');
  if (!root) {
    return;
  }

  // Wie CurrencyFormatter auf dem Server: nach der Sprache des Browsers.
  const money = new Intl.NumberFormat(navigator.language, {
    style: 'currency',
    currency: root.dataset.currency || 'EUR',
  });
  const rows = () => Array.from(root.querySelectorAll('.fork-checklist-row'));
  // i18n ist in Upstream eine globale const, also nicht über window erreichbar.
  const t = (key, fallback) => (typeof i18n !== 'undefined' && i18n[key]) || fallback;

  function fail(message) {
    if (typeof showErrorMessage === 'function') {
      showErrorMessage(message);
    }
  }

  // "1.234,56", "1234,56", "1234.56", "-50" und "−50" werden verstanden.
  function parseAmount(value) {
    let s = String(value).replace(/[\s€]/g, '').replace(/[−–]/g, '-');
    if (s === '' || s === '-') {
      return null;
    }
    if (s.includes(',')) {
      s = s.replace(/\./g, '').replace(',', '.');
    }
    const n = Number(s);
    return Number.isFinite(n) ? n : null;
  }

  function update() {
    let openIncome = 0;
    let openExpenses = 0;
    let nIncome = 0;
    let nExpenses = 0;
    let paid = 0;
    rows().forEach((row) => {
      const amount = Number(row.dataset.amount);
      if (row.dataset.paid === '1') {
        paid++;
      } else if (row.dataset.income === '1') {
        openIncome += amount;
        nIncome++;
      } else {
        openExpenses += amount;
        nExpenses++;
      }
    });

    const set = (selector, text) => {
      const el = root.querySelector(selector);
      if (el) {
        el.textContent = text;
      }
    };
    set('[data-open="income"]', '+ ' + money.format(openIncome));
    set('[data-open="expenses"]', '− ' + money.format(openExpenses));
    set('[data-open-count="income"]', String(nIncome));
    set('[data-open-count="expenses"]', String(nExpenses));
    set('[data-paid-count]', t('fork_checklist_paid_count', '{paid} / {total}')
      .replace('{paid}', paid).replace('{total}', rows().length));

    const clear = root.querySelector('[data-clear-all]');
    if (clear) {
      clear.hidden = paid === 0;
    }

    const result = root.querySelector('[data-result]');
    const input = root.querySelector('#fork-calc-balance');
    if (result && input) {
      const balance = parseAmount(input.value);
      if (balance === null) {
        result.textContent = t('fork_checklist_enter_balance', '–');
        result.classList.remove('fork-negative-text');
        result.classList.add('fork-calc-pending');
      } else {
        const end = balance + openIncome - openExpenses;
        result.textContent = money.format(end);
        result.classList.toggle('fork-negative-text', end < 0);
        result.classList.remove('fork-calc-pending');
      }
    }
  }

  function setPaid(row, paid) {
    row.dataset.paid = paid ? '1' : '0';
    row.classList.toggle('paid', paid);
    const box = row.querySelector('input[type="checkbox"]');
    if (box) {
      box.checked = paid;
    }
  }

  function post(body) {
    return fetch('endpoints/fork/checklist.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.csrfToken },
      body: JSON.stringify(body),
    }).then((response) => response.json().then((data) => {
      if (!response.ok || !data.success) {
        throw new Error(data.message || t('error', 'Error'));
      }
      return data;
    }));
  }

  root.addEventListener('change', (event) => {
    const box = event.target;
    if (box.matches('.fork-checklist-row input[type="checkbox"]')) {
      const row = box.closest('.fork-checklist-row');
      const paid = box.checked;
      setPaid(row, paid);
      update();
      box.disabled = true;
      post({ action: paid ? 'mark' : 'unmark', id: Number(row.dataset.id) })
        .catch((error) => {
          setPaid(row, !paid);
          update();
          fail(error.message);
        })
        .finally(() => {
          box.disabled = false;
        });
    }
  });

  const clear = root.querySelector('[data-clear-all]');
  if (clear) {
    clear.addEventListener('click', () => {
      clear.disabled = true;
      post({ action: 'clear' })
        .then(() => {
          rows().forEach((row) => {
            if (row.querySelector('input[type="checkbox"]')) {
              setPaid(row, false);
            }
          });
          update();
        })
        .catch((error) => fail(error.message))
        .finally(() => {
          clear.disabled = false;
        });
    });
  }

  const input = root.querySelector('#fork-calc-balance');
  if (input) {
    input.addEventListener('input', update);
  }
  update();
})();
