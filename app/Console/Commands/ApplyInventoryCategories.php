<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Moves existing items onto the fixed category list, from the reviewed Excel
 * file (one sheet per category; columns: item id, name, center, state, old
 * category, final category, optional correction). Checks only by default;
 * --apply saves. Without a file argument it reads the reviewed file kept in
 * database/data. An item whose name no longer matches the file is skipped,
 * so a file made from another database never touches the wrong item.
 */
class ApplyInventoryCategories extends Command
{
    protected $signature = 'inventory:apply-categories
        {file? : ملف الاكسل لتوزيع المواد على التصنيفات (بدونه يُستخدم الملف المعتمد في المشروع)}
        {--apply : حفظ التغييرات (بدونه يُعرض الفحص فقط)}';

    protected $description = 'نقل المواد الموجودة إلى قائمة التصنيفات الثابتة من ملف المراجعة';

    private const ID_HEADER = 'رقم المادة';

    /** The reviewed distribution of December 2026, kept in the project. */
    public const DEFAULT_FILE = 'data/inventory-categories.xlsx';

    public function handle(): int
    {
        $file = (string) ($this->argument('file') ?? database_path(self::DEFAULT_FILE));
        $this->line("الملف: {$file}");

        if (! is_file($file)) {
            $this->error("الملف غير موجود: {$file}");

            return self::FAILURE;
        }

        [$targets, $errors] = $this->readFile($file);

        $items = InventoryItem::query()->whereIn('id', array_keys($targets))->get()->keyBy('id');
        $changes = [];
        $unchanged = 0;

        foreach ($targets as $id => $target) {
            $item = $items->get($id);

            if ($item === null) {
                $errors[] = "المادة رقم {$id} ({$target['name']}) غير موجودة في قاعدة البيانات.";

                continue;
            }

            if ($this->normalize($item->name) !== $this->normalize($target['name'])) {
                $errors[] = "المادة رقم {$id}: اسمها في قاعدة البيانات «{$item->name}» وفي الملف «{$target['name']}».";

                continue;
            }

            if ($item->category === $target['category']->value) {
                $unchanged++;

                continue;
            }

            $changes[] = [$item, $target['category']];
        }

        $this->info('مواد ستُنقل: '.count($changes).' — مواد تصنيفها صحيح أصلاً: '.$unchanged);

        $this->table(
            ['التصنيف الجديد', 'عدد المواد'],
            collect($changes)
                ->countBy(fn (array $change): string => $change[1]->value)
                ->map(fn (int $count, string $category): array => [$category, $count])
                ->values()
                ->all()
        );

        $outside = InventoryItem::query()
            ->whereNotIn('id', array_keys($targets))
            ->where(fn ($query) => $query->whereNull('category')->orWhereNotIn('category', InventoryCategory::values()))
            ->get(['id', 'name', 'category']);

        if ($outside->isNotEmpty()) {
            $this->warn('مواد ليست في الملف وتصنيفها خارج القائمة (تُصحَّح من شاشة المادة):');
            $this->table(['رقم', 'المادة', 'التصنيف الحالي'], $outside->map(
                fn (InventoryItem $item): array => [$item->id, $item->name, $item->category ?? '(بلا تصنيف)']
            )->all());
        }

        if ($errors !== []) {
            $this->error('لم يُحفظ أي شيء — صحّح هذه المشاكل ثم أعد المحاولة:');

            foreach ($errors as $error) {
                $this->line('  • '.$error);
            }

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->comment('فحص فقط: لم يُحفظ شيء. أعد التشغيل مع ‎--apply للحفظ.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes): void {
            foreach ($changes as [$item, $category]) {
                $item->update(['category' => $category->value]);
            }
        });

        $this->info('تم نقل '.count($changes).' مادة.');

        return self::SUCCESS;
    }

    /**
     * @return array{0: array<int, array{name: string, category: InventoryCategory}>, 1: list<string>}
     */
    private function readFile(string $file): array
    {
        $targets = [];
        $errors = [];

        foreach (IOFactory::load($file)->getAllSheets() as $sheet) {
            $rows = $sheet->toArray(null, true, false, false);

            if (trim((string) ($rows[0][0] ?? '')) !== self::ID_HEADER) {
                continue;
            }

            foreach (array_slice($rows, 1, null, true) as $index => $row) {
                $id = (int) ($row[0] ?? 0);

                if ($id < 1) {
                    continue;
                }

                $line = "ورقة «{$sheet->getTitle()}» سطر ".($index + 1);
                $correction = trim((string) ($row[6] ?? ''));
                $chosen = $correction !== '' ? $correction : trim((string) ($row[5] ?? ''));
                $category = InventoryCategory::fromName($chosen);

                if ($category === null) {
                    $errors[] = "{$line}: التصنيف «{$chosen}» غير موجود في القائمة.";

                    continue;
                }

                $previous = $targets[$id]['category'] ?? null;

                if ($previous !== null && $previous !== $category) {
                    $errors[] = "{$line}: المادة رقم {$id} موضوعة في «{$previous->value}» و«{$category->value}» معاً.";

                    continue;
                }

                $targets[$id] = ['name' => trim((string) $row[1]), 'category' => $category];
            }
        }

        if ($targets === []) {
            $errors[] = 'لم أجد في الملف أي ورقة فيها عمود «'.self::ID_HEADER.'».';
        }

        return [$targets, $errors];
    }

    private function normalize(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
