<?php

declare(strict_types=1);

namespace Webkul\DAM\Helpers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardStats
{
    protected const CACHE_TTL = 300;

    protected const CACHE_KEY = 'dam.dashboard.stats';

    protected const GENERATION_KEY = 'dam.dashboard.stats.generation';

    protected const TYPES = ['image', 'video', 'audio', 'document'];

    protected const DONUT_CENTER = 80;

    protected const DONUT_RADIUS = 68;

    protected const MAX_ARC_SHARE = 0.9999;

    /**
     * Move the cache to a new generation once the current transaction commits (or now,
     * outside one). A rebuild that started before the write stores its numbers under the
     * old generation, which is never read again, so it cannot overwrite fresh data.
     */
    public static function invalidate(): void
    {
        DB::afterCommit(static function (): void {
            if (Cache::increment(self::GENERATION_KEY) === false) {
                Cache::forever(self::GENERATION_KEY, 1);
            }
        });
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
        $key = self::CACHE_KEY.'.'.(int) Cache::get(self::GENERATION_KEY, 0);

        return Cache::remember($key, self::CACHE_TTL, function (): array {
            $byType = DB::table('dam_assets')
                ->select('file_type', DB::raw('COUNT(*) as count'), DB::raw('COALESCE(SUM(file_size), 0) as size'))
                ->groupBy('file_type')
                ->get()
                ->keyBy('file_type');

            $totals = [
                'assets'    => (int) $byType->sum('count'),
                'storage'   => (int) $byType->sum('size'),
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

    /**
     * Donut chart slices for the asset types that have assets.
     *
     * @param  array<int, array{type: string, count: int, size: int}>  $types
     * @return array<int, array{type: string, count: int, size: int, percent: int, path: string}>
     */
    public function typeSlices(array $types, int $total): array
    {
        $slices = [];
        $offset = 0.0;

        foreach ($types as $type) {
            if ($type['count'] === 0) {
                continue;
            }

            $share = $type['count'] / $total;

            $slices[] = [
                ...$type,
                'percent' => (int) round($share * 100),
                'path'    => $this->arcPath($offset, $share),
            ];

            $offset += $share;
        }

        return $slices;
    }

    /**
     * SVG arc path, clockwise from the top of the donut. Both values are fractions of the
     * full circle. A whole circle stops just short, as SVG draws nothing when an arc ends
     * where it starts.
     */
    protected function arcPath(float $offset, float $share): string
    {
        [$startX, $startY] = $this->donutPoint($offset);
        [$endX, $endY] = $this->donutPoint($offset + min($share, self::MAX_ARC_SHARE));

        return sprintf(
            'M %.3F %.3F A %d %d 0 %d 1 %.3F %.3F',
            $startX,
            $startY,
            self::DONUT_RADIUS,
            self::DONUT_RADIUS,
            $share > 0.5 ? 1 : 0,
            $endX,
            $endY,
        );
    }

    /**
     * @return array{0: float, 1: float}
     */
    protected function donutPoint(float $fraction): array
    {
        $angle = 2 * M_PI * $fraction;

        return [
            self::DONUT_CENTER + self::DONUT_RADIUS * sin($angle),
            self::DONUT_CENTER - self::DONUT_RADIUS * cos($angle),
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
