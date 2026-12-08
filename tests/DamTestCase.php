<?php

namespace Webkul\DAM\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;
use Webkul\AdminApi\Tests\Traits\ApiHelperTrait;
use Webkul\Core\Helpers\Database\DatabaseSequenceHelper;
use Webkul\Core\Platform\ModuleGate;
use Webkul\DAM\Support\PimIntegration;
use Webkul\User\Tests\Concerns\UserAssertions;

class DamTestCase extends TestCase
{
    use ApiHelperTrait, UserAssertions {
        UserAssertions::getFullTableName insteadof ApiHelperTrait;
    }

    protected const TEST_ROOT_URL = 'http://localhost';

    protected function setUp(): void
    {
        PimIntegration::fake(true);

        parent::setUp();

        config(['app.url' => self::TEST_ROOT_URL]);

        URL::forceRootUrl(self::TEST_ROOT_URL);

        if (Schema::hasTable('dam_configuration')) {
            DB::table('dam_configuration')->delete();
        }

        $this->enablePimAndDam();
    }

    /**
     * Switch both modules on, so results do not depend on the modules saved in the database under test.
     */
    protected function enablePimAndDam(): void
    {
        // UnoPim releases without the platform selector have no modules to switch on.
        if (! class_exists(ModuleGate::class)) {
            return;
        }

        DB::table('core_config')->where('code', ModuleGate::CONFIG_KEY)->delete();
        DB::table('core_config')->insert(['code' => ModuleGate::CONFIG_KEY, 'value' => 'pim,dam']);

        $this->app->forgetInstance(ModuleGate::class);
    }

    protected function tearDown(): void
    {
        PimIntegration::clearFake();

        parent::tearDown();
    }

    /**
     * Give a database that has no directories yet, such as a new parallel worker's, the Root directory under id 1.
     */
    protected function damEnsureRootDirectory(): void
    {
        if (DB::table('dam_directories')->where('id', 1)->exists()) {
            return;
        }

        DB::table('dam_directories')->insert(['id' => 1, '_lft' => 1, '_rgt' => 2, 'name' => 'Root', 'parent_id' => null]);

        DatabaseSequenceHelper::fixSequence('dam_directories');
    }

    protected function damResetAssetTables(): void
    {
        $tables = [
            'dam_asset_comments',
            'dam_asset_directory',
            'dam_asset_properties',
            'dam_asset_resource_mappings',
            'dam_asset_tag',
            'dam_assets',
            'dam_tags',
            'dam_directory_role',
            'dam_explorer_bookmarks',
            'dam_directories',
        ];

        Schema::disableForeignKeyConstraints();

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }

        Schema::enableForeignKeyConstraints();
    }
}
