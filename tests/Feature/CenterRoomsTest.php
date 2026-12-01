<?php

use App\Enums\Roles;
use App\Filament\Resources\CenterResource\Pages\ListCenters;
use App\Models\Center;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->create(['role' => Roles::GeneralAdmin()]));
    $this->center = testCenter();
    // The panel runs in Arabic; the city select needs a label in that locale.
    $this->center->city->update(['name' => ['en' => 'Test City', 'ar' => 'مدينة تجريبية']]);
});

it('adds rooms to a center that has none', function () {
    Livewire::test(ListCenters::class)
        ->callTableAction('edit', $this->center, [
            'rooms' => [
                ['name' => 'Silent Zone 1', 'seat_capacity' => 12, 'is_rest_area' => false],
                ['name' => 'Garden', 'seat_capacity' => 8, 'is_rest_area' => true],
            ],
        ])
        ->assertHasNoTableActionErrors();

    expect($this->center->rooms()->orderBy('name')->get(['name', 'seat_capacity', 'is_rest_area'])->toArray())->toBe([
        ['name' => 'Garden', 'seat_capacity' => 8, 'is_rest_area' => true],
        ['name' => 'Silent Zone 1', 'seat_capacity' => 12, 'is_rest_area' => false],
    ]);
});

it('corrects, adds and removes rooms of an existing center', function () {
    $wrong = $this->center->rooms()->create(['name' => 'Quite Zone 1', 'seat_capacity' => 320]);
    $removed = $this->center->rooms()->create(['name' => 'Old Room', 'seat_capacity' => 5]);

    // Replace the whole list, as deleting a row in the form does (filling would merge).
    Livewire::test(ListCenters::class)
        ->mountTableAction('edit', $this->center)
        ->set('mountedActions.0.data.rooms', [
            "record-{$wrong->id}" => ['name' => 'Quite Zone 1', 'seat_capacity' => 32, 'is_rest_area' => false],
            'new' => ['name' => 'Social Zone 1', 'seat_capacity' => 38, 'is_rest_area' => false],
        ])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($wrong->fresh()->seat_capacity)->toBe(32)
        ->and($removed->fresh())->toBeNull()
        ->and($this->center->rooms()->pluck('name')->sort()->values()->all())->toBe(['Quite Zone 1', 'Social Zone 1']);
});

it('rejects two rooms with the same name in one center', function () {
    Livewire::test(ListCenters::class)
        ->callTableAction('edit', $this->center, [
            'rooms' => [
                ['name' => 'Silent Zone 1', 'seat_capacity' => 12, 'is_rest_area' => false],
                ['name' => 'Silent Zone 1', 'seat_capacity' => 10, 'is_rest_area' => false],
            ],
        ])
        ->assertHasTableActionErrors();

    expect($this->center->rooms()->count())->toBe(0);
});

it('creates a new center together with its rooms', function () {
    Livewire::test(ListCenters::class)
        ->callAction(CreateAction::class, [
            'name' => ['en' => 'New Center', 'ar' => 'مركز جديد'],
            'phone' => '0000',
            'order' => 1,
            'city_id' => $this->center->city_id,
            'address' => 'Somewhere',
            'rooms' => [
                ['name' => 'Silent Zone 1', 'seat_capacity' => 20, 'is_rest_area' => false],
            ],
        ])
        ->assertHasNoActionErrors();

    $center = Center::query()->latest('id')->first();

    expect($center->id)->not->toBe($this->center->id)
        ->and($center->rooms()->pluck('seat_capacity', 'name')->all())->toBe(['Silent Zone 1' => 20]);
});
