<?php

declare(strict_types=1);

namespace App\Filament\Resources\DiscountReasonResource\Pages;

use App\Filament\Resources\DiscountReasonResource;
use App\Models\DiscountReason;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/** One tab per kind of reason: reduced daily, free. */
class ListDiscountReasons extends ListRecords
{
    protected static string $resource = DiscountReasonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->createAnother(false)
                // A new reason belongs to the tab it is added from.
                ->fillForm(fn (): array => [
                    'kind' => in_array($this->activeTab, DiscountReason::KINDS, true) ? $this->activeTab : DiscountReason::KIND_REDUCED,
                    'is_active' => true,
                ]),
        ];
    }

    public function getTabs(): array
    {
        $tabs = [];

        foreach (DiscountReason::KINDS as $kind) {
            $tabs[$kind] = Tab::make(__('general.discount_reasons.kinds.'.$kind))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('kind', $kind));
        }

        return $tabs;
    }
}
