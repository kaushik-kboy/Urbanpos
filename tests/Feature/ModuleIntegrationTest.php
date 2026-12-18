<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ModuleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_module_integration_index_renders_successfully(): void
    {
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $user->assignRole('Owner');

        $response = $this->actingAs($user)->get(route('tools.module-integrations.index'));
        $response->assertOk();
    }

    public function test_all_adminlte_menu_urls_are_covered_in_menu_catalog(): void
    {
        $catalog = \App\Services\Menu\MenuCatalogService::getMainMenusCatalog();
        $catalogKeys = [];
        foreach ($catalog as $cat) {
            foreach (array_keys($cat['items'] ?? []) as $k) {
                $catalogKeys[$k] = true;
            }
        }

        $reports = \App\Services\Reports\ReportPermissionRegistry::getAllReports();
        foreach (array_keys($reports) as $slug) {
            $catalogKeys['report.' . $slug] = true;
        }

        $missing = [];
        $walk = function (array $items) use (&$walk, $catalogKeys, &$missing) {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (! empty($item['url'])) {
                    $resolved = \App\Services\Menu\MenuCatalogService::resolveMenuKey($item);
                    if (! $resolved || ! isset($catalogKeys[$resolved])) {
                        $missing[] = ($item['text'] ?? '') . ' (' . $item['url'] . ' => ' . ($resolved ?? 'null') . ')';
                    }
                }
                if (! empty($item['submenu'])) {
                    $walk($item['submenu']);
                }
            }
        };
        $walk(config('adminlte.menu', []));

        $this->assertSame([], $missing, 'Every sidebar menu item must be manageable in Module & Menu Integration.');
    }
}
