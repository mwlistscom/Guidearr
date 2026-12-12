# v1.23.41 — M3U refreshes no longer leave their download behind

> **Application code only.** No image rebuild, no database change, no nginx change. `git pull` is
> enough: the code is bind-mounted, and the feed workers pick it up on their next job. See
> **Upgrading** below.

---

## Fixed

### Leftover M3U downloads could fill the disk

An M3U provider refresh first downloads the whole playlist into `storage/app/feeds/`
(`dl_<provider>_<id>.m3u`), then reads it into the provider's store. The download was deleted only
when the import finished normally. If the download or the parsing failed with an error, or the
worker was stopped partway through, the file was left behind and nothing ever removed it. Large
provider lists can be hundreds of megabytes; one install found a 587 MB file left behind three months earlier,
for a provider that had since been deleted.

Now:

- **The download is deleted whenever the import ends**, whether it succeeded or failed.
- **The hourly "Purge deleted-account stores" task also removes leftover downloads** that nothing
  has written to for 24 hours. That covers a worker that was killed mid-import (a container
  restart, for example). It goes by modification time, so a download still in progress is never
  touched, and the provider data files next to it are never matched. Run it by hand from
  Admin → Maintenance, or `php artisan feed:purge`; `--stale-downloads=0` turns the sweep off.

If your install has been running for a while, it is worth a look: `ls -lh storage/app/feeds/dl_*`.
The first hourly run after upgrading deletes any file there older than a day.

## Upgrading

```bash
cd Guidearr
git pull
```

Nothing to rebuild or restart. If you are coming from v1.23.39 or earlier, follow the
[v1.23.40 notes](https://github.com/mwlistscom/Guidearr/releases/tag/v1.23.40) instead: it needs
`docker compose up -d --build` and a recreate of the `web` container for the nginx and Fortify security updates.
