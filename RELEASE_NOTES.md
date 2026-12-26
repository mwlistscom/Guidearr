# v1.23.47 — Schedules Direct: one download a day

> **No rebuild needed.** `git pull` is enough; no containers need recreating.

---

## Changed

### Schedules Direct is contacted at most once a day

Guidearr now downloads from Schedules Direct **at most once per day per account**, at the provider's daily
refresh time. Clicking **Refresh**, **Re-check matches** or re-enabling the provider in between sends no
request to Schedules Direct. Instead it re-matches the playlist and rebuilds the guide from the data already
downloaded, so manual match changes still apply at once. The provider log says when the next download is
allowed.

These still download straight away:

- the first refresh of a new Schedules Direct provider;
- a refresh after the account (username) changes.

A failed download doesn't use up the day. Its retries are limited by the usual backoff (1, 5, then 15
minutes) and the provider is disabled after 4 errors.

## Fixed

Repeated clicks on Refresh or Re-check could each send a full round of requests to Schedules Direct.

## Security

Login tests from the provider form are limited to **five per user per hour**. Schedules Direct locks accounts
after repeated failed logins, so a mistyped password can no longer be retried into a lockout.
