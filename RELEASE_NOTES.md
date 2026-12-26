# v1.23.49 — Combined guides

> **No rebuild needed.** `git pull` is enough; no containers need recreating.

---

## Added

### Combined guide: one playlist guide from several sources

A new provider type, **Combined guide**, builds a playlist's guide from your other providers:

1. **Sources, in your order:** Guide XML providers such as Samsung TV Plus, Pluto, Roku or xmltvfr.fr, and
   Schedules Direct for the user allowed to use it. Each channel takes its listings from the first source that
   matches it, by tvg-id or by channel name.
2. **Everything else** keeps its own provider's guide, so a Combined guide never has fewer listings than the
   playlist had.

Add your sources as Guide XML providers first, then add a **Combined guide** provider. (You need at least one
provider before you can add one.) Set the Combined guide as the playlist's guide, and open it to choose the
sources.

### The editor

- **Sources:** reorder them, and limit any source to some groups or to channel names starting with a prefix.
  For example, a French guide only for channels named `FR…`. Choose whether it matches by tvg-id as well as by
  name.
- **Excluded groups** always keep their own guide (local channels, say).
- **Every channel** shows where its listings come from and how it matched. Pin a source channel or station,
  keep the channel on its own guide, or put it back to automatic. Manual choices survive every rebuild.
- **Summary blocks** at the top filter the list when clicked. The Schedules Direct matches page gets the same.

Every change rebuilds the guide from data already downloaded, within a minute.

## Changed

- A Combined guide rebuilds whenever one of its sources, or a provider its channels fall back on, finishes
  refreshing.
- Schedules Direct is still contacted at most once a day. A station newly chosen in a Combined guide is fetched
  once, then joins the daily cycle.

## Fixed

**Gzipped guide URLs** (`.xml.gz`) were rejected when adding a Guide XML provider ("did not look like an XMLTV
guide"), although Guidearr imports them fine. Large free guides such as xmltvfr.fr are only offered gzipped.

## Security

A Combined guide that holds Schedules Direct listings is served only while its owner is the chosen Schedules
Direct user. Choosing someone else rebuilds it without them, and nothing is served until that rebuild runs.
