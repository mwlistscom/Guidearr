<?php

namespace App\Http\Controllers;

use App\Models\Playlist;
use App\Models\Provider;
use App\Models\FeedQueue;
use App\Models\FeedLog;
use App\Services\CombinedGuide\Builder as CombinedBuilder;
use App\Services\M3uProviderMigrator;
use App\Services\ProviderStore;
use App\Services\ProviderValidator;
use App\Services\SchedulesDirect\Client as SdClient;
use App\Services\SchedulesDirect\SdException;
use App\Support\SdAccess;
use App\Services\XtreamCredentialMigrator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class ProviderController extends Controller
{
    public function index()
    {
        return view('providers.index');
    }

    /** JSON feed for the Tabulator grid (current user's providers only, no passwords). */
    public function data()
    {
        $rows = Provider::where('user_id', Auth::id())
            ->orderBy('name')
            ->get()
            ->map->toGridArray();

        return response()->json($rows);
    }

    public function store(Request $request, ProviderValidator $validator)
    {
        $v = $this->makeValidator($request);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();
        if ($data['type'] === 'schedulesdirect') {
            return $this->storeSchedulesDirect($data);
        }
        if ($data['type'] === 'combined') {
            return $this->storeCombined($data);
        }

        // Confirm the source actually matches the declared type (skips 'manual').
        if ($data['type'] !== 'manual') {
            $check = $validator->validate($data['type'], $data['url'] ?? null, $data['username'] ?? null, $data['password'] ?? null);
            if (! $check['ok']) {
                return response()->json(['message' => $check['message']], 422);
            }
            if (! empty($check['timeshift'])) {
                $data['timeshift'] = $check['timeshift'];
            }
            $data['last_status']     = 'ok';
            $data['last_refresh_at'] = now();
        }

        $data['user_id']       = Auth::id();
        $data['last_touch_at'] = now();

        $provider = Provider::create($data);

        // Queue the actual download so a worker can populate channels/guide (overlay will tail the log).
        $job = FeedQueue::enqueue($provider);

        return response()->json([
            'id'      => $provider->id,
            'msgid'   => $job->msgid,
            'message' => 'Provider added.',
        ], 201);
    }

    /** Return a single provider for the edit form — includes the decrypted password (owner only). */
    public function show(Provider $provider)
    {
        $this->authorizeOwner($provider);

        return response()->json([
            'id'           => $provider->id,
            'name'         => $provider->name,
            'type'         => $provider->type,
            'url'          => $provider->url,
            'epg_url'      => $provider->epg_url,
            'username'     => $provider->username,
            // Decrypted by the cast, for the owner's form. A Schedules Direct provider stores only a
            // password hash, which is never sent back.
            'password'     => $provider->type === 'schedulesdirect' ? '' : $provider->password,
            'myshift'      => $provider->myshift,
            'refresh_hour' => $provider->refresh_hour,
            'refresh_minute' => $provider->refresh_minute,
            'enabled'      => (bool) $provider->enabled,
            'enhance_guide' => (bool) $provider->enhance_guide,
        ]);
    }

    public function update(Request $request, Provider $provider, ProviderValidator $validator)
    {
        $this->authorizeOwner($provider);

        $v = $this->makeValidator($request);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();
        if ($provider->type === 'schedulesdirect' || $data['type'] === 'schedulesdirect') {
            return $this->updateSchedulesDirect($provider, $data);
        }
        if ($provider->type === 'combined' || $data['type'] === 'combined') {
            abort_unless($provider->type === 'combined' && $data['type'] === 'combined', 422, 'Provider type can’t be changed.');
            $provider->update(['name' => $data['name'], 'enabled' => $data['enabled'] ?? $provider->enabled, 'last_touch_at' => now()]);

            return response()->json(['message' => 'Provider updated.']);
        }

        // Leaving the password blank on edit keeps the existing one.
        if (($data['password'] ?? '') === '' || ! array_key_exists('password', $data)) {
            unset($data['password']);
        }

        // "Auto" (blank) refresh hour on edit -> assign a fresh random 1–3am slot.
        if (array_key_exists('refresh_hour', $data) && empty($data['refresh_hour'])) {
            $data['refresh_hour']   = random_int(1, 3);
            $data['refresh_minute'] = random_int(0, 59);
        }

        if ($data['type'] !== 'manual') {
            $pass  = $data['password'] ?? $provider->password;
            $check = $validator->validate($data['type'], $data['url'] ?? null, $data['username'] ?? null, $pass);
            if (! $check['ok']) {
                return response()->json(['message' => $check['message']], 422);
            }
            if (! empty($check['timeshift'])) {
                $data['timeshift'] = $check['timeshift'];
            }
            $data['last_status']     = 'ok';
            $data['last_refresh_at'] = now();
        }

        $data['last_touch_at'] = now();

        // Changing an Xtream provider's URL/username/password can't just be saved: the
        // channel URLs (which embed the credentials) and every playlist pointer would
        // break. Instead, validate the match and rewrite the stored URLs in place — after
        // the response is sent, streaming progress to the log overlay via the msgid.
        if ($this->isXtreamCredentialChange($provider, $data)) {
            $newUrl  = $data['url'];
            $newUser = $data['username'];
            $newPass = $data['password'] ?? $provider->password;

            // Save everything EXCEPT the credentials now; the migration applies those only
            // if the >=70% channel match passes (so a bad change leaves the provider intact).
            $provider->update(Arr::except($data, ['url', 'username', 'password']));

            $job = FeedQueue::openCredentialMigration($provider);
            FeedLog::write($job->msgid, $provider->id, $provider->user_id, 'info',
                'Login validated. Checking that the new credentials serve the same channels…');

            [$pid, $msgid] = [$provider->id, $job->msgid];
            defer(fn () => app(XtreamCredentialMigrator::class)->run($pid, $newUrl, $newUser, $newPass, $msgid));

            return response()->json(['message' => 'Validating credentials…', 'msgid' => $msgid]);
        }

        // Changing an M3U provider's URL: same idea as Xtream. The signature was already
        // verified above; the migrator confirms it's the SAME provider (>=70% channel match by
        // tvg-id/name) and rewrites the matched channel URLs in place so playlists survive.
        if ($this->isUrlChange($provider, $data, 'm3u')) {
            $newUrl = $data['url'];
            $provider->update(Arr::except($data, ['url'])); // save everything but the URL now

            $job = FeedQueue::openCredentialMigration($provider);
            FeedLog::write($job->msgid, $provider->id, $provider->user_id, 'info',
                'M3U validated. Checking the new URL serves the same channels…');

            [$pid, $msgid] = [$provider->id, $job->msgid];
            defer(fn () => app(M3uProviderMigrator::class)->run($pid, $newUrl, $msgid));

            return response()->json(['message' => 'Validating the new M3U…', 'msgid' => $msgid]);
        }

        // Changing a Guide XML (xmltv) URL: it was already verified as an XML guide above, and
        // guide data has no playlist pointers (reloaded atomically), so just save and refresh.
        if ($this->isUrlChange($provider, $data, 'xmltv')) {
            $provider->update($data);
            $job = FeedQueue::enqueue($provider);

            return response()->json(['message' => 'Guide URL updated — refreshing.', 'msgid' => $job->msgid]);
        }

        $provider->update($data);

        return response()->json(['message' => 'Provider updated.']);
    }

    /** True when this update changes an existing Xtream provider's URL, username, or password. */
    private function isXtreamCredentialChange(Provider $provider, array $data): bool
    {
        return ($data['type'] ?? null) === 'xtream'
            && $provider->type === 'xtream'
            && (
                ($data['url'] ?? null) !== $provider->url
                || ($data['username'] ?? null) !== $provider->username
                || array_key_exists('password', $data) // present only when a non-blank (changed) password was submitted
            );
    }

    /** True when this update changes an existing provider's URL, for a given (unchanged) type. */
    private function isUrlChange(Provider $provider, array $data, string $type): bool
    {
        return ($data['type'] ?? null) === $type
            && $provider->type === $type
            && ($data['url'] ?? null) !== $provider->url;
    }

    /**
     * Preview for the grid's delete confirmation: which playlists this delete would take with it,
     * and which would survive in a changed state. Read-only — the UI refuses to proceed if this
     * fails, so the user is never asked to confirm a delete whose blast radius is unknown.
     */
    public function deleteImpact(Provider $provider)
    {
        $this->authorizeOwner($provider);

        return response()->json([
            'name' => $provider->name,
        ] + $provider->playlistDeleteImpact());
    }

    public function destroy(Provider $provider)
    {
        $this->authorizeOwner($provider);

        $impact = $provider->playlistDeleteImpact();

        DB::transaction(function () use ($provider, $impact) {
            // One at a time, as models, so Playlist::deleting fires and unlinks each SQLite
            // pointer store — a mass delete on the query builder would leave the files orphaned.
            foreach ($impact['deleted'] as $row) {
                Playlist::where('id', $row['id'])->first()?->delete();
            }

            // Survivors must not be left pointing at a provider that no longer exists. There is no
            // FK on either column (playlist_providers.provider_id is a bare indexed column, and
            // guide_provider_id is nullable with no constraint), so nothing cleans these up for us.
            DB::table('playlist_providers')
                ->where('provider_id', $provider->id)
                ->delete();

            Playlist::where('user_id', $provider->user_id)
                ->where('guide_provider_id', $provider->id)
                ->update(['guide_provider_id' => null]);

            $provider->delete();
        });

        return response()->json([
            'message' => 'Provider deleted.',
            'deleted_playlists' => $impact['deleted'],
            'affected_playlists' => $impact['affected'],
        ]);
    }

    /** Inline single-cell edit from the grid (safe text fields only). */
    public function updateCell(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);

        $field = $request->input('field');
        if (! in_array($field, ['name', 'url'], true)) {
            return response()->json(['message' => "Field '{$field}' is not editable inline."], 422);
        }

        $value = $request->input('value');
        if ($field === 'url' && $value === '') {
            $value = null;
        }

        $rules = [
            'name' => ['required', 'string', 'max:128'],
            'url'  => ['nullable', 'string', 'max:1024', 'url'],
        ][$field];

        $v = \Illuminate\Support\Facades\Validator::make(['value' => $value], ['value' => $rules]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }

        $provider->forceFill([$field => $value, 'last_touch_at' => now()])->save();

        return response()->json(['ok' => true]);
    }

    public function toggle(Provider $provider)
    {
        $this->authorizeOwner($provider);
        if (! $provider->enabled) {
            $this->assertSdUsable($provider);
        }
        $provider->forceFill([
            'enabled'       => ! $provider->enabled,
            'last_touch_at' => now(),
        ])->save();

        $msgid = null;
        if ($provider->enabled) {
            $msgid = FeedQueue::enqueue($provider)->msgid;          // re-enable -> re-insert work
        } else {
            // disable -> cancel PENDING work. A run in flight is left to finish: the worker carries
            // on regardless, and deleting its row let a re-enable queue a second, concurrent import.
            // failJob() will not requeue it once the provider is disabled.
            $job = FeedQueue::where('provider_id', $provider->id)->first();
            if ($job && ! $job->isInFlight()) {
                $job->delete();
            }
        }

        return response()->json(['enabled' => (bool) $provider->enabled, 'msgid' => $msgid]);
    }

    /** Re-queue the provider for a background download; returns the msgid to tail. */
    public function refresh(Provider $provider)
    {
        $this->authorizeOwner($provider);
        $this->assertSdUsable($provider);

        $provider->forceFill(['last_touch_at' => now()])->save();
        $job = FeedQueue::enqueue($provider);
        $message = $job->state === 'running' ? 'Already refreshing — showing the current run.' : 'Refresh queued.';

        return response()->json(['msgid' => $job->msgid, 'message' => $message]);
    }

    /** Open the LOG: return the provider's current run msgid + its log lines. */
    public function logs(Provider $provider)
    {
        $this->authorizeOwner($provider);

        $job = $provider->feedQueue;
        if (! $job) {
            return response()->json(['msgid' => null, 'state' => null, 'logs' => []]);
        }

        return response()->json($this->feedPayload($job, 0));
    }

    /** Poll a single run by msgid (owner-scoped); returns state + new log lines since ?since. */
    public function feed(Request $request, string $msgid)
    {
        $job = FeedQueue::where('msgid', $msgid)->first();
        abort_unless($job && $job->user_id === Auth::id(), 403);

        return response()->json($this->feedPayload($job, (int) $request->query('since', 0)));
    }

    private function feedPayload(FeedQueue $job, int $since): array
    {
        $lines = FeedLog::where('msgid', $job->msgid)
            ->where('id', '>', $since)
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->map(fn (FeedLog $l) => [
                'id'      => $l->id,
                'level'   => $l->level,
                'message' => $l->message,
                'at'      => optional($l->created_at)->format('Y-m-d H:i:s'),
            ]);

        return [
            'msgid'     => $job->msgid,
            'state'     => $job->state,
            'processor' => $job->processor,
            'elapsed'   => $job->elapsed,
            'done'      => in_array($job->state, ['done', 'error'], true),
            'logs'      => $lines,
        ];
    }

    /** Browse one provider's ingested channels (owner only). Tabulator remote-pagination shape. */
    public function channels(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);

        $size   = min(200, max(10, (int) $request->query('size', 50)));
        $page   = max(1, (int) $request->query('page', 1));
        $search = $request->query('search');
        $group  = $request->query('group');

        try {
            if (! ProviderStore::exists($provider->id)) {
                return response()->json(['last_page' => 1, 'total' => 0, 'data' => []]);
            }
            $store = new ProviderStore($provider->id);
            $total = $store->channelCount($search, $group);
            $rows  = $store->channels($size, ($page - 1) * $size, $search, $group);

            return response()->json([
                'last_page' => max(1, (int) ceil($total / $size)),
                'total'     => $total,
                'data'      => $rows,
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['last_page' => 1, 'total' => 0, 'data' => [], 'error' => $e->getMessage()]);
        }
    }

    public function guideChannels(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);
        $size   = min(200, max(10, (int) $request->query('size', 50)));
        $page   = max(1, (int) $request->query('page', 1));
        $search = $request->query('search');
        if (! ProviderStore::exists($provider->id)) {
            return response()->json(['last_page' => 1, 'total' => 0, 'data' => []]);
        }
        $store = new ProviderStore($provider->id);
        $total = $store->guideChannelCount($search);
        $rows  = $store->guideChannelsPage($size, ($page - 1) * $size, $search);

        return response()->json(['last_page' => max(1, (int) ceil($total / $size)), 'total' => $total, 'data' => $rows]);
    }

    public function guideProgrammes(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);
        $tvg = (string) $request->query('tvg_id', '');
        if ($tvg === '' || ! ProviderStore::exists($provider->id)) {
            return response()->json(['programmes' => []]);
        }
        $from = now()->timestamp - 6 * 3600;
        $rows = (new ProviderStore($provider->id))->guideProgrammesFor($tvg, $from, 300);

        return response()->json(['programmes' => $rows]);
    }

    public function updateChannel(Request $request, Provider $provider, int $channel)
    {
        $this->authorizeOwner($provider);
        if (! ProviderStore::exists($provider->id)) {
            return response()->json(['message' => 'No channel store for this provider.'], 404);
        }
        $field = (string) $request->input('field');
        $ok    = (new ProviderStore($provider->id))->updateChannel($channel, $field, (string) $request->input('value'));

        return $ok
            ? response()->json(['ok' => true])
            : response()->json(['message' => "Field '{$field}' is not editable."], 422);
    }

    public function deleteChannel(Provider $provider, int $channel)
    {
        $this->authorizeOwner($provider);
        if (ProviderStore::exists($provider->id)) {
            (new ProviderStore($provider->id))->deleteChannel($channel);
        }

        return response()->json(['ok' => true]);
    }

    /** List a provider's groups (owner only) — powers the right pane and the Group dropdown. */
    public function groups(Provider $provider)
    {
        $this->authorizeOwner($provider);

        try {
            $groups = ProviderStore::exists($provider->id) ? (new ProviderStore($provider->id))->groups() : [];
            return response()->json(['groups' => $groups]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['groups' => [], 'error' => $e->getMessage()]);
        }
    }

    /** Add a manual group to a provider's store (owner only). */
    public function addGroup(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'group_title' => 'required|string|max:300',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }

        try {
            $id = (new ProviderStore($provider->id))->addGroup($v->validated()['group_title']);
            return response()->json(['ok' => true, 'id' => $id]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /** Add a manual channel to a provider's store (owner only). Marked 'user' so refreshes keep it. */
    public function addChannel(Request $request, Provider $provider)
    {
        $this->authorizeOwner($provider);

        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'name'  => 'required|string|max:300',
            'url'   => 'required|string|max:2000',
            'group' => 'nullable|string|max:300',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }

        try {
            $data = $v->validated();
            $id   = (new ProviderStore($provider->id))->addChannel([
                'name'  => $data['name'],
                'url'   => $data['url'],
                'group' => $data['group'] ?? '[Dummy]',
            ]);

            return response()->json(['ok' => true, 'id' => $id]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    private function makeValidator(Request $request): \Illuminate\Validation\Validator
    {
        $manual = $request->input('type') === 'manual';
        $xtream = $request->input('type') === 'xtream';
        $sd = $request->input('type') === 'schedulesdirect';
        $combined = $request->input('type') === 'combined';

        return \Illuminate\Support\Facades\Validator::make($request->all(), [
            'name'         => ['required', 'string', 'max:128'],
            'type'         => ['required', Rule::in(Provider::TYPES)],
            'url'          => [$manual || $sd || $combined ? 'nullable' : 'required', 'nullable', 'string', 'max:1024', 'url'],
            'epg_url'      => ['nullable', 'string', 'max:1024', 'url'],
            'username'     => [$xtream || $sd ? 'required' : 'nullable', 'nullable', 'string', 'max:255'],
            'password'     => [$xtream ? 'required' : 'nullable', 'nullable', 'string', 'max:255'],
            'myshift'      => ['nullable', 'integer', 'between:-23,23'],
            'refresh_hour' => ['nullable', 'integer', 'between:0,23'],
            'enabled'      => ['nullable', 'boolean'],
            'enhance_guide' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * Schedules Direct: only the one user chosen in Admin → Configuration, one account each. The
     * password is kept only as the SHA-1 hash the Schedules Direct API takes (still encrypted at rest),
     * and the login is tried exactly once: Schedules Direct locks accounts after repeated failures.
     */
    /**
     * A Combined guide builds a playlist guide from the user's other providers, so it needs at least
     * one of them first. It downloads nothing itself; sources are chosen in its editor.
     */
    private function storeCombined(array $data)
    {
        // Built for one of the user's channel providers (changeable in its editor); the first by name.
        $base = Provider::where('user_id', Auth::id())->whereIn('type', CombinedBuilder::BASE_TYPES)->orderBy('name')->first();
        if (! $base) {
            return response()->json(['message' => 'Add an M3U, Xtream or manual provider first: a Combined guide is built for one of them.'], 422);
        }
        $provider = Provider::create([
            'user_id' => Auth::id(), 'name' => $data['name'], 'type' => 'combined', 'url' => null,
            'enabled' => $data['enabled'] ?? true, 'enhance_guide' => false, 'refresh_hour' => $data['refresh_hour'] ?? null,
            'last_status' => 'ok', 'last_refresh_at' => now(), 'last_touch_at' => now(),
        ]);

        $db = (new ProviderStore($provider->id))->pdo();
        CombinedBuilder::ensureTables($db);
        CombinedBuilder::setMeta($db, 'base_provider_id', (string) $base->id);

        return response()->json(['id' => $provider->id, 'message' => "Combined guide added for '{$base->name}'. Open it to choose its sources."], 201);
    }

    private function storeSchedulesDirect(array $data)
    {
        abort_unless(SdAccess::allows(Auth::id()), 403, 'Schedules Direct is not enabled for this account.');
        if (Provider::where('user_id', Auth::id())->where('type', 'schedulesdirect')->exists()) {
            return response()->json(['message' => 'You already have a Schedules Direct provider.'], 422);
        }
        if (($data['password'] ?? '') === '') {
            return response()->json(['message' => 'Enter your Schedules Direct password.'], 422);
        }
        $hash = sha1((string) $data['password']);
        if ($err = $this->sdLoginError((string) $data['username'], $hash)) {
            return response()->json(['message' => $err], 422);
        }
        $provider = Provider::create([
            'user_id' => Auth::id(), 'name' => $data['name'], 'type' => 'schedulesdirect', 'url' => null,
            'username' => $data['username'], 'password' => $hash, 'enabled' => $data['enabled'] ?? true,
            'enhance_guide' => false, 'refresh_hour' => $data['refresh_hour'] ?? null,
            'last_status' => 'ok', 'last_refresh_at' => now(), 'last_touch_at' => now(),
        ]);
        $job = FeedQueue::enqueue($provider);

        return response()->json(['id' => $provider->id, 'msgid' => $job->msgid, 'message' => 'Provider added.'], 201);
    }

    private function updateSchedulesDirect(Provider $provider, array $data)
    {
        abort_unless($provider->type === 'schedulesdirect' && ($data['type'] ?? '') === 'schedulesdirect', 422, 'Provider type can’t be changed.');
        abort_unless(SdAccess::allows(Auth::id()), 403, 'Schedules Direct is not enabled for this account.');
        $hash = ($data['password'] ?? '') !== '' ? sha1((string) $data['password']) : (string) $provider->password;
        $credsChanged = $data['username'] !== $provider->username || $hash !== (string) $provider->password;
        if ($hash === '') {
            return response()->json(['message' => 'Enter your Schedules Direct password.'], 422);
        }
        if ($credsChanged && ($err = $this->sdLoginError((string) $data['username'], $hash))) {
            return response()->json(['message' => $err], 422);
        }
        $refresh = $data['refresh_hour'] ?? null;
        $provider->update([
            'name' => $data['name'], 'username' => $data['username'], 'password' => $hash,
            'enabled' => $data['enabled'] ?? $provider->enabled, 'refresh_hour' => $refresh ?: random_int(1, 3),
            'last_touch_at' => now(),
        ]);
        if ($credsChanged) {
            $job = FeedQueue::enqueue($provider);

            return response()->json(['message' => 'Login OK — refreshing.', 'msgid' => $job->msgid]);
        }

        return response()->json(['message' => 'Provider updated.']);
    }

    /** A Schedules Direct provider may only run for the chosen user, and only with a stored password. */
    private function assertSdUsable(Provider $provider): void
    {
        if ($provider->type !== 'schedulesdirect') {
            return;
        }
        abort_unless(SdAccess::allows($provider->user_id), 403, 'Schedules Direct is not enabled for this account.');
        abort_if((string) $provider->password === '', 422, 'Re-enter your Schedules Direct password (Edit) first.');
    }

    private function sdLoginError(string $username, string $hash): ?string
    {
        // A handful of login tests per user per hour: each one reaches Schedules Direct, and
        // repeated failures there lock the member's account.
        $key = 'sd-login:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return 'Too many Schedules Direct login attempts; try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.';
        }
        RateLimiter::hit($key, 3600);
        try {
            (new SdClient($username, $hash))->login();

            return null;
        } catch (SdException $e) {
            return $e->getMessage();
        }
    }

    private function authorizeOwner(Provider $provider): void
    {
        abort_unless($provider->user_id === Auth::id(), 403);
    }
}
