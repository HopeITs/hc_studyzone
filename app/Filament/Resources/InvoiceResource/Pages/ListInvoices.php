<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Enums\Roles;
use App\Filament\Resources\InvoiceResource;
use App\Models\Center;
use App\Services\JavaSalesExporter;
use App\Services\JavaSalesImporter;
use App\Support\JavaSalesSheet;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListInvoices extends ListRecords
{
    protected static string $resource = InvoiceResource::class;

    // Errors shown in the notification; the rest are summarised as a count.
    private const MAX_ERRORS_SHOWN = 10;

    protected function getHeaderActions(): array
    {
        return [
            // Old-system sales land in locked historical months for any
            // center, so only the general admin may import them.
            ActionGroup::make([
                $this->importLegacySalesAction(),
                $this->downloadLegacySalesTemplateAction(),
            ])
                ->label(__('invoices.legacy_import.group'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->button()
                ->visible(fn (): bool => Auth::user()?->role === Roles::GeneralAdmin()),

            CreateAction::make()
                ->label(__('invoices.actions.create')),
        ];
    }

    private function importLegacySalesAction(): Action
    {
        return Action::make('import_legacy_sales')
            ->label(__('invoices.legacy_import.upload'))
            ->icon('heroicon-o-arrow-down-tray')
            ->modalHeading(__('invoices.legacy_import.heading'))
            ->modalDescription(__('invoices.legacy_import.description'))
            ->modalSubmitActionLabel(__('invoices.legacy_import.submit'))
            ->schema([
                Select::make('center_id')
                    ->label(__('invoices.fields.center'))
                    ->options(fn () => Center::query()->pluck('name', 'id'))
                    ->searchable()
                    ->required(),

                FileUpload::make('file')
                    ->label(__('invoices.legacy_import.file'))
                    // Sales history is internal business data: private disk,
                    // deleted right after the import.
                    ->disk('local')
                    ->visibility('private')
                    ->directory('legacy-sales-imports')
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(51200)
                    ->required(),

                DatePicker::make('new_currency_from')
                    ->label(__('invoices.legacy_import.new_currency_from'))
                    ->helperText(__('invoices.legacy_import.new_currency_from_help'))
                    ->native(false)
                    ->displayFormat('Y-m-d'),

                TagsInput::make('excluded_sections')
                    ->label(__('invoices.legacy_import.excluded_sections'))
                    ->helperText(__('invoices.legacy_import.excluded_sections_help'))
                    ->default(JavaSalesExporter::ENTRY_SECTIONS),
            ])
            ->action(function (array $data, JavaSalesImporter $importer): void {
                $user = Auth::user();

                if ($user?->role !== Roles::GeneralAdmin()) {
                    $this->notifyFailure([__('finance.messages.not_allowed')]);

                    return;
                }

                // A center's history is tens of thousands of lines (Damascus:
                // 18k rows read in ~115MB, over a typical 128M limit).
                set_time_limit(600);
                ini_set('memory_limit', '512M');

                $path = Storage::disk('local')->path($data['file']);

                try {
                    $result = $importer->import(
                        $path,
                        (int) $data['center_id'],
                        $user->id,
                        excludedSections: array_values((array) ($data['excluded_sections'] ?? [])),
                        newCurrencyFrom: filled($data['new_currency_from'] ?? null)
                            ? Carbon::parse($data['new_currency_from'])->startOfDay()
                            : null,
                    );
                } catch (\Throwable $e) {
                    report($e);
                    $this->notifyFailure([__('invoices.legacy_import.unreadable')]);

                    return;
                } finally {
                    Storage::disk('local')->delete($data['file']);
                }

                if ($result['type'] !== 'java_sales') {
                    $this->notifyFailure([__('invoices.legacy_import.wrong_template')]);

                    return;
                }

                if ($importer->errors !== []) {
                    $this->notifyFailure($importer->errors);

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('invoices.legacy_import.success', [
                        'created' => $result['invoices_created'],
                        'replaced' => $result['invoices_replaced'],
                        'skipped' => $result['invoices_skipped'],
                    ]))
                    ->body(__('invoices.legacy_import.success_body', [
                        'first' => $result['first'] ?? '-',
                        'last' => $result['last'] ?? '-',
                        'lines' => Number::format($result['lines']),
                        'total' => Number::format($result['total']),
                        'items' => $result['items_created'],
                    ]).($result['excluded_lines'] > 0 ? ' — '.__('invoices.legacy_import.excluded_body', [
                        'lines' => Number::format($result['excluded_lines']),
                        'total' => Number::format($result['excluded_total']),
                    ]) : ''))
                    ->persistent()
                    ->send();
            });
    }

    private function downloadLegacySalesTemplateAction(): Action
    {
        return Action::make('download_legacy_sales_template')
            ->label(__('invoices.legacy_import.download_template'))
            ->icon('heroicon-o-document-arrow-down')
            ->action(fn (): BinaryFileResponse => response()->download(
                base_path(JavaSalesSheet::TEMPLATE_PATH),
                'نموذج_مبيعات_النظام_القديم.xlsx'
            ));
    }

    /** @param list<string> $errors */
    private function notifyFailure(array $errors): void
    {
        $shown = array_slice($errors, 0, self::MAX_ERRORS_SHOWN);
        $hidden = count($errors) - count($shown);

        if ($hidden > 0) {
            $shown[] = __('invoices.legacy_import.more_errors', ['count' => $hidden]);
        }

        // Messages quote cell values from the uploaded file: escape each line.
        $body = new HtmlString(implode('<br>', array_map(fn (string $line): string => '• '.e($line), $shown)));

        Notification::make()
            ->danger()
            ->title(__('invoices.legacy_import.failed'))
            ->body($body)
            ->persistent()
            ->send();
    }
}
