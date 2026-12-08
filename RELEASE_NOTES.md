# v1.23.39 — A refresh during an import no longer starts a second import

> **Application code only.** No image rebuild, no database change, no nginx change. `git pull` is
> enough: the code is bind-mounted, and the feed workers pick it up on their next job. See
> **Upgrading** below.

---

## Fixed

### Pressing Refresh during an import started a second, concurrent import

Each provider has a single job in the feed queue. Pressing **Refresh** reset that job to "queued"
even while a worker was still importing it, and so did re-enabling the provider or using
**Run** in Admin → Feeds. A second worker then picked up the same provider, and two imports wrote to
its data at the same time. The visible symptom was a failed run with
`no such table: guide_new`, because the second import removed the table the first was still
loading the TV guide into.

The run that finished last usually left the data correct, but the failure counted against the
provider's error budget (four failures disable a provider).

Now:

- **Refresh, re-enable or Run during an import starts nothing new.** The request joins the run
  already in progress. Refresh replies "Already refreshing — showing the current run." and the
  log window follows that run.
- **A stuck job does not block a provider.** A job that has been "running" for longer than the
  orphan window (60 minutes by default, `guidearr.feed.orphan_minutes`) belongs to a worker that
  died, and it can be queued again as before.
- **Switching a provider off during an import lets that import finish.** Previously the job was
  deleted while the worker carried on, so switching the provider straight back on queued a
  duplicate. If the import then fails, it is not retried, because the provider is now off.
  Switching off a provider whose job is only waiting still cancels the job.
- Credential changes in progress (Xtream username/password, M3U URL) are protected the same way:
  no import starts while one is running.

## Upgrading

```bash
cd Guidearr
git pull
```

Nothing to rebuild or restart. If you are coming from v1.23.37 or earlier, run
`docker compose up -d --build` instead to pick up the v1.23.38 security updates as well.
