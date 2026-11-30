<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Center;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportCenterRooms extends Command
{
    protected $signature = 'center-rooms:import {--force : Import without asking for confirmation}';

    protected $description = 'Import the reviewed room capacities of every center in the capacity workbook';

    /**
     * Workbook center name => the center's English name in the centers table.
     * Matched by name, not ID, so the import works on any copy of the database.
     */
    private const CENTERS = [
        'S.Z 1 Nezha' => 'Homs - Study Zone 1',
        'S.Z 2 Inshaat' => 'Homs - Study Zone 2',
        'S.Z 3 Arman' => 'Homs - Study Zone 3',
        'Mouzaineh' => 'Al Mouzeina',
        'S.Z 1 Bab touma' => 'Damascus - Study Zone 1',
        'S.Z 3 Bab Sharki' => 'Damascus - Study Zone 3',
        'S.Z 1 Ziraa1' => 'Latakia - Study Zone 1',
        'S.Z 2 Ziraa2' => 'Latakia - Study Zone 2',
        'S.Z 3 8 Azar' => 'Latakia - Study Zone 3',
        'Tartous' => 'Tartus - Study Zone 1',
        'Science Zone Homs' => 'Homs - Science Zone',
        'Science Zone Aleppo' => 'Aleppo - Science Zone',
    ];

    public function handle(): int
    {
        $sources = json_decode(file_get_contents(database_path('data/center-rooms.json')), true, flags: JSON_THROW_ON_ERROR);

        $centersByName = Center::query()->get()->groupBy(
            fn (Center $center): string => mb_strtolower(trim(json_decode($center->getRawOriginal('name'), true)['en'] ?? ''))
        );

        $plan = [];
        $errors = [];

        foreach ($sources as $source => $rooms) {
            $name = self::CENTERS[$source] ?? null;
            $matches = $name === null ? collect() : $centersByName->get(mb_strtolower($name), collect());

            if ($name === null) {
                $errors[] = "\"{$source}\" has no center mapping in ".self::class.'::CENTERS.';
            } elseif ($matches->count() !== 1) {
                $errors[] = "\"{$source}\" → \"{$name}\" matches {$matches->count()} centers (expected exactly 1).";
            } else {
                $plan[] = ['source' => $source, 'center' => $matches->first(), 'rooms' => $rooms];
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }
            $this->error('Nothing was imported.');

            return self::FAILURE;
        }

        $this->table(
            ['Workbook center', 'Center ID', 'Center', 'Rooms', 'Seats'],
            array_map(fn (array $row): array => [
                $row['source'],
                $row['center']->id,
                $row['center']->name,
                count($row['rooms']),
                array_sum(array_column($row['rooms'], 'seat_capacity')),
            ], $plan),
        );

        if (! $this->option('force') && ! $this->confirm('Import the rooms of these '.count($plan).' centers?')) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($plan): void {
            foreach ($plan as $row) {
                Center::query()->whereKey($row['center']->id)->lockForUpdate()->firstOrFail();

                foreach ($row['rooms'] as $room) {
                    $row['center']->rooms()->updateOrCreate(['name' => $room['name']], $room);
                }
            }
        });

        $this->info('Room capacities imported for '.count($plan).' centers.');

        return self::SUCCESS;
    }
}
