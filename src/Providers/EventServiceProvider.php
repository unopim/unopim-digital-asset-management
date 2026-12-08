<?php

namespace Webkul\DAM\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Helpers\Importers\Asset\Importer as AssetImporter;
use Webkul\DAM\Listeners\ApiKey;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\AssetResourceMapping;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\Share;
use Webkul\DAM\Models\Tag;
use Webkul\DAM\Repositories\DirectoryRolePermissionRepository;
use Webkul\DAM\Services\AssetWebhookDispatcher;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Support\PimIntegration;
use Webkul\Theme\ViewRenderEventManager;

class EventServiceProvider extends ServiceProvider
{
    const ASSET_ATTRIBUTE_TYPE = 'asset';

    const ASSET_CATEGORY_FIELD_TYPE = 'asset';

    protected $listen = [
        'catalog.product.create.after' => [
            'Webkul\DAM\Listeners\Product@afterCreateOrupdate',
        ],

        'catalog.product.update.after' => [
            'Webkul\DAM\Listeners\Product@afterCreateOrupdate',
        ],

        'data_transfer.imports.batch.product.created.after' => [
            'Webkul\DAM\Listeners\Product@afterImportBatch',
        ],

        'data_transfer.imports.batch.product.updated.after' => [
            'Webkul\DAM\Listeners\Product@afterImportBatch',
        ],

        'catalog.category.create.after' => [
            'Webkul\DAM\Listeners\Category@afterUpdateOrCreate',
        ],

        'catalog.category.update.after' => [
            'Webkul\DAM\Listeners\Category@afterUpdateOrCreate',
        ],

        'catalog.category_field.delete.after' => [
            'Webkul\DAM\Listeners\CategoryField@afterDelete',
        ],

        'catalog.attribute.delete.after' => [
            'Webkul\DAM\Listeners\Attribute@afterDelete',
        ],
    ];

    public function listens(): array
    {
        return PimIntegration::enabled() ? $this->listen : [];
    }

    /**
     * Clear the cached DAM dashboard numbers whenever a write changes them, so
     * the dashboard is current on the next load. Bulk query-builder writes that
     * skip model events call DashboardStats::invalidate() themselves.
     */
    protected function registerDashboardCacheInvalidation(): void
    {
        $invalidate = static fn () => DashboardStats::invalidate();

        foreach ([Asset::class, Share::class, AssetResourceMapping::class] as $model) {
            $model::created($invalidate);
            $model::deleted($invalidate);
        }

        Tag::deleted($invalidate);

        Asset::updated(static function (Asset $asset): void {
            if ($asset->wasChanged(['file_type', 'file_size'])) {
                DashboardStats::invalidate();
            }
        });

        Share::updated(static function (Share $share): void {
            if ($share->wasChanged(['revoked_at', 'expires_at'])) {
                DashboardStats::invalidate();
            }
        });

        Event::listen('core.model.proxy.sync.tag', $invalidate);
    }

    public function boot(): void
    {
        Asset::created(static function (Asset $asset): void {
            app(AssetWebhookDispatcher::class)->created($asset);
        });

        Asset::updated(static function (Asset $asset): void {
            app(AssetWebhookDispatcher::class)->updated($asset);
        });

        $this->registerDashboardCacheInvalidation();

        Event::listen('data_transfer.imports.batch.import.before', static function ($batch): void {
            if (($batch->jobTrack?->jobInstance?->entity_type ?? null) === AssetImporter::ENTITY_TYPE) {
                AssetWebhookDispatcher::beginBatch();
            }
        });

        Event::listen('data_transfer.imports.batch.import.after', static function ($batch): void {
            if (($batch->jobTrack?->jobInstance?->entity_type ?? null) !== AssetImporter::ENTITY_TYPE) {
                return;
            }

            AssetWebhookDispatcher::flushBatch(auth('admin')->id() ?? auth('api')->id());
        });

        if (PimIntegration::enabled()) {
            Event::listen('unopim.admin.categories.dynamic-fields.control.'.self::ASSET_CATEGORY_FIELD_TYPE.'.before', static function (ViewRenderEventManager $viewRenderEventManager) {
                $viewRenderEventManager->addTemplate('dam::asset.catalog.categories.dynamic-fields.asset-control');
            });

            Event::listen('unopim.admin.products.dynamic-attribute-fields.control.'.self::ASSET_ATTRIBUTE_TYPE.'.before', static function (ViewRenderEventManager $viewRenderEventManager) {
                $viewRenderEventManager->addTemplate('dam::asset.catalog.products.dynamic-attribute-fields.asset-control');
            });

            Event::listen('unopim.admin.layout.content.after', static function (ViewRenderEventManager $viewRenderEventManager) {
                if (! request()->routeIs('admin.catalog.products.bulkedit')) {
                    return;
                }

                $viewRenderEventManager->addTemplate('dam::catalog.products.bulk-edit.asset');
            });
        }

        Event::listen('unopim.admin.layout.head.before', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::style');
        });

        Event::listen('unopim.admin.layout.content.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            if (! auth()->guard('admin')->check()) {
                return;
            }

            if (! bouncer()->hasPermission('dam.asset.upload')) {
                return;
            }

            $viewRenderEventManager->addTemplate('dam::asset.upload-overlay-global');
        });

        Event::listen('unopim.admin.dashboard.index.cards.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::dashboard.cards');
        });

        Event::listen('unopim.admin.dashboard.index.analytics.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::dashboard.stats');
        });

        Event::listen('unopim.admin.layout.head', static function (ViewRenderEventManager $viewRenderEventManager) {
            if (auth()->guard('admin')->check()) {
                return;
            }

            $viewRenderEventManager->addTemplate('dam::style');
        });

        Event::listen('unopim.admin.settings.roles.edit.card.access-control.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::admin.roles.dam-permissions-tab');
        });

        Event::listen('unopim.admin.settings.roles.create.card.access_control.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::admin.roles.dam-permissions-tab');
        });

        Event::listen([
            'unopim.admin.configuration.integrations.create.card.access_control.after',
            'unopim.admin.configuration.integrations.edit.card.access-control.after',
        ], static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::admin.roles.dam-permissions-tab');
        });

        Event::listen('unopim.admin.settings.data_transfer.exports.create.card.scope.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::data-transfer.exports.asset-filters');
        });

        Event::listen('unopim.admin.settings.data_transfer.exports.edit.card.general.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::data-transfer.exports.asset-filters-edit');
        });

        Event::listen('unopim.admin.settings.data_transfer.imports.create.card.accordion.settings.after', static function (ViewRenderEventManager $viewRenderEventManager) {
            $viewRenderEventManager->addTemplate('dam::data-transfer.imports.asset-options');
        });

        $syncDirectoryGrants = static function ($role): void {
            if (! $role) {
                return;
            }

            if (! request()->boolean('dam_directory_grants_managed')) {
                return;
            }

            $directoryIds = array_values(array_filter(
                array_map('intval', (array) request('directories', [])),
                fn ($id) => $id > 0
            ));

            if (! empty($directoryIds)) {
                $directoryIds = Directory::whereIn('id', $directoryIds)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            if (empty($directoryIds)) {
                $rootId = Directory::whereNull('parent_id')
                    ->orderBy('id')
                    ->value('id');

                if ($rootId) {
                    $directoryIds = [(int) $rootId];
                }
            }

            $allDirectories = request()->boolean('dam_all_directories');
            $inheritChildren = request()->boolean('dam_inherit_children');

            if ($inheritChildren && count($directoryIds) > 1) {
                $existingGrants = app(DirectoryRolePermissionRepository::class)
                    ->getDirectoryIdsForRole((int) $role->id);

                $directoryIds = DB::table('dam_directories as d')
                    ->whereIn('d.id', $directoryIds)
                    ->where(function ($q) use ($directoryIds, $existingGrants) {
                        if (! empty($existingGrants)) {
                            $q->whereIn('d.id', $existingGrants);
                        }
                        $q->orWhereNotExists(function ($sub) use ($directoryIds) {
                            $sub->from('dam_directories as ancestor')
                                ->whereIn('ancestor.id', $directoryIds)
                                ->whereColumn('ancestor._lft', '<', 'd._lft')
                                ->whereColumn('ancestor._rgt', '>', 'd._rgt');
                        });
                    })
                    ->pluck('d.id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();
            }

            DB::table('dam_role_settings')->updateOrInsert(
                ['role_id' => (int) $role->id],
                [
                    'all_directories'  => $allDirectories,
                    'inherit_children' => $inheritChildren,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]
            );

            app(DirectoryRolePermissionRepository::class)
                ->syncForRole((int) $role->id, $directoryIds);

            app(DirectoryPermissionService::class)->flush();
        };

        Event::listen('user.role.update.after', $syncDirectoryGrants);
        Event::listen('user.role.create.after', $syncDirectoryGrants);

        Event::listen('user.api_integration.create.after', [ApiKey::class, 'syncDirectories']);
        Event::listen('user.api_integration.update.after', [ApiKey::class, 'syncDirectories']);
    }
}
