# Changelog

All notable changes to `glpi-warroom` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
