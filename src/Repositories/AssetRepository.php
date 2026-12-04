<?php

namespace Webkul\DAM\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Webkul\Core\Eloquent\Repository;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Services\DirectoryPermissionService;

class AssetRepository extends Repository
{
    protected $assets = [];

    public function model(): string
    {
        return Asset::class;
    }

    public function create(array $data)
    {
        $asset = $this->model->create($data);

        return $asset;
    }

    public function update(array $data, $id, $asset = 'id')
    {
        $asset = $this->find($id);

        $asset->update($data);

        return $asset;
    }

    public function queryBuilder()
    {
        return $this;
    }

    /**
     * Query the given assets, keeping only those in a directory the current admin may open.
     *
     * @param  array<int, int|string>  $ids
     */
    public function visibleQuery(array $ids): Builder
    {
        $query = $this->getModel()->newQuery()->whereIn('id', $ids);

        $permissions = app(DirectoryPermissionService::class);

        if (! $permissions->bypass()) {
            $query->whereHas(
                'directories',
                fn (Builder $directories): Builder => $directories->whereIn('dam_directories.id', $permissions->directlyGrantedIds())
            );
        }

        return $query;
    }
}
