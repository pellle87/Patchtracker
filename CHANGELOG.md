# Changelog

## 0.01

First version.

- Server inventory with hostname, IP, operating system, environment and last patched date; CSV import and export.
- Patch schedules: nth weekday of the month with offset (e.g. Patch Tuesday), day of month, weekly or once, with default servers.
- Checklists per patch day: choose servers, tick them off, and every tick is saved to the patch history.
- Patch history per server and overall, manual entries, CSV export.
- Users with roles (administrator, operator, read-only).
- Sign-in with password + TOTP, passkeys (WebAuthn) and Microsoft Entra ID with group → role mapping.
- Swedish and English, with a default language and a per-user choice.
- In-app update from GitHub releases signed with Ed25519 and ML-DSA-65.
- Docker image (nginx + PHP-FPM on Debian trixie) and Docker Compose example.
- Audit log.
