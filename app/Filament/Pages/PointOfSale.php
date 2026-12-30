<?php

namespace App\Filament\Pages;

use App\Enums\EntryType;
use App\Enums\InvoiceStatus;
use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\StudentResource;
use App\Models\AdmissionPrice;
use App\Models\CashShift;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Student;
use App\Models\StudentEntry;
use App\Services\PosService;
use App\Support\FinanceAccess;
use App\Support\PosCatalog;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class PointOfSale extends Page
{
    use InteractsWithActions;
    use InteractsWithForms;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static string|\UnitEnum|null $navigationGroup = 'النظام المالي';

    protected static ?string $slug = 'pos';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.point-of-sale';

    public ?int $centerId = null;

    public string $activeTab = 'all';

    public string $search = '';

    /**
     * Cart lines keyed by "i-{id}" (inventory) or "s-{id}" (service):
     * ['kind', 'id', 'name', 'unit_price', 'quantity'].
     *
     * @var array<string, array<string, mixed>>
     */
    public array $cart = [];

    #[Locked]
    public string $beneficiaryType = 'walk_in';

    public string $beneficiaryName = '';

    public ?string $studentNumber = null;

    /** UUID of the linked student, when the beneficiary is a registered one. */
    #[Locked]
    public ?string $studentId = null;

    public string $studentSearch = '';

    public string $discountType = 'amount';

    public $discountValue = null;

    public ?string $note = null;

    /**
     * Whether a manager is entering a past day's sales into the center's
     * backdated shift. Client-writable: every use re-checks the permission
     * and that the shift is still open (see backdatedShift).
     */
    public bool $useBackdatedShift = false;

    /** EntryType value of the admission being registered from the «دخوليات» tab, if any. */
    #[Locked]
    public ?int $admissionType = null;

    public static function getNavigationLabel(): string
    {
        return __('pos.title');
    }

    public function getTitle(): string
    {
        return __('pos.title');
    }

    public static function canAccess(): bool
    {
        return FinanceAccess::permits(UserPermission::OpenPointOfSale);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->centerId = $this->effectiveCenterId();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /**
     * The center every read/write must act on. Center-bound roles
     * (CenterAdmin, Cashier) ALWAYS act on their own center — the public
     * $centerId property is client-writable and is never trusted for them.
     * City administrators can choose an active center within their city.
     */
    public function effectiveCenterId(): ?int
    {
        $user = Auth::user();

        if (in_array($user->role, [Roles::CenterAdmin(), Roles::Cashier()], true)) {
            return $user->center_id !== null ? (int) $user->center_id : null;
        }

        $centerId = $this->centerId === null ? null : (int) $this->centerId;

        return $centerId !== null && once(fn (): bool => FinanceAccess::canUseCenter($user, $centerId))
            ? $centerId
            : null;
    }

    /** One place to tighten later if cashiers should lose the discount field. */
    public function canApplyDiscount(): bool
    {
        return in_array(Auth::user()->role, [
            Roles::GeneralAdmin(),
            Roles::CenterAdmin(),
            Roles::Cashier(),
        ], true);
    }

    /** Mirrors the cancel gate on InvoiceResource. */
    public function canCancelInvoice(): bool
    {
        return static::canAccess() && FinanceAccess::permits(UserPermission::CancelInvoice);
    }

    public function canSelectCenter(): bool
    {
        return in_array(Auth::user()->role, [Roles::GeneralAdmin(), Roles::CityAdmin()], true);
    }

    public function canCollectPayment(): bool
    {
        return static::canAccess() && FinanceAccess::permits(UserPermission::CollectInvoice);
    }

    public function canSaveUnpaidInvoice(): bool
    {
        // A past day's sale is collected at once, or it would later land in today's shift.
        return static::canAccess() && FinanceAccess::permits(UserPermission::SaveUnpaidInvoice)
            && ! $this->isBackdatedMode();
    }

    public function canIssueInvoice(): bool
    {
        return static::canAccess() && FinanceAccess::permits(UserPermission::CreateInvoice);
    }

    /** @return Collection<int, Center> */
    public function getCentersProperty(): Collection
    {
        return FinanceAccess::centerQuery(Auth::user())
            ->when(Auth::user()->role === Roles::CityAdmin(), fn (Builder $query) => $query->where('is_active', true))
            ->orderBy('order')->get(['id', 'name']);
    }

    public function updatedCenterId(): void
    {
        $this->cart = [];
        $this->useBackdatedShift = false;
    }

    public function updatedUseBackdatedShift(): void
    {
        // Entries carry their own date, so admissions are not sold into a past day.
        if ($this->isBackdatedMode() && $this->activeTab === PosCatalog::ADMISSIONS) {
            $this->activeTab = 'all';
        }

        if ($this->isBackdatedMode()) {
            $this->admissionType = null;
        }
    }

    /**
     * The center's open backdated shift, for a user allowed to enter past
     * days; null for everyone else.
     */
    public function getBackdatedShiftProperty(): ?CashShift
    {
        $centerId = $this->effectiveCenterId();

        if (! $centerId || ! FinanceAccess::permits(UserPermission::OpenBackdatedShift)) {
            return null;
        }

        return CashShift::openBackdatedShiftForCenter($centerId);
    }

    /** Selling into the backdated shift right now. */
    public function isBackdatedMode(): bool
    {
        return $this->useBackdatedShift && $this->backdatedShift !== null;
    }

    /** The day sales are recorded on: the backdated shift's, else today. */
    public function saleDay(): Carbon
    {
        return $this->isBackdatedMode() ? $this->backdatedShift->opened_at->copy()->startOfDay() : today();
    }

    /** The currently open cash shift for the selected center, if any. */
    public function getOpenShiftProperty(): ?CashShift
    {
        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            return null;
        }

        return CashShift::openShiftForCenter($centerId);
    }

    /**
     * Every sellable card of the selected center, read fresh from the
     * catalog so new services and items appear without code changes:
     * ['key', 'kind', 'id', 'name', 'tab', 'rule', 'unit_price', 'stock', 'threshold'].
     * A service shows only once it has an active price in this center.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getFullCatalogProperty(): Collection
    {
        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            return collect();
        }

        $items = InventoryItem::query()
            ->where('center_id', $centerId)
            ->sellable()
            ->withSum('movements as stock_sum', 'quantity')
            ->orderBy('name')
            ->get();

        // An item sold through a service shows its stock on that service's card.
        $linkedItems = $items->whereNotNull('service_id')->keyBy('service_id');

        $itemCards = $items->map(fn (InventoryItem $item) => [
            'key' => 'i-'.$item->id,
            'kind' => 'inventory',
            'id' => $item->id,
            'name' => $item->name,
            'tab' => PosCatalog::tabForItem($item->category),
            'rule' => PosCatalog::RULE_ANY,
            'service_id' => $item->service_id,
            'unit_price' => (int) $item->sale_price,
            'stock' => (int) ($item->stock_sum ?? 0),
            'threshold' => (int) $item->min_stock_threshold,
        ]);

        $services = Service::query()
            ->where('is_active', true)
            ->with('category:id,name')
            ->orderBy('name')
            ->get();

        $prices = ServicePrice::activePricesFor($centerId, $services->pluck('id')->all());

        $services = $services
            ->filter(fn (Service $service) => array_key_exists($service->id, $prices))
            ->map(fn (Service $service) => [
                'key' => 's-'.$service->id,
                'kind' => 'service',
                'id' => $service->id,
                'name' => $service->name,
                'tab' => PosCatalog::tabForService($service->reference_column_name, $service->category?->name),
                'rule' => PosCatalog::ruleForReference($service->reference_column_name),
                'unit_price' => $prices[$service->id],
                'stock' => $linkedItems->has($service->id) ? (int) $linkedItems[$service->id]->stock_sum : null,
                'threshold' => $linkedItems->has($service->id) ? (int) $linkedItems[$service->id]->min_stock_threshold : null,
            ]);

        return $itemCards
            ->reject(fn (array $card): bool => $card['service_id'] !== null && $services->contains('id', $card['service_id']))
            ->concat($services)
            ->values();
    }

    /**
     * The fixed tabs, then one tab per inventory category that matches none
     * of them, so a new category is never hidden.
     *
     * @return list<string>
     */
    public function getTabsProperty(): array
    {
        $fixed = $this->isBackdatedMode()
            ? array_values(array_diff(PosCatalog::TABS, [PosCatalog::ADMISSIONS]))
            : PosCatalog::TABS;

        $extra = $this->fullCatalog
            ->pluck('tab')
            ->filter(fn (?string $tab) => $tab !== null && ! in_array($tab, PosCatalog::TABS, true))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [...$fixed, ...$extra];
    }

    /**
     * Cards of the active tab matching the search.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getCatalogProperty(): Collection
    {
        if ($this->activeTab === PosCatalog::ADMISSIONS && ! $this->isBackdatedMode()) {
            return $this->admissionCards();
        }

        $term = mb_strtolower(trim($this->search));

        return $this->fullCatalog
            ->when($this->activeTab !== 'all', fn (Collection $cards) => $cards->where('tab', $this->activeTab))
            ->when($term !== '', fn (Collection $cards) => $cards
                ->filter(fn (array $card) => str_contains(mb_strtolower($card['name']), $term)))
            ->values();
    }

    /**
     * One card per admission category the entry form offers in this center, new
     * ones included. Priced categories show today's price; the fee itself is
     * recorded on the entry, never on a POS invoice, so the
     * finance reports count it once.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function admissionCards(): Collection
    {
        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            return collect();
        }

        $term = mb_strtolower(trim($this->search));
        $today = today()->toDateString();
        $offered = AdmissionPrice::entryTypeOptions($centerId, $today);

        return collect(EntryType::cases())
            // Like the entry form: the reduced daily entry only where it has a price today.
            ->filter(fn (EntryType $type): bool => array_key_exists($type->value, $offered))
            ->map(fn (EntryType $type) => [
                'key' => 'a-'.$type->value,
                'kind' => 'admission',
                'id' => $type->value,
                'name' => __('general.entry-types.'.$type->value),
                'tab' => PosCatalog::ADMISSIONS,
                'rule' => PosCatalog::RULE_STUDENT,
                'unit_price' => match (true) {
                    $type === EntryType::Free => 0,
                    in_array($type, AdmissionPrice::TYPES, true) => AdmissionPrice::amountOn($centerId, $type, $today),
                    default => null,
                },
                'stock' => null,
                'threshold' => null,
            ])
            ->when($term !== '', fn (Collection $cards) => $cards
                ->filter(fn (array $card) => str_contains(mb_strtolower($card['name']), $term)))
            ->values();
    }

    public function addToCart(string $key): void
    {
        if (str_starts_with($key, 'a-')) {
            $this->startAdmission((int) substr($key, 2));

            return;
        }

        if (isset($this->cart[$key])) {
            $this->cart[$key]['quantity']++;

            return;
        }

        $card = $this->fullCatalog->firstWhere('key', $key);

        if (! $card) {
            return;
        }

        $this->cart[$key] = [
            'kind' => $card['kind'],
            'id' => $card['id'],
            'name' => $card['name'],
            'unit_price' => $card['unit_price'],
            'quantity' => 1,
        ];

        if ($card['rule'] === PosCatalog::RULE_STUDENT) {
            $this->chooseBeneficiaryType('student');
        }
    }

    /** Start registering an admission: it always belongs to a registered student. */
    public function startAdmission(int $type): void
    {
        if (EntryType::tryFrom($type) === null || $this->isBackdatedMode()) {
            return;
        }

        $this->admissionType = $type;
        $this->chooseBeneficiaryType('student');
    }

    public function cancelAdmission(): void
    {
        $this->admissionType = null;
    }

    /**
     * Who may buy the current cart, decided from the catalog on the server
     * (the cart itself is browser-writable): one of PosCatalog::RULE_*.
     */
    public function getBeneficiaryRuleProperty(): string
    {
        if ($this->admissionType !== null) {
            return PosCatalog::RULE_STUDENT;
        }

        $serviceIds = collect($this->cart)
            ->where('kind', 'service')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($serviceIds === []) {
            return PosCatalog::RULE_ANY;
        }

        return PosCatalog::strictestRule(
            Service::query()->whereIn('id', $serviceIds)->pluck('reference_column_name')
        );
    }

    /** Link to the entry form for the selected student, preset to this center and admission category. */
    public function getAdmissionUrlProperty(): ?string
    {
        if ($this->admissionType === null) {
            return null;
        }

        $student = Student::query()->find($this->studentId);

        if ($student === null || ! $student->canHaveEntry() || ! StudentResource::canEdit($student)) {
            return null;
        }

        return StudentResource::getUrl('create-entry', [
            'record' => $student,
            'center_id' => $this->effectiveCenterId(),
            'entry_type' => $this->admissionType,
        ]);
    }

    public function removeLine(string $key): void
    {
        unset($this->cart[$key]);
    }

    public function normalizeQuantity(string $key): void
    {
        if (! isset($this->cart[$key])) {
            return;
        }

        $this->cart[$key]['quantity'] = max(1, (int) $this->cart[$key]['quantity']);
    }

    public function clearCart(): void
    {
        $this->reset([
            'cart', 'beneficiaryType', 'beneficiaryName', 'studentNumber', 'studentId', 'studentSearch',
            'discountType', 'discountValue', 'note', 'admissionType',
        ]);
    }

    public function chooseBeneficiaryType(string $type): void
    {
        if (! in_array($type, ['student', 'walk_in'], true) || $this->beneficiaryType === $type) {
            return;
        }

        if ($type === 'walk_in' && $this->beneficiaryRule === PosCatalog::RULE_STUDENT) {
            $this->notifyDanger(__('pos.messages.student_only'));

            return;
        }

        $this->clearStudent();
        $this->beneficiaryType = $type;
    }

    /**
     * Live student search results: ['id', 'name', 'phone'].
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getStudentResultsProperty(): Collection
    {
        $term = trim(mb_substr($this->studentSearch, 0, 120));

        if ($this->beneficiaryType !== 'student' || $this->studentId !== null || mb_strlen($term) < 2) {
            return collect();
        }

        $words = preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $students = $this->studentQuery();

        // Every word can match a different part of the registered name.
        foreach ($words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $students->where(fn (Builder $query) => $query
                ->where('firstname', 'like', $pattern)
                ->orWhere('father_name', 'like', $pattern)
                ->orWhere('lastname', 'like', $pattern)
                ->orWhere('phone', 'like', $pattern));
        }

        return $students
            ->orderByRaw('CASE WHEN firstname = ? THEN 0 ELSE 1 END', [$words[0] ?? $term])
            ->orderBy('firstname')
            ->orderBy('lastname')
            ->orderBy('id')
            ->limit(12)
            ->get(['id', 'firstname', 'father_name', 'lastname', 'phone'])
            ->map(fn (Student $student) => [
                'id' => $student->id,
                'name' => $student->getFilamentName(),
                'phone' => $student->phone,
            ]);
    }

    public function selectStudent(string $studentId): void
    {
        $student = $this->studentQuery()->find($studentId);

        if (! $student) {
            return;
        }

        $this->chooseBeneficiaryType('student');
        $this->studentId = $student->id;
        $this->beneficiaryName = $student->getFilamentName();
        $this->studentSearch = '';
    }

    private function studentQuery(): Builder
    {
        return Auth::user()->role === Roles::CityAdmin()
            ? StudentResource::getEloquentQuery()
            : Student::query();
    }

    public function clearStudent(): void
    {
        $this->reset(['studentId', 'studentSearch', 'beneficiaryName', 'studentNumber']);
    }

    /** The new-student form, for a cashier allowed to register students; opened in a new tab so the cart stays. */
    public function getCreateStudentUrlProperty(): ?string
    {
        return StudentResource::canCreate() ? StudentResource::getUrl('create') : null;
    }

    public function getSelectedStudentHasVisitProperty(): ?bool
    {
        if ($this->studentId === null || $this->effectiveCenterId() === null) {
            return null;
        }

        return $this->todayEntry !== null;
    }

    public function getRegisterVisitUrlProperty(): ?string
    {
        $student = $this->studentQuery()->find($this->studentId);

        if ($student === null || ! $student->canHaveEntry() || ! StudentResource::canEdit($student)) {
            return null;
        }

        return StudentResource::getUrl('create-entry', [
            'record' => $student,
            'center_id' => $this->effectiveCenterId(),
        ]);
    }

    /** The selected student's entry at this center on the sale day (today, or the backdated shift's day). */
    public function getTodayEntryProperty(): ?StudentEntry
    {
        $centerId = $this->effectiveCenterId();

        if ($this->studentId === null || ! $centerId) {
            return null;
        }

        return StudentEntry::onDayFor($this->studentId, $centerId, $this->saleDay());
    }

    /** Shown when the cart needs an entry and the buyer has none today; the cashier may still continue. */
    public function confirmNoEntryAction(): Action
    {
        return Action::make('confirmNoEntry')
            ->requiresConfirmation()
            ->icon('heroicon-o-exclamation-triangle')
            ->color('warning')
            ->modalHeading(__('pos.entry.confirm_heading'))
            ->modalDescription(__('pos.entry.confirm_no_entry'))
            ->modalSubmitActionLabel(__('pos.entry.confirm_submit'))
            ->action(function (array $arguments): void {
                if (isset($arguments['invoiceId'])) {
                    $this->collectExistingInvoice((int) $arguments['invoiceId'], confirmedWithoutEntry: true);

                    return;
                }

                $this->submit((bool) ($arguments['collect'] ?? false), confirmedWithoutEntry: true);
            });
    }

    public function getSubtotalProperty(): int
    {
        return (int) collect($this->cart)
            ->sum(fn (array $line) => max(1, (int) $line['quantity']) * (int) $line['unit_price']);
    }

    public function getDiscountPreviewProperty(): int
    {
        if (! $this->canApplyDiscount() || ! $this->discountValue) {
            return 0;
        }

        return app(PosService::class)->resolveDiscount(
            $this->subtotal,
            $this->discountType,
            (float) $this->discountValue,
        );
    }

    public function collect(): void
    {
        $this->submit(collect: true);
    }

    public function saveUnpaid(): void
    {
        $this->submit(collect: false);
    }

    protected function submit(bool $collect, bool $confirmedWithoutEntry = false): void
    {
        abort_unless($this->canIssueInvoice()
            && ($collect ? $this->canCollectPayment() : $this->canSaveUnpaidInvoice()), 403);

        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            $this->notifyDanger(__('pos.messages.select_center'));

            return;
        }

        if (empty($this->cart)) {
            $this->notifyDanger(__('pos.messages.cart_empty'));

            return;
        }

        // The backdated shift was closed (or the permission removed) since the
        // manager chose it: stop rather than silently selling into today.
        if ($this->useBackdatedShift && $this->backdatedShift === null) {
            $this->useBackdatedShift = false;
            $this->notifyDanger(__('pos.errors.backdated_shift_unavailable'));

            return;
        }

        if ($this->beneficiaryRule === PosCatalog::RULE_STUDENT && $this->studentId === null) {
            $this->beneficiaryType = 'student';
            $this->notifyDanger(__('pos.messages.student_only'));

            return;
        }

        if ($this->beneficiaryType === 'student' && $this->studentId === null) {
            $this->notifyDanger(__('pos.messages.select_student'));

            return;
        }

        abort_if($this->studentId !== null && ! $this->studentQuery()->whereKey($this->studentId)->exists(), 403);

        if ($this->beneficiaryType === 'walk_in') {
            $this->validate(['beneficiaryName' => ['nullable', 'string', 'max:255']]);
        }

        if (! $confirmedWithoutEntry && $this->todayEntry === null) {
            $this->mountAction('confirmNoEntry', ['collect' => $collect]);

            return;
        }

        $lines = collect($this->cart)
            ->map(fn (array $line) => [
                'inventory_item_id' => $line['kind'] === 'inventory' ? (int) $line['id'] : null,
                'service_id' => $line['kind'] === 'service' ? (int) $line['id'] : null,
                'quantity' => max(1, (int) $line['quantity']),
            ])
            ->values()
            ->all();

        $service = app(PosService::class);

        $discount = $this->canApplyDiscount() && $this->discountValue
            ? $service->resolveDiscount($this->subtotal, $this->discountType, (float) $this->discountValue)
            : 0;

        try {
            $invoice = $service->createInvoice(
                centerId: $centerId,
                lines: $lines,
                beneficiaryName: filled($this->beneficiaryName)
                    ? trim($this->beneficiaryName)
                    : __('pos.fields.walk_in'),
                studentNumber: filled($this->studentNumber) ? trim($this->studentNumber) : null,
                discount: $discount,
                note: filled($this->note) ? trim($this->note) : null,
                collect: $collect,
                userId: Auth::id(),
                studentId: $this->studentId,
                backdatedShift: $this->isBackdatedMode() ? $this->backdatedShift : null,
            );
        } catch (ValidationException $e) {
            $this->notifyDanger(collect($e->errors())->flatten()->first());

            return;
        }

        Notification::make()
            ->success()
            ->title($collect
                ? __('pos.messages.collected', ['number' => $invoice->number])
                : __('pos.messages.saved_unpaid', ['number' => $invoice->number]))
            ->send();

        $this->clearCart();

        if ($collect && FinanceAccess::permits(UserPermission::PrintInvoice, $invoice)) {
            $this->dispatch('pos-open-print', url: route('pos.invoice.print', ['invoice' => $invoice, 'auto' => 1]));
        }
    }

    /** @return Collection<int, Invoice> */
    public function getUnpaidInvoicesProperty(): Collection
    {
        if (! InvoiceResource::canViewAny()) {
            return collect();
        }

        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            return collect();
        }

        return Invoice::query()
            ->where('center_id', $centerId)
            ->where('status', InvoiceStatus::Unpaid->value)
            ->latest('id')
            ->limit(50)
            ->get();
    }

    public function collectInvoice(int $invoiceId): void
    {
        $this->collectExistingInvoice($invoiceId);
    }

    protected function collectExistingInvoice(int $invoiceId, bool $confirmedWithoutEntry = false): void
    {
        abort_unless($this->canCollectPayment() && InvoiceResource::canViewAny(), 403);

        $invoice = $this->findAuthorizedInvoice($invoiceId);

        if (! $invoice) {
            return;
        }

        if (! $confirmedWithoutEntry
            && ($invoice->student_id === null || StudentEntry::todayFor($invoice->student_id, $invoice->center_id) === null)) {
            if ($this->getMountedAction()?->getName() === 'unpaidInvoices') {
                $this->unmountAction();
            }

            $this->mountAction('confirmNoEntry', ['invoiceId' => $invoiceId]);

            return;
        }

        try {
            $invoice->markPaid();
        } catch (ValidationException $e) {
            $this->notifyDanger(collect($e->errors())->flatten()->first());

            return;
        }

        Notification::make()
            ->success()
            ->title(__('invoices.messages.collected'))
            ->send();

        if (FinanceAccess::permits(UserPermission::PrintInvoice, $invoice)) {
            $this->dispatch('pos-open-print', url: route('pos.invoice.print', ['invoice' => $invoice, 'auto' => 1]));
        }
    }

    public function cancelInvoice(int $invoiceId): void
    {
        if (! $this->canCancelInvoice() || ! InvoiceResource::canViewAny()) {
            return;
        }

        $invoice = $this->findAuthorizedInvoice($invoiceId);

        if (! $invoice) {
            return;
        }

        try {
            $invoice->markCancelled();
        } catch (ValidationException $e) {
            $this->notifyDanger(collect($e->errors())->flatten()->first());

            return;
        }

        Notification::make()
            ->success()
            ->title(__('invoices.messages.cancelled'))
            ->send();
    }

    /** The invoice, only when it belongs to the center this cashier is selling for. */
    protected function findAuthorizedInvoice(int $invoiceId): ?Invoice
    {
        $centerId = $this->effectiveCenterId();

        if (! $centerId) {
            return null;
        }

        return Invoice::query()
            ->where('center_id', $centerId)
            ->find($invoiceId);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unpaidInvoices')
                ->authorize(fn (): bool => static::canAccess() && InvoiceResource::canViewAny())
                ->label(__('pos.actions.unpaid_invoices'))
                ->icon('heroicon-o-clock')
                ->color('primary')
                ->badge(fn (): ?string => $this->unpaidInvoices->count() ?: null)
                ->modalHeading(__('pos.actions.unpaid_invoices'))
                ->modalContent(fn (): View => view('filament.pages.partials.pos-unpaid-invoices', [
                    'invoices' => $this->unpaidInvoices,
                    'canCancel' => $this->canCancelInvoice(),
                    'canCollect' => $this->canCollectPayment(),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->slideOver(),

            Action::make('teamAllocation')
                ->authorize(fn (): bool => static::canAccess() && FinanceAccess::permits(UserPermission::RecordTeamAllocation))
                ->label(__('pos.actions.team_allocation'))
                ->icon('heroicon-o-user-group')
                ->color('secondary')
                ->visible(fn (): bool => (bool) $this->effectiveCenterId())
                ->modalHeading(__('pos.actions.team_allocation'))
                ->schema([
                    Repeater::make('lines')
                        ->label(__('pos.fields.items'))
                        ->schema([
                            Select::make('inventory_item_id')
                                ->label(__('invoices.fields.inventory_item'))
                                ->options(fn () => InventoryItem::query()
                                    ->where('center_id', $this->effectiveCenterId())
                                    ->where('is_active', true)
                                    ->orderBy('name')
                                    ->pluck('name', 'id'))
                                ->searchable()
                                ->required(),

                            TextInput::make('quantity')
                                ->label(__('invoices.fields.quantity'))
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->default(1)
                                ->required(),
                        ])
                        ->columns(2)
                        ->minItems(1)
                        ->required(),

                    TextInput::make('recipient')
                        ->label(__('pos.fields.recipient'))
                        ->maxLength(255)
                        ->required(),

                    Textarea::make('note')
                        ->label(__('invoices.fields.note'))
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess() && FinanceAccess::permits(UserPermission::RecordTeamAllocation)
                        && $this->effectiveCenterId() !== null, 403);

                    try {
                        app(PosService::class)->recordTeamAllocation(
                            centerId: (int) $this->effectiveCenterId(),
                            lines: collect($data['lines'])
                                ->map(fn (array $line) => [
                                    'inventory_item_id' => (int) $line['inventory_item_id'],
                                    'quantity' => (int) $line['quantity'],
                                ])
                                ->values()
                                ->all(),
                            recipient: $data['recipient'],
                            note: $data['note'] ?? null,
                            userId: Auth::id(),
                        );
                    } catch (ValidationException $e) {
                        $this->notifyDanger(collect($e->errors())->flatten()->first());

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(__('pos.messages.allocation_recorded'))
                        ->send();
                }),
        ];
    }

    protected function notifyDanger(?string $message): void
    {
        Notification::make()
            ->danger()
            ->title($message ?? __('pos.messages.failed'))
            ->send();
    }
}
