<?php

declare(strict_types=1);

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\CityResource;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\LockedMonthResource\Pages\ListLockedMonths;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ManageRolePermissions;
use App\Filament\Resources\UserResource\Pages\ManageUserPermissions;
use App\Models\City;
use App\Models\Expense;
use App\Models\Street;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

function catalogCity(): City
{
    return City::create(['name' => ['en' => 'City '.Str::random(4)], 'code' => 'C-'.Str::random(6)]);
}

function grant(User $user, array $permissions): User
{
    $user->permission_overrides = ['role' => (int) $user->role, 'permissions' => $permissions];
    $user->save();

    return $user->fresh();
}

it('keeps every catalog permission on its previous role default', function (): void {
    foreach (UserPermission::catalogGroups() as $permissions) {
        foreach ($permissions as $permission) {
            expect($permission->defaultFor(Roles::GeneralAdmin()))->toBeTrue("general admin lost {$permission->value}");
        }
    }

    expect(UserPermission::ViewCities->defaultFor(Roles::Observer()))->toBeTrue()
        ->and(UserPermission::ViewCities->defaultFor(Roles::CityAdmin()))->toBeFalse()
        ->and(UserPermission::EditService->defaultFor(Roles::CityAdmin()))->toBeTrue()
        ->and(UserPermission::DeleteService->defaultFor(Roles::CityAdmin()))->toBeFalse()
        ->and(UserPermission::ViewStudentQr->defaultFor(Roles::Observer()))->toBeFalse()
        ->and(UserPermission::OpenShift->defaultFor(Roles::Cashier()))->toBeTrue()
        ->and(UserPermission::ChangeUserRole->defaultFor(Roles::CityAdmin()))->toBeFalse();
});

it('has a label for every catalog permission in both languages', function (): void {
    foreach (['ar', 'en'] as $locale) {
        app()->setLocale($locale);

        foreach (UserPermission::catalogGroups() as $group => $permissions) {
            expect(__("general.user_permissions.catalog.{$group}.actions"))->toHaveCount(count($permissions));
        }
    }
});

it('saves catalog choices from the permissions page and enforces them', function (): void {
    $own = catalogCity();
    $other = catalogCity();
    $manager = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $own->id]);

    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));

    Livewire::test(ManageUserPermissions::class, ['record' => $manager->getKey()])
        ->call('toggle', 'edit_city')
        ->call('save')
        ->assertHasNoErrors();

    $manager->refresh();
    expect($manager->hasPermission(UserPermission::ViewCities))->toBeTrue()
        ->and($manager->hasPermission(UserPermission::DeleteCity))->toBeFalse();

    $this->actingAs($manager);
    $this->get(CityResource::getUrl('index'))->assertOk();

    expect(CityResource::getEloquentQuery()->pluck('id')->all())->toBe([$own->id])
        ->and(CityResource::canEdit($own))->toBeTrue()
        ->and(CityResource::canEdit($other))->toBeFalse()
        ->and(CityResource::canDelete($own))->toBeFalse();
});

it('denies a catalog action without its view permission', function (): void {
    $manager = grant(User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => catalogCity()->id]), [
        'edit_city' => true,
    ]);
    $this->actingAs($manager);

    expect(CityResource::canViewAny())->toBeFalse()
        ->and(CityResource::canEdit(City::find($manager->city_id)))->toBeFalse();
});

it('never lets a granted manager create, change or promote an account', function (): void {
    $city = catalogCity();
    $manager = grant(User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $city->id]), [
        'view_users' => true, 'create_user' => true, 'edit_user' => true, 'change_user_role' => true,
    ]);
    $admin = User::factory()->create(['role' => Roles::GeneralAdmin(), 'city_id' => $city->id]);
    $peer = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $city->id]);
    $cashier = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => $city->id]);
    $elsewhere = User::factory()->create(['role' => Roles::Cashier(), 'city_id' => catalogCity()->id]);
    $this->actingAs($manager);

    expect(UserResource::getEloquentQuery()->pluck('id')->all())->toBe([$cashier->id])
        ->and(UserResource::canEdit($admin))->toBeFalse()
        ->and(UserResource::canEdit($peer))->toBeFalse()
        ->and(UserResource::canEdit($manager))->toBeFalse()
        ->and(UserResource::canEdit($elsewhere))->toBeFalse()
        ->and(UserResource::canView($cashier))->toBeTrue()
        // Only the general admin changes accounts, whatever was granted earlier.
        ->and(UserResource::canEdit($cashier))->toBeFalse()
        ->and(UserResource::canCreate())->toBeFalse();

    expect(fn () => UserResource::enforceScope(['role' => Roles::GeneralAdmin()], editing: false))
        ->toThrow(ValidationException::class);

    $data = UserResource::enforceScope(['role' => Roles::Cashier(), 'city_id' => 999], editing: false);
    expect($data['city_id'])->toBe($city->id);
});

it('offers financial actions to city and center admins', function (): void {
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    $centerManager = User::factory()->create(['role' => Roles::CenterAdmin()]);

    $page = Livewire::test(ManageUserPermissions::class, ['record' => $centerManager->getKey()]);
    expect($page->instance()->isAvailable(UserPermission::ViewExpenses))->toBeTrue()
        ->and($page->get('choices.open_point_of_sale'))->toBeTrue()
        ->and($page->get('choices.view_expenses'))->toBeFalse();

    $page = Livewire::test(ManageRolePermissions::class)->call('selectRole', Roles::Observer());
    expect($page->instance()->isAvailable(UserPermission::ViewExpenses))->toBeFalse();
});

it('guards table delete actions through the resource rules', function (): void {
    $center = testCenter();
    openShift($center);
    $expense = Expense::factory()->create(['center_id' => $center->id]);

    $this->actingAs(User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $center->city_id]));
    expect(ExpenseResource::getDeleteAuthorizationResponse($expense)->allowed())->toBeFalse();

    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    expect(ExpenseResource::getDeleteAuthorizationResponse($expense)->allowed())->toBeTrue();
});

it('requires the lock and unlock permissions to change a month', function (): void {
    $manager = grant(User::factory()->create(['role' => Roles::CityAdmin()]), [
        'view_locked_months' => true,
        'unlock_month' => true,
    ]);
    $this->actingAs($manager);

    Livewire::test(ListLockedMonths::class)
        ->call('setMonthLock', (int) now()->year, (int) now()->month, true)
        ->assertForbidden();
});

it('requires the QR download permission', function (): void {
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => catalogCity()->id]);
    $student = Student::factory()->create(['street_id' => $street->id]);

    $this->actingAs(User::factory()->create(['role' => Roles::Observer()]));
    $this->get(route('download-qr-code', ['uuid' => $student->id]))->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    $this->get(route('download-qr-code', ['uuid' => $student->id]))->assertOk();
});

it('renders every permission-gated page for the right roles', function (): void {
    $center = testCenter();
    $pages = [
        'pages.reports', 'pages.financial-report', 'resources.users.roles', 'resources.users.history',
        'resources.activitylogs.index', 'resources.cash-shifts.index', 'resources.centers.index',
        'resources.cities.index', 'resources.education.index', 'resources.entry-audit.index',
        'resources.expenses.index', 'resources.expenses.create', 'resources.inventory-items.index',
        'resources.inventory-items.create', 'resources.month-locks.index', 'resources.service-categories.index',
        'resources.services.index', 'resources.services.create', 'resources.streets.index',
        'resources.student-audit.index', 'resources.users.index', 'resources.users.create',
    ];

    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    foreach ($pages as $page) {
        $this->get(route("filament.admin.{$page}"))->assertOk();
    }

    // A city admin granted the extra cards reaches them inside their city.
    $manager = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $center->city_id]);
    grant($manager, collect(UserPermission::catalogGroups())->flatten()->mapWithKeys(fn (UserPermission $p) => [$p->value => true])->all());
    $this->actingAs($manager->fresh());
    // Account changes and permission settings stay with the general admin.
    $adminOnly = ['resources.users.roles', 'resources.users.history', 'resources.users.create'];
    foreach (array_diff($pages, $adminOnly) as $page) {
        $this->get(route("filament.admin.{$page}"))->assertOk();
    }
    foreach ($adminOnly as $page) {
        $this->get(route("filament.admin.{$page}"))->assertForbidden();
    }

    // Without overrides the same manager keeps the old, narrower access, but sees their city's accounts.
    $plain = User::factory()->create(['role' => Roles::CityAdmin(), 'city_id' => $center->city_id]);
    $this->actingAs($plain);
    foreach (['resources.cities.index', 'resources.month-locks.index', 'resources.activitylogs.index'] as $page) {
        $this->get(route("filament.admin.{$page}"))->assertForbidden();
    }
    $this->get(route('filament.admin.resources.users.index'))->assertOk();
});

it('logs only the changed user fields and never the password', function (): void {
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    $manager = User::factory()->create(['role' => Roles::CityAdmin()]);

    grant($manager, ['view_cities' => true]);

    $activity = Activity::query()
        ->where('subject_type', User::class)->where('subject_id', $manager->id)
        ->where('description', 'updated')->latest('id')->firstOrFail();

    expect(array_keys($activity->properties['attributes']))->toContain('permission_overrides')
        ->not->toContain('password')
        ->not->toContain('name')
        ->and($activity->properties['attributes']['permission_overrides']['permissions'])->toBe(['view_cities' => true])
        ->and(json_encode($activity->properties->all()))->not->toContain('$2y$');

    $manager->update(['password' => 'another-secret']);
    $last = Activity::query()->latest('id')->first();
    expect(json_encode($last->properties->all()))->not->toContain('$2y$');
});
