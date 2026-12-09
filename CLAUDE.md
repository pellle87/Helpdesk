# Helpdesk – working rules

- Code must be readable: proper indentation, one statement per line.
- Versions go 0.01, 0.02 …; bump `APP_VERSION` in helpdesk/src/bootstrap.php for every release.
- Add a section `## <version>` at the top of helpdesk/CHANGELOG.md **in English**. The release workflow uses it as the GitHub release notes.
- Add install/upgrade_<version>.sql only when the schema changes, and keep install/schema.sql up to date.
- UI texts are Swedish keys with `t('...')`; add the English translation to helpdesk/lang/en.php (and en.js.php for texts used in JavaScript). Never remove existing translations.
- Releases are signed by the workflow (tools/sign-release.mjs) with the repository secrets HELPDESK_SIGN_ED25519 and HELPDESK_SIGN_MLDSA. Do not remove helpdesk/keys/.
- After a version: push to main, run `gh workflow run release.yml --ref main`, and check that both the release and the Docker image build.
- All code must be secure and not exploitable. Before every release, check the changed code for: SQL built from input (always use prepared statements), output that is not escaped with `h()` (XSS), POST requests without `csrf_check()`, missing access checks (role, `Tickets::canView`, `Access::can`), file uploads and downloads (check the type with finfo, no paths from input), open redirects (`safe_local_path`), SSRF, secrets in the repo or in logs, and rate limits on anything that sends email or checks passwords. Fix what you find before releasing.
- Use the helpdesk dialogs (`uiConfirm`, `uiAlert`, `form.confirm`, `button[data-confirm]`) instead of the browser's confirm()/alert().
