# Ecosystem Integrations

`glpi-warroom` is designed to work standalone inside GLPI 11 & 12, and automatically
enhances itself when companion plugins from the same ecosystem are installed.

## `glpi-realtime` (Live Self-Service Banners)

- **Class**: `GlpiPlugin\Warroom\RealtimeBridge`
- **Channel**: `<key_prefix>warroom:banner` (reads `key_prefix`, `valkey_socket`,
  `valkey_db`, `valkey_username`, `valkey_password` from `GlpiPlugin\Realtime\Settings`).
- **Events**:
  - `warroom:incident_opened`
  - `warroom:incident_updated`
  - `warroom:incident_resolved`
  - `warroom:impact_updated`
- **Fallback**: When `glpi-realtime`, `phpredis`, or Valkey is absent, `RealtimeBridge::publish()`
  returns `false` without throwing, and banners render cleanly on normal page load.

## `glpi-documentaliste` (RGPD & Secret Redaction)

- **Integration point**: `PostMortem::redact()` checks for
  `GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact()`.
- **Behavior**: Delegates post-mortem redaction to `glpi-documentaliste`'s detector when
  installed so organization-wide RGPD/secret rules apply consistently across plugins.
- **Fallback**: Uses `GlpiPlugin\Warroom\FallbackRedactor::redact()`.

## `glpi-hive` (AI-Assisted Post-Mortem Drafting)

- **Integration point**: `PostMortem::requestAiDraft()` enqueues a
  `warroom.postmortem_draft` job onto `glpi-hive`'s `ai:jobs` queue via
  `GlpiPlugin\Hive\Queue::enqueue()` when installed.
- **Privacy guarantee**: Only the redacted Markdown context is placed in `prompt_data`.
- **Fallback**: Returns `['queued' => false, 'queue' => 'ai:jobs', 'job' => ...]` cleanly
  when `glpi-hive` is not installed.
