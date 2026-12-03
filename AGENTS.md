# glpi-warroom: notes for coding agents

Crisis management, war room & internal status page plugin for GLPI 11 and 12 (`plugin/`,
PHP >= 8.2), integrated with `glpi-realtime`, `glpi-hive`, and `glpi-documentaliste`.

**`CLAUDE.md` is the project's rulebook.** Read it in full before changing anything.

## The essentials

- Answer the maintainer in **French**; code, comments, docs, and commit messages in
  **English**.
- Never push directly to `master` once branch protection is enabled: work on a branch,
  open a pull request, and let CI pass before merging.
- Never without the maintainer: tags and releases, secrets, repository settings, deleting
  unmerged branches, rewriting published history, force pushes, deploying with `sudo`.
- Every bug fix comes with a regression test that fails without it.
- Verify by running `php -l` on all PHP files and running every `plugin/tests/*_test.php`
  script; report actual output.
- Pin GitHub Actions to full commit SHAs with the version in a trailing comment.
- Fail open: `plugin/setup.php` must wrap initialization in `try { ... } catch (\Throwable $e)`
  so GLPI never disables the plugin or breaks core pages if optional integrations
  (`glpi-realtime`, `glpi-hive`, `glpi-documentaliste`, or Valkey) are absent or down.
