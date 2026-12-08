# v1.23.38 — Security updates: passkey stack, Laravel 13.46, Guzzle

> **PHP dependency update. Rebuild the image** with `docker compose up -d --build`. PHP packages
> are installed into the image, so `git pull` alone leaves the old packages in place (the app
> container logs a warning that the lock file does not match). No database change and no nginx
> change. See **Upgrading** below.

---

## Security

Six PHP packages are updated. Nothing else moves.

| Package | From → To | Advisory | Exposure |
|---|---|---|---|
| `spomky-labs/cbor-php` | 3.4.2 → 3.5.0 | A few kilobytes of crafted CBOR exhaust memory inside `decode()` | **Reachable without an account.** The passkey sign-in decodes CBOR from the authenticator data the browser sends. The passkey rate limit and PHP's `memory_limit` bound the damage, but each request can still use a full worker's memory. |
| `spomky-labs/pki-framework` | 1.6.3 → 1.6.4 | 12 advisories: CPU exhaustion from small certificate chains, and parsing and name-constraint flaws | Passkey registration only, which requires a signed-in account |
| `web-auth/webauthn-lib` | 5.3.17 → 5.3.18 | GHSA-3m9m-888v-4275: an `x5c` sent as a CBOR map bypasses attestation chain validation | Not reachable: registration requests `attestation: none` |
| `laravel/framework` | 13.44.1 → 13.46.0 | GHSA-hr84-34m6-4g4j (client IP spoofing through `X-Forwarded-For` with `trustProxies('*')`), GHSA-w89r-9vfr-qfrm and GHSA-jrc9-gpx2-4p3r (`distinct` validation rule) | Not reachable: Guidearr trusts only `X-Forwarded-Proto` from the proxy (since v1.23.23), and does not use the `distinct` rule |
| `guzzlehttp/guzzle` | 7.17.0 → 7.17.4 | GHSA-fhrc-5gm6-wm85 (proxy credentials sent to the origin), GHSA-q8xj-qg45-4pvq (response header lines) | Not reachable: no outbound proxy is configured. Low severity. |
| `guzzlehttp/psr7` | 2.13.6 → 2.13.7 | Updated together with Guzzle | none |

Checked and already current: `laravel/fortify` 1.44.0, `livewire/livewire` 4.4.10,
`league/commonmark` 2.10.10, Symfony 8.1.12, PHP 8.4.28, nginx 1.30.8, MySQL 8.4.13.1.
`composer audit` and `npm audit` both report nothing after this update.

## Upgrading

```bash
cd Guidearr
git pull
docker compose up -d --build
```

The build reuses the cached PHP and extension layers, so only the dependency stage runs again.
Expect about a minute, not the long first build of v1.23.34.

To check that it took:

```bash
docker compose exec app composer show laravel/framework 2>/dev/null | grep versions \
  || docker compose exec app php artisan --version   # Laravel Framework 13.46.0
```
