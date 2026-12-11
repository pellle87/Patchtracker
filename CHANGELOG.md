# Changelog

## 0.02

- New service inventory: services that need patching (e.g. SQL Server, IIS, nginx, backup agents) with version, type and notes, each linked to a server.
- Services have their own "last patched" date and patch history; patching a service does not change the server's own date.
- Patch schedules and checklists can include services. The server picker shows each server's services underneath, and ticking a server also ticks its services ("incl. services").
- Checklists list services under their server; ticking a service saves it in the service's history.
- Overview shows services that need patching; the servers list shows how many services each server has.
- CSV import and export of services (hostname;service;version;type).
- History can be filtered per service.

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
