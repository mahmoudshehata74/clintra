<?php

namespace App\Support\Identity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What still blocks the identity rollout (auth_identity_rollout's `status`,
 * owners only), with each device's branch and number and the moment
 * automatic enforcement starts.
 */
final class RolloutStatus
{
    /** Past the automatic deadline, how long auth_identity_rollout waits for members and devices. */
    private const GRACE_HOURS = 168;

    /** @return array<string, mixed> */
    public static function current(): array
    {
        return self::describe(AuthCall::run('auth_identity_rollout', ['action' => 'status']));
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    public static function describe(array $status): array
    {
        $ready = array_column($status['devices'], 'bound', 'id');
        $status['devices'] = DB::table('device')->whereIn('id', array_keys($ready))
            ->orderBy('location_id')->orderBy('series')->orderBy('id')
            ->get(['id', 'location_id', 'series'])->map(fn ($device) => [
                'id' => $device->id,
                'location_id' => $device->location_id,
                'series' => (int) $device->series,
                'bound' => $ready[$device->id],
            ])->all();
        $status['enforce_at'] = self::enforceAt($status);

        return $status;
    }

    /**
     * For the pull: who and which device still block enforcement, and when it
     * starts regardless. Null unless the request runs as an owner.
     *
     * @return array{enforce_at: ?string, members: list<string>, devices: list<array{id: string, location_id: string, series: int}>}|null
     */
    public static function notice(): ?array
    {
        try {
            $status = self::current();
        } catch (AuthCallFailed $e) {
            return $e->sqlState === 'P0001' ? null : throw $e;
        }

        return [
            'enforce_at' => $status['enforce_at'],
            'members' => collect($status['members'])->where('has_username', false)->pluck('id')->values()->all(),
            'devices' => collect($status['devices'])->where('bound', false)
                ->map(fn (array $device) => collect($device)->except('bound')->all())->values()->all(),
        ];
    }

    /** @param  array<string, mixed>  $status */
    private static function enforceAt(array $status): ?string
    {
        if ($status['auto_at'] === null || $status['identity_enforced_at'] !== null
            || in_array('rolloutOwnerMissing', $status['blockers'], true)) {
            return null;
        }

        return Carbon::parse($status['auto_at'])->addHours($status['ready'] ? 0 : self::GRACE_HOURS)->toISOString();
    }
}
