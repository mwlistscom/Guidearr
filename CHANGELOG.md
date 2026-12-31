# Changelog

All notable changes to **Guidearr** since v1.18. Newest first.

> **Tagged public releases:** v1.20.0, v1.22.3, v1.22.5, v1.22.6, v1.22.7, v1.22.8, v1.22.9, v1.22.10, v1.22.11, v1.22.12, v1.22.13, v1.22.14, v1.23.0, v1.23.1, v1.23.2, v1.23.3, v1.23.4, v1.23.5, v1.23.6, v1.23.7, v1.23.8, v1.23.9, v1.23.10, v1.23.11, v1.23.12, v1.23.13, v1.23.14, v1.23.15, v1.23.16, v1.23.17, v1.23.18, v1.23.19, v1.23.20, v1.23.21, v1.23.22, v1.23.23, v1.23.24, v1.23.25, v1.23.26, v1.23.27, v1.23.28, v1.23.29, v1.23.30, v1.23.31, v1.23.32, v1.23.33, v1.23.34, v1.23.35, v1.23.36, v1.23.37, v1.23.38, v1.23.39, v1.23.40, v1.23.41, v1.23.42, v1.23.43, v1.23.44, v1.23.45, v1.23.46, v1.23.47, v1.23.48, v1.23.49, v1.23.50, v1.23.51, v1.23.52 and v1.23.53.
> Intermediate entries (1.21.0–1.22.2, 1.22.4) were development iterations rolled into the next tagged release.

---

## v1.23.53 — Security updates: Livewire, email validation, passkeys, Alpine · 2026-12-31

**Added**
- Nothing.

**Changed**
- Also updated: league/commonmark 2.13.2, nesbot/carbon 3.17.0 and nette/utils 4.1.7. Their advisories are
  low or medium denial-of-service bugs.

**Fixed**
- Nothing.

**Security**
- **Needs a rebuild:** `git pull && docker compose up -d --build`.
- **Livewire 4.4.14** fixes a critical remote code execution bug (GHSA-cj62-77f8-5j8p). It needs a component
  that uses `WithPagination`. Guidearr has none, so a stock install is not known to be exploitable; an install
  with custom Livewire components may be.
- **egulias/email-validator 4.0.7** fixes SMTP command injection through a line break in an address
  (GHSA-gqww-hx7q-rvqm; the mailer Guidearr uses already refuses such addresses) and heavy CPU use on very long
  domain names (GHSA-8fc8-4g95-gg3h).
- **spomky-labs/cbor-php 3.5.2** fixes heavy CPU and memory use when decoding hostile passkey data
  (GHSA-g5f9-xc77-6mhq).
- **App image:** newer Alpine packages, including sqlite (CVE-2026-154739, CVE-2026-154740) and musl.

## v1.23.52 — Free sources are downloaded once and shared · 2026-12-27

**Added**
- **Shared downloads of public URLs.** An M3U, M3U EPG or Guide XML URL with no credentials in it (no
  `user:pass@`, no `username`/`password`/`token`/`key`-style query values, not an Xtream `get.php`/`xmltv.php`
  endpoint) is downloaded at most once every 12 hours. Every provider using the same URL in that window, any
  user's, gets a copy of that download, including a manual Refresh. The update log says how old the copy is.
  Each provider still loads the copy into its own store, so playlists, channel ids, URL changes and deletion
  are unchanged. Two refreshes of the same URL at once make one download. Failed downloads are never shared.
  Set `FEED_SHARED_HOURS` to change the window (0 turns it off). Old copies are swept by the hourly
  `feed:purge`.
- User manual: a note on shared public sources.

**Changed**
- Nothing.

**Fixed**
- Nothing.

**Security**
- The cache is keyed on the exact URL, so a user only ever receives the content of a URL they entered.
  URLs with credentials are never cached.

## v1.23.51 — Guide rebuilds requested mid-build are no longer lost · 2026-12-27

**Added**
- `feed_queue.rerun` column (**run `php artisan migrate`**). Until it exists, Guidearr behaves as before.

**Changed**
- Nothing.

**Fixed**
- **A Combined or Schedules Direct guide missed new data when a source finished while it was building.**
  The rebuild request was dropped because a run in progress is never restarted, so the guide waited for the
  next night's refresh. Now the request is remembered and the guide builds once more as soon as the current
  run ends. Several requests during one run make one extra build. Nothing extra runs after a failed run (its
  retry rebuilds anyway) or for a provider that was disabled meanwhile. M3U, Xtream and Guide XML providers
  are unchanged: a second click during their download still never starts a second download.

**Security**
- Nothing.

## v1.23.50 — Combined guide: built for one provider, group checklists · 2026-12-26

**Added**
- **Each Combined guide is built for one of your channel providers** (M3U, Xtream or manual), chosen at the
  top of its editor. New Combined guides start with your first such provider. The guide covers all of that
  provider's channels, not only those in today's playlists, so channels added to a playlist later already have
  listings. Channels from other providers in playlists that use the guide are still included.
- **User manual** (`/docs`): a new *Combining guides* section, plus the richer guide fields, gzipped XMLTV URLs
  and the Combined guide provider type.
- **Group checklists.** "Only these groups" (per source) and "Groups never matched" are now lists of the base
  provider's groups to tick, with channel counts, instead of free text. Nothing ticked means all groups (or
  none excluded). A saved group the provider no longer has stays listed and flagged, so it can be unticked.

**Changed**
- A Combined guide also rebuilds when the provider it is built for finishes refreshing.
- Adding a Combined guide now needs an M3U, Xtream or manual provider. A Guide XML provider alone supplies no
  channels to build for.

**Fixed**
- Blank or mistyped group names in a source's group list could silently match nothing.

**Security**
- Nothing.

## v1.23.49 — Combined guides · 2026-12-26

**Added**
- **Combined guide provider type.** One playlist guide built from several sources in the order you choose:
  Guide XML providers (Samsung TV Plus, Pluto, Roku, xmltvfr and so on) and, for the user allowed to use it,
  Schedules Direct. Each channel takes its listings from the first source that matches it, and everything else
  keeps its own provider's guide. You need at least one provider before you can add one.
- **Combined guide editor:**
  - Order the sources, and limit any of them to some groups or to channel names starting with a prefix (for
    example `FR`).
  - Choose whether a source matches by tvg-id as well as by name, and exclude groups altogether.
  - See where every channel's listings come from. Pin a source channel or Schedules Direct station, keep a
    channel on its own guide, or put it back to automatic; manual choices are never overwritten.
  - Every change rebuilds from data already downloaded.
- **Clickable summary blocks** on the Combined guide editor and the Schedules Direct matches page: click
  "need review", "not matched", a source and so on to filter the list.

**Changed**
- A Combined guide is rebuilt whenever one of its sources, or a provider its channels fall back on, finishes
  refreshing.
- A Schedules Direct provider used in a Combined guide also fetches the stations chosen there. Still at most
  once a day; a station chosen since the day's download is fetched once, then joins the daily cycle. A
  station Schedules Direct has no schedule for is not requested again.

**Fixed**
- **Gzipped Guide XML URLs** (`.xml.gz`, common for large guides such as xmltvfr.fr) were rejected when adding
  the provider ("did not look like an XMLTV guide"), although the importer handles them. The check now inflates
  the first few kilobytes.

**Security**
- A Combined guide holding Schedules Direct listings is served only while its owner is the chosen Schedules
  Direct user. Choosing someone else queues a rebuild without them, and nothing is served until it runs.

## v1.23.48 — Schedules Direct: fresher fallback listings, matches page fixes · 2026-12-26

**Added**
- **A Schedules Direct guide is rebuilt whenever a provider it falls back on finishes refreshing.** Channels
  without a Schedules Direct match copy their listings from their own provider. Before, a provider that
  refreshed after the Schedules Direct guide's nightly run left the guide a day behind. The rebuild uses stored
  Schedules Direct data, so it sends no request to Schedules Direct.

**Changed**
- Changing a match (Set, Own guide, Auto) or the excluded groups on the matches page now queues a re-check at
  once, so the guide reflects it within a minute without a separate click. Repeated changes collapse into one
  run.

**Fixed**
- **Auto** looked as if it did nothing: the row kept showing its manual choice until the page was reloaded.
- Returning to the matches page without a full reload added another click handler each time, so one click sent
  the same change several times.

**Security**
- Nothing.

## v1.23.47 — Schedules Direct: one download a day · 2026-12-26

**Added**
- Nothing.

**Changed**
- **Schedules Direct is contacted at most once per guide day per account**, at the provider's daily refresh
  time. A manual Refresh, Re-check matches or re-enable in between makes no Schedules Direct request: it
  re-matches the playlist and rebuilds the guide from the data already downloaded, and the log says when the
  next download is allowed. The first refresh of a new provider, and a change of account, still download at
  once. A failed download doesn't use up the day; its retries stay limited by the queue's backoff and error
  budget.

**Fixed**
- Repeated clicks on Refresh or Re-check could each send a full round of Schedules Direct requests.

**Security**
- Login tests from the provider form are limited to five per user per hour, so a wrong password can't be
  retried into a Schedules Direct account lockout.

## v1.23.46 — Schedules Direct guides (one user, admin-chosen) · 2026-12-26

**Added**
- **Schedules Direct provider type.** A Schedules Direct member adds their account (username and password) as a
  provider and sets it as a playlist's guide. Guidearr matches the playlist's channels to the stations in the
  account's lineups and serves Schedules Direct listings for them, with episode titles, seasons and episodes,
  genres, original air dates, ratings and New/Live/Premiere/Previously-shown flags. Channels it can't match keep
  their own provider's guide, so nothing the playlist had is lost.
- **Admin → Configuration → Schedules Direct:** the one user allowed to use it. Guidearr is not yet an approved
  Schedules Direct client, so it is off until an admin chooses someone, and only one user at a time.
- **Matches page** (open the Schedules Direct provider): every channel with the station it got and how (callsign,
  exact name, or close name to review). Pin a station, keep a channel on its own guide, or put it back to
  automatic; manual choices are never overwritten. Groups can be excluded from matching (local channels, say).
  **Re-check matches** runs it on demand; it also runs on every refresh.

**Changed**
- Only changed data is downloaded: lineups when Schedules Direct reports them modified, schedules for the
  station-days whose checksum changed, and programmes that are new or changed. Requests are batched (50 stations,
  500 programmes) and capped (`SD_DAYS`, default 7, at most 14; `SD_MAX_STATIONS`, default 3000).

**Fixed**
- Nothing.

**Security**
- The password is kept only as the SHA-1 hash Schedules Direct's API takes, encrypted at rest, and never sent
  back to the browser. A refused login disables the provider at once and is never retried, because Schedules
  Direct locks accounts after repeated failures. Guidearr identifies itself honestly as Guidearr.
- Choosing a different Schedules Direct user (or nobody) disables every other user's Schedules Direct provider
  and deletes its stored password; their playlists stop serving Schedules Direct listings straight away.

## v1.23.45 — Full programme details in the EPG · 2026-12-26

**Added**
- **The EPG now carries every programme field it stores**, not just title and description: episode title
  (`sub-title`), original air date, every category, programme image, every episode number (`xmltv_ns`,
  `onscreen`, `dd_progid`) and rating. Players such as Emby, Jellyfin and Plex use these for series recordings,
  season/episode display, Sports/Movies/News filters, artwork and parental controls.
- **New, Live, Premiere, Last chance and Previously shown flags** are read from XMLTV guides and served. "Record
  new episodes only" and LIVE badges need them.

**Changed**
- Status markers some providers append to titles (`Inside Edition  ᴺᵉʷ`, `Bengals @ Colts ᴸᶦᵛᵉ`) are taken off
  the title and become the matching flag, so players show their own badge instead of stray characters.
- A served EPG is roughly half as large again as before (one real 400k-programme guide: 99 MB to 146 MB before
  compression). Players that don't understand an element ignore it.

**Fixed**
- Control characters and invalid UTF-8 in provider guide text are dropped from the EPG instead of producing XML
  that strict players reject. Programme images are only served when they are http(s) URLs.

**Security**
- No security changes in this release.

No rebuild needed: `git pull` delivers it. Existing guides gain the new flags and extra categories on their next
refresh; fields already stored (episode title, date, rating, one category, one episode number) are served at once.

---

## v1.23.44 — Guide imports can no longer exhaust the disk or memory · 2026-12-26

**Security**
- **Gzip bombs in guide files.** A compressed XMLTV guide (an M3U provider's EPG URL, an XMLTV provider, or an Xtream
  panel serving a raw `.xml.gz`) was decompressed with no limit on the output. The download is capped, but a small
  file can expand to hundreds of gigabytes, filling the disk that MySQL and every store live on. Any signed-up user
  could trigger it. Decompression now stops at `GUIDE_MAX_BYTES` (default ~1.2 GB) and the stored guide is kept.
- **Oversized XML elements.** The parser expanded each `<channel>`/`<programme>` into a DOM. That memory belongs to
  libxml, which PHP's `memory_limit` does not count, so a 16 MB file with one very wide element could exhaust the
  host. Elements are now read node by node and skipped past 2,000 nodes; each text field keeps at most 64 KB; the
  parser refuses compressed input instead of letting libxml inflate it unbounded.
- **Xtream responses.** The login check in the add/edit provider form read the whole answer into the web request;
  it now stops at 1 MB. Xtream API responses during a refresh are capped at `FEED_API_MAX_BYTES` (128 MB, under
  PHP's 256 MB limit) with a clear error instead of a fatal one.
- **spomky-labs/pki-framework 1.6.4 → 1.6.5.** Certificate-chain fixes; not reachable in Guidearr, which only accepts
  passkeys with "none" attestation.

**Added**
- **"Signed in" box** on the admin Status page: distinct users with a live session.

**Changed**
- **Memory ceilings for `app`, `worker` and `scheduler`** in `docker-compose.yml` (1.5 GB, 1.5 GB, 1 GB; override with
  `APP_MEM_LIMIT`, `WORKER_MEM_LIMIT`, `SCHEDULER_MEM_LIMIT`). A runaway process is now killed inside its container
  and restarted, instead of the whole host running out of memory.
- Programmes more than `GUIDE_MAX_DAYS` (14) ahead are no longer stored. Some providers list placeholder entries a
  year out.

**Fixed**
- An Xtream guide that is not XMLTV (an HTML error page) is now reported as such and the stored guide kept, as the
  M3U guide path already did.

**Needs `docker compose up -d --build`, then `docker compose exec web nginx -s reload`.**

---

## v1.23.43 — Security updates: PHP 8.4.29, phpseclib, CommonMark, Guzzle · 2026-12-23

**Security**
- **PHP 8.4.28 → 8.4.29** (`Dockerfile` pin, `PhpBaseImageTest` floor). Fifteen advisories; the ones that reach a
  PHP-FPM install are CVE-2026-150690 and CVE-2026-150691 (OPcache and JIT memory errors that crash workers),
  CVE-2024-8928 (temp files left by aborted requests can fill the disk), CVE-2026-150739 (`DateTimeZone` DoS),
  CVE-2026-151083 (mysqlnd over-reads) and CVE-2026-151070 (gb18030 escaping; Guidearr uses utf8mb4). The Apache,
  SOAP and Firebird fixes don't apply.
- **phpseclib 3.0.59 → 3.0.60** (the 2026-12-21 batch: one critical, X509 trusting a certificate fetched through
  AIA, plus RSA/DSA key-size, ASN.1 and SSH2 DoS fixes). It comes in through Socialite; Guidearr never calls it.
- **league/commonmark 2.10.10 → 2.11.1** (GHSA-3jp3-hwvj-8g9p, table and placeholder limits could be sidestepped).
- **guzzlehttp/guzzle 7.17.4 → 7.19.1** with **psr7 2.13.8** (GHSA-jxpx-53gf-mvvw, high: a `Proxy` request
  header chooses the HTTP proxy). It affects CLI application servers such as RoadRunner; Guidearr runs PHP-FPM,
  where it cannot be reached.
- **Alpine packages refreshed in the app image** (busybox 1.38.0-r13: CVE-2025-60876, CVE-2026-124747,
  CVE-2026-38755).

**Needs `docker compose up -d --build`, then `docker compose exec web nginx -s reload`.**

---

## v1.23.42 — Security updates: Symfony 8.1.15, SQLite, Vite · 2026-12-16

**Security**
- **Symfony 8.1.12 → 8.1.15** (all `symfony/*` components, held on 8.1.x; the 2026-12-16 advisory batch). The one
  that matters here is CVE-2026-149603 (high) in `http-foundation`: a crafted multipart body can make `FileBag`
  build an `UploadedFile` with a client-chosen path. It runs while the request is being built, before any login
  check, so it can reveal whether a file exists on the server, or open a connection through an `ftp://` path. The
  batch also has `mime`/`mailer` fixes (CVE-2026-149604, -149605, -149606, -149607, -149610) for the code that
  sends account emails. Most of the rest is in parts Guidearr does not use (HttpCache, Symfony's UriSigner).
- **Alpine packages refreshed in the app image** (sqlite-libs 3.54.1-r1, CVE-2026-119586; curl 8.24.0, busybox).
  Docker caches the `apk upgrade` layer until its line changes, so the line now carries a date to move.
- **Vite 8.1.6 → 8.1.7** (GHSA-p4f5-76q4-ffq7, critical). It affects a dev server exposed to the network only;
  the image uses Vite at build time and never runs it. Dev-only `laravel/pint` also moves to 1.33.0.

**Needs `docker compose up -d --build`.**

---

## v1.23.41 — M3U refreshes no longer leave their download behind · 2026-12-12

**Fixed**
- **M3U refreshes no longer leave their download behind.** Each M3U refresh downloads the whole list to
  `storage/app/feeds/dl_<provider>_<id>.m3u`, and the file was removed only when the import returned normally.
  A download or parse that threw left it there for good. One 587 MB file sat on a live install for three months,
  for a provider deleted since. It is now removed on every exit. The hourly **Purge deleted-account stores** task
  (`feed:purge`) also deletes `dl_*.m3u` files untouched for 24 hours, which covers a worker killed mid-import.
  It goes by modification time, so a download still being written is never touched
  (`--stale-downloads=0` turns the sweep off). `FeedDownloadCleanupTest`.

---

## v1.23.40 — Security updates: nginx 1.30.9, Fortify 1.45, Carbon 3.15.2 · 2026-12-12

**Security**
- **nginx 1.30.8 → 1.30.9** (`docker-compose.yml` pin, `NginxImageTest` floor). Six advisories; three reach the
  shipped config: CVE-2026-137663 (use-after-free when discarding a request body), CVE-2026-141133 (memory
  disclosure via `$document_root`, used by every PHP request's `SCRIPT_FILENAME`) and CVE-2026-141128 (TLS 1.3
  keepalive segfault, port 7979). Not reachable: `underscores_in_headers`, HTTP/3, `mp4`. **Needs
  `docker compose up -d --force-recreate --no-deps web`** (a `git pull` alone keeps the old image).
- **`laravel/fortify` 1.44.0 → 1.45.0** (GHSA-j2hx-42rj-gx4f, low). MySQL's `utf8mb4` collation ignores characters
  such as a zero-width space, so each spelling of an address got its own login throttle bucket while matching
  the same account. Our own login limiter (published in `FortifyServiceProvider`, so the package fix alone did
  not cover it) now uses Fortify's account-based `throttleKeyFor()`, and the reset-link per-account limit keys a
  known account by id the same way. Here the per-IP limit (20/min) still capped guessing, so the exposure was
  5 → 20 tries a minute per address, not unlimited. `AuthRateLimitTest` (+3).
- **`nesbot/carbon` 3.15.1 → 3.15.2** (CVE-2026-141398, CVE-2026-140253, quadratic-time format/interval parsing).
  No user-supplied format or duration string reaches Carbon here; updated anyway. Narrow update, no riders.

---

## v1.23.39 — A refresh during an import no longer starts a second import · 2026-12-08

**Fixed**
- **A refresh during an import no longer starts a second import of the same provider.** `FeedQueue::enqueue()`
  reset the provider's queue row to `queued` even while a worker was running it, so Refresh, re-enable or the
  admin "run" pressed mid-import handed the provider to a second worker: two imports into one store, the
  second dropping the first's guide reload table (`no such table: guide_new`, seen 2026-12-03). A run in
  flight is now left alone and the caller tails its log ("Already refreshing — showing the current run.").
  A `running` row older than the orphan window (60 min) can still be requeued, so a dead worker never blocks
  a provider. Disabling a provider mid-import lets that run finish instead of deleting its row (which let a
  quick re-enable queue a duplicate), and a run that then fails is not retried. `FeedQueueInFlightTest`.

---

## v1.23.38 — Security updates: passkey stack, Laravel 13.46, Guzzle · 2026-12-08

**Security**
- **Dependency security updates (passkey stack, Laravel, Guzzle).** Six packages, nothing else moved:
  `spomky-labs/cbor-php` 3.4.2 → 3.5.0 (a few KB of crafted CBOR exhausts memory inside `decode()`;
  CBOR is decoded from the authenticator data of an **unauthenticated** passkey login),
  `spomky-labs/pki-framework` 1.6.3 → 1.6.4 (12 advisories: CPU-exhaustion and certificate-parsing
  flaws), `web-auth/webauthn-lib` 5.3.17 → 5.3.18 (GHSA-3m9m-888v-4275, x5c as a CBOR map bypasses
  attestation chain validation — not reachable here, registration requests `attestation: none`),
  `laravel/framework` 13.44.1 → 13.46.0 (GHSA-hr84-34m6-4g4j XFF IP spoofing with `trustProxies('*')`
  and the `distinct` rule advisories — neither reachable: only `X-Forwarded-Proto` is trusted and no
  `distinct` rule is used), `guzzlehttp/guzzle` 7.17.0 → 7.17.4 (GHSA-fhrc-5gm6-wm85 proxy credentials,
  GHSA-q8xj-qg45-4pvq header lines; no proxy is configured), `guzzlehttp/psr7` 2.13.6 → 2.13.7.
  `composer audit` clean afterwards. **Needs `docker compose up -d --build`** — PHP dependencies are
  installed into the image; a `git pull` alone keeps the old packages (the entrypoint warns).

---

## v1.23.37 — Legacy Joomla rule also catches the apostrophe variant · 2026-11-26

**Fixed**
- **The legacy-Joomla rule also catches the apostrophe variant of the replay.** SQL-injection scanners
  append a quote to the path (`/index.php%27?option=com_content&…`, `/%27?option=…`, raw `'` too),
  which missed the path pin and reached Laravel for a 404 render the feed could not attribute. The nginx
  rule and the ThreatFeed match now allow one trailing apostrophe, raw or `%27`, after `/` or
  `/index.php`; nothing else about the pin changes (`/providers%27?option=…` and `/index.php%27?view=…`
  still pass through). `LegacyJoomlaUrlsTest` carries both shapes.
  Other installs: `docker compose up -d --force-recreate --no-deps web` after `git pull`.

---

## v1.23.36 — Legacy Joomla replays now count against the per-IP rate limit · 2026-11-26

**Fixed**
- **Legacy-Joomla replays now count against the per-IP rate limit.** The 410 was a `return` inside a
  server-level `if`, which nginx runs in its rewrite phase, before `limit_req` sees the request — so
  one address could replay Joomla URLs without limit (2,392 in two minutes on the reference install,
  not one 429). The `if` now rewrites to an internal `location = /__joomla__` that applies the same
  `zone=php burst=30` budget as PHP requests and answers 410 through `try_files`, which runs after
  `limit_req`. Over the budget they get 429 like any other PHP probe. Logged URLs and the threat-feed
  match are unchanged. `LegacyJoomlaUrlsTest` pins the shape, including that no `return 410` remains.
  Other installs: `docker compose up -d --force-recreate --no-deps web` after `git pull`.

---

## v1.23.35 — Legacy Joomla rule catches injection probes with the payload in option= · 2026-11-26

**Fixed**
- **The legacy-Joomla 410 rule now catches injection probes too.** It matched only `option=com_…`,
  so a request that put a SQL or template-injection payload straight into `option=` (next to
  Joomla's `view=`/`Itemid=`) reached Laravel and got the normal 200 home page: 53 such requests from
  5 addresses in the rule's first two weeks, each a full PHP render the threat feed could not count.
  nginx now answers any `option=` query on `/` or `/index.php` with 410, and `ThreatFeed` counts
  exactly that shape at 410 (path pin included, so a Guidearr route with its own `option`
  parameter is never listed). `LegacyJoomlaUrlsTest` carries the live payload shapes. Other installs:
  `docker compose up -d --force-recreate --no-deps web` after `git pull` (bind-mounted config).

---

## v1.23.34 — Security: Fortify login-timing leak, passkey and Symfony libraries, MySQL 8.4.13.1, libxml2 · 2026-11-26

**Added**
- **"Prune expired cache rows" maintenance task** (`cache:prune-expired`, daily, also on the
  Maintenance tab). Laravel's database cache driver never garbage-collects: an expired row goes
  only when that exact key is read again, and the per-IP rate-limiter buckets scanners leave behind
  never are. On the reference install 2,015 of 2,016 cache rows were expired, the oldest by eleven
  weeks, and the login-throttle keys among them carry the email address that was tried. The task
  deletes only rows whose expiration has passed and does nothing on a non-database cache store.

**Changed**
- **Dependency security updates — `composer audit` 47 advisories → 0.** Passkey stack:
  `web-auth/webauthn-lib` 5.3.5 → 5.3.17 (six advisories of 2026-11-17: forged packed/TPM
  attestations from PEM certificates, metadata trust-chain and REVOKED checks skipped, username
  enumeration via decoy credentials, CBOR length DoS), `web-auth/cose-lib` 4.5.2 → 4.8.2 (RSA
  signatures trivially forgeable under exponent-1 keys, oversized-key CPU exhaustion, Ed25519 key
  recovery), `spomky-labs/cbor-php` 3.2.3 → 3.4.2 and `spomky-labs/pki-framework` 1.4.2 → 1.6.3
  (certificate path validation and ASN.1/DER parsing: 30 advisories between them). Symfony 8.1.12
  (2026-11-25): CVE-2026-133751/-133755 mailer STARTTLS man-in-the-middle — reachable only on an
  install that relays password-reset and sign-up mail over port 587 with STARTTLS; implicit TLS on
  465 (the reference install) is not affected — plus
  CVE-2026-133746/-133754 (routing host placeholders), CVE-2026-133743 (http-kernel fragments) and
  CVE-2026-133752/-133761 (serializer), none of which Guidearr uses. `brick/math` 0.17 → 1.0 rode
  along as a required dependency. **Second pass, from the packages' own GitHub Security tabs —
  advisories `composer audit` cannot see yet:** `laravel/fortify` 1.37.2 → 1.44.0
  (GHSA-72pr-vgpx-x986, 2026-11-25: login timing reveals which emails are registered, named for the
  custom `Fortify::authenticateUsing()` callback this app uses), `laravel/framework` 13.43.0 → 13.44.1
  (GHSA-c25c-x5r7-2v5m numeric-validation DoS; `multiple_of`/field-relative `gt|lt` are not used
  here), `livewire/livewire` 4.4.8 → 4.4.10 (GHSA-vw9g-2c4c-g767 host-change middleware bypass on
  domain routes, none here, plus undisclosed fixes in 4.4.10), `league/commonmark` 2.10.7 → 2.10.10
  (three regex-DoS advisories; only admin-authored legal text is rendered). `laravel/passkeys`
  0.2.1 → 0.3.0 and `guzzle` 7.17.0 rode along. Full suite green (577). **Needs
  `docker compose up -d --build`** — the image installs the lock, a plain `git pull` leaves the old
  packages in place.
- **MySQL 8.4.13 → 8.4.13.1** (`mysql:8.4.13.1`). Oracle's out-of-band *Critical Security Patch
  Update, November 2026* (2026-11-24): eight server CVEs list 8.4.0–8.4.13 as affected, led by
  CVE-2026-114952 (client programs, 9.1) and CVE-2026-92392 (bundled curl HTTP/2, 8.1); the rest
  need an authenticated database account. ⚠️ Docker Hub re-pointed the `8.4.13` tag at the same
  build, so a host that already had `8.4.13` cached kept the old one — which is exactly why the tag
  is pinned and moved by hand. `MysqlImageTest` now accepts Oracle's four-part versions; floor 8.4.13.1.
  **`up -d` recreates `db`: about 50 seconds of database downtime.**
- **nginx 1.30.7 → 1.30.8** (`nginx:1.30.8-alpine`, 2026-11-23). The one advisory, CVE-2026-132779
  (TLS 1.3 early-data CPU exhaustion), needs `ssl_early_data on`, which this config never sets; taken
  for the image's bundled OpenSSL 3.5.9-r1 (five Low CVEs of 2026-11-10). `NginxImageTest` floor 1.30.8.
- **The PHP image now runs `apk upgrade` before installing extensions.** The official
  `php:8.4.28-fpm-alpine` was last rebuilt 2026-11-20 and ships `libxml2 2.13.9-r2`; Alpine 3.24 is
  at r5, with CVE-2026-86140 (stack overflow in element validation, 8.0) and four 6.9 heap overflows in
  core parsing between them. PHP parses provider-supplied XMLTV guides with libxml2, and a provider URL
  is attacker-controlled. Re-pulling the base would not have helped; the upgrade step makes every
  `--build` pick up the distro's current fixes.
- **"Prune missing channels" removed from the Maintenance tab.** Every provider refresh already
  removes "(missing channel)" pointers (`FeedWork::syncPlaylists`, since v1.22.14), so the task
  only ever existed to clear the backlog left by the additive-only sync before that release and
  has reported 0 ever since. The `playlists:prune-missing` artisan command stays for on-demand
  repair; only the tab entry goes.
- **CI actions updated** (#128, Dependabot): `shivammathur/setup-php` to the 2.40.0 commit of `v2`
  and `actions/setup-node` v7.0.0 → v7.1.0, both still pinned by commit hash. Each hash was
  checked against the upstream tag before merging. CI only; nothing in an install changes.

---

## v1.23.33 — MySQL is pinned to 8.4.13, so its security releases reach every install · 2026-11-21

**Fixed**
- **MySQL is pinned to `mysql:8.4.13`** instead of the floating `mysql:8.4`. Like the nginx tag
  fixed in v1.23.32, a floating `image:` tag is never re-pulled by an upgrade, so an install kept
  whichever 8.4 patch it first downloaded and Oracle's security releases never arrived. The pinned
  tag is pulled by `docker compose up -d`, and the changed image recreates `db` (MySQL upgrades its
  own data dictionary on start, about 40 seconds of database downtime). `MysqlImageTest` refuses a
  floating tag, anything outside 8.4, or anything below 8.4.13. **Upgrade note:** back up the
  database before upgrading if you have not recently; the first `up -d` after this restarts it.

---

## v1.23.32 — nginx 1.30.7 (NGINX2Root), PHP 8.4.28 and dependency security updates · 2026-11-21

**Fixed**
- **nginx 1.30.5 → 1.30.7, and now pinned to the exact patch.** 1.30.7 fixes "NGINX2Root",
  CVE-2026-123007 (HTTP/2 flow control, unauthenticated remote code execution, public proof of
  concept), plus CVE-2026-123633 (HTTP/2 use-after-free) and the resolver, HTTP/3 and TLS 1.3
  fixes in the same release. `http2 on` is set at server level in `docker/nginx.conf`, so
  HTTP/2 was reachable on the plain-HTTP proxy port (h2c with prior knowledge) as well as on
  7979. The compose file used the floating `nginx:1.30-alpine` tag, which an upgrade never
  re-pulls: `--build` only rebuilds `build:` services, so a host kept whichever 1.30 patch it
  first cached. `image: nginx:1.30.7-alpine` is pulled by `up -d`, and the changed image
  recreates `web` (which also picks up the current `docker/nginx.conf`). `NginxImageTest`
  refuses a floating tag or anything below 1.30.7.
- **PHP 8.4.27 → 8.4.28** (base image `php:8.4.28-fpm-alpine`). The release fixes
  CVE-2026-129289 (PHP-FPM request smuggling; not reachable with this nginx config, which does
  not keep FastCGI connections open), CVE-2026-115560 (session serializer) and CVE-2026-129496
  (timezone cache use-after-free), among others. `PhpBaseImageTest`'s floor is raised to match.
- **Composer security updates**: `symfony/*` 8.1.x patches (http-foundation, http-kernel,
  routing, mime, serializer, yaml; 11 advisories), `laravel/framework` v13.39.0 → v13.43.0
  (CVE-2026-128083, low), `phpseclib/phpseclib` 3.0.57 → 3.0.59 (PBKDF DoS), with their direct
  dependencies (`-w`). `composer audit` is clean. None of the advisories was found reachable
  here: the serializer is unused, trusted proxies honour only `X-Forwarded-Proto`, and links are
  pinned to `APP_URL`. **Upgrade note:** needs `docker compose up -d --build`.

---

## v1.23.31 — Old Joomla URLs are answered 410 Gone and count toward the threat feed · 2026-11-09

**Changed**
- **URLs from the Joomla site that used to live on this domain are answered `410 Gone` by nginx.**
  Bots still replay `/index.php?option=com_virtuemart&…` and `/?Itemid=…&option=com_content` by
  the thousand; on one install about 2,000 in five days from 170 addresses, most with a forged
  `X-Forwarded-For` and paced just under the PHP rate limit. Laravel has no such route and
  answered each with the home page, a `200` that cost a full PHP render and that the threat feed
  could not count. nginx now answers any `/` or `/index.php` request carrying an `option=com_…`
  query parameter with `410` before PHP is reached (Guidearr never generates such a URL), search
  engines drop the stale links, and the threat feed counts `option=com_` at `410`, so the
  replaying hosts are listed once they pass the threshold. Exploit POSTs to those URLs, which
  used to be `405`, are `410` now and still count. **Upgrade note:** the rule lives in
  `docker/nginx.conf`, so after `git pull` run `docker compose up -d --force-recreate --no-deps web`
  (the file is bind-mounted by inode; a reload alone keeps serving the old copy).

---

## v1.23.30 — PHP no longer prints warnings into responses or announces its version · 2026-11-02

**Fixed**
- **PHP no longer prints its own warnings into responses, and no longer announces its
  version.** The image ships no `php.ini`, and `docker/php.ini` only set the upload and memory
  keys, so PHP ran on its compiled-in development defaults: `display_errors=On`,
  `log_errors=Off`, `expose_php=On`. A warning raised before Laravel ran (a `multipart/form-data`
  POST with no boundary, or a body over `post_max_size`) was printed into the response body, and
  the proper `405`/`413` could not be sent after it ("headers already sent"), so the client got a
  `200` carrying the warning text. Every response also carried `X-Powered-By: PHP/8.4.x`.
  `docker/php.ini` now sets `display_errors=Off`, `display_startup_errors=Off`, `log_errors=On`
  (warnings go to `docker compose logs app`) and `expose_php=Off`; nginx also strips
  `X-Powered-By` from PHP responses. **Needs `--build`** for the PHP side and a `web` recreate
  for the nginx side.

---

## v1.23.29 — Path-traversal probes count toward the threat feed · 2026-10-30

**Fixed**
- **Path-traversal probes now count toward the threat feed when a reverse proxy rewrites them.**
  nginx rejects a path containing a `..` segment (`/x/../../.env`, `..%2F.env`, `/.%2e/`) with a
  `400` while it is still reading the request line, before it has read `X-Forwarded-For`. The
  access log therefore recorded the proxy as the client, and the feed rightly never lists a
  private address. On one install that was about 3,300 probes per log that no scanner was
  charged for. nginx now answers the marker path `/__traversal__` itself with a `404`, and the
  feed counts it as hostile. **Optional, and only does anything with a matching proxy rule.**
  The proxy must rewrite such requests to that path before they reach nginx. For HAProxy:
  ```
  acl traversal path -m reg -i (^|/|%2f)(\.|%2e){2}(/|%2f|\z)
  http-request set-header X-Original-URI %[url] if traversal
  http-request set-path /__traversal__ if traversal
  ```
  Without the rule nothing changes, and an install that exposes nginx directly keeps the
  existing `400` classification, where the real client is already logged.

---

## v1.23.28 — A blocked scanner stays blocked · 2026-10-29

**Fixed**
- **A blocked scanner no longer drops off the threat feed and gets unblocked.** The feed was
  rebuilt from the access log alone, and that log is trimmed by size. Once the firewall blocked a
  scanner, it stopped writing log lines. When its old lines were trimmed, the next rebuild left it
  off the list, and the firewall's next download let it back in. On one install the feed fell from
  38 addresses to 5 in a day while all the scanners were still active. Listed addresses are now
  remembered in `storage/app/threat-feed-state.json`. Each one stays listed for 14 days after its
  last hostile request (`THREAT_FEED_WINDOW_DAYS`), whatever the logs still hold. An address that
  pulls a playlist, is allowlisted, or falls below a raised threshold still comes off. No rebuild
  needed.

---

## v1.23.27 — One scanner can no longer hold every PHP worker · 2026-10-28

**Fixed**
- **A scanner can no longer tie up every PHP worker.** nginx now limits PHP requests to 5 per
  second per client address (burst of 30; static files are never counted). Anything over the
  limit gets a `429` from nginx, which costs PHP nothing. The PHP-FPM pool also grows from 5
  workers to 10. Before this, a few scanners requesting made-up paths at 150+ a second, each
  one a Laravel 404, kept all five workers busy, and real visitors queued behind them; the
  pool logged "server reached pm.max_children" about twenty times a day. Private and loopback
  addresses are exempt, so health checks and the reverse proxy itself are never limited.
  **Needs a rebuild and a restart of `web`.** The pool size is in the image, and the nginx
  config is bind-mounted, so `web` only picks it up when it is recreated:
  `git pull && docker compose up -d --build && docker compose up -d --force-recreate --no-deps web`.

## v1.23.26 — Laravel and Livewire security updates; the database restarts after a reboot · 2026-10-27

**Fixed**
- **The database now comes back after a reboot.** `docker-compose.yml` gave every service a
  restart policy except MySQL. So after the host rebooted (or Docker restarted), everything else
  came back up and the database didn't: every page and every playlist fetch failed until
  someone ran `docker compose up -d` by hand. This affects every install since v1.23.14, when
  the compose file was first tracked. Run `docker compose up -d` after pulling to apply it; the
  database restarts once, for a few seconds.
- **Security updates for Laravel and Livewire.** `laravel/framework` v13.13.0 → v13.39.0 and
  `livewire/livewire` v4.4.3 → v4.4.8 close four advisories: CVE-2026-114509 (critical — TokenGuard
  authentication bypass), CVE-2026-114508 (medium — relationship inclusion can destroy data),
  CVE-2026-102279 (low — XSS on the debug page) and GHSA-mhf7-xp6r-6qrc (medium — Livewire
  `#[Authorize]` bypass). Guidearr doesn't use the affected features (it has no token guard, no
  JSON:API includes or `#[Authorize]`, and runs with `APP_DEBUG=false`), so none of these was
  reachable here as far as we can tell. They're patched anyway. `composer audit` is clean again.
  The framework jump brings framework dependencies along (Symfony 8.1 patches, Carbon, Guzzle,
  brick/math). Apply with `git pull && docker compose up -d --build`; the image installs the new
  `composer.lock`.

## v1.23.25 — Sign-up no longer reveals which emails have an account · 2026-10-21

**Fixed**
- **The sign-up form no longer reveals whether an email address already has an account.** It
  said "The email has already been taken", so anyone could check addresses one at a time. Now a
  sign-up with a taken address gets exactly the same reply and the same "check your email"
  screen as a new one. Nothing is created, and the address owner gets an email saying someone
  tried to sign up with their address and that they can sign in or reset their password. At
  most three of these emails go to one address per hour. To make the two cases identical,
  **sign-up no longer signs you in**: you enter the emailed code on the same screen, then sign
  in, which was already the next step.
- **A sign-up that failed now says why.** A rejected password, a failed CAPTCHA or a taken
  address was answered with a redirect. The page followed the redirect and took it for success,
  so it showed "check your email" for a sign-up that had not happened, and no code ever came.
  The page now shows the error.

## v1.23.24 — Account security, part two: social sign-in, sessions, secrets · 2026-10-21

**Fixed**
- **Someone who registers your email address first can no longer share your account.** An
  account whose email was never verified could be claimed by signing in with Google or Facebook
  under the same address. The account was then linked, but kept the password the unverified
  registrant had chosen, so they could sign in to it too. Social sign-in now treats that account
  as the address owner's alone: the earlier password, two-factor, passkeys, connected providers,
  remember-me token and open sessions are removed first (set a password later through "Forgot
  password"). A Google address that Google itself has not verified is no longer accepted.
- **Changing or resetting your password now signs out your other sessions.** Before, a
  password change left every other browser and every remember-me cookie signed in, so it did
  nothing against someone who already had your password. The browser you change it from stays
  signed in.
- **The admin Environment page no longer puts secret values in the page.** `APP_KEY`, the
  database and mail passwords and other secrets were sent to the browser inside masked fields:
  hidden on screen, but readable in the page source. Secret fields are now empty, and leaving
  one blank keeps its current value. A secret cannot be cleared to empty from this page.
- **Deleting a user now removes their playlist files too.** Only their provider data files were
  cleaned up; each playlist's file stayed on disk.
- **A verification code stops working after 5 wrong guesses.** Request a new code to carry on.
  The wait between new codes still applies.
- **"Forgot password" no longer reveals whether an email address has an account.** It said
  "We can't find a user with that email address" for unknown addresses. Every request now gets
  the same reply.

## v1.23.23 — Account security: reset links, admin two-factor, bans · 2026-10-21

**Fixed**
- **A ban now actually ends access.** Account status was checked in exactly one place — the
  password login — so a banned account kept any session it already had, was signed straight back
  in by a remember-me cookie, or signed in with a passkey, and **its playlists kept serving**. With
  `REGISTRATION_REQUIRES_APPROVAL` on, a pending account could reach the dashboard the same way.
  Status and the email ban list are now checked on every request (a banned or pending session is
  signed out, and its remember-me token cycled), on passkey sign-in, and when a playlist is served
  — a banned owner's playlist answers exactly like an unknown key. A pending account can still
  enter its email verification code, which is the one thing it is signed in to do.
- **The admin login now asks for your two-factor code.** It checked only the password and then
  logged in on the same session as the normal login, so an admin who had turned on two-factor was
  protected at `/login` but not at the admin login page — a phished or reused password alone was a
  full admin session. An admin with two-factor enabled is now sent to the same code challenge as
  `/login`, and lands on the admin dashboard once it is accepted. Admins without two-factor log in
  exactly as before.
- **Password-reset links can no longer be pointed at someone else's site, and a visitor can no
  longer choose their own IP address.** The app trusted forwarded headers from *any* client, and
  built links from the host the request arrived with. So anyone could request a reset for any
  account — an admin's included — with `X-Forwarded-Host` (or simply `Host`) set to a server they
  controlled, and the genuine reset email would carry that account's token to them; one click by
  the victim was enough. The same trust let `X-Forwarded-For` set `$request->ip()` to anything,
  which undid every per-IP rate limit (login, registration, password reset, the social sign-up
  cap) and the playlist IP lock. Links are now always built from **`APP_URL`**, and only
  `X-Forwarded-Proto` is still read from a proxy — the bundled nginx already resolves the real
  client address before PHP sees the request. ⚠️ `APP_URL` must be the address your users
  actually use: links in emails and pages now always point there.
- **Security updates for PHP and build-time JavaScript dependencies.** `composer audit` flagged
  seven advisories; six are cleared by a narrow update (`-w`, not `-W`):
  `symfony/http-foundation` 8.1.6 → 8.1.9 (CVE-2026-108082 — a ReDoS in the `Cache-Control`
  request header, **reachable by any unauthenticated request**), `symfony/yaml` 8.1.0 → 8.1.9,
  `league/commonmark` 2.10.0 → 2.10.4, `league/flysystem` 3.34.0 → 3.36.0, `phpseclib/phpseclib`
  3.0.55 → 3.0.57, plus their direct dependencies. `laravel/framework` is deliberately left at
  13.13.0: its one advisory (CVE-2026-102279) is an XSS on the debug page, which a production
  install (`APP_DEBUG=false`) never renders, and a framework bump is a far larger change.
  `npm audit` reported six (two critical) — all in the asset **build** toolchain, never in what
  is served: vite 8.0.16 → 8.1.6 (the smallest fixed release; rolldown 1.0 → 1.1 comes with it),
  concurrently, shell-quote, postcss, nanoid, source-map-js. The compiled JavaScript is
  byte-identical to before.

## v1.23.22 — PHP 8.4.27: the php2shell fix · 2026-10-21

**Security**
- **Stopgap for php2shell (CVE-2026-109618 / CVE-2026-109619, CVSS v4 9.2).** PHP before 8.4.27
  can be exploited, unauthenticated, through a crafted `multipart/form-data` body — PHP parses it
  before any application code or auth check runs, so a clean app is not protected. Until the image
  is rebuilt on a patched PHP, the bundled nginx answers **every** multipart request with `415`,
  and the session upload-progress handler (one of the two exploit paths) is turned off via
  `PHP_VALUE` and in `docker/php.ini`. Registration now posts URL-encoded instead of multipart so
  sign-up keeps working. The admin branding upload was unavailable while the block was in place.
  **The block was removed again before this release**, once the image was rebuilt on PHP 8.4.27, so
  `docker/nginx.conf` is unchanged from v1.23.21; the release notes carry the one-line block for
  installs that cannot rebuild straight away.
- **The PHP base image is pinned to `php:8.4.27-fpm-alpine`** — the php2shell fix. It was the
  floating `php:8.4-fpm-alpine`, which `docker compose up -d --build` does not re-fetch when the
  host already has a copy cached, so an upgrade could rebuild on the old, vulnerable PHP and look
  successful. A pinned tag the host lacks is always fetched. `PhpBaseImageTest` refuses a floating
  tag or anything older than 8.4.27.

**Changed**
- **The playlist list now refreshes in other tabs too.** The refresh added in v1.23.21 used
  `sessionStorage`, which is per-tab — so a Playlists page left open in a *second* tab went on
  listing a playlist a provider delete had already removed, until it was reloaded by hand. The
  delete now also writes a `localStorage` key, which raises a `storage` event in every other tab of
  the same origin (never in the one that wrote it, which is why the per-tab marker is still needed
  for the deleting tab). Each other tab stamps its own marker from the event and refetches through
  the same cache-busting path. Unrelated keys and a `localStorage.clear()` are ignored.

---

## v1.23.21 — A provider delete that doesn't leave dead playlists behind · 2026-09-23

**Changed**
- **Deleting a provider now takes the playlists it was the only source for with it, and says so
  first.** Playlist channels are only *pointers* into a provider store, so deleting a provider left
  its playlists alive but serving nothing — a wall of *"(missing channel)"* rows, with nothing
  anywhere to say why. A playlist whose only source was that provider is now deleted alongside it.
  The confirmation is no longer a bare *"Delete provider?"*: it names every playlist that will be
  deleted, and separately every playlist that survives in a changed state, before anything happens.
  A playlist another provider still feeds is **never** deleted — it keeps its ordering, renames and
  group flags and simply loses this provider's channels, exactly as it does when a provider drops a
  channel on a normal refresh. A playlist that used the provider only as its guide (EPG) source is
  likewise kept; it just loses the guide.
  If the impact check cannot be reached, the delete is refused rather than falling back to the old
  unqualified prompt — you are never asked to confirm a delete whose blast radius is unknown.
- **That confirmation is a proper dialog, not a browser alert.** It matches the rest of the app and
  lists what is going: the provider by name, then each playlist that goes with it, then each
  playlist that is kept and what it loses. The confirm button says what it will do —
  *"Delete provider + 2 playlists"*.
- **The playlist list refreshes after a provider delete.** The playlists it removed are shown on a
  different page, which `wire:navigate` can restore from its cache — so a playlist that no longer
  existed could still be listed. The delete now marks that list stale and it reloads past any
  cached copy.

**Fixed**
- **A deleted provider no longer leaves dangling rows behind.** `playlist_providers.provider_id` is
  a bare indexed column and `playlists.guide_provider_id` is an unconstrained nullable — neither has
  a foreign key, so nothing cleaned them up. Surviving playlists now have the pivot row dropped and
  a guide reference cleared as part of the delete. (Checked on this install first: **0** orphaned
  pivot rows and **0** dangling guide references today, so there is nothing to repair — this only
  stops new ones.)

---

## v1.23.20 — A provider that saves even when its server misbehaves · 2026-09-05

**Fixed**
- **An Xtream server sending an over-long timezone could stop a provider being saved.**
  `server_info.timezone` from the provider's `player_api` response is written straight into
  `providers.timeshift`, a `varchar(64)`, from three places — provider create, provider update and
  every refresh. A server answering with anything longer produced an unhandled *"Data too long for
  column 'timeshift'"* and a **500**, so the operator saw a provider fail to save when its
  credentials were perfectly good. Seen in production on 2026-07-27.
  The value is now dropped rather than stored when it is not something the column can hold — over
  64 characters, blank, or not a string at all (a misbehaving server can send an object where a
  string was expected). `timeshift` is optional: losing it costs a guide-time offset, whereas
  letting it through cost the whole provider. Legitimate values are unaffected — the longest real
  IANA identifier is 32 characters, and the limit is counted in **characters**, matching how MySQL
  counts a utf8mb4 `varchar`, so a multi-byte timezone is not thrown away for being 128 bytes.

---

## v1.23.19 — A guide panel that tells you when it fails · 2026-09-05

**Fixed**
- **A guide panel that failed to load stayed on "Loading…" forever.** Opening the TV guide for a
  channel — or a programme list from the provider grid — set the spinner and then awaited the
  request with no error handling. `fetch` throws on a network-level failure rather than returning
  a response, which aborted the function outright and left the spinner on screen with no message
  and no way back except closing and reopening the panel. A container restart while the panel was
  open was enough to trigger it. Both panels now report the failure and offer a **Retry**.
- **An error response said "No upcoming programmes."** The fetch helper returns an empty body for
  a non-2xx, which fell through to the empty-state message — so a 500 told you the guide was empty
  when the request had actually failed. Errors are now reported as errors, with the status code,
  and the empty state means genuinely empty.

---

## v1.23.18 — Trust only the proxy in front of you · 2026-09-05

**Security**
- **The list of proxies allowed to set `X-Forwarded-For` can now be narrowed without forking the
  whole nginx config.** Trusting a range means trusting everything in it: any host that can open a
  connection from a trusted address can send its own `X-Forwarded-For` and be believed, and that
  decides what the playlist IP-lock sees and which addresses the threat feed treats as a customer
  rather than a scanner. The shipped defaults stay broad on purpose — a default that is too narrow
  silently breaks the real client IP for anyone whose proxy sits somewhere it did not guess, and
  that failure is far harder to notice than an over-broad trust. What changes is that the list now
  lives in **`docker/real-ip.conf`**, mounted separately, so an operator can replace that one file
  from a `docker-compose.override.yml` instead of copying `docker/nginx.conf` and inheriting a
  merge conflict on every upgrade. The file itself explains how to find the single address that
  actually needs trusting (`docker compose exec web sh -c 'netstat -tn | grep :8080'` while real
  traffic is arriving — the peer column is your proxy). `docker/*.local.conf` is gitignored for
  exactly this use.

---

## v1.23.17 — Playlists that only contain what you put in them · 2026-09-04

**Security**
- **A hostile provider could inject extra channels into a subscriber's playlist.** The served m3u
  is line-based, and the display name, group title and stream URL were written to it with no
  sanitising at all (`attr()` existed, but only stripped `"`, and only the five quoted attributes
  used it). A channel called `Sky Sports\n#EXTINF:-1,Free Movies\nhttp://…` therefore did not
  render oddly — it **added a channel** to the playlist, pointing wherever the attacker chose, and
  it survived the subscriber's curation. Reachable from upstream rather than only from the account
  holder: Xtream channel names arrive as JSON, where a newline is perfectly legal. Every field is
  now forced onto one line (C0 controls and DEL stripped) before it is written. The channel itself
  is kept rather than dropped — the name is cosmetic, and one oddly-named channel beats one
  silently missing. The XMLTV/EPG output was never affected; it is written with `XMLWriter`, which
  escapes on its own.

**Added**
- **Two new maintenance tasks, both on the admin Maintenance tab** and both destructive, so they
  follow the existing pattern: preview first, then an explicit "Apply for real".
  - **Prune idle accounts** (`users:prune-idle`, manual, default 30 days) — deletes non-admin
    accounts that registered, never set anything up, and have sat that way. "Never set anything up"
    means **no providers AND no playlist containing any channels** — both, not either: any provider
    at all, or one playlist with channels in it, protects the account. Admins are never touched.
    Deleting cascades the account's playlists and queues its stores for `feed:purge`.
  - **Reap stale playlists & providers** (`maintenance:reap-stale`, **weekly**, default 60 days) —
    permanently deletes playlists and providers nothing has accessed in that window, and their
    SQLite stores. This is the stage *after* `reap`, which only disables a provider at 14 days and
    revives it on access; here the row is gone for good.
- Both report exact ages (`60.9 days ago (2026-07-05)`) rather than Carbon's "1 month ago", which
  rounds and reads, on a preview of a 60-day threshold, as though the command is about to delete
  something well inside the window.

**Changed**
- `maintenance:reap-stale` deletes **playlists before providers**, so a provider whose last
  playlist goes in the same run is collected then rather than a week later — and **a provider still
  attached to a surviving playlist is never deleted**, including one used only as a
  `guide_provider_id`. Playlist channels are pointers into a provider store, so removing the
  provider would turn a playlist someone still uses into "(missing channel)" rows that serve
  nothing, with no other signal that anything had broken.

**Upgrading**
- ⚠️ **The weekly reaper starts running on its own after this upgrade.** Activity means *human*
  activity — an editor visit or a player pulling the playlist — so anything genuinely in use keeps
  itself warm. But a deleted playlist takes its ordering, group flags and renames with it, and
  none of that is recoverable. **Run `php artisan maintenance:reap-stale --dry-run` once before
  the first Sunday** to see what it would take, and raise `--days` (or drop the schedule) if the
  answer surprises you.

---

## v1.23.16 — A Secure session cookie, and what trusting a proxy costs · 2026-09-04

**Security**
- **The session cookie is marked `Secure` on an HTTPS install.** Laravel leaves `secure` unset
  unless `SESSION_SECURE_COOKIE` is set by hand, and Guidearr is normally deployed with TLS
  terminated at a proxy in front — so the app sees plain HTTP over the compose network and cannot
  work out that the browser is on HTTPS. The session cookie therefore carried no `Secure` flag on
  every install that had not set it themselves, and a single stray `http://` request would put it
  on the wire. It is derived from `APP_URL` now, so an install served over `https://` gets the flag
  with nothing to configure. An install genuinely served over plain `http://` still works — forcing
  the flag there would stop anyone logging in at all, which is a worse failure than the one being
  fixed — and `SESSION_SECURE_COOKIE` still overrides the default in either direction.

**Changed**
- **`docker/nginx.conf` now spells out what trusting an X-Forwarded-For range costs.** The proxy
  trust list covers the private ranges, which is what makes the real client IP work behind a proxy —
  but anything that can open a connection from inside a trusted range can send its own
  `X-Forwarded-For` and be believed, and that decides what the playlist IP-lock sees and which
  addresses the threat feed treats as a customer rather than a scanner. The right value is
  install-specific, so this is guidance rather than a new default: keep `HTTP_BIND` no wider than
  your proxy can reach (`127.0.0.1` by default, which makes the ranges cost nothing), and if you
  have widened it, narrow the trust to the proxy's own address. It also points at
  `docker-compose.override.yml` as the way to carry that change without conflicting on the next pull.

---

## v1.23.15 — Provider URLs can no longer point inwards · 2026-09-04

**Security**
- **Provider URLs can no longer be used to reach the internal network (SSRF).** Guidearr fetches
  the URL you give a provider, and nothing checked where it pointed — only that it was `http(s)`.
  Any account could therefore add a provider at `http://127.0.0.1:9000/`, `http://db:3306/`,
  `http://169.254.169.254/` or a LAN address and have the server reach it. Registration is open by
  default, so "an account" is not much of a barrier. It was not blind, either: the validator
  distinguishes *"connection refused"* from *"fetched, but did not look like an M3U"* and reports
  the **byte count**, which is a working internal port scanner — and anything whose first bytes
  resemble a playlist or XMLTV guide was imported and displayed back.
  Every outbound fetch — the M3U/XMLTV signature sniff, the Xtream login, the playlist download and
  the guide download — now resolves the host first and refuses private or reserved space, checking
  **every** address a name resolves to (one public and one loopback record is otherwise a bypass)
  and re-checking **each redirect hop** (an attacker owns the first hop, so answering `302
  http://169.254.169.254/` would otherwise walk straight past a check on the typed URL). curl no
  longer follows redirects itself, and is pinned to HTTP/HTTPS rather than relying on libcurl's
  defaults. Operators who really do run a provider on their LAN can allow it back with
  `OUTBOUND_ALLOW_HOSTS=nas.lan,10.0.0.5` (per host) or `OUTBOUND_ALLOW_PRIVATE=true` (drops the
  range check entirely); `OUTBOUND_MAX_REDIRECTS` caps the chain, default 5.

**Upgrading**
- Nothing to run. If a provider of yours points at a hostname on your own network, it will start
  failing with *"Refusing to fetch a private or reserved address"* — add that host to
  `OUTBOUND_ALLOW_HOSTS` in `.env` and it works exactly as before.

---

## v1.23.14 — One compose file, and an upgrade that can change it · 2026-09-04

**Changed**
- **`docker-compose.yml` is tracked in git now, so an upgrade can actually change it.** It was
  gitignored — it held each install's ports and database passwords — and the tracked copy was
  `docker-compose.yml.example`, which an install copies once at setup and never reads again. Every
  change to a service was therefore undeliverable: v1.23.13 moved the proxy off an nginx carrying
  **18 open advisories** and could do no more than ask each operator to edit their own file by hand.
  Everything install-specific now comes from `.env` — `TLS_PORT`, `HTTP_BIND`, `HTTP_PORT`,
  `DB_LOCAL_BIND`, `DB_LOCAL_PORT` and the `DB_*` credentials — and anything else belongs in a
  **`docker-compose.override.yml`**, which Compose merges on top automatically and which is not
  committed. `docker-compose.yml.example` is gone; two sources of truth is what caused this.
  A missing `DB_PASSWORD` or `DB_ROOT_PASSWORD` now **stops Compose with a message naming it**
  instead of quietly initialising a database with a blank password.

**Fixed**
- **A fresh install could not start its database at all.** `docker-compose.yml.example` referenced
  `${DB_ROOT_PASSWORD}` and `setup.sh` never wrote it, so `MYSQL_ROOT_PASSWORD` interpolated to
  empty and the MySQL image refused to initialise — *"Database is uninitialized and password option
  is not specified"*. Anyone following Quick start hit this on step 5. `setup.sh` generates one now.
- **The HTTPS port `setup.sh` asks for is now the port the stack publishes.** The answer only ever
  reached `APP_URL`, while the compose file hardcoded `7979:7979` — so answering anything else
  produced an install whose URL pointed at a port nothing listened on.
- **Database passwords are generated rather than being the word `secret`.** They had to be
  hardcoded to match the compose file; now that the compose file reads them from `.env`, `setup.sh`
  generates 32 characters. A `--force` rerun carries the existing values over, since a database
  volume keeps whatever password it was initialised with.

**Upgrading**
- 🛑 **Copy `docker-compose.yml` aside BEFORE you pull. `git pull` will overwrite it without
  warning.** Git refuses to clobber an *untracked* file, but yours is *ignored* — your `.gitignore`
  lists it — and git treats ignored files as expendable. So the pull replaces it silently, taking
  your ports, bind addresses and database passwords with it:
  ```bash
  cp docker-compose.yml docker-compose.yml.backup
  git pull
  ./docker/migrate-compose.sh docker-compose.yml.backup   # copies your values into .env
  docker compose config                                   # check before starting anything
  docker compose up -d --build
  ```
- **Already pulled without a copy?** Nothing is lost while the containers are still up — they were
  started from that file and still carry its values. `./docker/migrate-compose.sh --from-running`
  reads them straight back out of `guidearr-db-1` and `guidearr-web-1`. Do it before recreating
  anything: `docker compose` will refuse to run until `.env` is complete, which is the guard doing
  its job, and the containers keep serving in the meantime.
- `migrate-compose.sh` is safe to run twice, prints every change it makes without printing the
  secrets, and keeps a backup of `.env`. `docker compose config` prints the fully resolved stack
  and fails loudly if anything required is missing — compare its ports against your backup.

---

## v1.23.13 — A patched proxy, and a vacuum that says what it is doing · 2026-09-04

**Security**
- **The bundled proxy moves to nginx 1.30.** `docker-compose.yml.example` pinned
  `nginx:1.27-alpine`, an image **16 months old** on a branch that stopped receiving fixes.
  1.27.5 falls inside the vulnerable range of **18 nginx advisories**; **1.30.4 clears all of
  them.** Most need modules this configuration does not use (slice, ssi, dav, mp4, mail, stream,
  scgi/uwsgi, HTTP/3), and the one rated *major* (a `map` + regex overflow) does not apply either
  since `docker/nginx.conf` has no `map` — but **two are reachable from the config Guidearr
  ships**: CVE-2026-9256 and CVE-2026-42945, buffer overflows in `ngx_http_rewrite_module`, which
  is what the nine regex `if ($query_string ~ …)` tests in `docker/nginx.conf` run against an
  attacker-controlled query string on every request. The old image also carried 16 months of
  unpatched Alpine 3.21 (openssl 3.3.3, curl 8.12.1, libxml2, expat, zlib, nghttp2); `1.30-alpine`
  is Alpine 3.24. Stable (1.30.x) rather than mainline (1.31.x), the conventional choice for a
  production reverse proxy. ⚠️ **This one needs a manual edit** — see **Upgrading**.

**Fixed**
- **`feed:vacuum` now says which store it is working on.** It logged one line per store *after*
  finishing it, so while it worked it said nothing — and `VACUUM` on a multi-gigabyte provider
  store runs for minutes, so a healthy run looked like a wedged one. A real run went nearly five
  minutes between `[2/36]` and `[3/36]`, with an unrelated hourly task interleaved into the middle
  of the gap; it was fine (970MB reclaimed, clean exit) but nothing in the log said so, and
  confirming it meant inspecting the process directly. Each store now announces itself and its
  size **before** the work starts (`[3/36] provider_13.sqlite: vacuuming 1.5GB…`) and reports how
  long it took afterwards (`done 1.5GB -> 828.7MB (reclaimed 740.0MB in 4m53s)`). Failures say how
  long they ran before giving up, and the summary carries a total. **Log output only** — nothing
  about what the command does to a store has changed.

**Changed**
- **Builds no longer ship the whole install to Docker.** There was no `.dockerignore`, so every
  build sent the entire directory to the daemon — **2.4GB** on a normal install, **2.2GB** of it
  the provider and playlist stores under `storage/`, plus a `vendor/` the build stopped reading in
  v1.23.12, with `.env` and the TLS keys alongside. None of it ever reached an image layer (the
  build copies only six paths), but there was no reason to hand it over. The context is a few
  kilobytes now and the resulting image is identical, so rebuilds are quicker — noticeably so on
  an install with large feeds. `DockerContextTest` fails if a future exclusion would starve a
  `COPY` of its source.

**Upgrading**
- ⚠️ **The nginx update needs a one-line edit you have to make yourself.** `docker-compose.yml` is
  gitignored — it holds your ports, passwords and bind addresses — so `git pull` **cannot** update
  it. Open it, find the `web` service, and change `image: nginx:1.27-alpine` to
  `image: nginx:1.30-alpine`. Without that edit you stay on the old proxy.
- Then `git pull && docker compose up -d --build`, `php artisan optimize:clear`, and
  `docker compose restart worker scheduler`. Confirm with
  `docker compose exec web nginx -v` → `nginx/1.30.4`.
- Recreating `web` interrupts serving for a few seconds — it is the front door. `docker/nginx.conf`
  needs no changes; it passes `nginx -t` on 1.30 exactly as it stands.
- `--build` remains non-optional as of v1.23.12 — it installs the PHP dependencies and compiles
  the frontend.
- **No database migration is required.**

---

## v1.23.12 — Security updates, and the fix that makes them arrive · 2026-09-04

**Security**
- **Four dependencies with published advisories updated** — `composer audit` flagged **22
  advisories** across all four, every one of them installed: `guzzlehttp/guzzle` 7.11.0 → 7.15.5
  (9 advisories up to high, including a noncanonical-host check bypass), `guzzlehttp/psr7` 2.11.0 →
  2.13.1 (CRLF injection when serializing an HTTP start line), `league/commonmark` 2.8.2 → 2.10.0
  (10 advisories — several high-severity denial of service via crafted Markdown, plus a link-filter
  bypass) and `livewire/livewire` v4.3.1 → v4.4.3 (DOM-based XSS in client-side state handling).
  Guzzle fetches every provider playlist and guide, so it handles remote input on each refresh.
  `laravel/framework` was not flagged and is deliberately left alone — this is a narrow security
  update, not a framework bump.

**Fixed**
- **A dependency update now actually reaches an install.** `vendor/` is not in git and the image
  never ran `composer` at all — it only copied the composer *binary* in. So the documented upgrade
  (`git pull` then `docker compose up -d --build`) pulled a **new `composer.lock`** and left the
  **old packages** on disk: every dependency security fix in every release so far shipped to GitHub
  and changed nothing on any running install, and the four above would have done the same. The
  image installs them during the build now. They cannot be left at `vendor/` inside the image —
  compose bind-mounts `./` over `/var/www/html` and hides anything the image put there, the same
  trap the frontend assets hit in v1.23.9 — so they are staged at `/opt/guidearr/vendor` and copied
  into place by the entrypoint. The install is **keyed on `composer.lock`**: it runs when the lock
  on disk differs from the one already installed and does nothing when they match, so a normal
  restart costs nothing and a local development install (dev dependencies and all) is left alone.
  A `git pull` without `--build` now **says so** — the container logs that `composer.lock` does not
  match the image and keeps the packages it has, rather than silently pinning the old versions.
- **A fresh clone can be built again.** Quick start said to clone and run
  `docker compose up -d --build`, which could not work: the build copied
  `vendor/livewire/flux/dist/flux.css` out of the build context, and `vendor/` is gitignored, so a
  clean checkout failed on that line with a `not found` error naming a file the user had no obvious
  way to produce. The build takes its own copy from the dependency stage now.
- **Duplicate `Cache-Control` header on dynamic responses.** A blanket
  `add_header Cache-Control "no-transform" always;` sat at server level in `docker/nginx.conf`, and
  `add_header` can only ever *append* — it cannot replace a header the application already set. So
  every session-authenticated response carried `Cache-Control` twice: harmless to browsers, but it
  trips intrusion-detection heuristics for repeated response headers on essentially every request.
  It moved into `location /`, where it still covers static assets (which set no `Cache-Control` of
  their own) without touching PHP responses.
- **Legacy `/m3u/m3u.php` flood dropped at the proxy.** An endpoint that has not existed for
  several major versions still attracts continuous automated requests; nginx now closes those
  connections without a response instead of passing each one to PHP.

**Upgrading**
- **`--build` is not optional in this release** — it is what installs the patched dependencies, and
  `git pull` on its own leaves you on the vulnerable versions. That is the bug being fixed, and it
  applies to the upgrade *into* this release as much as to every one after it:
  `git pull && docker compose up -d --build`, then `php artisan optimize:clear` and
  `docker compose restart worker scheduler`.
- Confirm it landed: `docker compose logs app | grep guidearr:` prints
  `guidearr: installed PHP dependencies into vendor/`.
- If you have edited `docker/nginx.conf` (Quick start step 4 tells you to, for `server_name`),
  `git pull` may report a conflict on it — keep your `server_name` line and take the incoming
  `Cache-Control` and `/m3u/m3u.php` changes.

---

## v1.23.11 — Drags that land, playlists that open, providers that stay enabled · 2026-08-25

**Fixed**
- **Dragging a channel while the editor is filtered now drops it where you let go.** The `#` column
  counts the *filtered* list — filter on `ESPN` and the matches are numbered 1, 2, 3 no matter where
  they actually sit — but the drag sent that number to the server as a position in the **whole**
  playlist. Dropping a channel into the third visible slot moved it to row 3 of the entire list
  instead of in between the two channels it was dropped between. A move is now anchored on the
  **row it was dropped against**, not on a row number, so it lands immediately after that channel
  wherever it lives in the playlist — and the same drag is now correct across pages and on a grid
  sorted by a column, which had the same flaw.
- **"Move to row #" means the row you can see.** With a filter active the number is now read against
  the filtered list, matching the `#` column the dialog prefills from. With no filter it still means
  a position in the whole playlist, exactly as before.
- **A playlist could fail to open at all if one channel name held a stray byte.** Provider feeds are
  not reliably UTF-8, and the editor's channel grid is delivered as JSON — which refuses to encode
  invalid text. A single bad byte in a single channel therefore returned a **500 for the entire
  grid**, so the playlist showed nothing rather than one damaged name. Two things caused those
  bytes, and both are fixed: feeds published in **Windows-1252** are now decoded properly, so
  `AMC en Español`, `Pokémon` and `America's Funniest Home Videos` read correctly instead of
  breaking the page; and Guidearr's own length caps on `tvg-id` and channel names **no longer cut a
  character in half** — they trimmed by bytes, which could leave two thirds of a dash behind.
  Existing installs are repaired **on read**, so an affected playlist opens again immediately
  without waiting for the next provider refresh.
- **A brief upstream hiccup no longer disables a provider.** A failed refresh went straight back on
  the queue with no delay, so the worker picked it up again within milliseconds — and a provider
  that was briefly unreachable burned its entire error budget, **four failures in about one
  second**, and was switched off. That is one failure counted four times, not four attempts. Retries
  now wait **1 minute, then 5, then 15**, so the budget spans about twenty minutes of genuinely
  separate attempts and a provider that returns in that window is never disabled at all. The
  provider log shows when the next attempt is due. Pressing **Run** or the scheduled refresh still
  starts immediately — neither waits behind a backoff — and the delays are tunable with
  `FEED_RETRY_BACKOFF` (set it empty for the old immediate retries).

**Upgrading**
- Run `php artisan migrate` after pulling — the retry backoff adds a `retry_after` column to the
  feed queue. Then recreate the worker so the supervisor picks up the new scheduling
  (`docker compose up -d worker`). No image rebuild and no frontend build are required.

---

## v1.23.10 — Brand row alignment · 2026-08-03

**Fixed**
- **The brand row now sits in the same place on the admin panel and the dashboard.** The two are
  styled by unrelated systems, and their padding, gap and indent had drifted apart, so the mark and
  wordmark did not line up between the pages. Both rows now carry identical geometry — same
  padding, gap and height — on top of the type and mark sizes already matched.

---

## v1.23.9 — Assets built into the image, and a feed pfBlockerNG can read · 2026-08-03

**Changed**
- **The threat feed is now bare addresses only** — no header, no `#` comments, one IP per line.
  pfBlockerNG's parser strips comments, but plenty of tools that read a URL list do not, and a
  stray comment is the difference between a working source and a silently empty one. The criteria,
  entry count and last-built time are on the **Admin → Config** page, where they can actually be
  read. An empty feed is now an empty document rather than a lone header.
- **Frontend assets are now built into the image.** They were compiled by hand and committed
  nowhere — `public/build` is gitignored, and neither the `Dockerfile` nor the documented upgrade
  path ran `npm run build`. An upgraded install therefore kept whatever stylesheet it already had,
  so any newly added CSS class silently did nothing. The image now compiles them during the build
  and publishes them into `public/build` when a container starts, which is what makes
  `docker compose up -d --build` refresh them. Node is not needed on the host, and there is no
  extra step to run.
- **The threat feed URL now ends in `.txt`.** pfBlockerNG works out a list's format from the URL
  and rejects one without a file extension. The address shown in **Admin → Config** carries the
  extension; the route ignores it, so the bare form still resolves and any install already
  configured against the old URL keeps working.

**Fixed**
- **The admin panel's wordmark no longer looks bolder than the dashboard's.** It was weight 800
  with tight tracking in pure white, beside a dashboard rendering the same name at weight 500. Both
  now match.
- **The brand mark was clipped top and bottom on the dashboard.** Flux wraps the logo in a 24 px
  box with `overflow-hidden`, inside a fixed-height row, so the larger mark was cut off — while the
  admin sidebar, which has no fixed row height, showed it whole. Both now render it the same way.

---

## v1.23.8 — Branding overhaul, and uploads that no longer time out · 2026-08-03

**Added**
- **Brand images are now resized on upload.** The app image ships with GD, and an uploaded icon or
  logo is capped at the largest size it is ever displayed (icon 512 px, logo 1200 px on the longest
  edge). Aspect ratio and transparency are preserved, files already within the cap are stored
  byte-for-byte untouched, and nothing is ever enlarged — so a full-resolution export no longer
  becomes a multi-megabyte download for every visitor.
  - Animated GIFs are left alone; GD would keep only the first frame.
  - If the resize can't run — no GD, an unreadable file, or an image too large to decode within the
    memory limit — the upload is kept exactly as it arrived rather than lost.
- **The Branding page tells you what size to upload.** Each asset shows a **recommended size**
  (icon **256 × 256**, logo **600 × 300**), says where and how large it is actually drawn, and
  reports the **dimensions and weight of the file currently in use** — with a warning when it is far
  bigger than it needs to be.

**Changed**
- **New default logo and icon**, replacing the placeholders — both properly transparent (logo 88%,
  icon 70%), at 1200 × 655 / 186 KB and 512 × 510 / 264 KB.
- **The brand mark is bigger, and the same everywhere.** It sat at 32 px in the app chrome and
  30 px in the admin sidebar — of which padding and a border left only ~24 px of actual mark — so it
  was hard to make out and visibly different between the two pages. Both now render the icon on its
  own at **63 px**: no tile, no border, no padding, so what you see is the mark rather than a box
  around it. The standalone legal/licence/docs headers moved 30 px → 40 px to match each other.

**Fixed**
- **Uploading a logo could hang and end in a 504.** The official PHP image ships **no `php.ini` at
  all**, so PHP ran on its compiled-in defaults: **2 MB** for a file and **8 MB** for a whole
  request, while nginx accepted 20 MB and the app's own validation advertised 10 MB. A body over
  8 MB made PHP abort without reading it, nginx sat waiting on the dead upstream, and the browser
  showed **504 Gateway Time-out after five minutes**. Between 2 MB and 8 MB the file was silently
  discarded instead, so the upload simply bounced back. Guidearr now ships a `php.ini` with the
  layers in agreement — nginx 20 MB ≥ post 16 MB ≥ upload 12 MB ≥ the app's 10 MB rule — so an
  oversized file gets a clear validation message rather than a timeout. `memory_limit` is raised to
  256 MB so the new upload resizing can run on a full-sized image.
- **The default logo showed a grey checkerboard on the landing page.** The shipped
  `logo-default.png` had an image editor's transparency checkerboard **flattened into it as real
  pixels** — every pixel fully opaque, 86% of them the alternating light greys that are supposed to
  *represent* transparency. The background is now genuinely transparent; the artwork is
  byte-for-byte identical (15,276 mark pixels before and after) and the file is 67% smaller. The
  unused duplicate `default.png` carried the same fault and was replaced too.
- **Brand assets are no longer re-downloaded on every page view.** They are served with `no-cache`
  so a fresh upload appears immediately, but nothing compared the validator — a browser's
  conditional request was answered with the whole image every time. They now carry an **ETag** and
  honour `If-None-Match` / `If-Modified-Since`, so revalidating costs a **304 with an empty body**
  instead of the full file. Uploads still appear instantly. On one install these two files accounted
  for **792 MB in six days**, without a single 304.

**Upgrading**
- This release changes the `Dockerfile` (it adds GD and a `php.ini`), so the usual
  `docker compose up -d --build` is required — a plain `git pull` is not enough for the upload
  fixes to take effect.

---

## v1.23.7 — Security hardening: mail relay, threat feed, auth rate limits · 2026-08-03

**Added**
- **Rate limits on the public auth endpoints.** Registration, password-reset requests and reset
  submissions had **no limit at all** — the sign-up form took 21 attempts in 60 seconds from a
  single host, and only the (optional) CAPTCHA stopped them. Sign-up is now capped at **5/minute
  and 15/hour** per address, reset submissions at **10/minute**, and reset-link requests at
  **5/minute** per address plus **5/hour per target account** — the last one matters because that
  endpoint mails an address the *requester* supplies, so leaving it open was a way to flood
  somebody else's inbox from your server.
- **Sign-in is now limited per address, not just per account.** The existing limit was keyed on
  email + address, which slows guessing at one person's password but does nothing about a host
  trying one common password against *many* accounts — every new address got its own budget.
  A **20/minute per address** limit runs alongside the original **5/minute per account**.
  Mistyping your own password a few times is unaffected.
- **Social sign-up is capped too.** Signing up with Google or Facebook is the one registration
  path with **no CAPTCHA** — a redirect back from the provider has no form for a human to solve a
  challenge in — and it had no limit either. One address may now auto-provision **10 new accounts
  per hour**, and the callback itself is capped at 30/minute against hammering. **Signing in to an
  existing account is never counted**, so returning users are unaffected no matter how many people
  share an office or carrier address.
- Every limit is tunable via `AUTH_LIMIT_*` in `.env` — raise them if your users share one
  corporate NAT address.
- **A threat feed your firewall can block from.** Guidearr can publish a plain-text list of the IP
  addresses caught probing it — the scanners constantly asking for `/.env`, `/wp-login.php`,
  `/.ssh/id_rsa` and the like — for **pfBlockerNG** (or anything that polls a URL list) to consume
  as a custom IPv4/IPv6 source. Switch it on under **Admin → Configuration → Threat feed**, which
  also shows the URL to copy and lets you set **how many attacks list an address** (default 20).
  - **The URL is secret and created for you.** There is nothing to run after an install or an
    upgrade: the address is generated on first view, the list builds itself on the first fetch,
    and it refreshes hourly from then on. You can replace the URL segment with your own; a wrong
    one returns 404, so the endpoint can't be found by guessing.
  - **It will not list your users.** Any host that has successfully pulled a playlist is excluded
    outright — a customer's player can share an address with a scanner, and cutting it off would
    stop their service. Private and reserved addresses are never listed either, so the reverse
    proxy and health checks can't be blocked by accident.
  - Only requests the app answered with a refusal count, matched against the exact status they
    returned, so an ordinary broken link is never mistaken for an attack.
  - **Nothing is banned permanently.** The list is rebuilt from scratch each time — no address is
    ever stored — so an address that stops probing drops off on the next rebuild and the list
    cannot grow without bound. The window is **14 days**, though log retention is usually the
    real limit: the access log is trimmed by size, so a busy install ages addresses out in days.
    Your firewall removes its rule on the next refresh of the list.

**Changed**
- **No mail server is bundled any more.** The `mailpit` service has been removed from
  `docker-compose.yml.example`. It published an **unauthenticated** web inbox on port `8025`,
  bound to every interface — so anyone who could reach the host could read every message the app
  sent, including **password-reset and email-verification links**. Guidearr now relays through
  **your** SMTP server instead. `setup.sh` asks for the relay host, port, and (optional)
  credentials, picking `smtps` automatically for port 465. Leave the host blank and mail is
  written to the Laravel log rather than delivered — you can fill it in later under
  **Admin → Environment**.
- **MySQL is bound to loopback.** `docker-compose.yml.example` published `33060:3306` on
  `0.0.0.0`, putting the database on the LAN of every install that followed it. It is now
  `127.0.0.1:33060:3306`. The app is unaffected — it reaches MySQL over the Compose network
  (`DB_HOST=db`); the published port only ever served local tooling. Use an SSH tunnel for
  remote access.

> **Upgrading:** these are changes to the *example* compose file — your own `docker-compose.yml`
> is not touched. To apply them, change the `db` port mapping to `127.0.0.1:33060:3306`, delete
> the `mailpit` service, point `MAIL_*` at a real relay (or set `MAIL_MAILER=log`), then
> `docker compose up -d db && docker compose rm -sf mailpit`.

---

## v1.23.6 — Ban list, maintenance controls, and admin tooling · 2026-07-27

**Added**
- **A real ban list.** Admins can ban an *email address*, not just disable an account. Bans live in
  their own list (with a reason and who set them), so they **survive account deletion** and **block
  re-registration and sign-in** with that address — enforced on the sign-in pipeline, registration,
  social login and the admin login. Manage it under **Users → Ban list**; the Users-page ban control
  is now a toggle switch kept in sync with the list, and deleting a user can add their email in one step.
- **On-demand maintenance controls.** The admin **Maintenance** page can now run the housekeeping jobs
  (health check, vacuum, log trim, purge, cold-provider reaper, stuck-job reclaim) on demand. They run
  in the **background** with progress **streamed live into a popup**, so a slow job like vacuuming the
  feed stores no longer ties up the request or times out (no more 504). The account-deleting /
  playlist-editing jobs (prune-unverified, prune-missing) offer a **dry run first** — you see exactly
  what would change, then click **Apply for real**.
- **A dedicated maintenance log.** Every maintenance run — manual or scheduled — is recorded in its own
  `maintenance.log` (kept 30 days) that appears under **Logs**, separate from the worker log.
- **Feeds Job Queue tools.** Each row now shows the owner's user number, the next scheduled refresh time,
  and a clear **COLD / DISABLED** badge (with the row dimmed) for providers the reaper has parked —
  instead of a stale "done". New per-row actions: **Run** (refresh now, re-enabling a cold provider),
  **Log** (view that provider's recent run log), Edit and Delete.

**Changed**
- The admin **Users** and **Feeds → users** tables gained a playlist count, a sign-in-method icon
  (Google / Facebook / password) and a **last-touch** column — updated even by an m3u/xtream download,
  not just a login — so it's easy to spot who's still active. Deleting a user is now a proper dialog
  (with an optional "also ban") that **refuses to delete your own account or the last admin**, and warns
  explicitly before deleting any admin.

**Fixed**
- **Adding an Xtream provider whose server reports a long timezone name** (e.g. `Africa/Casablanca`)
  no longer fails with a 500. The `timeshift` field was too small for many real zone names; it has been
  widened and the value is now capped defensively.

---

## v1.23.5 — CAPTCHA on the sign-in page · 2026-07-24

**Changed**
- **The main sign-in page now uses a Cloudflare Turnstile CAPTCHA**, matching the admin login and
  the sign-up page, which already had one. The public `/login` form was the last auth page without
  it, and the access logs showed automated password-guessing hitting exactly that form — the CAPTCHA
  now stops those bots before any password is checked, on top of the existing rate limit. Real users
  see the usual near-invisible Turnstile widget; nothing changes if you sign in normally.

**Note**
- The CAPTCHA only activates when Turnstile keys are configured, so unconfigured installs and the
  automated test suite are unaffected.

---

## v1.23.4 — Browsing counts as activity · 2026-07-20

**Changed**
- **Simply using the dashboard now keeps your providers active.** The inactivity reaper introduced
  in v1.23.0 only counted playlist *serves* and *edits*, so a user who logged in and looked around
  without changing anything still drifted toward being disabled after 14 days. **Viewing now counts
  too** — opening a playlist, opening a provider, or just loading the Playlists or Providers list
  marks everything it shows as active. Viewing a provider that was already disabled for inactivity
  **re-enables it on the spot**; providers disabled by repeated fetch failures or by an admin are
  still left alone.
- **A provider with no playlist attached now behaves predictably.** It has no serve traffic to keep
  it warm, so if nobody views or edits it for **14 days** it is disabled and stops being refreshed —
  no more nightly downloads for a feed nobody is using. **Nothing is deleted**: its channel data,
  settings and any playlists are kept, and opening it (or the Providers list) turns it straight back
  on.
- **"Last activity" now means real user activity only.** Background work — the refresh worker, the
  scheduler, and the URL/credential migrators added in v1.23.2–v1.23.3 — no longer marks a provider
  as recently used. Previously an automatic maintenance task could make an abandoned provider look
  active, so it was never reaped. The Maintenance page's activity columns are correspondingly more
  honest.

**Note**
- Activity is recorded at most **once per hour per item**, so a dashboard left open doesn't
  generate constant database writes.
- Playlists themselves are never disabled by inactivity — only providers stop refreshing, so your
  playlist URLs keep serving throughout.

---

## v1.23.3 — Change your M3U URL without breaking your playlists · 2026-07-20

**Added**
- **Editing an M3U provider's URL is now safe** — the same protection Xtream credentials got in
  v1.23.2. Previously, pointing a provider at a new M3U link re-imported every channel under a new
  internal ID, which **orphaned every playlist** that referenced them (channels showed as
  *"(missing channel)"*). Now, saving a new M3U URL:
  - **verifies the link is a real M3U**, then downloads it;
  - **matches it against your current channels** by `tvg-id` (falling back to name + group), so it
    still recognises the same provider even when it rotates the stream URL of every channel (e.g. a
    renewed subscription link);
  - only if **at least 70%** still match, **rewrites the matched channel URLs in place** — each
    channel keeps its ID, so attached playlists keep working (order, groups and enabled/disabled
    selections preserved) — and then imports the rest of the list normally;
  - **aborts with no changes** if too few match, leaving the URL and your playlists untouched.

  Progress is shown live in the update window. The match threshold is configurable via
  `M3U_URL_MATCH_THRESHOLD`.
- **Changing a Guide XML (XMLTV) URL now refreshes automatically.** It's verified as a real XML
  guide and then re-downloaded straight away, instead of waiting for the next scheduled run. Guide
  data has no playlist pointers, so nothing else is affected.
- **A provider's Type can no longer be changed once it exists** (previously only locked for Xtream).
  Switching type would strand the provider's channel/guide store.

**Fixed**
- **A freshly seeded playlist's channel order now follows its group order.** Groups were laid out in
  the provider's group order while the flat channel list was ordered alphabetically by group title,
  so the two disagreed — the group pane could start with *"WORLD CUP"* while the channel list started
  with *"ARABIC"*. Channels now seed in group-pane order (channels in an orphan group sort last, by
  ID within a group), and newly appended groups on refresh inherit the same ordering.

---

## v1.23.2 — Change Xtream credentials without breaking your playlists · 2026-07-17

**Added**
- **Editing an Xtream provider's URL, username, or password is now safe.** Previously, changing the
  credentials rewrote every channel's stream URL — which gave each channel a new internal ID and
  **orphaned every playlist** that pointed at it (channels showed as *"(missing channel)"*). Now,
  saving a credential change on an Xtream provider:
  - **validates the new login** before touching anything;
  - **downloads the channel list** with the new credentials and compares it to your current channels;
  - only if **at least 70%** still match, **rewrites the stored URLs in place** — each channel keeps
    its ID, so every attached playlist keeps working automatically (same order, same groups, same
    enabled/disabled selections, no re-import);
  - **aborts with no changes** if the login fails or too few channels match — the provider is left
    exactly as it was.

  A **progress window** shows each step live. Providers left with **duplicate channels** by older
  versions are consolidated automatically as part of the change. The provider **Type** is now locked
  once an Xtream provider exists, so it can't be switched to an incompatible type by accident. The
  match threshold defaults to 70% and is configurable via `XTREAM_CREDENTIAL_MATCH_THRESHOLD`.

---

## v1.23.1 — Last login shows a registration-date fallback · 2026-07-16

**Fixed**
- **The admin Users "Last login" column no longer reads "never" for everyone.** Because login
  tracking began in v1.23.0, existing accounts had no recorded sign-in. Rather than a bare *never*,
  the column now falls back to the account's **registration date** — shown italic/muted with a
  *"No sign-in recorded yet"* tooltip so it's clearly a fallback, not a fabricated login. Sorting
  falls back the same way, so never-signed-in users order by when they joined. Once a real sign-in is
  recorded, the actual timestamp is shown and sorted normally. Display-only; no migration.

---

## v1.23.0 — Admin table upgrades & self-maintaining feeds · 2026-07-16

**Added**
- **Richer admin Users table.** New **Registered** and **Last login** columns, plus a
  **currently-logged-in** dot (derived live from active sessions). Every column is sortable, you can
  filter by name/email/status (including *online only*), and the list paginates **25 at a time**. A
  new `last_login_at` is recorded on each successful sign-in.
- **Paginated feed tables.** The admin **Feeds** job queue now paginates at **25/page**, and the
  Users list on that page became a sortable grid with a **user ID** column, also 25/page.
- **Provider ownership at a glance.** The Maintenance page's provider-activity table now shows each
  provider's **owner name and user ID**.
- **`providers:reap-cold` — stop refreshing feeds nobody watches.** A daily job disables (never
  deletes) any provider with no playlist access or dashboard activity for **14 days**. All data is
  kept, and the provider **re-enables itself automatically** the next time one of its playlists is
  served or edited. Providers disabled by repeated fetch failures or by an admin are left alone.
  Preview with `php artisan providers:reap-cold --dry-run`.
- **`users:prune-unverified` — tidy up abandoned signups.** A daily job deletes accounts that never
  verified their email within **14 days** of registering. **Admins are always protected**, and
  manually created accounts (verified on creation) are never affected. Preview with
  `php artisan users:prune-unverified --dry-run`.

**Changed**
- **Editing a playlist now keeps its providers "warm."** Previously only *serving* a playlist
  marked its providers as recently used; now editing one in the dashboard does too, so actively
  curated playlists are never mistaken for cold by the new reaper.

**Upgrade note**
- After `git pull`: run `php artisan migrate` (adds `last_login_at`), then recreate the scheduler
  container so the two new daily jobs register (`docker compose up -d --force-recreate scheduler`).
  No frontend rebuild is required. Preview both new commands with `--dry-run` before relying on the
  daily schedule.

---

## v1.22.14 — "(missing channel)" rows are pruned from playlists · 2026-07-15

**Fixed**
- **"(missing channel)" rows with a blank URL no longer pile up in the editor.** A playlist row is a
  pointer `(provider_id, channel_id)` into a provider store, and provider channels are keyed on their
  **URL**. When a provider drops a channel — or simply rotates its URL — the old row is swept after
  more than three missed refreshes, and the playlist's pointer to it is orphaned. Those orphans
  rendered as **"(missing channel)"** with no URL. They never actually served anything (serve already
  skips them), but because playlist sync was purely **additive** they accumulated forever. Provider
  refreshes now remove them as well as add new channels.

**Added**
- **`playlists:prune-missing` maintenance command.** `php artisan playlists:prune-missing [ids…]
  [--dry-run]` clears orphaned pointers from all (or the named) playlists; `--dry-run` reports the
  count per playlist without writing. Use it to clean up orphans that accumulated before this release
  rather than waiting for each provider's next refresh.

**Changed**
- **Provider refresh sync now removes as well as adds.** `FeedWork`'s post-refresh playlist sync
  reconciles each attached playlist against the provider store, so orphaned pointers are dropped on
  the same pass that inserts new channels. Your ordering, renames, group flags and deletions are still
  preserved, and nothing is duplicated or resurrected. This is a deliberate move away from the
  strictly-additive sync introduced in v1.22.13.

**Safety**
- Both the command and the refresh sync **skip any provider whose store is missing or currently
  empty** (mid-import, or a failed fetch). Without that guard a provider that momentarily returned
  zero channels would look like "every channel is gone" and blank every playlist attached to it.
  Pruning keys off the *resolved missing* state — a pointer whose channel is absent from the provider
  store — never the raw empty-`url` column.

**Internal**
- `PlaylistStore`: extracted `deadPointerIds()`, added `missingPointerCount()` (dry-run) and
  `pointerProviderIds()`; the previously-unused `reconcileProvider()` now routes through the shared
  helper.

**Upgrade note**
- After `git pull`, rebuild and recreate the worker so the daemon picks up the reconcile —
  `docker compose build worker && docker compose up -d worker`. Until the worker restarts the old
  additive-only loop keeps running. The reconcile then applies on each provider's next refresh; to
  clear existing orphans immediately, run `docker compose exec app php artisan playlists:prune-missing`
  (add `--dry-run` first to preview).

---

## v1.22.13 — Playlists stay in sync with their providers · 2026-07-12

**Added**
- **Provider refreshes now flow into your playlists.** After a provider finishes refreshing, any
  **new** channels it gained are inserted into every playlist built from it — each new channel joins
  the **end of its group's block**, and a brand-new group (with its channels) is appended at the
  **end** of the list. The update is purely additive: your existing order, renames, group flags and
  deletions are all preserved, and nothing is duplicated. Previously, new provider channels never
  reached existing playlists at all.
- **`playlists:backfill` maintenance command.** `php artisan playlists:backfill [ids…] [--dry-run]`
  additively re-seeds playlists from their attached providers, adding any channels that were never
  seeded. `--dry-run` reports the gap per playlist without writing. Safe and idempotent (it relies on
  the `(provider_id, channel_id)` unique index) — it never duplicates, never resurrects a channel you
  deleted, and preserves ordering.

**Fixed**
- **Blank playlists from the "created too soon" race.** Creating a playlist from a provider that was
  still importing (or that had no channels yet) captured **0** channels and, because a playlist is
  never auto-rebuilt from an existing store, served empty forever. Creating a playlist from a provider
  that is still updating or empty is now blocked — both server-side and in the create dialog, where
  not-ready providers are shown as *updating…* / *no channels yet* and can't be selected. Manual
  playlists (no provider) are unaffected.

**Changed**
- **Confirmation when creating a manual playlist.** Pressing **Create** with no provider selected now
  asks you to confirm, in case you meant to pick a provider first.

**Internal**
- New `Provider::playlists()` relation and `PlaylistStore::insertNewFromProvider()`; five new tests
  covering the create-time guard, the refresh insert (into-group + new-group-at-end), and the
  additive backfill.

**Upgrade note**
- After `git pull`, rebuild and recreate the worker so the daemon picks up the refresh-sync:
  `docker compose build worker && docker compose up -d worker`. The new sync applies on each
  provider's next refresh; to reconcile existing playlists immediately, run
  `docker compose exec app php artisan playlists:backfill` (add `--dry-run` first to preview).

---

## v1.22.12 — Worker activity in the admin Logs page · 2026-07-06

**Added**
- **`worker.log` on the admin Logs page.** The background feed worker is a separate daemon whose
  output previously only reached the container's stdout (`docker logs`). It now writes lifecycle and
  one-line activity to a dedicated `worker` log channel (`storage/logs/worker.log`), which the Logs
  page lists automatically — so you can watch the worker from the admin without shell access. It
  records the supervisor start/stop, each spawn/scale decision (backlog, running, limit → workers
  started), per-job claim + `done in Ns` summaries, and failures (with the disable-after-N-errors
  event). Full per-provider detail still lives in the `feed_logs` table (**Admin → Feeds**), and
  worker exceptions still land in `laravel.log`. The file is clearable from the UI and included in
  the downloadable log bundle.

**Upgrade note**
- After `git pull`, restart the worker (`docker compose restart worker`) so the supervisor reloads
  and starts writing its lifecycle lines; per-job lines from worker children appear immediately.

---

## v1.22.11 — Parallel feed workers (Worker Limit) · 2026-07-06

**Added**
- **Configurable Worker Limit** (**Admin → Config → Worker limit**). Run more than one provider
  refresh at a time: a new `feed:supervise` process keeps up to *N* `feed:work` children busy while
  providers are queued and scales the pool back to zero when idle. Default **1** matches the classic
  single-worker behavior; the setting is stored in the settings JSON store and takes effect within a
  few seconds — no restart. Best for parallelising **many** providers refreshing at once (e.g. the
  daily refresh hour); a single large feed is still one job on one worker.

**Internal**
- Feed queue claims already used `SELECT … FOR UPDATE SKIP LOCKED`, so multiple workers never claim
  the same job and each provider writes only its own store. The supervisor owns the liveness
  heartbeat and orphan reclaim, and shuts down gracefully on `SIGTERM` — a child cut off mid-job is
  reset to `queued` and retried, so no work is lost.
- CI: bumped the pinned commit SHAs for the `actions/checkout` and `shivammathur/setup-php` GitHub
  Actions (Dependabot).

**Upgrade note**
- The `worker` container command changed to `php artisan feed:supervise`. After `git pull`, recreate
  it (`docker compose up -d worker`) so it picks up the new command. Cloners get it from the updated
  `docker-compose.yml.example`.

---

## v1.22.10 — Interactive admin recovery & social-account badges · 2026-07-06

**Changed**
- **Admin recovery is now interactive.** `php artisan admin:password` prompts for the email and a
  hidden password (nothing lands on the command line or in shell history), then **creates the admin
  if none exists** (e.g. it was deleted) or **resets** the matching account — re-activating and
  email-verifying it. This replaces the old `admin:sync` command together with the `ADMIN_EMAIL` /
  `ADMIN_PASSWORD` `.env` variables, which are **removed**.

**Security**
- The admin password is no longer kept in plain text in `.env`. Existing installs can delete the
  now-unused `ADMIN_EMAIL` / `ADMIN_PASSWORD` lines — the Environment page no longer lists them, and
  nothing reads them.

**Added**
- **Social-account badges in Admin → Users.** A small **G** (Google) or **F** (Facebook) badge next
  to a user's role marks a linked social identity, so social sign-ins are distinguishable at a glance.

**Fixed**
- The **Continue with Google / Facebook** button text is now white, so it stays readable on the dark
  sign-in and registration pages.

---

## v1.22.9 — Social sign-in (Google & Facebook) · 2026-07-06

**Added**
- **Sign in with Google and Facebook.** Optional OAuth social login (Laravel Socialite) —
  "Continue with Google / Facebook" on the login and registration pages. Accounts are found,
  created, or linked by the provider's verified email; new social users are created already
  email-verified. Requires `php artisan migrate` (adds `social_accounts`, makes `password` nullable).
- **Admin → Social** — configure it without touching `.env`: a per-provider **Enable** toggle,
  Client ID / Secret / Redirect inputs, and on-page setup instructions with the exact callback,
  data-deletion, and privacy URLs to register. Secrets are **encrypted at rest** in the settings
  store and injected into `config('services.*')` at boot.
- **Settings → Connected accounts** — link or disconnect Google/Facebook, and **set a password**
  for social-only accounts so they can also sign in by email (and safely disconnect a provider).
- **Data deletion** — a Facebook data-deletion callback (`/data-deletion/facebook`, required by
  Meta) plus a human-readable, editable **`/data-deletion`** instructions page (Admin → Legal); the
  privacy policy links to it.

**Security**
- Social login re-applies the login guards `Auth::login()` would otherwise bypass: a non-active
  account can't sign in, and a 2FA-enabled account must use password + 2FA.

**Internal**
- The test harness now relocates storage and clears the settings store **before** the app boots, so
  tests can never read or write real production data.

---

## v1.22.8 — Legal pages, email verification & log tooling · 2026-07-06

**Added**
- **Editable legal pages.** Public `/privacy`, `/terms` and `/cookies`, rendered from Markdown and
  editable in **Admin → Legal** (stored in the settings JSON store, with shipped defaults and a
  per-doc "reset to default"). Footer links on the landing and sign-in/registration pages. The
  default privacy policy includes a Google/Facebook sign-in section for the planned social-login
  release. Raw HTML in the source is stripped on render.
- **Email verification by code.** Sign-up email verification now uses a six-digit code (with a
  resend cooldown) instead of a link, plus an admin **Send test email** action on the Environment
  page to check SMTP settings before saving.

**Fixed**
- The Environment page's **Send test email** button no longer disappears when `.env` has no
  `MAIL_PASSWORD` row yet — you configure mail there, so the button is always available.

**Changed**
- The downloadable **log bundle** now also includes rotated siblings (`nginx-access.log.1`,
  `nginx-error.log.2.gz`, …) within the retention window, so a support bundle keeps the full
  recent history even right after a rotation. The viewer already lists every live `*.log`
  (`laravel`, `nginx-access`, `nginx-error`).

---

## v1.22.7 — Playlist reordering fixes & self-healing stores · 2026-07-06

**Fixed**
- **Group reordering now moves the whole group.** `moveGroupToRow` relocates all of a group's
  channels together to the target spot (front of the list for row 1), so a group sent to the top
  actually leads the exported playlist. Replaces the old "largest contiguous run + anchor" logic
  that could leave a group's channels mid-list when the flat order had drifted from the group pane.
- **Manual channel moves are authoritative.** Moving a channel (single or bulk) places it exactly
  where dropped — anywhere in the list, across group boundaries — while keeping its own group
  label. The serve/editor order stays flat on `position_order`; group order never overrides it.

**Added**
- **Self-healing playlist stores.** `Playlist::ensureStoreSeeded()` rebuilds a playlist's channel
  store from its attached providers when the store file is missing (only when missing — an empty
  store may be a deliberate delete-all), wired into the public serve path and the editor. A warning
  is logged when a provider-backed playlist serves zero channels, so a lost/emptied store surfaces
  in **Admin → Logs**.

**Changed**
- Removed the internal hostname from docs, examples and the admin config placeholder,
  replacing it with the generic `guidearr.example.com` and neutral "docker host" wording
  (`README.md`, `build/README.md`, `health/README.md`, `health/heartbeat.sh`,
  `resources/views/admin/config.blade.php`). The live `docker/nginx.conf` already used
  `server_name _;`, so it needed no change.

**Internal**
- The test suite now isolates its storage to a temp dir (`tests/TestCase::setUp()` →
  `useStoragePath`), so running it can never touch real playlist/provider SQLite stores.

---

## v1.22.6 — Automatic nginx log rotation · 2026-06-07

**Added**
- The bundled web server now keeps its own logs bounded automatically: `docker/nginx-logrotate.sh`
  runs inside the `web` container (via the nginx image's `/docker-entrypoint.d/`) and trims
  `nginx-access.log` / `nginx-error.log` to a recent tail once they pass a size cap — checked
  daily, no host cron or logrotate to set up. It runs as root in nginx's container (the logs are
  root-owned) and relies on nginx's `O_APPEND` writes so the in-place trim stays clean.
  Tunable: `NGINX_LOG_MAX_BYTES` (15 MB), `NGINX_LOG_KEEP_BYTES` (5 MB), `NGINX_LOG_INTERVAL` (daily).
  `docker-compose.yml.example` mounts it on the `web` service.

---

## v1.22.5 — Distribution-ready web server & log tooling · 2026-06-07

**Added**
- The bundled nginx now writes its access/error logs into `storage/logs` as
  `nginx-access.log` / `nginx-error.log` (alongside container stdout/stderr), so they
  appear in the **Admin → Logs** tail viewer and in the downloadable log bundle — but
  only when you're running Guidearr's own web server.
- The admin **log bundle** is trimmed to the **last 5 days** of every log (timestamp-aware
  across Laravel, nginx-access and nginx-error formats); `diagnostics.txt` notes the window.

**Changed**
- `docker/nginx.conf` is now distribution-ready: trusts private-range proxies for
  `real_ip` (X-Forwarded-For) so logs and per-IP logic see the true client behind a
  reverse proxy; sends security headers (X-Frame-Options, X-Content-Type-Options,
  X-XSS-Protection, Referrer-Policy, Cache-Control); adds a query-string WAF;
  sets `server_tokens off`; and enlarges fastcgi buffers (clears the
  "buffered to a temporary file" warnings on large branding images).
- Admin **Clear** is disabled/guarded for `nginx-*` logs — nginx holds them open and
  they're rotated on the host, not truncated from the app.

---

## v1.22.4 — Admin: clear a log file · 2026-06-07

**Added**
- **Clear** button on Admin → Logs truncates the selected `storage/logs/*.log` in place
  (keeps the file so logging continues). Path-traversal-guarded, admin-only.

---

## v1.22.3 — Worker resilience & health monitoring · 2026-06-06

**Added**
- `php artisan health:check` — internal probe for DB connectivity, worker liveness,
  stuck queue jobs and refresh staleness. `--format=human|env|json`; exits 1 on any issue.
- `health/heartbeat.sh` — host cron (every 5 min) that runs the probe, checks container
  status and host CPU/memory/disk, **auto-restarts** wedged services, and **emails the
  admin** — throttled to one alert per issue per 4 h, with a single "recovered" note.
- Worker liveness heartbeat written to `storage/app/health/worker.beat` every poll.
- Config: `FEED_LOW_SPEED_LIMIT`/`FEED_LOW_SPEED_TIME`, `HEALTH_WORKER_STALE`,
  `HEALTH_REFRESH_MAX_AGE_HOURS`.

**Changed / Fixed**
- `feed:work` now wraps its loop in `try/catch` with backoff: a transient DB error is a
  logged retry instead of a crash-loop, so a momentary database outage no longer becomes a
  silent multi-hour stall. *(Root cause of the missed scheduled refreshes.)*
- cURL **stall-abort** on Xtream + M3U downloads: a dead upstream is dropped in ~60 s
  instead of holding a worker for the full 20-minute timeout cap.
- `docker-compose.yml`: `db` healthcheck + `depends_on: { db: { condition: service_healthy } }`
  on app/worker/scheduler so the daemons never start ahead of MySQL.
- README rewritten to document the feed/scheduler/worker subsystem, guide enhancement,
  health monitoring and resilient startup (`health/README.md` covers heartbeat setup).

---

## v1.22.2 — Enhance Guide: read fresh channel names · 2026-06-05

**Fixed**
- The guide enhancer now reads the **live channel-list name** (updated in real time),
  overriding the XMLTV `<display-name>` which lags a day — so current/upcoming events
  (e.g. ESPN+ channels) are picked up instead of stale ones.
- Event titles are cut at the human-date marker and have trailing stream IDs stripped
  (`… Johnson 1395` → `… Johnson`).

---

## v1.22.1 — Enhance Guide: keep filler for ended events · 2026-06-05

**Fixed**
- Channels whose only embedded event has already ended keep their `No EVENT Today`
  filler so they stay visible in the guide; only live/upcoming events replace filler.
  (Fixes the blank-guide regression from v1.22.0.) Default synthetic duration raised to 180 min.

---

## v1.22.0 — Enhance Guide: replace filler with real event · 2026-06-05

**Changed**
- Replaced `No EVENT Today` filler rows with the synthesized event for channels that had
  no real programmes. *(Regression: all-ended event channels went blank — fixed in v1.22.1.)*

---

## v1.21.1 — Enhance Guide: richer logs · 2026-06-05

**Changed**
- Feed import logs now report examined / added / enhanced counts.

---

## v1.21.0 — Enhance Guide · 2026-06-05

**Added**
- Per-provider **Enhance Guide** toggle (on by default). Synthesizes EPG programmes for
  event / PPV channels that encode the event in the channel name (parsed as US Eastern)
  but ship no guide of their own.

---

## v1.20.0 — Reverse-proxy aware · 2026-06-05  *(public release)*

**Added / Changed**
- App is reverse-proxy aware out of the box: nginx serves TLS on `:7979` **and** plain
  HTTP on `:8080`, with `TrustProxies` configured for an upstream proxy/HAProxy.
- Corrected the `docker-compose.yml` / `.env` examples.

**Fixed**
- Playlist editor UX: scroll-jump on reorder and the reindex loader-flash.

---

## v1.19.1 — Reorder migration guard · 2026-06-05

**Fixed**
- Made the flat-ordering migration idempotent (safe to re-run without re-numbering).

---

## v1.19.0 — Flat per-channel ordering · 2026-06-05

**Changed**
- Reworked playlist ordering to a single flat per-channel sequence with **group as an
  attribute** rather than the sort key, plus group-move support. Channels now keep a
  stable position independent of their group.

---

## v1.18.0 — Bulk channel move · 2026-06-05

**Added**
- Multi-row **bulk channel move** with shift-range selection in the playlist editor.
