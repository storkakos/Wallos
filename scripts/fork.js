// Eigenes JavaScript des Patch-Stapels; wird nach allen Upstream-Skripten im <head> geladen.
// Upstream-Funktionen werden erst nach DOMContentLoaded umhüllt, wenn die Seitenskripte geladen sind.

(function () {
  "use strict";

  // --- Einnahmen markieren ------------------------------------------------------
  // Einträge tragen in Upstream data-id oder onClick="showSubscriptionDetails(event, ID)".
  const incomeIds = new Set((window.wallosForkIncomeIds || []).map(Number));

  function entryIdOf(element) {
    if (element.dataset && element.dataset.id) {
      return Number(element.dataset.id);
    }
    const onclick = element.getAttribute && element.getAttribute("onclick");
    const match = onclick && onclick.match(/showSubscriptionDetails\(event,\s*(\d+)\)/);
    return match ? Number(match[1]) : null;
  }

  const ENTRY_SELECTOR = ".subscription[data-id], .subscription-item[data-id], .calendar-event[onclick]";

  function markIncome(root) {
    const scope = root && root.querySelectorAll ? root : document;
    const elements = Array.from(scope.querySelectorAll(ENTRY_SELECTOR));
    if (scope.matches && scope.matches(ENTRY_SELECTOR)) {
      elements.push(scope);
    }
    elements.forEach(function (element) {
      const id = entryIdOf(element);
      if (id !== null) {
        element.classList.toggle("income", incomeIds.has(id));
      }
    });
  }

  // --- Formular: Ausgabe oder Einnahme --------------------------------------------
  function typeSelect() {
    return document.getElementById("fork-entry-type");
  }

  // --- Liste nach Art filtern -----------------------------------------------------
  // Upstream baut die Listen-URL in fetchSubscriptions() selbst; der Typ-Filter
  // hängt sich an genau diese Anfrage an.
  let entryTypeFilter = "";
  const LIST_ENDPOINT = "endpoints/subscriptions/get.php";
  const upstreamFetch = window.fetch.bind(window);
  window.fetch = function (resource, init) {
    if (entryTypeFilter !== "" && typeof resource === "string" && resource.startsWith(LIST_ENDPOINT)) {
      resource += (resource.includes("?") ? "&" : "?") + "entryType=" + encodeURIComponent(entryTypeFilter);
    }
    return upstreamFetch(resource, init);
  };

  // Capture-Phase: läuft vor Upstreams Handler an .filter-item, der danach die Liste lädt.
  document.addEventListener("click", function (event) {
    const item = event.target.closest && event.target.closest(".filter-item[data-entrytype]");
    if (!item) {
      return;
    }
    const value = item.getAttribute("data-entrytype");
    entryTypeFilter = entryTypeFilter === value ? "" : value;
    Array.from(item.parentNode.children).forEach(function (sibling) {
      sibling.classList.toggle("selected", sibling === item && entryTypeFilter !== "");
    });
  }, true);

  // Bubble-Phase: nach Upstream, das "Filter löschen" nur für seine eigenen Filter zeigt.
  document.addEventListener("click", function (event) {
    if (entryTypeFilter !== "" && event.target.closest && event.target.closest(".filter-item")) {
      const clear = document.getElementById("clear-filters");
      if (clear) {
        clear.classList.remove("hide");
      }
    }
  });

  function wrapBefore(name, before) {
    const original = window[name];
    if (typeof original !== "function") {
      return;
    }
    window[name] = function () {
      before.apply(this, arguments);
      return original.apply(this, arguments);
    };
  }

  function wrap(name, after) {
    const original = window[name];
    if (typeof original !== "function") {
      return;
    }
    window[name] = function () {
      const result = original.apply(this, arguments);
      after.apply(this, [result].concat(Array.from(arguments)));
      return result;
    };
  }

  document.addEventListener("DOMContentLoaded", function () {
    markIncome(document);
    new MutationObserver(function (mutations) {
      mutations.forEach(function (mutation) {
        mutation.addedNodes.forEach(function (node) {
          if (node.nodeType === 1) {
            markIncome(node);
          }
        });
      });
    }).observe(document.body, { childList: true, subtree: true });

    wrap("fillEditFormFields", function (_, subscription) {
      const select = typeSelect();
      if (select) {
        select.value = subscription && subscription.type === "income" ? "income" : "expense";
      }
    });

    wrapBefore("clearFilters", function () {
      entryTypeFilter = "";
    });

    wrap("resetForm", function () {
      const select = typeSelect();
      if (select) {
        select.value = "expense";
      }
    });

    // Neu geladene Liste: Typ kommt aus dem Payload.
    wrap("renderSubscriptions", function (_, data) {
      (data && data.subscriptions || []).forEach(function (item) {
        if (item.type === "income") {
          incomeIds.add(Number(item.id));
        } else {
          incomeIds.delete(Number(item.id));
        }
      });
      markIncome(document);
    });

    // Eine neue Einnahme startet ohne Benachrichtigung; der Schalter bleibt frei wählbar.
    const select = typeSelect();
    if (select) {
      select.addEventListener("change", function () {
        const isNew = !document.getElementById("id") || document.getElementById("id").value === "";
        const notifications = document.getElementById("notifications");
        if (select.value === "income" && isNew && notifications && notifications.checked) {
          notifications.checked = false;
          if (typeof window.toggleNotificationDays === "function") {
            window.toggleNotificationDays();
          }
        }
      });
    }
  });
})();
