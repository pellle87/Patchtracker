# PatchTracker – working rules

- Code must be readable: proper indentation, one statement per line.
- Versions go 0.01, 0.02 …; bump `VERSION` for every release.
- Add a section `## <version>` at the top of CHANGELOG.md **in English**. The release workflow uses it as the GitHub release notes.
- Keep sql/schema.sql up to date. When the schema changes, add sql/migrations/<version>.sql that only adds what is missing (safe to run again).
- UI texts are Swedish keys with `t('...')`; add the English translation to lang/en.php. Never remove existing translations.
- Releases are signed by the workflow (tools/sign-release.mjs) with the repository secrets PATCHTRACKER_SIGN_ED25519 and PATCHTRACKER_SIGN_MLDSA. Do not remove config/keys/.
- After a version: push to main, run `gh workflow run release.yml --ref main`, and check that both the release and the Docker image build.
- All code must be secure and not exploitable: prepared statements only, escape output with `e()`, `csrf_check()` on every POST, role checks (`require_role`), no paths or redirects from input, secrets encrypted with `Crypto`, rate limits on anything that checks passwords or codes.
- The GitHub README is in English.
