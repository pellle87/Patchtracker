# PatchTracker

Keep track of server patching: an inventory of your servers with the date each one was last patched,
recurring patch schedules (e.g. Patch Tuesday), and a checklist for every patch day where you tick off
each server as it is patched. Every tick is saved to the server's patch history.

Built with PHP, MariaDB, HTML, JavaScript and jQuery. Swedish and English UI.

![Overview](screenshots/overview.png)

| Checklist for a patch day | Server inventory |
|---|---|
| ![Checklist](screenshots/checklist.png) | ![Servers](screenshots/servers.png) |

| Services | Schedule with servers and services |
|---|---|
| ![Services](screenshots/services.png) | ![Schedule](screenshots/schedule.png) |

## Features

- **Inventory** – hostname, IP, operating system, environment, notes and *last patched*, colour-coded by age.
  CSV import and export.
- **Services** – software that is patched on its own (SQL Server, IIS, nginx, agents…), linked to a server,
  with version, type and its own *last patched* date. CSV import and export.
- **Patch schedules** – nth weekday of the month (e.g. second Tuesday + offset days), day of month,
  weekly or once. Each schedule has a default set of servers and services.
- **Checklists** – create one for an upcoming patch day, choose servers and services, tick them off as you go.
  Ticking writes a history entry; unticking removes it. Mark the checklist completed when done.
- **History** – per server or for everything, filter by date, export CSV. Patches made outside a checklist can be recorded manually.
- **Users and roles** – administrator, operator (manages servers, schedules and checklists) and read-only.
- **Sign-in** – local password with TOTP (authenticator app), passkeys (Windows Hello, Touch ID, phone, security key),
  and Microsoft Entra ID (OpenID Connect) with Entra group → role mapping. All settings are made in the web GUI;
  the client secret and TOTP seeds are stored encrypted.
- **Updates** – in-app update from GitHub releases. Every release is signed with Ed25519 and ML-DSA-65 (post-quantum),
  and the updater refuses unsigned or tampered packages.
- **Audit log** of sign-ins and changes.

## Install with Docker (recommended)

```bash
mkdir patchtracker && cd patchtracker
curl -O https://raw.githubusercontent.com/pellle87/patchtracker/main/docker-compose.yml
curl -o .env https://raw.githubusercontent.com/pellle87/patchtracker/main/.env.example
nano .env        # set DB_PASSWORD, DB_ROOT_PASSWORD and BASE_URL
docker compose up -d
```

Open `http://<server>:8080` – the first visit creates the administrator account.

`docker-compose.yml`:

```yaml
services:
  db:
    image: mariadb:11
    restart: unless-stopped
    environment:
      MARIADB_DATABASE: patchtracker
      MARIADB_USER: patchtracker
      MARIADB_PASSWORD: ${DB_PASSWORD}
      MARIADB_ROOT_PASSWORD: ${DB_ROOT_PASSWORD}
    volumes:
      - db-data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      retries: 12

  web:
    image: ghcr.io/pellle87/patchtracker:latest
    restart: unless-stopped
    depends_on:
      db:
        condition: service_healthy
    environment:
      PATCHTRACKER_DB_HOST: db
      PATCHTRACKER_DB_NAME: patchtracker
      PATCHTRACKER_DB_USER: patchtracker
      PATCHTRACKER_DB_PASS: ${DB_PASSWORD}
      PATCHTRACKER_BASE_URL: https://patch.example.com
      TZ: Europe/Stockholm
    ports:
      - "8080:80"
    volumes:
      - patchtracker-data:/data

volumes:
  db-data:
  patchtracker-data:
```

Or with `docker run` (against an existing MariaDB):

```bash
docker run -d --name patchtracker -p 8080:80 \
  -e PATCHTRACKER_DB_HOST=10.0.0.5 \
  -e PATCHTRACKER_DB_NAME=patchtracker \
  -e PATCHTRACKER_DB_USER=patchtracker \
  -e PATCHTRACKER_DB_PASS=secret \
  -e PATCHTRACKER_BASE_URL=https://patch.example.com \
  -v patchtracker-data:/data \
  ghcr.io/pellle87/patchtracker:latest
```

The image is published to GitHub Container Registry (`ghcr.io/pellle87/patchtracker`) and to Docker Hub
([`pellle87/patchtracker`](https://hub.docker.com/r/pellle87/patchtracker)), with the tags `<version>` and `latest`.
Both are the same image; to use Docker Hub, set `image: pellle87/patchtracker:latest`.

**Update:** `docker compose pull && docker compose up -d`. The database is migrated when the container starts.
The volume `/data` holds the encryption key for stored secrets – back it up together with the database.

Behind a reverse proxy (e.g. Nginx Proxy Manager) the container picks up `X-Forwarded-Proto` and the client IP
from private networks automatically.

## Install on a web server

Requirements: PHP 8.2+ with `pdo_mysql`, `curl`, `mbstring`, `sodium`, `zip`, `openssl`; MariaDB 10.6+.
OpenSSL 3.5+ on the server lets the updater also verify the ML-DSA-65 signature.

1. Download `PatchTracker_<version>.zip` from [Releases](https://github.com/pellle87/patchtracker/releases) and unzip it.
2. Point the web root at the `public/` folder. If you serve the whole folder instead, the folders `src`, `config`, `data`,
   `sql` and `lang` contain `.htaccess` files that deny access (Apache). On nginx, only expose `public/`.
3. Create a database and user:
   ```sql
   CREATE DATABASE patchtracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'patchtracker'@'localhost' IDENTIFIED BY 'secret';
   GRANT ALL ON patchtracker.* TO 'patchtracker'@'localhost';
   ```
4. Make `config/` and `data/` writable by the web server, open the site and follow the installer.
   For in-app updates the web server also needs write access to the application folder.

## Microsoft Entra ID

1. Entra admin center → App registrations → New registration.
   Platform **Web**, redirect URI: `https://<your address>/entra_callback.php` (shown under Settings).
2. Certificates & secrets → New client secret.
3. Optional, for group → role mapping: Token configuration → Add groups claim → Security groups.
4. In PatchTracker: Admin → Settings → Microsoft Entra ID. Enter tenant ID, client ID and secret,
   map group object IDs to roles, and choose the role for users that match no group (or *No access*).

## Passkeys

Passkeys need HTTPS and a fixed address. Set **System address (URL)** under Settings (or `PATCHTRACKER_BASE_URL`)
to the address users open, e.g. `https://patch.example.com`. Passkeys require user verification (PIN, fingerprint,
face), so a passkey counts as multi-factor on its own.

## Signed releases (maintainers)

Releases are built and signed by `.github/workflows/release.yml`. One-time setup with Node.js 24+:

```bash
node tools/gen-signing-keys.mjs
gh secret set PATCHTRACKER_SIGN_ED25519 < signing-keys-PRIVATE/release-ed25519.key.pem
gh secret set PATCHTRACKER_SIGN_MLDSA   < signing-keys-PRIVATE/release-mldsa65.key.pem
git add config/keys && git commit -m "Add release signing public keys" && git push
```

Release a version: bump `VERSION`, add a `## <version>` section to `CHANGELOG.md`, push to `main` and run
`gh workflow run release.yml --ref main`.

## License

[AGPL-3.0](LICENSE).
