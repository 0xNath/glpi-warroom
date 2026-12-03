# Security & Privacy

`glpi-warroom` follows GLPI's security boundaries and fail-open reliability principles.

## Authentication, CSRF & Entity Isolation

- **Authenticated access**: `front/status.php` and `ajax/impacted.php` require an active
  GLPI user session (`Session::checkLoginUser()`).
- **CSRF protection**: `plugin/setup.php` declares `Hooks::CSRF_COMPLIANT`, and
  `ajax/impacted.php` enforces `POST` + `Session::validateCSRF($_POST)`.
- **Entity scoping**: Every business service and major incident carries `entities_id` and
  `is_recursive`. Users can only view or click "I'm impacted" on incidents visible in their
  active GLPI entities (or recursive ancestor entities). Attempts to interact with an
  incident outside the user's entity scope return HTTP `403`.
- **Output escaping**: All dynamic strings rendered in `Banner::renderHtml()` and
  `front/status.php` are escaped with `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.

## Secret & RGPD / PII Redaction

Incident timelines and root cause notes often contain pasted logs, IP addresses, user emails,
or accidentally exposed credentials.

- `PostMortem::generateMarkdown()` always passes the rendered Markdown through
  `PostMortem::redact()`.
- When `glpi-documentaliste` is installed, `GlpiPlugin\Documentaliste\Detector\SensitiveContentDetector::redact()`
  is invoked automatically.
- Otherwise, `FallbackRedactor::redact()` strips PEM private keys, JWTs, AWS access keys,
  common API tokens, `Bearer` headers, `password=`/`secret=`/`api_key=` assignments,
  email addresses, IPv4 addresses, and payment-card-like numbers.
- `PostMortem::requestAiDraft()` **always redacts first** before constructing the `ai:jobs`
  payload for `glpi-hive`, ensuring raw secrets or personal data never leave GLPI to an AI
  worker.

## Fail-Open Initialization

`plugin_init_warroom()` wraps hook registration in `try { ... } catch (\Throwable $e)` so
GLPI never deactivates the plugin or breaks page rendering if an optional integration or
Valkey is unavailable.
