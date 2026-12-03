# Architecture

`glpi-warroom` is a PHP >= 8.2 plugin for GLPI 11 and 12 under the `GlpiPlugin\Warroom`
namespace.

## Layers

1. **Storage Layer (`StorageInterface`, `DbStorage`, `InMemoryStorage`)**
   - `DbStorage` persists records in six `glpi_plugin_warroom_*` tables via GLPI's global `$DB`.
   - `InMemoryStorage` provides a deterministic backend for unit tests without a live MySQL instance.

2. **Domain Services**
   - `Service`: manages business services (`operational`, `maintenance`, `degraded`,
     `partial_outage`, `major_outage`), GLPI entity scoping (`entities_id`, `is_recursive`),
     worst-case status aggregation, and effective status computation from active incidents.
   - `Incident`: manages major incident lifecycle (`investigating` -> `identified` ->
     `monitoring` -> `resolved` -> `postmortem`), GLPI `Problem` / `Ticket` references,
     crisis roles (`commander`, `comms_lead`, `tech_lead`), and deduplicated "I'm impacted"
     subscriptions + ticket deflection counters.
   - `TimelineEntry`: maintains an append-only, chronologically sorted crisis log with
     `public` (status page) and `internal` (war room) visibility levels.
   - `Banner` & `RealtimeBridge`: builds entity-scoped Self-Service banners, renders escaped
     HTML with the 1-click "I'm impacted" action, and broadcasts live updates via
     `glpi-realtime` Valkey when available.
   - `PostMortem` & `FallbackRedactor`: renders structured Markdown post-mortems, redacts
     secrets and PII via `glpi-documentaliste` (or `FallbackRedactor`), and optionally
     enqueues redacted drafting jobs into `glpi-hive` (`ai:jobs`).

3. **Entry Points**
   - `plugin/setup.php`: fail-open plugin bootstrap and hook registration.
   - `plugin/hook.php`: schema installation and uninstallation.
   - `plugin/front/status.php`: authenticated internal status page.
   - `plugin/ajax/impacted.php`: authenticated, CSRF-protected "I'm impacted" endpoint.

## Data Model

- `glpi_plugin_warroom_services`: business services with `status`, `entities_id`, `is_recursive`.
- `glpi_plugin_warroom_incidents`: major incidents with `status`, `severity`, `problems_id`,
  `tickets_id`, `impact_count`, `deflected_tickets_count`, `started_at`, `resolved_at`.
- `glpi_plugin_warroom_incident_services`: M:N link between incidents and business services.
- `glpi_plugin_warroom_roles`: unique `(incident_id, role)` assignments for crisis roles.
- `glpi_plugin_warroom_timeline`: chronological crisis timeline entries.
- `glpi_plugin_warroom_impacted`: unique `(incident_id, users_id)` subscriptions enforcing
  deduplication at both application and database levels.
