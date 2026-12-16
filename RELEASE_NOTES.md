# v1.23.42 — Security updates: Symfony 8.1.15, SQLite, Vite

> **Rebuild needed.** This release changes the PHP dependencies and the app image. `git pull` alone
> does **not** deliver it: the old packages stay installed. See **Upgrading** below.

---

## Security

### Symfony 8.1.12 → 8.1.15

Symfony published a large batch of security fixes on 16 December 2026. Guidearr uses several of the
affected components through Laravel. The most important one here:

- **CVE-2026-149603** (high): a crafted file upload request can make the application treat any path on
  the server as an uploaded file. This happens while the request is being read, before any login
  check. It can reveal whether a given file exists on the server, or make the server open a
  connection to another host.

The batch also fixes several problems in the code that builds and sends email (CVE-2026-149604,
CVE-2026-149605, CVE-2026-149606, CVE-2026-149607, CVE-2026-149610), which Guidearr uses for
verification and password-reset messages. Most of the remaining fixes are in features Guidearr doesn't use.

### SQLite and other system packages in the app image

The image picks up current Alpine packages, including a SQLite fix (CVE-2026-119586).

### Vite 8.1.6 → 8.1.7

GHSA-p4f5-76q4-ffq7 is rated critical, but it only affects a Vite **development server** exposed to the
network. Guidearr uses Vite only to build its assets, so a normal install was never exposed. If you run
`npm run dev` with `--host`, update your local packages with `npm ci`.

## Upgrading

```bash
cd Guidearr
git pull
docker compose up -d --build
docker compose exec web nginx -s reload
```

The build recompiles the PHP extensions this time: usually a few minutes, up to 15 on a small machine.
The site stays up while it builds. The last command points the proxy at the new app container; without it
you may see 502 errors.

To check that it took:

```bash
docker compose exec app php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("symfony/http-foundation"), PHP_EOL;'   # v8.1.15
```

There are no database or nginx configuration changes. If you are coming from v1.23.39 or earlier, also
recreate the proxy as described in the
[v1.23.40 notes](https://github.com/mwlistscom/Guidearr/releases/tag/v1.23.40).
