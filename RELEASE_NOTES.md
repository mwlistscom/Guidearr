# v1.23.45 — Full programme details in the EPG

> **No rebuild needed.** `git pull` is enough; no containers need recreating. Guides pick up the new flags on
> their next refresh.

---

## Added

### Every programme field, not just title and description

Guidearr stored more about each programme than it served. The EPG it hands to players now includes:

- **Episode title** (`sub-title`)
- **Original air date** (`date`)
- **Every category**, such as Sports, Movie or News
- **Programme image**
- **Every episode number** the guide provides: `xmltv_ns`, `onscreen` (S02E05) and `dd_progid`
- **Rating**, such as TV-PG

Players like Emby, Jellyfin and Plex use these for series recordings, season and episode display, the Sports,
Movies, News and Kids filters, artwork and parental controls.

### New, Live and repeat flags

Guidearr now reads and serves the **New**, **Live**, **Premiere**, **Last chance** and **Previously shown** flags
from XMLTV guides. They drive LIVE and NEW badges, and "record new episodes only".

## Changed

- Some providers mark titles with characters like `Inside Edition  ᴺᵉʷ` or `Bengals @ Colts ᴸᶦᵛᵉ`. Those
  markers now come off the title and become the matching flag, so players show their own badge.
- The served EPG is larger, about half as big again (a real 400,000-programme guide went from 99 MB to 146 MB
  before compression). Players ignore anything they don't use.

## Fixed

- Control characters and invalid UTF-8 in a provider's guide text are dropped from the EPG instead of producing
  XML that strict players reject.
- Programme images are only served when they are http(s) links.

## Upgrading

```bash
git pull
```

Fields already stored (episode title, date, rating, one category and one episode number) appear in the EPG
straight away. The flags, extra categories and extra episode numbers appear after each guide's next refresh.
