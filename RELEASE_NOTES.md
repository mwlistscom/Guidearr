# v1.23.43 — Security updates: PHP 8.4.29, phpseclib, CommonMark, Guzzle

> **Rebuild needed.** This release moves the PHP base image and changes the PHP dependencies. `git pull`
> alone does **not** deliver it: the old PHP and the old packages stay installed. See **Upgrading** below.

---

## Security

### PHP 8.4.28 → 8.4.29

PHP 8.4.29 (17 December 2026) fixes fifteen security issues. The ones that affect Guidearr, which runs
PHP-FPM:

- **CVE-2026-150690, CVE-2026-150691**: memory errors in OPcache and the JIT that can crash PHP workers.
  A crashed worker drops the request it was serving.
- **CVE-2024-8928**: requests aborted mid-upload can leave temporary files behind until the disk fills.
- **CVE-2026-150739**: a time-zone lookup that can loop for a very long time (denial of service).
- **CVE-2026-151083**: the MySQL driver can read past the end of a packet from the database server.
- **CVE-2026-151070**: an escaping bypass with the gb18030 character set. Guidearr uses utf8mb4, so this
  is fixed for completeness.

The Apache module, SOAP and Firebird fixes don't apply to Guidearr.

### phpseclib 3.0.59 → 3.0.60

A large batch published on 21 December 2026, including one critical certificate-trust issue and several
denial-of-service fixes. phpseclib comes in as a dependency of the social sign-in library; Guidearr
doesn't call it, so none of these can be reached through the app. It is updated anyway.

### CommonMark 2.10.10 → 2.11.1

GHSA-3jp3-hwvj-8g9p: the limits that protect Markdown rendering from oversized tables could be
sidestepped.

### Guzzle 7.17.4 → 7.19.1

GHSA-jxpx-53gf-mvvw is rated high: a `Proxy` header on an incoming request can choose the proxy for the
application's outgoing requests. It affects PHP running under the CLI as an application server (for
example RoadRunner). Guidearr runs PHP-FPM and is not affected; the update keeps the dependency current.

### System packages in the app image

The image picks up current Alpine packages, including busybox fixes (CVE-2025-60876, CVE-2026-124747,
CVE-2026-38755).

## Upgrading

```bash
cd Guidearr
git pull
docker compose up -d --build
docker compose exec web nginx -s reload
```

The build pulls the new PHP base image and recompiles the PHP extensions: usually a few minutes, up to 15
on a small machine. The site stays up while it builds. The last command points the proxy at the new app
container; **without it you may see 502 errors** on every page.

To check that it took:

```bash
docker compose exec app php -v | head -1   # PHP 8.4.29
docker compose exec app php -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("phpseclib/phpseclib"), PHP_EOL;'   # 3.0.60
```

There are no database or nginx configuration changes. If you are coming from v1.23.39 or earlier, also
recreate the proxy as described in the
[v1.23.40 notes](https://github.com/mwlistscom/Guidearr/releases/tag/v1.23.40).
