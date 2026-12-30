# Patch-Stapel auf Upstream-Releases statt eigenständigem Fork

Der erste Fork (archiviert als `legacy/fork-v5.10`) war nach zwei Monaten 55 Commits voraus und 101 hinter Upstream; 46 Dateien waren auf beiden Seiten geändert, und Upstream hatte Funktionen wie „Bezahlt markieren“ inzwischen selbst. Deshalb ist `main` jetzt ein reiner Spiegel von `ellite/main`, und alle eigenen Änderungen liegen als wenige Commits auf `alex-patches`, die bei jedem Upstream-Release-Tag per Rebase (mit `rerere`) neu aufgesetzt werden. Eigener Code steht möglichst in eigenen Dateien, in Upstream-Dateien nur kurze Hooks.

Die Änderungen werden bewusst nicht an Upstream angeboten (kein Issue, kein PR): Der Patch-Stapel ist dauerhaft, nicht eine Übergangslösung.

## Considered Options

- **Weiter mergen wie bisher**: führt wieder zur selben Divergenz.
- **Patch-Dateien (quilt / `format-patch`), beim Docker-Build angewendet**: Konflikte fallen erst im Build auf und müssen in `.patch`-Dateien gelöst werden; verworfen zugunsten eines normalen Git-Rebase.
- **Rebase auf `ellite/main`**: verworfen zugunsten von Release-Tags, damit jeder Stand einer Upstream-Version entspricht.

## Consequences

- `alex-patches` ist Default-Branch, damit geplante Workflows dort laufen; `main` wird nie direkt bearbeitet.
- `alex-patches` wird regelmäßig force-gepusht. Wer darauf aufbaut, muss mit umgeschriebener Historie rechnen.
