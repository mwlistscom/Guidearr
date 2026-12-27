# v1.23.51 — Guide rebuilds requested mid-build are no longer lost

> **Run `php artisan migrate` after pulling** (`docker compose exec app php artisan migrate --force`). It adds
> one column to `feed_queue`. No image rebuild or container recreate is needed. Without the migration
> nothing breaks; the fix just stays off until you run it.

---

## Fixed

### Combined and Schedules Direct guides no longer miss new data

A Combined or Schedules Direct guide rebuilds when one of its sources finishes refreshing. If that happened
**while the guide was already building**, the request was dropped, because a run in progress is never
restarted. The guide then went without the new listings until the next night's refresh.

The request is now remembered, and the guide builds once more as soon as the current run ends:

- Several requests during one run make **one** extra build.
- Nothing extra runs after a **failed** run (its retry rebuilds anyway) or for a provider **disabled** in the
  meantime.
- **M3U, Xtream and Guide XML providers are unchanged.** A second click during their download still never
  starts a second download, so providers are never fetched twice.
