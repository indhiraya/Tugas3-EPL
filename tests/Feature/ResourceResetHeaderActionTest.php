<?php

namespace Tests\Feature;

use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Characterization tests for the identical "reset" header action and header
 * action layout duplicated across CreateCategory/EditCategory,
 * CreateProduct/EditProduct, CreateRole/EditRole, and CreateUser/EditUser
 * (jscpd clones #2-4 and #6-8, docs/LOG-REFACTORING.md Aktivitas 13). These
 * pin current behavior before the Extract Trait step.
 */
class ResourceResetHeaderActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $permissions = [
            'view_any_category', 'create_category', 'update_category', 'delete_category',
            'view_any_product', 'create_product', 'update_product', 'delete_product',
            'view_any_role', 'create_role', 'update_role', 'delete_role',
            'view_any_user', 'create_user', 'update_user', 'delete_user',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        $this->actingAs($user);
    }

    /**
     * @return array<int, Action>
     */
    private function headerActionsOf(object $instance): array
    {
        return (fn () => $this->getHeaderActions())->call($instance);
    }

    // ---- Category ----

    public function test_category_create_reset_clears_filled_name_to_default(): void
    {
        $page = Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'Kategori Baru']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => null]);
    }

    public function test_category_edit_reset_restores_saved_name(): void
    {
        $category = Category::factory()->create(['name' => 'Kategori Lama']);

        $page = Livewire::test(EditCategory::class, ['record' => $category->getKey()])
            ->fillForm(['name' => 'Diubah tapi belum disimpan']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => 'Kategori Lama']);
    }

    public function test_category_create_header_actions_contains_only_reset(): void
    {
        $actions = $this->headerActionsOf(Livewire::test(CreateCategory::class)->instance());

        $this->assertCount(1, $actions);
        $this->assertSame('reset', $actions[0]->getName());
    }

    public function test_category_edit_header_actions_are_reset_then_delete(): void
    {
        $category = Category::factory()->create();

        $actions = $this->headerActionsOf(
            Livewire::test(EditCategory::class, ['record' => $category->getKey()])->instance()
        );

        $this->assertCount(2, $actions);
        $this->assertSame('reset', $actions[0]->getName());
        $this->assertInstanceOf(DeleteAction::class, $actions[1]);
        $this->assertSame('delete', $actions[1]->getName());
    }

    // ---- Product ----

    public function test_product_create_reset_clears_filled_name_to_default(): void
    {
        $page = Livewire::test(CreateProduct::class)
            ->fillForm(['name' => 'Produk Baru']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => null]);
    }

    public function test_product_edit_reset_restores_saved_name(): void
    {
        $product = Product::factory()->create(['name' => 'Produk Lama']);

        $page = Livewire::test(EditProduct::class, ['record' => $product->getKey()])
            ->fillForm(['name' => 'Diubah tapi belum disimpan']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => 'Produk Lama']);
    }

    public function test_product_create_header_actions_contains_only_reset(): void
    {
        $actions = $this->headerActionsOf(Livewire::test(CreateProduct::class)->instance());

        $this->assertCount(1, $actions);
        $this->assertSame('reset', $actions[0]->getName());
    }

    public function test_product_edit_header_actions_are_reset_then_delete(): void
    {
        $product = Product::factory()->create();

        $actions = $this->headerActionsOf(
            Livewire::test(EditProduct::class, ['record' => $product->getKey()])->instance()
        );

        $this->assertCount(2, $actions);
        $this->assertSame('reset', $actions[0]->getName());
        $this->assertInstanceOf(DeleteAction::class, $actions[1]);
        $this->assertSame('delete', $actions[1]->getName());
    }

    // ---- Role ----

    public function test_role_create_reset_clears_filled_name_to_default(): void
    {
        $page = Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Peran Baru']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => null]);
    }

    public function test_role_edit_reset_restores_saved_name(): void
    {
        $role = Role::create(['name' => 'Peran Lama', 'guard_name' => 'web']);

        $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->fillForm(['name' => 'Diubah tapi belum disimpan']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => 'Peran Lama']);
    }

    public function test_role_create_header_actions_contains_only_reset(): void
    {
        $actions = $this->headerActionsOf(Livewire::test(CreateRole::class)->instance());

        $this->assertCount(1, $actions);
        $this->assertSame('reset', $actions[0]->getName());
    }

    /**
     * EditRole extends FilamentShield's base EditRole, whose own getActions()
     * (Filament 3-era method name) is never invoked under Filament 4 — see
     * docs/LOG-REFACTORING.md Aktivitas 13. The DeleteAction seen here comes
     * solely from our own getHeaderActions() override, not from the parent.
     */
    public function test_role_edit_header_actions_are_reset_then_delete(): void
    {
        $role = Role::create(['name' => 'Peran Edit', 'guard_name' => 'web']);

        $actions = $this->headerActionsOf(
            Livewire::test(EditRole::class, ['record' => $role->getKey()])->instance()
        );

        $this->assertCount(2, $actions);
        $this->assertSame('reset', $actions[0]->getName());
        $this->assertInstanceOf(DeleteAction::class, $actions[1]);
        $this->assertSame('delete', $actions[1]->getName());
    }

    // ---- User ----

    public function test_user_create_reset_clears_filled_name_to_default(): void
    {
        $page = Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Pengguna Baru']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => null]);
    }

    public function test_user_edit_reset_restores_saved_name(): void
    {
        $user = User::factory()->create(['name' => 'Pengguna Lama']);

        $page = Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->fillForm(['name' => 'Diubah tapi belum disimpan']);

        $page->callAction('reset');

        $page->assertFormSet(['name' => 'Pengguna Lama']);
    }

    public function test_user_create_header_actions_contains_only_reset(): void
    {
        $actions = $this->headerActionsOf(Livewire::test(CreateUser::class)->instance());

        $this->assertCount(1, $actions);
        $this->assertSame('reset', $actions[0]->getName());
    }

    public function test_user_edit_header_actions_are_reset_then_delete(): void
    {
        $user = User::factory()->create();

        $actions = $this->headerActionsOf(
            Livewire::test(EditUser::class, ['record' => $user->getKey()])->instance()
        );

        $this->assertCount(2, $actions);
        $this->assertSame('reset', $actions[0]->getName());
        $this->assertInstanceOf(DeleteAction::class, $actions[1]);
        $this->assertSame('delete', $actions[1]->getName());
    }
}
