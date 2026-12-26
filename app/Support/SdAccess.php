<?php

namespace App\Support;

use App\Models\FeedQueue;
use App\Models\Provider;
use App\Services\CombinedGuide\Builder;
use App\Services\ProviderStore;
use Illuminate\Support\Facades\Log;

/**
 * Schedules Direct is licensed per member for personal use, and Guidearr is not yet an approved
 * Schedules Direct client. Until it is, exactly one user (chosen in Admin → Configuration, none by
 * default) may use the Schedules Direct provider type. Every path checks here: the provider form,
 * create/update/refresh, the worker before each fetch, and EPG serving.
 */
class SdAccess
{
    public const SETTING = 'schedules_direct_user_id';

    public static function userId(): ?int
    {
        $id = (int) Settings::get(self::SETTING, 0);

        return $id > 0 ? $id : null;
    }

    public static function allows(?int $userId): bool
    {
        return $userId !== null && $userId > 0 && $userId === self::userId();
    }

    /**
     * Make $userId the one Schedules Direct user (null = nobody). Everyone else's Schedules Direct
     * providers are disabled and their stored password hash wiped, so nothing fetches or serves for
     * them; they would have to re-enter it if chosen again.
     *
     * @return int providers disabled
     */
    public static function select(?int $userId, ?int $byAdminId = null): int
    {
        $userId = ($userId !== null && $userId > 0) ? $userId : null;
        $before = self::userId();
        Settings::set(self::SETTING, $userId ?? 0);

        $disabled = 0;
        foreach (Provider::where('type', 'schedulesdirect')->get() as $p) {
            if ($p->user_id !== $userId) {
                $p->forceFill(['enabled' => false, 'password' => null, 'last_status' => 'disabled'])->save();
                $disabled++;
            }
        }
        if ($before !== $userId) {
            // Combined guides holding Schedules Direct listings for anyone no longer allowed are
            // rebuilt without them (and serve nothing until then; see PlaylistServeController::epg).
            foreach (Provider::where('type', 'combined')->where('enabled', true)->where('user_id', '!=', $userId ?? 0)->get() as $cg) {
                if (ProviderStore::exists($cg->id)) {
                    $db = (new ProviderStore($cg->id))->pdo();
                    Builder::ensureTables($db);
                    if (Builder::meta($db, 'has_sd') === '1') {
                        FeedQueue::enqueue($cg);
                    }
                }
            }
            Log::info('Schedules Direct user changed', ['from' => $before, 'to' => $userId, 'by_admin' => $byAdminId, 'providers_disabled' => $disabled]);
        }

        return $disabled;
    }
}
