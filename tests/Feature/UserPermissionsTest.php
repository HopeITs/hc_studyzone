<?php

declare(strict_types=1);

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\EntryResource;
use App\Filament\Resources\StudentResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\ManageRolePermissions;
use App\Filament\Resources\UserResource\Pages\ManageUserPermissions;
use App\Filament\Resources\UserResource\Pages\PermissionHistory;
use App\Models\Center;
use App\Models\City;
use App\Models\RolePermission;
use App\Models\StudentEntry;
use App\Models\User;
use App\Support\PermissionMatrix;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

function asAdmin(): User
{
    $admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    test()->actingAs($admin);

    return $admin;
}

function permissionsOf(User $user): Testable
{
    return Livewire::test(ManageUserPermissions::class, ['record' => $user->getKey()]);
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

it('puts the existing finance actions in the matrix columns', function (): void {
    $modules = PermissionMatrix::modules();

    expect($modules['shifts']['columns'])->toBe(['view' => UserPermission::ViewShifts, 'create' => UserPermission::OpenShift, 'edit' => UserPermission::CloseShift, 'export' => UserPermission::PrintShiftReport])
        ->and($modules['shifts']['extras'])->toBe([UserPermission::OpenBackdatedShift])
        ->and($modules['financial_report']['columns'])->toBe(['view' => UserPermission::ViewFinancialReport, 'export' => UserPermission::PrintFinancialReport])
        ->and($modules['invoices']['columns']['delete'])->toBe(UserPermission::CancelInvoice);

    // The general admin can switch each of them for a city admin.
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);
    permissionsOf($manager)
        ->call('toggle', 'open_shift')
        ->assertSet('choices.open_shift', true)
        ->assertSet('choices.view_shifts', true)
        ->call('toggle', 'cancel_invoice')
        ->call('save')
        ->assertHasNoErrors();

    expect($manager->fresh()->hasPermission(UserPermission::OpenShift))->toBeTrue()
        ->and($manager->fresh()->hasPermission(UserPermission::CancelInvoice))->toBeTrue();
});

it('stores only exceptions to the role and restores the role default', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $this->get(UserResource::getUrl('permissions', ['record' => $manager]))->assertOk();

    $page = permissionsOf($manager)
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

    permissionsOf($manager)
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

    $this->get(UserResource::getUrl('roles'))->assertForbidden();
    $this->get(UserResource::getUrl('history'))->assertForbidden();
    // Accounts outside the viewer's reach are not even found.
    $this->get(UserResource::getUrl('permissions', ['record' => $manager]))->assertNotFound();
    $this->get(route('filament.admin.resources.students.index'))->assertForbidden();
    $this->get(route('filament.admin.resources.entries.index'))->assertForbidden();
    expect(StudentResource::canCreate())->toBeFalse()
        ->and(EntryResource::canEdit(new StudentEntry))->toBeFalse();
});

it('rejects unknown permissions and protected accounts', function (): void {
    $admin = asAdmin();
    $centerManager = User::factory()->create(['role' => Roles::CenterAdmin()]);

    permissionsOf($centerManager)
        ->call('toggle', 'not_a_permission')
        ->assertStatus(422);

    permissionsOf($admin)
        ->assertSee(__('general.user_permissions.read_only_role'))
        ->call('toggle', 'view_students')
        ->assertForbidden();

    expect($centerManager->fresh()->permission_overrides)->toBeNull();
});

it('stages presets until save', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $page = permissionsOf($manager)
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

    permissionsOf($target)
        ->call('copyFrom', $source->id)
        ->call('save');

    expect($target->fresh()->hasPermission(UserPermission::EditCity))->toBeTrue();
});

it('applies a role setting to its users and preserves an individual choice', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);
    $otherManager = User::factory()->create(['role' => Roles::CityAdmin()]);

    $this->get(UserResource::getUrl('roles'))->assertOk();

    $rolePage = Livewire::test(ManageRolePermissions::class)
        ->assertSet('tab', 'roles')
        ->call('selectRole', Roles::CityAdmin())
        ->call('toggle', 'create_student')
        ->call('save')
        ->assertHasNoErrors();

    expect(RolePermission::overridesFor(Roles::CityAdmin()))->toBe(['create_student' => true])
        ->and($manager->fresh()->hasPermission(UserPermission::CreateStudent))->toBeTrue()
        ->and(RolePermission::overridesFor(Roles::CenterAdmin()))->toBe([]);

    permissionsOf($manager)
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
    $this->get(UserResource::getUrl('roles'))->assertForbidden();

    asAdmin();
    foreach ([Roles::GeneralAdmin()] as $role) {
        Livewire::test(ManageRolePermissions::class)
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

    permissionsOf($manager)
        ->call('toggle', 'edit_city')
        ->set('reason', 'Covering a leave')
        ->call('save');

    $this->get(UserResource::getUrl('history'))->assertOk();
    Livewire::test(PermissionHistory::class)
        ->assertSee('Covering a leave')
        ->assertSee($manager->name);

    $log = Activity::query()->where('log_name', UserResource::PERMISSIONS_LOG)->sole();
    expect($log->causer_id)->toBe($admin->id)
        ->and(collect($log->properties['changes'])->pluck('on', 'permission')->all())->toBe(['view_cities' => true, 'edit_city' => true])
        ->and($log->properties['reason'])->toBe('Covering a leave');
});

it('does not log a save with no changes', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    permissionsOf($manager)->call('save');

    expect(Activity::query()->where('log_name', UserResource::PERMISSIONS_LOG)->count())->toBe(0);
});

it('renders every tab and target', function (): void {
    asAdmin();
    $manager = User::factory()->create(['role' => Roles::CenterAdmin()]);

    $this->get(UserResource::getUrl('index'))->assertOk()
        ->assertSee(__('general.user_permissions.matrix.tabs.roles'))
        ->assertSee(__('general.user_permissions.matrix.tabs.history'));
    $this->get(UserResource::getUrl('edit', ['record' => $manager]))->assertOk()
        ->assertSee(__('general.user_permissions.matrix.tabs.permissions'));

    permissionsOf($manager)
        ->assertSee(__('general.user_permissions.matrix.modules.invoices'))
        ->assertSee(__('general.user_permissions.matrix.modules.cities'));

    Livewire::test(ManageRolePermissions::class)
        ->assertSee(__('general.user_permissions.matrix.pick_role'))
        ->call('selectRole', Roles::CityAdmin())
        ->assertSee(__('general.user_permissions.matrix.modules.invoices'));

    Livewire::test(PermissionHistory::class)
        ->assertSee(__('general.user_permissions.matrix.history_empty'));

    $this->get('/user-permissions')->assertRedirect('/users');
    $this->get('/role-permissions')->assertRedirect('/users/roles');
});

it('lets observers be given view and export actions only', function (): void {
    asAdmin();
    $observer = User::factory()->create(['role' => Roles::Observer()]);

    permissionsOf($observer)
        ->call('toggle', 'edit_student')
        ->assertStatus(422);

    permissionsOf($observer)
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

    $page = permissionsOf($meal);
    foreach (['edit_city', 'view_users', 'view_expenses', 'lock_month'] as $blocked) {
        expect($page->instance()->isAvailable(UserPermission::from($blocked)))->toBeFalse("{$blocked} should be unavailable");
    }

    $page->call('toggle', 'create_student')
        ->call('toggle', 'view_cities')
        ->call('save')
        ->assertHasNoErrors();

    expect($meal->fresh()->hasPermission(UserPermission::CreateStudent))->toBeTrue()
        ->and($meal->fresh()->hasPermission(UserPermission::ViewCities))->toBeTrue();

    Livewire::test(ManageRolePermissions::class)
        ->call('selectRole', Roles::MealAdmin())
        ->call('toggle', 'delete_entry')
        ->call('save')
        ->assertHasNoErrors();

    expect(RolePermission::overridesFor(Roles::MealAdmin()))->toBe(['delete_entry' => true]);
});

it('lets cashiers be given finance actions only', function (): void {
    asAdmin();
    $cashier = User::factory()->create(['role' => Roles::Cashier()]);

    $page = permissionsOf($cashier);
    expect($page->instance()->isAvailable(UserPermission::ViewStudents))->toBeFalse()
        ->and($page->get('choices.open_point_of_sale'))->toBeTrue();

    $page->call('toggle', 'collect_invoice')->call('save')->assertHasNoErrors();
    expect($cashier->fresh()->hasPermission(UserPermission::CollectInvoice))->toBeFalse();
});

// ----- Accounts: who may create, edit and look ---------------------------------

it('lets the general admin create an account and opens its permissions', function (): void {
    asAdmin();
    // The city select lists names in the current language, so give it both.
    $city = City::create(['name' => ['en' => 'Homs', 'ar' => 'حمص'], 'code' => 'HM-'.Str::random(6)]);
    $center = Center::factory()->create(['city_id' => $city->id]);

    $this->get(UserResource::getUrl('create'))->assertOk();

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'New Cashier',
            'email' => 'new.cashier@example.test',
            'password' => 'a-strong-password',
            'role' => Roles::Cashier(),
            'city_id' => $center->city_id,
            'center_id' => $center->id,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(UserResource::getUrl('permissions', ['record' => User::query()->where('email', 'new.cashier@example.test')->sole()]));

    $user = User::query()->where('email', 'new.cashier@example.test')->sole();
    expect((int) $user->role)->toBe(Roles::Cashier())
        ->and($user->center_id)->toBe($center->id)
        ->and((bool) $user->is_active)->toBeTrue()
        ->and(Hash::check('a-strong-password', $user->password))->toBeTrue();
});

it('rejects a new account with a taken email or no password', function (): void {
    asAdmin();
    $taken = User::factory()->create();

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'Copy', 'email' => $taken->email, 'password' => '', 'role' => Roles::Observer()])
        ->call('create')
        ->assertHasFormErrors(['email' => 'unique', 'password' => 'required']);

    expect(User::query()->where('name', 'Copy')->exists())->toBeFalse();
});

it('lets a city admin only view the accounts and permissions of their city', function (): void {
    $center = testCenter();
    $cityAdmin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $center->city_id]);
    $cashier = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => $center->city_id, 'center_id' => $center->id]);
    $elsewhere = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => testCenter()->city_id]);
    $this->actingAs($cityAdmin);

    $this->get(UserResource::getUrl('index'))->assertOk()->assertSee($cashier->name)->assertDontSee($elsewhere->email);
    $this->get(UserResource::getUrl('create'))->assertForbidden();
    $this->get(UserResource::getUrl('edit', ['record' => $cashier]))->assertForbidden();
    $this->get(UserResource::getUrl('roles'))->assertForbidden();
    $this->get(UserResource::getUrl('permissions', ['record' => $elsewhere]))->assertNotFound();
    $this->get(UserResource::getUrl('permissions', ['record' => $cashier]))->assertOk()
        ->assertSee(__('general.user_permissions.read_only_viewer'));

    expect(UserResource::canCreate())->toBeFalse()
        ->and(UserResource::canDelete($cashier))->toBeFalse();

    permissionsOf($cashier)->call('toggle', 'collect_invoice')->assertForbidden();
    permissionsOf($cashier)->call('applyPreset', 'none')->assertForbidden();
    expect($cashier->fresh()->permission_overrides)->toBeNull();
});

it('ignores an old grant that let a manager create accounts', function (): void {
    $center = testCenter();
    $cityAdmin = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $center->city_id]);
    $cityAdmin->permission_overrides = ['role' => Roles::CityAdmin(), 'permissions' => ['create_user' => true, 'edit_user' => true, 'delete_user' => true]];
    $cityAdmin->save();
    $this->actingAs($cityAdmin);

    expect(UserResource::canCreate())->toBeFalse();
    $this->get(UserResource::getUrl('create'))->assertForbidden();

    foreach (['create_user', 'edit_user', 'delete_user', 'toggle_user_active'] as $permission) {
        expect(PermissionMatrix::unavailableReason(UserPermission::from($permission), Roles::CityAdmin()))->not->toBeNull();
    }
});

it('keeps center admins and cashiers out of the users page', function (Roles $role): void {
    $center = testCenter();
    $user = User::factory()->create(['role' => $role->value, 'city_id' => $center->city_id, 'center_id' => $center->id]);
    $user->permission_overrides = ['role' => $role->value, 'permissions' => ['view_users' => true]];
    $user->save();
    $this->actingAs($user);

    expect(UserResource::canViewAny())->toBeFalse();
    $this->get(UserResource::getUrl('index'))->assertForbidden();
})->with([
    'center admin' => [Roles::CenterAdmin],
    'cashier' => [Roles::Cashier],
]);
