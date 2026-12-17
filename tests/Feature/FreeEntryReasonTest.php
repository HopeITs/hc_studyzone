<?php

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Models\DiscountReason;
use App\Models\Street;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Models\User;
use App\Support\DiscountReasonField;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->center = testCenter();
    $this->admin = User::factory()->create(['role' => Roles::GeneralAdmin()]);
    $street = Street::create(['name' => ['en' => 'Test Street'], 'city_id' => $this->center->city_id]);
    $this->student = Student::factory()->create(['street_id' => $street->id]);
});

function freeEntry($test, array $attributes = []): StudentEntry
{
    return StudentEntry::create([
        'student_id' => $test->student->id,
        'center_id' => $test->center->id,
        'user_id' => $test->admin->id,
        'entry_type' => EntryType::Free(),
        'entry_time' => today()->toDateString().' 10:00:00',
        ...$attributes,
    ]);
}

function freeReason(string $name): DiscountReason
{
    return DiscountReason::query()->where('kind', DiscountReason::KIND_FREE)->where('name', $name)->firstOrFail();
}

it('starts with the six free reasons, each with a note on when to pick it', function () {
    $reasons = DiscountReason::query()->where('kind', DiscountReason::KIND_FREE)->orderBy('id')->get();

    expect($reasons->pluck('name')->all())->toBe([
        'متطوع / عضو فريق',
        'ظرف مادي / حالة إنسانية',
        'مستفيد من برنامج أو شريك',
        'زيارة تعريفية / أول مرة',
        'مكافأة / تفوّق',
        'تعويض عن خلل',
    ])
        ->and($reasons->every(fn (DiscountReason $reason): bool => filled($reason->description)))->toBeTrue()
        ->and(DiscountReason::options(DiscountReason::KIND_FREE))->toHaveCount(6)
        ->and(DiscountReason::options(DiscountReason::KIND_REDUCED))->toHaveCount(3);
});

it('requires a reason or an «other» note on a new free entry', function () {
    expect(fn () => freeEntry($this))->toThrow(ValidationException::class);

    $listed = freeEntry($this, ['discount_reason_id' => freeReason('تعويض عن خلل')->id]);
    $other = freeEntry($this, ['discount_note' => 'ضيف المدير']);

    expect($listed->discountReasonLabel())->toBe('تعويض عن خلل')
        ->and($other->discountReasonLabel())->toBe('أخرى: ضيف المدير');
});

it('refuses a reason of the other kind', function () {
    $reducedReason = DiscountReason::query()->where('kind', DiscountReason::KIND_REDUCED)->firstOrFail();

    expect(fn () => freeEntry($this, ['discount_reason_id' => $reducedReason->id]))
        ->toThrow(ValidationException::class);
});

it('keeps an old free entry without a reason when it is edited, but not when it becomes free', function () {
    // A free entry recorded before the free reasons.
    $id = (string) Str::uuid();
    DB::table('student_entries')->insert([
        'id' => $id,
        'student_id' => $this->student->id,
        'center_id' => $this->center->id,
        'user_id' => $this->admin->id,
        'entry_type' => EntryType::Free(),
        'entry_time' => today()->toDateString().' 09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $old = StudentEntry::query()->findOrFail($id);

    $old->update(['entry_time' => today()->toDateString().' 11:00:00']);

    expect($old->fresh()->discount_reason_id)->toBeNull()
        ->and($old->fresh()->discountReasonLabel())->toBeNull();

    $daily = StudentEntry::create([
        'student_id' => $this->student->id,
        'center_id' => $this->center->id,
        'user_id' => $this->admin->id,
        'entry_type' => EntryType::Daily(),
        'entry_time' => today()->toDateString().' 12:00:00',
    ]);

    expect(fn () => $daily->update(['entry_type' => EntryType::Free()]))->toThrow(ValidationException::class);
});

it('fills the entry form with the reason, «other», or nothing for an old free entry', function () {
    $listed = freeEntry($this, ['discount_reason_id' => freeReason('مكافأة / تفوّق')->id]);
    $other = freeEntry($this, ['discount_note' => 'ضيف']);
    $old = new StudentEntry(['entry_type' => EntryType::Free()]);

    expect(DiscountReasonField::fill($listed)['discount_reason'])->toBe($listed->discount_reason_id)
        ->and(DiscountReasonField::fill($other)['discount_reason'])->toBe(DiscountReasonField::OTHER)
        ->and(DiscountReasonField::fill($old)['discount_reason'])->toBeNull();
});
