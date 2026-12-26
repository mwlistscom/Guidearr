# v1.23.48 — Schedules Direct: fresher fallback listings, matches page fixes

> **No rebuild needed.** `git pull` is enough; no containers need recreating.

---

## Added

### The Schedules Direct guide follows your providers' refreshes

Channels without a Schedules Direct match take their listings from their own provider's guide. Until now those
listings were copied only during the Schedules Direct guide's nightly run, so a provider that refreshed later
in the night left them a day behind. Now the guide is rebuilt whenever one of those providers finishes
refreshing. The rebuild uses Schedules Direct data already downloaded and sends **no request** to Schedules
Direct.

## Changed

Changes on the matches page (**Set**, **Own guide**, **Auto**, excluded groups) now queue a re-check straight
away, so the guide shows them within a minute. Several quick changes collapse into one run.

## Fixed

- **Auto** appeared to do nothing: the row kept showing the manual choice until the page was reloaded.
- Going back to the matches page without a full reload added a duplicate click handler each time, so a single
  click could send the same change several times.
