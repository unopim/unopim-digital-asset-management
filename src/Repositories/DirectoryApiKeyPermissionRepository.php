<?php

namespace Webkul\DAM\Repositories;

use Illuminate\Support\Facades\DB;

class DirectoryApiKeyPermissionRepository
{
    protected string $table = 'dam_directory_api_key';

    protected string $settingsTable = 'dam_api_key_settings';

    /**
     * A key without saved settings is not limited to any directory.
     *
     * @return array{all_directories: bool, inherit_children: bool}
     */
    public function getSettings(int $apiKeyId): array
    {
        $settings = DB::table($this->settingsTable)->where('api_key_id', $apiKeyId)->first();

        return [
            'all_directories'  => (bool) ($settings->all_directories ?? true),
            'inherit_children' => (bool) ($settings->inherit_children ?? false),
        ];
    }

    /**
     * @return array<int, int>
     */
    public function getGrantedIds(int $apiKeyId): array
    {
        return DB::table($this->table)
            ->where('api_key_id', $apiKeyId)
            ->pluck('directory_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function addDirectory(int $apiKeyId, int $directoryId): void
    {
        DB::table($this->table)->insertOrIgnore([
            'directory_id' => $directoryId,
            'api_key_id'   => $apiKeyId,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    /**
     * Replaces the directory access of a key; an empty list without "all directories" grants nothing.
     *
     * @param  array<int, int>  $directoryIds
     */
    public function sync(int $apiKeyId, bool $allDirectories, bool $inheritChildren, array $directoryIds): void
    {
        $directoryIds = $this->existingIds($directoryIds, $inheritChildren);

        DB::transaction(function () use ($apiKeyId, $allDirectories, $inheritChildren, $directoryIds) {
            $now = now();

            DB::table($this->settingsTable)->upsert([[
                'api_key_id'       => $apiKeyId,
                'all_directories'  => $allDirectories,
                'inherit_children' => $inheritChildren,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]], ['api_key_id'], ['all_directories', 'inherit_children', 'updated_at']);

            DB::table($this->table)->where('api_key_id', $apiKeyId)->delete();

            foreach (array_chunk($directoryIds, 500) as $chunk) {
                DB::table($this->table)->insert(array_map(fn (int $id) => [
                    'directory_id' => $id,
                    'api_key_id'   => $apiKeyId,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ], $chunk));
            }
        });
    }

    /**
     * Drops unknown ids and, when children are inherited, ids already covered by a selected ancestor.
     *
     * @param  array<int, int>  $directoryIds
     * @return array<int, int>
     */
    protected function existingIds(array $directoryIds, bool $topmostOnly): array
    {
        $directories = collect(array_chunk(array_unique($directoryIds), 1000))
            ->flatMap(fn (array $chunk) => DB::table('dam_directories')->whereIn('id', $chunk)->get(['id', '_lft', '_rgt']))
            ->sortBy('_lft');

        $ids = [];
        $coveredUntil = 0;

        foreach ($directories as $directory) {
            if ($topmostOnly && (int) $directory->_rgt < $coveredUntil) {
                continue;
            }

            $ids[] = (int) $directory->id;
            $coveredUntil = max($coveredUntil, (int) $directory->_rgt);
        }

        return $ids;
    }
}
