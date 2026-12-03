<?php

declare(strict_types=1);

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\UserPermissions;
use App\Filament\Resources\EntryResource;
use App\Filament\Resources\StudentResource;
use App\Models\RolePermission;
use App\Models\StudentEntry;
use App\Models\User;
use App\Support\PermissionMatrix;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

function asAdmin(): User
{
    $admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    test()->actingAs($admin);

    return $admin;
}

it('places every permission in the matrix exactly once', function (): void {
    $placed = collect(PermissionMatrix::modules())
        ->flatMap(fn (array $m) => [...array_values($m['columns']), ...$m['extras']])
        ->map->value;

    expect($placed->duplicates()->all())->toBe([])
        ->and($placed->sort()->values()->all())->toBe(collect(UserPermission::cases())->map->value->sort()->values()->all());

    foreach (['ar', 'en'] as $locale) {
        app()->setLocale($locale);
        foreach (array_keys(PermissionMatrix::modules()) as $module) {
            expect(__("general.user_permissions.matrix.modules.{$module}"))->not->toStartWith('general.');
        }
    }
});

it('stores only exceptions to the role and restores the role default', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $this->get(route('filament.admin.pages.user-permissions'))->assertOk();

    $page = Livewire::test(UserPermissions::class)
        ->call('selectUser', $manager->id)
        ->assertSet('choices.create_student', false)
        ->call('toggle', 'create_student')
        ->call('toggle', 'create_entry')
        ->call('save')
        ->assertHasNoErrors();

    $manager->refresh();
    expect($manager->permission_overrides['permissions'])->toEqualCanonicalizing(['create_student' => true, 'create_entry' => false])
        ->and($manager->hasPermission(UserPermission::CreateStudent))->toBeTrue()
        ->and($manager->hasPermission(UserPermission::CreateEntry))->toBeFalse()
        ->and($manager->hasPermission(UserPermission::ViewEntries))->toBeTrue();

    $page->call('applyPreset', 'inherit')->call('save');
    expect($manager->fresh()->permission_overrides)->toBeNull();
});

it('keeps dependencies consistent while editing', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $manager->id)
        ->call('toggle', 'edit_city')
        ->assertSet('choices.edit_city', true)
        ->assertSet('choices.view_cities', true)
        ->call('toggle', 'manage_city_links')
        ->call('toggle', 'view_cities')
        ->assertSet('choices.view_cities', false)
        ->assertSet('choices.edit_city', false)
        ->assertSet('choices.manage_city_links', false)
        ->call('toggle', 'download_student_qr')
        ->assertSet('choices.view_student_qr', true)
        ->assertSet('choices.view_students', true);
});

it('blocks other roles from managing permissions and applies section denials', function (): void {
    $manager = User::factory()->create(['role' => Roles::CenterAdmin()]);
    $manager->permission_overrides = [
        'role' => Roles::CenterAdmin(),
        'permissions' => ['view_students' => false, 'view_entries' => false],
    ];
    $manager->save();
    $this->actingAs($manager);

    $this->get(route('filament.admin.pages.user-permissions'))->assertForbidden();
    $this->get(route('filament.admin.resources.students.index'))->assertForbidden();
    $this->get(route('filament.admin.resources.entries.index'))->assertForbidden();
    expect(StudentResource::canCreate())->toBeFalse()
        ->and(EntryResource::canEdit(new StudentEntry))->toBeFalse();
});

it('rejects unknown permissions and protected accounts', function (): void {
    $admin = asAdmin();
    $centerManager = User::factory()->create(['role' => Roles::CenterAdmin()]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $centerManager->id)
        ->call('toggle', 'not_a_permission')
        ->assertStatus(422);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $admin->id)
        ->assertSee(__('general.user_permissions.read_only_role'))
        ->call('toggle', 'view_students')
        ->assertForbidden();

    expect($centerManager->fresh()->permission_overrides)->toBeNull();
});

it('stages presets until save', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $page = Livewire::test(UserPermissions::class)
        ->call('selectUser', $manager->id)
        ->call('applyPreset', 'read_only')
        ->assertSet('choices.view_cities', true)
        ->assertSet('choices.edit_student', false);

    expect($manager->fresh()->permission_overrides)->toBeNull();

    $page->call('save');
    expect($manager->fresh()->hasPermission(UserPermission::ViewCities))->toBeTrue()
        ->and($manager->fresh()->hasPermission(UserPermission::EditStudent))->toBeFalse();

    $page->call('applyPreset', 'none')->call('discard')->assertSet('choices.view_cities', true);
});

it('copies another manager\'s effective permissions', function (): void {
    asAdmin();
    $source = User::factory()->create(['role' => Roles::CityAdmin()]);
    $source->permission_overrides = ['role' => Roles::CityAdmin(), 'permissions' => ['view_cities' => true, 'edit_city' => true]];
    $source->save();
    $target = User::factory()->create(['role' => Roles::CityAdmin()]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $target->id)
        ->call('copyFrom', $source->id)
        ->call('save');

    expect($target->fresh()->hasPermission(UserPermission::EditCity))->toBeTrue();
});

it('applies a role setting to its users and preserves an individual choice', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);
    $otherManager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $this->get(route('filament.admin.pages.role-permissions'))->assertOk();

    $rolePage = Livewire::test(RolePermissions::class)
        ->assertSet('tab', 'roles')
        ->call('selectRole', Roles::CityAdmin())
        ->call('toggle', 'create_student')
        ->call('save')
        ->assertHasNoErrors();

    expect(RolePermission::overridesFor(Roles::CityAdmin()))->toBe(['create_student' => true])
        ->and($manager->fresh()->hasPermission(UserPermission::CreateStudent))->toBeTrue()
        ->and(RolePermission::overridesFor(Roles::CenterAdmin()))->toBe([]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $manager->id)
        ->assertSet('choices.create_student', true)
        ->call('toggle', 'create_student')
        ->call('save');

    expect($manager->fresh()->permission_overrides['permissions'])->toBe(['create_student' => false])
        ->and($otherManager->fresh()->hasPermission(UserPermission::CreateStudent))->toBeTrue();

    $rolePage->call('applyPreset', 'inherit')->call('save');
    expect($otherManager->fresh()->hasPermission(UserPermission::CreateStudent))->toBeFalse();
});

it('protects the role page and keeps protected roles read only', function (): void {
    $this->actingAs(User::factory()->create(['role' => Roles::CenterAdmin()]));
    $this->get(route('filament.admin.pages.role-permissions'))->assertForbidden();

    asAdmin();
    foreach ([Roles::GeneralAdmin()] as $role) {
        Livewire::test(RolePermissions::class)
            ->call('selectRole', $role)
            ->assertSee(__('general.user_permissions.read_only_role'))
            ->call('save')
            ->assertForbidden();
    }

    expect(RolePermission::query()->count())->toBe(0);
});

it('records each save with its changes and reason in the history', function (): void {
    $admin = asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $manager->id)
        ->call('toggle', 'edit_city')
        ->set('reason', 'Covering a leave')
        ->call('save')
        ->call('setTab', 'history')
        ->assertSee('Covering a leave')
        ->assertSee($manager->name);

    $log = Activity::query()->where('log_name', UserPermissions::LOG_NAME)->sole();
    expect($log->causer_id)->toBe($admin->id)
        ->and(collect($log->properties['changes'])->pluck('on', 'permission')->all())->toBe(['view_cities' => true, 'edit_city' => true])
        ->and($log->properties['reason'])->toBe('Covering a leave');
});

it('does not log a save with no changes', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    Livewire::test(UserPermissions::class)->call('selectUser', $manager->id)->call('save');

    expect(Activity::query()->where('log_name', UserPermissions::LOG_NAME)->count())->toBe(0);
});

it('renders every tab and target', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CenterAdmin()]);

    Livewire::test(UserPermissions::class)
        ->assertSee(__('general.user_permissions.matrix.pick_user'))
        ->call('selectUser', $manager->id)
        ->assertSee(__('general.user_permissions.matrix.modules.invoices'))
        ->assertSee(__('general.user_permissions.matrix.modules.cities'))
        ->call('setTab', 'roles')
        ->call('selectRole', Roles::CityAdmin())
        ->assertSee(__('general.user_permissions.matrix.modules.invoices'))
        ->call('setTab', 'history')
        ->assertSee(__('general.user_permissions.matrix.history_empty'));
});

it('lets observers be given view and export actions only', function (): void {
    asAdmin();
    $observer = User::factory()->create(['role' => Roles::Observer()]);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $observer->id)
        ->call('toggle', 'edit_student')
        ->assertStatus(422);

    Livewire::test(UserPermissions::class)
        ->call('selectUser', $observer->id)
        ->call('toggle', 'view_cities')
        ->call('toggle', 'view_student_qr')
        ->call('applyPreset', 'full')
        ->assertSet('choices.delete_student', false)
        ->call('save');

    $observer->refresh();
    expect($observer->hasPermission(UserPermission::ViewCities))->toBeTrue()
        ->and($observer->hasPermission(UserPermission::ViewStudentQr))->toBeTrue()
        ->and($observer->hasPermission(UserPermission::DeleteStudent))->toBeFalse()
        ->and($observer->hasPermission(UserPermission::EditCity))->toBeFalse();
});

it('lets meal admins change daily work and only read the rest', function (): void {
    asAdmin();
    $meal = User::factory()->create(['role' => Roles::MealAdmin()]);

    $page = Livewire::test(UserPermissions::class)->call('selectUser', $meal->id);
    foreach (['edit_city', 'view_users', 'view_expenses', 'lock_month'] as $blocked) {
        expect($page->instance()->isAvailable(UserPermission::from($blocked)))->toBeFalse("{$blocked} should be unavailable");
    }

    $page->call('toggle', 'create_student')
        ->call('toggle', 'view_cities')
        ->call('save')
        ->assertHasNoErrors();

    expect($meal->fresh()->hasPermission(UserPermission::CreateStudent))->toBeTrue()
        ->and($meal->fresh()->hasPermission(UserPermission::ViewCities))->toBeTrue();

    Livewire::test(RolePermissions::class)
        ->call('selectRole', Roles::MealAdmin())
        ->call('toggle', 'delete_entry')
        ->call('save')
        ->assertHasNoErrors();

    expect(RolePermission::overridesFor(Roles::MealAdmin()))->toBe(['delete_entry' => true]);
});

it('lets cashiers be given finance actions only', function (): void {
    asAdmin();
    $cashier = User::factory()->create(['role' => Roles::Cashier()]);

    $page = Livewire::test(UserPermissions::class)->call('selectUser', $cashier->id);
    expect($page->instance()->isAvailable(UserPermission::ViewStudents))->toBeFalse()
        ->and($page->get('choices.open_point_of_sale'))->toBeTrue();

    $page->call('toggle', 'collect_invoice')->call('save')->assertHasNoErrors();
    expect($cashier->fresh()->hasPermission(UserPermission::CollectInvoice))->toBeFalse();
});
