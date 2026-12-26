# v1.23.46 — Schedules Direct guides (one user, admin-chosen)

> **No rebuild needed.** `git pull` is enough; no containers need recreating. Schedules Direct stays **off**
> until an admin chooses a user under Admin → Configuration.

---

## Added

### Schedules Direct as a guide provider

[Schedules Direct](https://www.schedulesdirect.org/) is a paid, member-supported listings service for North
America and the UK. A member can now add their account as a provider and use it as a playlist's guide:

1. **Admin → Configuration → Schedules Direct:** choose the user allowed to use it.
2. That user adds a provider of type **Schedules Direct** with their account username and password.
3. They set it as the playlist's **guide** and refresh.

Guidearr matches the playlist's channels to the stations in the account's lineups (manage lineups on the
Schedules Direct website). Matched channels get Schedules Direct listings, with episode titles, season and
episode numbers, genres, air dates, ratings and New / Live / Premiere / Previously-shown flags. **Every other
channel keeps its own provider's guide**, so switching never loses listings.

### One user at a time

Guidearr is not yet an approved Schedules Direct client, so the feature is off until an admin picks a user, and
only one user can use it. Choosing someone else, or nobody, disables every other Schedules Direct provider,
deletes its stored password, and stops serving its listings.

### Matches page

Open the Schedules Direct provider to see every channel, the station it got and how:

- **callsign** or **exact** name: confident.
- **review**: a close name (shown with its score). Worth a glance.
- **manual**: your choice. Pin a station, keep the channel on its own guide, or put it back to automatic.
  Manual choices survive every re-check.

Groups can be excluded from matching, for example local channels you would rather keep on your provider's
guide. **Re-check matches** runs matching on demand; it also runs on every refresh.

## Changed

Only changed data is downloaded: lineups when Schedules Direct reports a change, schedules whose checksum
changed, and new or changed programmes. Requests are batched and capped:

| Setting | Default | |
|---|---|---|
| `SD_DAYS` | 7 | days of listings (1–14) |
| `SD_MAX_STATIONS` | 3000 | most stations fetched for one account |

## Security

- The password is stored only as the SHA-1 hash Schedules Direct's API takes, encrypted at rest, and never sent
  back to the browser.
- A refused login disables the provider immediately and is **never retried**: Schedules Direct locks accounts
  after repeated failed logins. Fix the password under Edit, then re-enable.
- Guidearr identifies itself to Schedules Direct as Guidearr.
