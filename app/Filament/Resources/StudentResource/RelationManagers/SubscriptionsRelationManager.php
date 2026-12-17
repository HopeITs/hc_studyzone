<?php

declare(strict_types=1);

namespace App\Filament\Resources\StudentResource\RelationManagers;

use App\Enums\EntryType;
use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\AdmissionCategoryResource;
use App\Filament\Resources\EntryResource;
use App\Models\AdmissionPrice;
use App\Models\Center;
use App\Models\Student;
use App\Models\StudentSubscription;
use App\Support\FinanceDisplay;
use App\Support\MonthlySubscription;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema as Database;
use Illuminate\Validation\ValidationException;

/**
 * The monthly subscriptions registered for a student: who paid how much,
 * in which center, from which day to which day. Whoever may record the
 * student's entries may register them.
 */
class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return EntryResource::canViewAny() && Database::hasTable('student_subscriptions');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('general.subscriptions.title');
    }

    // Subscriptions are also added from the student's view page.
    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canCreateFor(Student $student): bool
    {
        return Database::hasTable('student_subscriptions') && EntryResource::canCreateForStudent($student);
    }

    public static function canChange(StudentSubscription $subscription, UserPermission $permission): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->hasPermission(UserPermission::ViewEntries)
            && $user->hasPermission($permission)
            && ! $subscription->isLocked()
            && static::allowsCenter((int) $subscription->center_id);
    }

    /** The centers the user works in: all, those of their city, or their own. */
    protected static function centerScope(Builder $query): Builder
    {
        $user = auth()->user();

        return match (true) {
            in_array($user->role, [Roles::GeneralAdmin(), Roles::Observer()], true) => $query,
            in_array($user->role, [Roles::CityAdmin(), Roles::MealAdmin()], true) => $query->where('city_id', $user->city_id),
            default => $query->where('id', $user->center_id),
        };
    }

    public static function allowsCenter(int $centerId): bool
    {
        return static::centerScope(Center::query())->where('id', $centerId)->exists();
    }

    /**
     * The user's centers that have a monthly subscription price in the
     * admission categories on the day the subscription starts.
     *
     * @return array<int, string>
     */
    public static function centerOptions(mixed $date = null): array
    {
        $priced = AdmissionPrice::centerIdsOn(EntryType::Monthly, Carbon::parse($date ?: today())->toDateString());

        return static::centerScope(Center::query()->where('is_active', 1))
            ->when($priced !== null, fn (Builder $query) => $query->whereIn('id', $priced))
            ->orderBy('order')
            ->get()
            ->pluck('name', 'id')
            ->all();
    }

    protected static function defaultCenterId(): ?int
    {
        $options = static::centerOptions();
        $own = auth()->user()->center_id;

        return match (true) {
            $own !== null && array_key_exists($own, $options) => (int) $own,
            count($options) === 1 => (int) array_key_first($options),
            default => null,
        };
    }

    /** The center's monthly subscription price on a day, as shown in the form. */
    protected static function suggestedAmount(mixed $centerId, mixed $date): ?int
    {
        if (! $centerId) {
            return null;
        }

        $amount = AdmissionPrice::amountOn(
            (int) $centerId,
            EntryType::Monthly,
            Carbon::parse($date ?: today())->toDateString(),
        );

        return $amount === null ? null : (FinanceDisplay::enabled() ? $amount * 100 : $amount);
    }

    /** The form, shared with the "add subscription" button of the students table. */
    public static function formComponents(): array
    {
        return [
            Select::make('center_id')
                ->label(__('general.subscriptions.center'))
                ->helperText(__('general.subscriptions.center_help'))
                ->options(fn (Get $get): array => static::centerOptions($get('starts_on')))
                ->validationMessages(['in' => __('general.subscriptions.errors.center_without_subscription')])
                ->default(fn (): ?int => static::defaultCenterId())
                ->searchable()
                ->required()
                ->live()
                ->afterStateUpdated(fn ($state, Get $get, Set $set) => $set('amount', static::suggestedAmount($state, $get('starts_on')))),
            TextInput::make('amount')
                ->label(__('general.subscriptions.amount'))
                ->helperText(__('general.subscriptions.amount_help'))
                ->suffix(fn (): string => AdmissionCategoryResource::currency())
                ->default(fn (): ?int => static::suggestedAmount(static::defaultCenterId(), today()))
                // Always the price of the admission categories, read again on saving.
                ->readOnly()
                ->dehydrated(false),
            DatePicker::make('starts_on')
                ->label(__('general.subscriptions.starts_on'))
                ->default(fn (): string => today()->toDateString())
                ->required()
                ->live()
                ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                    if ($state) {
                        $set('ends_on', MonthlySubscription::coveredUntil(Carbon::parse($state))->toDateString());
                        $set('amount', static::suggestedAmount($get('center_id'), $state));
                    }
                }),
            DatePicker::make('ends_on')
                ->label(__('general.subscriptions.ends_on'))
                ->helperText(__('general.subscriptions.ends_on_help'))
                ->default(fn (): string => MonthlySubscription::coveredUntil(today())->toDateString())
                ->afterOrEqual('starts_on')
                ->required(),
            Textarea::make('notes')
                ->label(__('general.subscriptions.notes'))
                ->maxLength(500)
                ->columnSpanFull(),
        ];
    }

    /** Register a subscription for a student from the form. */
    public static function store(Student $student, array $data): StudentSubscription
    {
        abort_unless(static::canCreateFor($student), 403);

        return static::reportingErrors(function () use ($student, $data): StudentSubscription {
            static::assertCenterAllowed((int) $data['center_id']);

            return $student->subscriptions()->create(static::attributes($data) + ['user_id' => auth()->id()]);
        });
    }

    public static function change(StudentSubscription $subscription, array $data): StudentSubscription
    {
        abort_unless(static::canChange($subscription, UserPermission::EditEntry), 403);

        return static::reportingErrors(function () use ($subscription, $data): StudentSubscription {
            static::assertCenterAllowed((int) $data['center_id']);
            $subscription->update(static::attributes($data, $subscription));

            return $subscription;
        });
    }

    /**
     * The amount is the monthly subscription price of the center on the
     * start day; a subscription keeps the amount it was paid with as long
     * as its center and start stay.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException when the center has no monthly subscription
     */
    protected static function attributes(array $data, ?StudentSubscription $current = null): array
    {
        $centerId = (int) $data['center_id'];
        $start = Carbon::parse($data['starts_on'])->toDateString();

        $unchanged = $current !== null
            && $current->center_id === $centerId
            && $current->starts_on->toDateString() === $start;

        return [
            'center_id' => $centerId,
            'amount' => $unchanged ? $current->amount : StudentSubscription::approvedAmount($centerId, $start),
            'starts_on' => $start,
            'ends_on' => Carbon::parse($data['ends_on'])->toDateString(),
            'notes' => $data['notes'] ?? null,
        ];
    }

    /** @throws ValidationException */
    protected static function assertCenterAllowed(int $centerId): void
    {
        if (! static::allowsCenter($centerId)) {
            throw ValidationException::withMessages([
                'center_id' => __('general.subscriptions.errors.center_not_allowed'),
            ]);
        }
    }

    /**
     * Run a change; a refused one is shown as a notification and keeps the
     * modal open.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public static function reportingErrors(callable $change): mixed
    {
        try {
            return $change();
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title(__('general.subscriptions.not_saved'))
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            throw new Halt;
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(static::formComponents());
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['center', 'user']))
            ->modelLabel(__('general.subscriptions.single'))
            ->pluralModelLabel(__('general.subscriptions.plural'))
            ->description(__('general.subscriptions.help'))
            ->defaultSort('starts_on', 'desc')
            ->columns([
                TextColumn::make('center.name')
                    ->label(__('general.labels.center')),
                TextColumn::make('amount')
                    ->label(__('general.subscriptions.amount'))
                    ->formatStateUsing(fn (int $state): string => FinanceDisplay::format($state).' '.AdmissionCategoryResource::currency())
                    ->sortable(),
                TextColumn::make('starts_on')
                    ->label(__('general.subscriptions.starts_on'))
                    ->date('Y-m-d')
                    ->sortable(),
                TextColumn::make('ends_on')
                    ->label(__('general.subscriptions.ends_on'))
                    // The end with the days its center was closed added.
                    ->state(fn (StudentSubscription $record): string => $record->effectiveEndsOn()->toDateString())
                    ->description(fn (StudentSubscription $record): ?string => ($days = $record->closureDays()) > 0
                        ? __('general.subscriptions.closure_days', ['days' => $days])
                        : null)
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('general.subscriptions.status'))
                    ->state(fn (StudentSubscription $record): string => $record->status())
                    ->formatStateUsing(fn (string $state): string => __('general.admission_preview.'.$state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'scheduled' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('user.name')
                    ->label(__('general.subscriptions.recorded_by'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('notes')
                    ->label(__('general.subscriptions.notes'))
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('general.subscriptions.add'))
                    ->icon('heroicon-o-plus-circle')
                    ->modalHeading(__('general.subscriptions.add'))
                    ->modalDescription(__('general.subscriptions.help'))
                    ->createAnother(false)
                    ->visible(fn (): bool => static::canCreateFor($this->getOwnerRecord()))
                    ->using(fn (array $data): StudentSubscription => static::store($this->getOwnerRecord(), $data))
                    ->successNotificationTitle(__('general.subscriptions.saved')),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (StudentSubscription $record): bool => static::canChange($record, UserPermission::EditEntry))
                    ->fillForm(fn (StudentSubscription $record): array => [
                        'center_id' => $record->center_id,
                        'amount' => FinanceDisplay::enabled() ? $record->amount * 100 : $record->amount,
                        'starts_on' => $record->starts_on->toDateString(),
                        'ends_on' => $record->ends_on->toDateString(),
                        'notes' => $record->notes,
                    ])
                    ->using(fn (StudentSubscription $record, array $data): StudentSubscription => static::change($record, $data))
                    ->successNotificationTitle(__('general.subscriptions.saved')),
                DeleteAction::make()
                    ->modalDescription(__('general.subscriptions.delete_help'))
                    ->visible(fn (StudentSubscription $record): bool => static::canChange($record, UserPermission::DeleteEntry))
                    ->using(function (StudentSubscription $record): bool {
                        abort_unless(static::canChange($record, UserPermission::DeleteEntry), 403);

                        return static::reportingErrors(fn (): bool => (bool) $record->delete());
                    }),
            ]);
    }
}
