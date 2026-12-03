# Roadmap

## v0.1.0 (Current)
- Entity-scoped Business Services & internal status page (`front/status.php`).
- Major Incident lifecycle, crisis roles (`commander`, `comms_lead`, `tech_lead`), GLPI
  `Problem` / `Ticket` links, and chronological timeline.
- Self-Service Incident Banner & 1-click **"I'm impacted"** ticket deflection with
  deduplication and `glpi-realtime` Valkey live broadcast.
- Structured Markdown post-mortem export with `glpi-documentaliste` / built-in redaction
  and `glpi-hive` (`ai:jobs`) AI drafting integration.

## Planned
- **v0.2.0**: Automated GLPI notifications to all subscribed impacted users on incident
  status transitions and resolution; SLA / MTTR / deflection analytics dashboard.
- **v0.3.0**: Dedicated War Room management UI in Central interface (role handoff, live
  timeline editor via `glpi-realtime`, one-click Problem/Ticket creation).
- **v0.4.0**: Scheduled maintenance windows with automatic service status transitions and
  calendar export (ICS).
- **v0.5.0**: PHPStan analysis against GLPI 11 & 12 archives in CI, and full i18n
  (`.pot`/`.po`) translation pipeline.
