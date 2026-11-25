<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Center;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportCenterRooms extends Command
{
    protected $signature = 'center-rooms:import {center : Center ID} {source : Center name in the capacity workbook}';

    protected $description = 'Import the reviewed room capacities for an explicitly selected center';

    public function handle(): int
    {
        $sources = json_decode(file_get_contents(database_path('data/center-rooms.json')), true, flags: JSON_THROW_ON_ERROR);
        $rooms = $sources[$this->argument('source')] ?? null;
        $center = Center::find($this->argument('center'));

        if ($rooms === null || $center === null) {
            $this->error('Choose an existing center ID and one of these workbook centers: '.implode(', ', array_keys($sources)));

            return self::FAILURE;
        }

        if (! $this->confirm("Import {$this->argument('source')} into {$center->name} (ID {$center->id})?")) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($center, $rooms): void {
            Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();

            foreach ($rooms as $room) {
                $center->rooms()->updateOrCreate(['name' => $room['name']], $room);
            }
        });

        $this->info('Room capacities imported.');

        return self::SUCCESS;
    }
}
