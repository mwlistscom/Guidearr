# v1.23.44 — Guide imports can no longer exhaust the disk or memory

> **Rebuild needed.** Run `git pull && docker compose up -d --build`, then `docker compose exec web nginx -s reload`.
> The code fixes arrive with `git pull` alone, but the new memory ceilings only apply once the containers are
> recreated, and the pki-framework update only once the image is rebuilt. Skip the nginx reload and every page
> answers 502 until it happens (the app container gets a new address).

---

## Security

Guide URLs are chosen by users, so a guide file is attacker-controlled. Any signed-up user could add a provider
whose guide would take the server down. This release puts a ceiling on every step of a guide import.

### Gzip bombs could fill the disk

Compressed guides (`.xml.gz` EPG URLs, XMLTV providers, Xtream panels that serve a raw gzip file) were decompressed
with no limit on the output. The download itself was capped at about 1.2 GB, but a gzip file a few megabytes long
can expand to hundreds of gigabytes. The disk would fill, and MySQL, the logs and every playlist store with it.

Decompression now stops at **`GUIDE_MAX_BYTES`** (default about 1.2 GB). The import reports the guide as too large
and keeps the guide it already had.

### One oversized XML element could exhaust memory

The parser expanded each `<channel>` and `<programme>` element whole. That memory is allocated by libxml, outside
PHP's `memory_limit`, so a 16 MB file containing one element with millions of children could use all of the host's
memory. In testing, the old parser was killed for running out of memory in a 400 MB container on exactly that file;
the new one parsed it in 51 MB.

Elements are now read node by node, keeping only the fields Guidearr stores:

- an element with more than 2,000 nodes is skipped, and parsing carries on with the next one;
- each text field keeps at most 64 KB;
- the parser refuses compressed input instead of letting libxml inflate it without limit.

On a normal guide, the output is identical to the old parser's, and it is about 25% faster.

### Xtream responses are capped

- The login check in the add and edit provider forms read the panel's whole answer inside a web request. It now
  stops at 1 MB (a real answer is a few KB).
- Xtream API responses during a refresh are capped at **`FEED_API_MAX_BYTES`** (128 MB). That is below PHP's 256 MB
  limit, so an oversized response fails with a clear message instead of a fatal error.

### spomky-labs/pki-framework 1.6.4 → 1.6.5

Certificate-chain fixes. They can't be reached in Guidearr, which only accepts passkeys with "none" attestation.

## Added

- **"Signed in" box** on the admin Status page, next to Users: the number of distinct users with a live session.

## Changed

- **Memory ceilings** for the `app`, `worker` and `scheduler` containers (1.5 GB, 1.5 GB and 1 GB). If anything gets
  past PHP's own limit, the kernel kills that process inside its container, and Docker restarts it, instead of the
  whole host running out of memory and hanging. Raise them in `.env` with `APP_MEM_LIMIT`, `WORKER_MEM_LIMIT` and
  `SCHEDULER_MEM_LIMIT` if a very large provider needs more.
- Programmes more than **`GUIDE_MAX_DAYS`** (14) days ahead are no longer stored. Some providers list placeholder
  entries a year out, which only made the guide tables bigger.

## Fixed

- When an Xtream panel returns something other than XMLTV for its guide (an HTML error page, for example), the
  import now says so and keeps the stored guide, as the M3U guide path already did.

## Upgrading

```bash
git pull
docker compose up -d --build
docker compose exec web nginx -s reload
```
