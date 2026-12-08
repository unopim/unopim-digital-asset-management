<?php

namespace Webkul\DAM\Http\Controllers\API\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\DAM\Enums\EventType;
use Webkul\DAM\Http\Requests\DirectoryRequest;
use Webkul\DAM\Jobs\DeleteDirectory as DeleteDirectoryJob;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryRepository;
use Webkul\DAM\Repositories\DirectoryRolePermissionRepository;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Traits\ActionRequest as ActionRequestTrait;

class DirectoryController
{
    use ActionRequestTrait;

    public function __construct(
        protected DirectoryRepository $directoryRepository,
        protected DirectoryPermissionService $permissionService,
        protected DirectoryRolePermissionRepository $permissionRepository,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $directories = $request->boolean('with_assets')
            ? $this->directoryRepository->getDirectoryTree()
            : $this->directoryRepository->getDirectoryTreeOnly();

        return new JsonResponse([
            'success' => true,
            'message' => trans('dam::app.admin.dam.index.directory.fetch-all-success'),
            'data'    => $directories,
        ]);
    }

    public function store(DirectoryRequest $request): JsonResponse
    {
        $parentDirectoryId = $request->input('parent_id', 1);

        if (! $this->permissionService->canAccess((int) $parentDirectoryId)) {
            return new JsonResponse([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        try {
            $newDirectory = $this->directoryRepository->create([
                'name'      => $request->input('name'),
                'parent_id' => $parentDirectoryId,
            ]);

            $this->autoGrantToCreator($newDirectory->id);

            return response()->json([
                'success' => true,
                'message' => trans('dam::app.admin.dam.index.directory.created-success'),
                'data'    => $newDirectory,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.creation-failed'),
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function autoGrantToCreator(int $directoryId): void
    {
        $this->permissionService->grantToCurrentApiKey($directoryId);

        $admin = auth()->guard('admin')->user() ?? auth()->guard('api')->user();

        if (! $admin) {
            return;
        }

        $role = $admin->role;

        if (! $role || $role->permission_type !== 'custom') {
            return;
        }

        if (DB::table('dam_role_settings')->where('role_id', $role->id)->where('all_directories', true)->exists()) {
            return;
        }

        $this->permissionRepository->addDirectoryToRole($role->id, $directoryId);
        $this->permissionService->flush();
    }

    /**
     * Deleting a directory deletes everything below it, so every descendant must be accessible too.
     */
    private function canAccessDescendants(int $directoryId): bool
    {
        if ($this->permissionService->bypass()) {
            return true;
        }

        $descendantIds = Directory::descendantsOf($directoryId)->pluck('id')->all();

        return array_diff($descendantIds, $this->permissionService->directlyGrantedIds()) === [];
    }

    public function getDirectory(int $id): JsonResponse
    {
        if (! $this->permissionService->canView($id)) {
            return new JsonResponse([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        $directory = $this->directoryRepository->getDirectoryTree($id);
        if (! $directory) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.not-found'),
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $directory,
        ], 200);
    }

    public function update(DirectoryRequest $request, int $id): JsonResponse
    {
        if (! $this->permissionService->canAccess($id)) {
            return new JsonResponse([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        try {
            $directory = $this->directoryRepository->find($id);

            if (! $directory) {
                return response()->json([
                    'success' => false,
                    'message' => trans('dam::app.admin.dam.index.directory.not-found'),
                ], 404);
            }

            if ($directory->name !== $request->input('name')) {
                $directory = $this->directoryRepository->update([
                    'name' => $request->input('name'),
                ], $id);
                $this->start(EventType::RENAME_DIRECTORY->value);
                $this->completed(EventType::RENAME_DIRECTORY->value, $this->getUser()->id);
            }

            return response()->json([
                'success' => true,
                'message' => trans('dam::app.admin.dam.index.directory.updated-success'),
                'data'    => $directory,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.update-failed'),
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(int $id): JsonResponse
    {
        if (! $this->permissionService->canAccess($id)) {
            return new JsonResponse([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        $directory = $this->directoryRepository->find($id);

        if (! $directory) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.not-found'),
            ], 404);
        }

        if (! $directory->isDeletable()) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.can-not-deleted'),
            ], 403);
        }

        if (! $this->canAccessDescendants($id)) {
            return new JsonResponse([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        try {
            $parentDirectory = $directory->parent_id
                ? $this->directoryRepository->getDirectoryTree($directory->parent_id)
                : null;

            $requestAction = $this->start(EventType::DELETE_DIRECTORY->value);

            DeleteDirectoryJob::dispatch($id, $requestAction->getUser()->id);

            return response()->json([
                'success' => true,
                'message' => trans('dam::app.admin.dam.index.directory.deleting-in-progress'),
                'data'    => $parentDirectory,
            ], 202);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
