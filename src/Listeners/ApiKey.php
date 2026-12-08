<?php

namespace Webkul\DAM\Listeners;

use Webkul\DAM\Repositories\DirectoryApiKeyPermissionRepository;
use Webkul\DAM\Services\DirectoryPermissionService;

class ApiKey
{
    public function __construct(
        protected DirectoryApiKeyPermissionRepository $permissionRepository,
        protected DirectoryPermissionService $permissionService,
    ) {}

    /**
     * Saves the directory access submitted with the API key form.
     *
     * Grants the editing admin cannot see in the tree are kept, since they could not have been submitted.
     *
     * @param  object|null  $apiKey
     */
    public function syncDirectories($apiKey): void
    {
        if (! $apiKey
            || ! request()->boolean('dam_directory_grants_managed')
            || ! bouncer()->hasPermission('dam.directory')
        ) {
            return;
        }

        $apiKeyId = (int) $apiKey->id;

        $directoryIds = array_map('intval', array_filter((array) request('directories', []), 'is_numeric'));

        if (! $this->permissionService->bypass()) {
            $hiddenIds = array_diff($this->permissionRepository->getGrantedIds($apiKeyId), $this->permissionService->viewableIds());

            $directoryIds = array_merge($directoryIds, $hiddenIds);
        }

        $this->permissionRepository->sync(
            $apiKeyId,
            request()->boolean('dam_all_directories'),
            request()->boolean('dam_inherit_children'),
            array_values($directoryIds),
        );

        $this->permissionService->flush();
    }
}
