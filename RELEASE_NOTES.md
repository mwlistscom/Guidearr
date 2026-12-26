# v1.23.50 — Combined guide: built for one provider, group checklists

> **No rebuild needed.** `git pull` is enough; no containers need recreating.

---

## Added

### Built for one provider

A Combined guide is now built for **one of your channel providers** (M3U, Xtream or manual), chosen with
**Built for provider** at the top of its editor. New Combined guides start with your first such provider.

- The guide covers **all** of that provider's channels, not just those in your playlists today, so channels
  you add to a playlist later already have listings.
- Channels from other providers in playlists that use the guide are still included.
- The group lists below come from that provider.

### Group checklists

**Only these groups** (per source) and **Groups never matched** are now checklists of the provider's groups,
with channel counts, instead of free text:

- Nothing ticked means **all groups** for a source, or **none excluded**.
- A saved group the provider no longer has stays listed and flagged, so you can untick it.

### User manual

The documentation page (`/docs`) has a new **Combining guides** section. It also covers the richer guide
fields (episode titles, New/Live flags and so on) and gzipped XMLTV URLs.

## Changed

- A Combined guide also rebuilds when the provider it is built for finishes refreshing.
- Adding a Combined guide needs an M3U, Xtream or manual provider. A Guide XML provider supplies no channels
  to build for.

## Fixed

Blank or mistyped group names in a source's group list could silently match nothing.
