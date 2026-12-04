# Changelog

All notable changes to `glpi-warroom` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-04

### Added
- **Crisis Command Center UI** (`front/warroom.php`, `public/css/warroom.css`,
  `public/js/warroom.js`): native GLPI 11/12 Tabler dashboard displaying active SEV1/SEV2
  crises, ICS role assignments (Incident Commander, Tech Lead, Comms Lead, Scribe),
  live stakeholder update cadence countdown with overdue warning badges, interactive
  timeline filter (decisions, actions, comms, Dynatrace events), impacted business
  services status badges, FR/EN scrubbed template previews, and direct Markdown/JSON
  blameless post-mortem downloads — strict CSP compliant (zero inline scripts/styles/handlers).
- **Stakeholder Communication Cadence & FR/EN Templates** (`CommCadence`, `CommTemplate`):
  configurable per-severity cadence tracker (defaults: SEV1 15 min, SEV2 30 min, SEV3 60 min)
  evaluating `on_track`, `due_soon`, or `overdue`, plus structured FR/EN templates
  (`investigating`, `identified`, `monitoring`, `resolved`) with automatic fail-open
  `SecretGuard` / `glpi-documentaliste` + `FallbackRedactor` scrubbing.
- **Blameless Post-Mortem Exporter** (`PostmortemExporter`): structured Markdown and JSON
  exports including Executive Summary, Impact & MTTD/MTTA/MTTR metrics, Chronological
  Redacted Timeline, Contributing Factors & 5-Whys structure, owned/dated Action Items,
  and "What Went Well" section, with strict external-audience isolation guaranteeing zero
  internal-only notes or raw secrets leak.
- **Fail-Open Ecosystem Integrations** (`EcosystemBridge`): on-call commander suggestions
  from `glpi-oncall`, scrubbed stakeholder blasts to `glpi-chatbridge`, live timeline
  streaming via `glpi-realtime`, severity transition audit logging to `glpi-siem-bridge`,
  and impacted service configuration drift correlation with `glpi-cmdb-drift`.
- ICS `scribe` role in `Incident` and `decision` / `dynatrace` timeline entry types in
  `TimelineEntry`.
- Unit test suites `comm_cadence_test.php`, `postmortem_exporter_test.php`, and
  `ecosystem_bridge_test.php`.

## [0.1.0] - 2026-12-03

### Added
- Business Services & Status Page (`Service`, `Incident`, `TimelineEntry`, `front/status.php`)
  with five service states (`operational`, `degraded`, `partial_outage`, `major_outage`,
  `maintenance`) and GLPI entity scoping (including recursive parent entities).
- Major Incident lifecycle (`investigating` -> `identified` -> `monitoring` -> `resolved` ->
  `postmortem`), linked GLPI `Problem` / `Ticket` references, crisis roles (`commander`,
  `comms_lead`, `tech_lead`), and chronological crisis timeline with `public`/`internal`
  visibility.
- Self-Service Incident Banner & Ticket Deflection (`Banner`, `ajax/impacted.php`,
  `public/warroom.js`, `public/warroom.css`) with 1-click **"I'm impacted"** deduplicated
  subscription and deflection counter.
- Live banner push integration via `glpi-realtime` Valkey (`RealtimeBridge`), failing open
  when `glpi-realtime` or Valkey is absent.
- Structured Markdown Post-Mortem export (`PostMortem`) with automatic secret & RGPD
  redaction via `GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact()`
  when installed, built-in `FallbackRedactor`, and optional AI drafting via `glpi-hive`
  (`ai:jobs`).
- Fail-open GLPI 11 & 12 plugin bootstrap (`setup.php`, `hook.php`), documentation
  (`docs/`), GitHub Actions CI, and comprehensive PHP unit test suite.
