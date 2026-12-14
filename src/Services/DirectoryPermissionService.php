<?php

namespace Webkul\DAM\Services;

use Illuminate\Support\Facades\DB;
use Laravel\Passport\AccessToken;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryApiKeyPermissionRepository;

class DirectoryPermissionService
{
    protected ?array $viewableIdsCache = null;

    protected ?int $cachedForAdminId = null;

    protected ?bool $bypassCache = null;

    protected ?array $directlyGrantedCache = null;

    protected ?int $directlyGrantedForAdminId = null;

    protected ?array $apiKeyGrantsCache = null;

    protected bool $apiKeyGrantsResolved = false;

    /**
     * Whether every directory is accessible: neither the admin's role nor the API key in use narrows it.
     */
    public function bypass(): bool
    {
        return $this->roleBypass() && $this->apiKeyGrantedIds() === null;
    }

    protected function roleBypass(): bool
    {
        if ($this->bypassCache !== null) {
            return $this->bypassCache;
        }

        $admin = $this->currentAdmin();

        if (! $admin) {
            return $this->bypassCache = true;
        }

        if (optional($admin->role)->permission_type !== 'custom') {
            return $this->bypassCache = true;
        }

        return $this->bypassCache = DB::table('dam_role_settings')
            ->where('role_id', $admin->role_id)
            ->where('all_directories', true)
            ->exists();
    }

    public function viewableIds(): array
    {
        if ($this->bypass()) {
            return Directory::query()->pluck('id')->all();
        }

        $admin = $this->currentAdmin();

        if ($this->viewableIdsCache !== null && $this->cachedForAdminId === $admin->id) {
            return $this->viewableIdsCache;
        }

        $granted = $this->directlyGrantedIds();

        if (empty($granted)) {
            $this->viewableIdsCache = [];
            $this->cachedForAdminId = $admin->id;

            return [];
        }

        $ids = DB::table('dam_directories as ancestor')
            ->join('dam_directories as descendant', function ($join) {
                $join->whereColumn('ancestor._lft', '<=', 'descendant._lft')
                    ->whereColumn('ancestor._rgt', '>=', 'descendant._rgt');
            })
            ->whereIn('descendant.id', $granted)
            ->distinct()
            ->pluck('ancestor.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->viewableIdsCache = $ids;
        $this->cachedForAdminId = $admin->id;

        return $ids;
    }

    /**
     * The directories granted by the role, narrowed to those of the API key in use.
     */
    public function directlyGrantedIds(): array
    {
        $admin = $this->currentAdmin();

        if (! $admin) {
            return [];
        }

        if ($this->directlyGrantedCache !== null && $this->directlyGrantedForAdminId === $admin->id) {
            return $this->directlyGrantedCache;
        }

        $explicit = DB::table('dam_directory_role')
            ->where('role_id', $admin->role_id)
            ->pluck('directory_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $inheritChildren = (bool) DB::table('dam_role_settings')
            ->where('role_id', $admin->role_id)
            ->value('inherit_children');

        $ids = $this->expandGrants($explicit, $inheritChildren);

        $apiKeyIds = $this->apiKeyGrantedIds();

        if ($apiKeyIds !== null) {
            $ids = $this->roleBypass()
                ? $apiKeyIds
                : array_values(array_intersect($ids, $apiKeyIds));
        }

        $this->directlyGrantedCache = $ids;
        $this->directlyGrantedForAdminId = $admin->id;

        return $ids;
    }

    public function canView(int $directoryId): bool
    {
        if ($this->bypass()) {
            return true;
        }

        return in_array($directoryId, $this->viewableIds(), true);
    }

    public function canAccess(int $directoryId): bool
    {
        if ($this->bypass()) {
            return true;
        }

        return in_array($directoryId, $this->directlyGrantedIds(), true);
    }

    /**
     * The API key of the current request, or null outside the API.
     */
    public function currentApiKeyId(): ?int
    {
        try {
            if (auth()->guard('admin')->user()) {
                return null;
            }

            $user = auth()->guard('api')->user();
        } catch (\BadMethodCallException) {
            return null;
        }

        if (! $user) {
            return null;
        }

        $token = $user->token();

        $clientId = $token instanceof AccessToken ? ($token->toArray()['oauth_client_id'] ?? null) : null;

        $apiKeyId = $clientId
            ? DB::table('api_keys')->where('admin_id', $user->id)->where('oauth_client_id', $clientId)->value('id')
            : null;

        $apiKeyId ??= $user->apiKey?->id;

        return $apiKeyId ? (int) $apiKeyId : null;
    }

    /**
     * Grants a directory created through a directory-limited API key to that key.
     */
    public function grantToCurrentApiKey(int $directoryId): void
    {
        if ($this->apiKeyGrantedIds() === null) {
            return;
        }

        app(DirectoryApiKeyPermissionRepository::class)->addDirectory($this->currentApiKeyId(), $directoryId);

        $this->flush();
    }

    /**
     * The directories the current API key is limited to, or null when no key narrows the access.
     *
     * @return array<int, int>|null
     */
    protected function apiKeyGrantedIds(): ?array
    {
        if ($this->apiKeyGrantsResolved) {
            return $this->apiKeyGrantsCache;
        }

        $grants = null;
        $apiKeyId = $this->currentApiKeyId();

        if ($apiKeyId !== null) {
            $repository = app(DirectoryApiKeyPermissionRepository::class);
            $settings = $repository->getSettings($apiKeyId);

            if (! $settings['all_directories']) {
                $grants = $this->expandGrants($repository->getGrantedIds($apiKeyId), $settings['inherit_children']);
            }
        }

        $this->apiKeyGrantsResolved = true;

        return $this->apiKeyGrantsCache = $grants;
    }

    /**
     * @param  array<int, int>  $explicit
     * @return array<int, int>
     */
    protected function expandGrants(array $explicit, bool $inheritChildren): array
    {
        if (! $inheritChildren || empty($explicit)) {
            return $explicit;
        }

        $descendants = DB::table('dam_directories as ancestor')
            ->join('dam_directories as descendant', function ($join) {
                $join->whereColumn('descendant._lft', '>=', 'ancestor._lft')
                    ->whereColumn('descendant._rgt', '<=', 'ancestor._rgt');
            })
            ->whereIn('ancestor.id', $explicit)
            ->distinct()
            ->pluck('descendant.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($explicit, $descendants)));
    }

    public function flush(): void
    {
        $this->apiKeyGrantsCache = null;
        $this->apiKeyGrantsResolved = false;
        $this->viewableIdsCache = null;
        $this->cachedForAdminId = null;
        $this->bypassCache = null;
        $this->directlyGrantedCache = null;
        $this->directlyGrantedForAdminId = null;
    }

    protected function currentAdmin()
    {
        try {
            return auth()->guard('admin')->user()
                ?? auth()->guard('api')->user();
        } catch (\BadMethodCallException) {
            return null;
        }
    }
}
