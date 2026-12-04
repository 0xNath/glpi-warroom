# glpi-warroom

[![CI](https://github.com/0xNath/glpi-warroom/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/0xNath/glpi-warroom/actions/workflows/ci.yml)
[![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-blue)](https://glpi-project.org/)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777BB4)](https://www.php.net/)
[![License: GPL-3.0-or-later](https://img.shields.io/badge/License-GPL--3.0--or--later-green.svg)](LICENSE)

Crisis management, war room coordination, and internal status page plugin for **GLPI 11 and 12**.

`glpi-warroom` turns GLPI into a structured incident command center: track business service
health per entity, run major incidents with clear crisis roles and timelines, deflect
duplicate Self-Service tickets with a live **"I'm impacted"** banner, and export
secret-redacted Markdown post-mortems.

## Screenshots (GLPI 12)

![GLPI 12 Crisis Command Center with active SEV1/SEV2 incidents, ICS roles, cadence countdown and timeline](docs/img/warroom-command-center.png)

| Internal Service Status Page | Active Major Incident Banner on GLPI Central |
|---|---|
| ![GLPI 12 Internal Service Status Page with active SEV1 incident and business services](docs/img/status-page.png) | ![GLPI 12 live SEV1 major incident banner with I'm impacted deflection button](docs/img/self-service-banner.png) |

## Features

- **Crisis Command Center UI (`v0.2.0`)**: native GLPI 11/12 Tabler incident war room
  dashboard (`front/warroom.php`, `public/css/warroom.css`, `public/js/warroom.js`)
  displaying active SEV1/SEV2 crises, ICS role assignments (`commander`, `tech_lead`,
  `comms_lead`, `scribe`), live stakeholder update cadence countdowns with overdue warning
  badges, interactive timeline filters (`decisions`, `actions`, `comms`, `Dynatrace`), and
  impacted business services status badges — 100% strict CSP compliant.
- **Stakeholder Communication Cadence & FR/EN Templates (`v0.2.0`)**: deterministic
  cadence tracker (`CommCadence` — defaults: SEV1 every 15 min, SEV2 every 30 min, SEV3
  every 60 min, configurable) returning `on_track`, `due_soon`, or `overdue`, paired with
  structured FR/EN status-update templates (`CommTemplate`: `investigating`, `identified`,
  `monitoring`, `resolved`) that automatically scrub secrets and PII via fail-open
  `SecretGuard` / `glpi-documentaliste` + built-in `FallbackRedactor`.
- **Blameless Post-Mortem Exporter (`v0.2.0`)**: structured Markdown and JSON export
  (`PostmortemExporter`) with Executive Summary, MTTD/MTTA/MTTR & impact metrics,
  Chronological Redacted Timeline, Contributing Factors & 5-Whys structure, owned/dated
  Action Items, and "What Went Well" section — guaranteeing zero internal-only notes or
  raw secrets leak into external customer-safe summaries.
- **Fail-Open Ecosystem Bridges (`v0.2.0`)**: `EcosystemBridge` connects to `glpi-oncall`
  (on-call commander suggestions), `glpi-chatbridge` (scrubbed stakeholder update blasts),
  `glpi-realtime` (live banner & timeline streaming), `glpi-siem-bridge` (severity
  transition audit logging), and `glpi-cmdb-drift` (impacted service configuration drifts).
- **Business Services & Status Page**: model internal services (`operational`, `degraded`,
  `partial_outage`, `major_outage`, `maintenance`) scoped by GLPI entity (with recursive
  inheritance), compute worst-case service health automatically, and display a clean
  internal status page (`front/status.php`).
- **Self-Service Incident Banner & Ticket Deflection**: surface active major incidents on
  Self-Service pages with a 1-click **"I'm impacted"** button (`ajax/impacted.php`) that
  subscribes the user to resolution updates and increments the deduplicated impact and
  deflection counters instead of flooding the helpdesk with duplicate tickets.
- **Optional AI Drafting via `glpi-hive`**: enqueue pre-redacted incident data into
  [`glpi-hive`](https://github.com/0xNath/glpi-hive) (`ai:jobs`) to draft executive
  summaries and action items asynchronously.

## Architecture

```mermaid
flowchart LR
    ss["Self-Service Browser<br/>(warroom.js + status.php)"]
    glpi["GLPI 11 / 12<br/>(plugin/warroom)"]
    db[("GLPI Database")]
    rt["glpi-realtime<br/>(Valkey pub/sub)"]
    doc["glpi-documentaliste<br/>(SensitiveContentDetector)"]
    hive["glpi-hive<br/>(ai:jobs queue)"]

    ss -- "HTTPS + CSRF<br/>(ajax/impacted.php)" --> glpi
    glpi -- "Services, Incidents,<br/>Timeline, Impacted" --> db
    glpi -. "optional live banner" .-> rt
    rt -. "WebSocket push" .-> ss
    glpi -. "optional redact()" .-> doc
    glpi -. "optional redacted job" .-> hive
```

Every external integration is optional and **fails open**: if `glpi-realtime`,
`glpi-documentaliste`, `glpi-hive`, or Valkey is unavailable, `glpi-warroom` continues to
operate cleanly inside GLPI.

## Installation

1. Requirements: **GLPI 11.0+ or 12.0+** and **PHP >= 8.2**.
2. Copy `plugin/` into your GLPI plugins directory as `plugins/warroom`:
   ```bash
   cp -r plugin /var/www/glpi/plugins/warroom
   ```
3. In GLPI, go to **Setup > Plugins**, install and enable **War Room**.
4. Open the internal status page at `/plugins/warroom/front/status.php`.

## Development & Verification

```bash
# Syntax check all PHP files
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l

# Run unit tests (no live GLPI or DB required)
for t in plugin/tests/*_test.php; do php "$t"; done
```

## Documentation

- [Architecture](docs/architecture.md)
- [Security & Privacy](docs/security.md)
- [Ecosystem Integrations (`glpi-realtime`, `glpi-hive`, `glpi-documentaliste`)](docs/integrations.md)
- [Roadmap](docs/roadmap.md)

## License

Released under the [GNU General Public License v3.0 or later](LICENSE).
