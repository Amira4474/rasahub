<?php

namespace Tests\Feature\Admin;

use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Filament\Resources\ModifierGroups\Pages\CreateModifierGroup;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\BranchSettingsRelationManager;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\Category;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductPriceChange;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogueTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->business = Business::factory()->onPlan(Plan::Growth)->create();
    }

    private function in(callable $callback): mixed
    {
        return $this->business->run($callback);
    }

    public function test_the_menu_pages_open_for_those_who_may_see_the_menu(): void
    {
        $product = $this->in(fn () => Product::factory()->create());

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        foreach (['/admin/categories', '/admin/categories/create', '/admin/products', '/admin/products/create', "/admin/products/{$product->id}", "/admin/products/{$product->id}/edit", '/admin/modifier-groups', '/admin/modifier-groups/create'] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_each_role_reaches_the_menu_as_planned(): void
    {
        $product = $this->in(fn () => Product::factory()->create());

        // Supervisors and Inventory may look, but not change the menu.
        foreach ([Role::Supervisor, Role::Inventory] as $role) {
            $this->actingAs($this->userWithRole($role, $this->business));

            $this->get('/admin/products')->assertOk();
            $this->get("/admin/products/{$product->id}")->assertOk();
            $this->get('/admin/products/create')->assertForbidden();
            $this->get("/admin/products/{$product->id}/edit")->assertForbidden();
        }

        $this->actingAs($this->userWithRole(Role::Manager, $this->business));
        $this->get('/admin/products/create')->assertOk();

        $this->actingAs($this->userWithRole(Role::Cashier, $this->business));
        $this->get('/admin/products')->assertForbidden();
    }

    public function test_a_product_can_be_created_with_modifier_groups(): void
    {
        [$category, $size] = $this->in(fn () => [
            Category::factory()->create(['name' => 'Drinks']),
            ModifierGroup::factory()->create(['name' => 'Size']),
        ]);

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'type' => ProductType::Single->value,
                'name' => 'Teh Tarik',
                'category_id' => $category->id,
                'price' => '4.50',
                'modifierGroups' => [$size->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = $this->in(fn () => Product::with('modifierGroups')->sole());

        $this->assertSame('Teh Tarik', $product->name);
        $this->assertSame('4.50', $product->price);
        $this->assertSame(['Size'], $product->modifierGroups->pluck('name')->all());
    }

    public function test_a_set_meal_is_made_of_choices_of_single_items(): void
    {
        [$category, $nasi, $teh] = $this->in(fn () => [
            $category = Category::factory()->create(),
            Product::factory()->create(['name' => 'Nasi Lemak', 'category_id' => $category->id]),
            Product::factory()->create(['name' => 'Teh Tarik', 'category_id' => $category->id]),
        ]);

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'type' => ProductType::Set->value,
                'name' => 'Breakfast Set',
                'category_id' => $category->id,
                'price' => '12.90',
            ])
            ->set('data.setGroups', [
                'a' => ['name' => 'Choose a main', 'min_select' => 1, 'max_select' => 1, 'items' => ['x' => ['product_id' => $nasi->id, 'extra_price' => '0.00', 'is_default' => true]]],
                'b' => ['name' => 'Choose a drink', 'min_select' => 1, 'max_select' => 1, 'items' => ['y' => ['product_id' => $teh->id, 'extra_price' => '1.50', 'is_default' => false]]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $set = $this->in(fn () => Product::where('name', 'Breakfast Set')->with('setGroups.items.product')->sole());

        $this->assertTrue($set->isSet());
        $this->assertSame(['Choose a main', 'Choose a drink'], $set->setGroups->pluck('name')->all());
        $this->assertSame('Teh Tarik', $set->setGroups[1]->items[0]->product->name);
        $this->assertSame('1.50', $set->setGroups[1]->items[0]->extra_price);
    }

    public function test_a_set_meal_needs_at_least_one_choice(): void
    {
        $category = $this->in(fn () => Category::factory()->create());

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(CreateProduct::class)
            ->fillForm(['type' => ProductType::Set->value, 'name' => 'Empty Set', 'category_id' => $category->id, 'price' => '10'])
            ->set('data.setGroups', [])
            ->call('create')
            ->assertHasFormErrors(['setGroups']);
    }

    public function test_every_price_change_is_kept_with_who_made_it(): void
    {
        $owner = $this->userWithRole(Role::Owner, $this->business);
        $this->actingAs($owner);

        $product = $this->in(fn () => Product::factory()->create(['price' => '10.00']));

        Livewire::test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['price' => '11.50'])
            ->call('save')
            ->assertHasNoFormErrors();

        $changes = $this->in(fn () => ProductPriceChange::orderBy('id')->get());

        $this->assertSame([null, '10.00'], [$changes[0]->old_price, $changes[0]->new_price]);
        $this->assertSame(['10.00', '11.50'], [$changes[1]->old_price, $changes[1]->new_price]);
        $this->assertSame($owner->id, $changes[1]->changed_by);
    }

    public function test_a_branch_can_have_its_own_price_and_availability(): void
    {
        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        [$product, $branch, $other] = $this->in(fn () => [
            Product::factory()->create(['price' => '10.00']),
            Branch::factory()->create(),
            Branch::factory()->create(),
        ]);

        Livewire::test(BranchSettingsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('create', data: ['branch_id' => $branch->id, 'is_available' => false, 'price' => '12.00'])
            ->assertHasNoTableActionErrors();

        $product = $this->in(fn () => Product::with('branchSettings')->find($product->id));

        $this->assertSame('12.00', $product->priceAt($branch));
        $this->assertFalse($product->isAvailableAt($branch));
        // Other branches are unaffected.
        $this->assertSame('10.00', $product->priceAt($other));
        $this->assertTrue($product->isAvailableAt($other));

        $this->assertSame($branch->id, $this->in(fn () => ProductPriceChange::whereNotNull('branch_id')->sole()->branch_id));
    }

    public function test_branch_prices_are_for_growth_and_above(): void
    {
        $starter = Business::factory()->create();
        [$product, $branch] = $starter->run(fn () => [Product::factory()->create(['price' => '10.00']), Branch::factory()->create()]);

        $this->actingAs($this->userWithRole(Role::Owner, $starter));

        Livewire::test(BranchSettingsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->mountTableAction('create')
            ->assertTableActionDataSet(['is_available' => true])
            ->assertFormFieldIsHidden('price', 'mountedActionSchema0');

        $this->assertTrue($starter->subscription->plan->includes('menus'));
        $this->assertFalse($starter->subscription->plan->includes('branch_pricing'));
    }

    public function test_a_supervisor_can_mark_a_product_sold_out_only_at_their_own_branch(): void
    {
        [$product, $mine, $theirs] = $this->in(fn () => [
            Product::factory()->create(),
            Branch::factory()->create(['name' => 'Mine']),
            Branch::factory()->create(['name' => 'Theirs']),
        ]);

        $supervisor = $this->userWithRole(Role::Supervisor, $this->business, [$mine]);
        $this->actingAs($supervisor);

        $this->assertFalse($supervisor->can(Permission::ManageCatalogue));

        Livewire::test(BranchSettingsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->mountTableAction('create')
            ->assertFormFieldIsHidden('price', 'mountedActionSchema0');

        Livewire::test(BranchSettingsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->callTableAction('create', data: ['branch_id' => $mine->id, 'is_available' => false])
            ->assertHasNoTableActionErrors();

        $this->assertFalse($this->in(fn () => Product::with('branchSettings')->find($product->id))->isAvailableAt($mine));

        // The other branch cannot be chosen.
        Livewire::test(BranchSettingsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->callTableAction('create', data: ['branch_id' => $theirs->id, 'is_available' => false])
            ->assertHasTableActionErrors(['branch_id']);

        $this->assertSame(1, $this->in(fn () => BranchProduct::count()));
    }

    public function test_a_category_with_products_cannot_be_deleted(): void
    {
        [$full, $empty] = $this->in(fn () => [
            tap(Category::factory()->create(), fn (Category $category) => Product::factory()->create(['category_id' => $category->id])),
            Category::factory()->create(),
        ]);

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(ListCategories::class)
            ->assertTableActionHidden('delete', $full)
            ->assertTableActionVisible('delete', $empty)
            ->callTableAction('delete', $empty);

        $this->assertSame([$full->id], $this->in(fn () => Category::pluck('id')->all()));
    }

    public function test_a_modifier_group_cannot_start_with_more_defaults_than_it_allows(): void
    {
        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(CreateModifierGroup::class)
            ->fillForm(['name' => 'Size', 'min_select' => 1, 'max_select' => 1])
            ->set('data.modifiers', [
                'a' => ['name' => 'Regular', 'price_delta' => '0', 'is_default' => true, 'is_active' => true],
                'b' => ['name' => 'Large', 'price_delta' => '2', 'is_default' => true, 'is_active' => true],
            ])
            ->call('create')
            ->assertHasFormErrors(['modifiers']);

        Livewire::test(CreateModifierGroup::class)
            ->fillForm(['name' => 'Size', 'min_select' => 1, 'max_select' => 1])
            ->set('data.modifiers', [
                'a' => ['name' => 'Regular', 'price_delta' => '0', 'is_default' => true, 'is_active' => true],
                'b' => ['name' => 'Large', 'price_delta' => '2', 'is_default' => false, 'is_active' => true],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $group = $this->in(fn () => ModifierGroup::with('modifiers')->sole());

        $this->assertSame('Choose 1', $group->rule());
        $this->assertSame(['Regular', 'Large'], $group->modifiers->pluck('name')->all());
        $this->assertSame('2.00', $group->modifiers[1]->price_delta);
    }

    public function test_one_tenants_menu_is_never_seen_by_another(): void
    {
        $theirs = Business::factory()->create();
        $theirs->run(fn () => Product::factory()->create(['name' => 'Their Secret Recipe']));
        $mine = $this->in(fn () => Product::factory()->create(['name' => 'My Nasi Lemak']));

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        $this->get('/admin/products')->assertSee('My Nasi Lemak')->assertDontSee('Their Secret Recipe');
        // Product IDs restart in every tenant database, so the same ID is
        // my own product, never theirs.
        $this->get("/admin/products/{$mine->id}")->assertOk()->assertDontSee('Their Secret Recipe');
    }
}
