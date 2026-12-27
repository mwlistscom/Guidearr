# v1.23.52 — Free sources are downloaded once and shared

> **No rebuild, migration or recreate needed.** `git pull` is enough.

---

## Added

### Shared downloads of public URLs

Free playlists and guides (iptv-org lists, i.mjh.nz guides, xmltvfr and the like) are often added by many
users. Until now every refresh downloaded its own copy, so a popular free source was asked for the same file
many times a day from your server.

Now a **public URL** is downloaded **at most once every 12 hours**, and every provider using the same URL
in that window gets a copy of that download, whoever owns it. That includes a manual **Refresh**; the update
log says how old the copy is.

- **Public** means an M3U, M3U EPG or Guide XML URL with no credentials in it: no `user:pass@`, no
  `username`, `password`, `token` or `key`-style query values, and not an Xtream `get.php`/`xmltv.php`
  endpoint. Those are always downloaded fresh, as before.
- Each provider still loads the copy into its own store, so playlists, channel ids, URL changes and deletion
  work exactly as before.
- Two refreshes of the same URL at the same moment make one download. A failed download is never shared:
  the next refresh tries again.
- `FEED_SHARED_HOURS` in `.env` changes the window; `0` turns sharing off. Old copies are removed by the
  hourly `feed:purge`.

The cache is keyed on the exact URL, so a user only ever receives the content of a URL they entered
themselves.

The user manual (`/docs`) has a short note on this.
