# glpi-warroom

Crisis management, war room & internal status page plugin for GLPI 11 and 12.

## Language & Communication

- Answer the maintainer in **French**.
- Write all code, comments, documentation, tests, and commit messages in **English**.

## Architecture & Conventions

- Plugin key: `warroom`
- PHP namespace: `GlpiPlugin\Warroom`
- Requirements: GLPI `11.0.0` – `12.0.99`, PHP `>= 8.2`
- License: `GPL-3.0-or-later`
- `plugin/setup.php` MUST fail open (wrap `plugin_init_warroom()` in `try / catch (\Throwable)`).
- Optional integrations (`glpi-realtime`, `glpi-hive`, `glpi-documentaliste`) are soft
  dependencies: detect at runtime and degrade gracefully when absent.
- Every user-visible output MUST be escaped (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`).
- All state-changing endpoints (`plugin/ajax/*.php`) MUST require an authenticated GLPI
  session, validate the CSRF token, and enforce GLPI entity visibility.
- Before sending any incident text to external/AI workers (`glpi-hive` `ai:jobs`), ALWAYS
  redact secrets and PII via `GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact()`
  when installed, or `GlpiPlugin\Warroom\FallbackRedactor::redact()` otherwise.

## Verify, Do Not Assume

Run before committing:

```bash
find plugin -name '*.php' -print0 | xargs -0 -n1 php -l
for t in plugin/tests/*_test.php; do php "$t"; done
```

## Security & Git Hygiene

- Never commit secrets, tokens, or real user data.
- Pin all GitHub Actions in `.github/workflows/` to exact commit SHAs.
- Keep `CHANGELOG.md` updated for user-visible changes.
