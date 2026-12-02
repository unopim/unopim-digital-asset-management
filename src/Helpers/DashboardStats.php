<?php

declare(strict_types=1);

namespace Webkul\DAM\Helpers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardStats
{
    protected const CACHE_TTL = 300;

    protected const CACHE_KEY = 'dam.dashboard.stats.v5';

    protected const TYPES = ['image', 'video', 'audio', 'document'];

    /**
     * Forget the cached numbers once the current transaction commits (or now,
     * outside one), so a dashboard load mid-transaction cannot re-cache old data.
     */
    public static function invalidate(): void
    {
        DB::afterCommit(static fn () => Cache::forget(self::CACHE_KEY));
    }

    /**
     * @return array{
     *     totals: array<string, int>,
     *     types: array<int, array{type: string, count: int, size: int}>,
     *     health: array{unused: int, linked: int, untagged: int, active_shares: int}
     * }
     */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function (): array {
            $byType = DB::table('dam_assets')
                ->select('file_type', DB::raw('COUNT(*) as count'), DB::raw('COALESCE(SUM(file_size), 0) as size'))
                ->groupBy('file_type')
                ->get()
                ->keyBy('file_type');

            $totals = [
                'assets'    => (int) DB::table('dam_assets')->count(),
                'storage'   => (int) DB::table('dam_assets')->sum('file_size'),
                'added_30d' => (int) DB::table('dam_assets')->where('created_at', '>=', now()->subDays(30))->count(),
            ];

            $types = array_map(fn (string $type): array => [
                'type'  => $type,
                'count' => (int) ($byType[$type]->count ?? 0),
                'size'  => (int) ($byType[$type]->size ?? 0),
            ], self::TYPES);

            $health = $this->health($totals['assets']);

            return compact('totals', 'types', 'health');
        });
    }

    /**
     * Library housekeeping counts: assets no product or category uses,
     * assets without tags, and share links that still open.
     *
     * @return array{unused: int, linked: int, untagged: int, active_shares: int}
     */
    protected function health(int $totalAssets): array
    {
        $unused = DB::table('dam_assets')
            ->whereNotExists(function ($sub): void {
                $sub->select(DB::raw(1))
                    ->from('dam_asset_resource_mappings')
                    ->whereColumn('dam_asset_resource_mappings.dam_asset_id', 'dam_assets.id');
            })
            ->count();

        $untagged = DB::table('dam_assets')
            ->whereNotExists(function ($sub): void {
                $sub->select(DB::raw(1))
                    ->from('dam_asset_tag')
                    ->whereColumn('dam_asset_tag.asset_id', 'dam_assets.id');
            })
            ->count();

        $activeShares = Schema::hasTable('dam_shares')
            ? DB::table('dam_shares')
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count()
            : 0;

        return [
            'unused'        => $unused,
            'linked'        => $totalAssets - $unused,
            'untagged'      => (int) $untagged,
            'active_shares' => (int) $activeShares,
        ];
    }

    public static function humanBytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max(0.0, (float) $bytes);

        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        $value = $bytes / (1024 ** $power);

        return round($value, $power === 0 ? 0 : 1).' '.$units[$power];
    }
}
