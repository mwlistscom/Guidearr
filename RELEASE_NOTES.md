# v1.23.53 — Security updates: Livewire, email validation, passkeys, Alpine

> **This release needs a rebuild:** `git pull && docker compose up -d --build`.
> A plain `git pull` leaves the old, vulnerable packages running. There is no migration.

---

## Security

- **Livewire 4.4.14** (was 4.4.10) fixes a **critical** remote code execution bug,
  [GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p). An attack
  needs a component that uses `WithPagination`. Guidearr has none, so a stock install is not known to be
  exploitable. If you added your own Livewire components that paginate, update now and follow the advisory's
  advice on rotating `APP_KEY` and stored credentials if you think you were targeted.
- **egulias/email-validator 4.0.7** (was 4.0.5) fixes two high-severity bugs: SMTP command injection through a
  line break in an address, which the mailer Guidearr uses already refuses, and heavy CPU use on very long
  domain names.
- **spomky-labs/cbor-php 3.5.2** (was 3.5.0) fixes heavy CPU and memory use when decoding hostile passkey data.
- **App image:** newer Alpine packages, including sqlite (CVE-2026-154739, CVE-2026-154740) and musl.

## Changed

- league/commonmark 2.13.2, nesbot/carbon 3.17.0 and nette/utils 4.1.7. Their advisories are low or medium
  denial-of-service bugs.

Laravel 13.46.0 and Fortify 1.45.0 already have every published security fix, so they are unchanged.
