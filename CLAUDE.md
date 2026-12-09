# Helpdesk – working rules

- Code must be readable: proper indentation, one statement per line.
- Versions go 0.01, 0.02 …; bump `APP_VERSION` in helpdesk/src/bootstrap.php for every release.
- Add a section `## <version>` at the top of helpdesk/CHANGELOG.md **in English**. The release workflow uses it as the GitHub release notes.
- Add install/upgrade_<version>.sql only when the schema changes, and keep install/schema.sql up to date.
- UI texts are Swedish keys with `t('...')`; add the English translation to helpdesk/lang/en.php (and en.js.php for texts used in JavaScript). Never remove existing translations.
- Releases are signed by the workflow (tools/sign-release.mjs) with the repository secrets HELPDESK_SIGN_ED25519 and HELPDESK_SIGN_MLDSA. Do not remove helpdesk/keys/.
- After a version: push to main, run `gh workflow run release.yml --ref main`, and check that both the release and the Docker image build.
- Use the helpdesk dialogs (`uiConfirm`, `uiAlert`, `form.confirm`, `button[data-confirm]`) instead of the browser's confirm()/alert().
