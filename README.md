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

| Internal Service Status Page | Active Major Incident Banner on GLPI Central |
|---|---|
| ![GLPI 12 Internal Service Status Page with active SEV1 incident and business services](docs/img/status-page.png) | ![GLPI 12 live SEV1 major incident banner with I'm impacted deflection button](docs/img/self-service-banner.png) |

## Features

- **Business Services & Status Page**: model internal services (`operational`, `degraded`,
  `partial_outage`, `major_outage`, `maintenance`) scoped by GLPI entity (with recursive
  inheritance), compute worst-case service health automatically, and display a clean
  internal status page (`front/status.php`).
- **Major Incident War Room**: link incidents to GLPI `Problem` and/or `Ticket` records,
  assign crisis roles (`commander`, `comms_lead`, `tech_lead`), enforce structured status
  transitions (`investigating` -> `identified` -> `monitoring` -> `resolved` ->
  `postmortem`), and maintain a chronological timeline with `public` and `internal` entries.
- **Self-Service Incident Banner & Ticket Deflection**: surface active major incidents on
  Self-Service pages with a 1-click **"I'm impacted"** button (`ajax/impacted.php`) that
  subscribes the user to resolution updates and increments the deduplicated impact and
  deflection counters instead of flooding the helpdesk with duplicate tickets.
- **Live Updates via `glpi-realtime`**: when [`glpi-realtime`](https://github.com/0xNath/glpi-realtime)
  is installed, banner and impact-count updates broadcast through Valkey so open
  Self-Service tabs update immediately without reload.
- **Post-Mortem Export & RGPD/Secret Redaction**: export structured Markdown post-mortems
  (duration, impact & deflection metrics, roles, root cause, chronological timeline, action
  items). Automatically redacts secrets and PII using
  [`glpi-documentaliste`](https://github.com/0xNath/glpi-documentaliste)
  (`GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact()`) when installed,
  with a built-in fallback redactor otherwise.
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
