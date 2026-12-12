# v1.23.40 — Security updates: nginx 1.30.9, Fortify 1.45, Carbon 3.15.2

> **Rebuild, and recreate the proxy.** This release changes the nginx image and the PHP
> dependencies. `git pull` alone delivers **neither**: the old nginx keeps running, and the old
> packages stay installed (the container logs a warning that the dependencies don't match). See
> **Upgrading** below.

---

## Security

### nginx 1.30.8 → 1.30.9

nginx published six advisories fixed in 1.30.9. Three apply to the configuration Guidearr ships:

- **CVE-2026-137663**: use-after-free when nginx discards a request body.
- **CVE-2026-141133**: memory disclosure through `$document_root`, which every PHP request uses
  to build `SCRIPT_FILENAME`.
- **CVE-2026-141128**: a worker crash on TLS 1.3 keepalive connections (the HTTPS port, 7979 by default).

The other three need `underscores_in_headers`, HTTP/3 or the `mp4` module, none of which
Guidearr uses.

### Login throttle bypass: Laravel Fortify 1.44 → 1.45 (GHSA-j2hx-42rj-gx4f)

MySQL compares email addresses with a collation that ignores some characters, such as a
zero-width space. The login throttle was keyed on the address as typed, so each invisible variant
of a real address got its own budget of attempts while still reaching the same account.

Guidearr has its own copy of the login limiter, so updating the package alone would not have fixed
it. That limiter now keys a known account by its id, and so does the per-account limit on
password-reset emails. The per-IP limit (20 attempts a minute) already applied, so this raised
guessing against one account from 5 to 20 attempts a minute per address. It never removed the
limit.

### Carbon 3.15.1 → 3.15.2

Two denial-of-service fixes (CVE-2026-141398, CVE-2026-140253) for very long format and duration
strings. No user input reaches the affected code in Guidearr. Updated anyway.

## Upgrading

```bash
cd Guidearr
git pull
docker compose up -d --build
docker compose up -d --force-recreate --no-deps web
```

The build reuses the cached PHP and extension layers, so only the dependency stage runs again.
Expect about a minute. The second command starts the proxy on the new nginx image and also
re-reads `docker/nginx.conf`.

To check that it took:

```bash
docker compose exec web nginx -v        # nginx/1.30.9
docker compose exec app php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("laravel/fortify"), PHP_EOL;'   # v1.45.0
```
