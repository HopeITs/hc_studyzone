<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\JavaSalesExporter;
use App\Support\JavaSalesSheet;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * Converts the sales of a center's Java desktop POS database (SQL Server
 * .mdf) into the "old system sales" Excel file, which is then uploaded from
 * the dashboard (Invoices → Import old system sales) for the chosen center.
 *
 * Needs SQL Server Express and the ODBC Driver 17 on this machine; the
 * dashboard server itself never reads SQL Server files.
 */
class ExportJavaSales extends Command
{
    protected $signature = 'finance:java-sales-export
        {database : اسم قاعدة البيانات في SQL Server (أحرف لاتينية وأرقام و _)، مثال: legacy_damascus}
        {--mdf= : مسار ملف .mdf لإلحاقه أولاً (يُنسخ ولا يُعدَّل الأصل)}
        {--output= : مسار ملف Excel الناتج}
        {--new-currency-from= : أول يوم صارت فيه أسعار برنامج الجافا بالليرة الجديدة YYYY-MM-DD (بدونه: كل المبالغ قديمة وتُقسم على 100)}
        {--exclude=* : قسم لا يُصدَّر (يتكرر). الافتراضي: دخولية و entries}
        {--include-entries : تصدير كل الأقسام بما فيها الدخوليات}';

    protected $description = 'تحويل مبيعات نظام الجافا (SQL Server) إلى ملف Excel جاهز للرفع من صفحة الفواتير';

    public function handle(JavaSalesExporter $exporter): int
    {
        $database = (string) $this->argument('database');

        if (! preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            $this->error('اسم قاعدة البيانات: أحرف لاتينية وأرقام و _ فقط.');

            return self::FAILURE;
        }

        try {
            if ($this->option('mdf') !== null) {
                $this->attach($database, (string) $this->option('mdf'));
            }

            $legacy = $this->connect($database);
            $rows = $exporter->rows($legacy, $this->excludedSections(), $this->newCurrencyFrom());
        } catch (\PDOException|\RuntimeException $e) {
            $this->error('تعذّر قراءة قاعدة بيانات الجافا: '.$e->getMessage());

            return self::FAILURE;
        }

        $output = (string) ($this->option('output')
            ?? storage_path('app/private/legacy-import/java-sales-'.$database.'-'.now()->format('Ymd-His').'.xlsx'));

        if (! is_dir(dirname($output))) {
            mkdir(dirname($output), 0775, true);
        }

        if ($exporter->currencyProblem !== null) {
            $this->error($exporter->currencyProblem.($exporter->detectedSwitch !== null
                ? " (الخيار: --new-currency-from={$exporter->detectedSwitch})"
                : ''));

            return self::FAILURE;
        }

        JavaSalesSheet::write($output, $rows);

        $stats = $exporter->stats;

        $this->table(['البند', 'القيمة'], [
            ['الفترة', ($stats['first'] ?? '-').' ← '.($stats['last'] ?? '-')],
            ['عدد الفواتير (الأيام)', $stats['invoices']],
            ['أسطر الملف', $stats['rows']],
            ['أسطر البيع الأصلية', $stats['lines']],
            ['إجمالي المبيعات (ليرة جديدة)', Number::format($stats['total'])],
            ['أقسام مستبعدة', implode('، ', $this->excludedSections()) ?: '-'],
            ['مستبعد (أسطر)', $stats['excluded_lines']],
            ['مستبعد (ليرة جديدة)', Number::format($stats['excluded_total'])],
        ]);

        $this->info("تم إنشاء الملف: {$output}");
        $this->line('الخطوة التالية: من الداشبورد ← الفواتير ← استيراد ← مبيعات النظام القديم، واختر المركز.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function excludedSections(): array
    {
        if ($this->option('include-entries')) {
            return [];
        }

        $sections = array_values(array_filter((array) $this->option('exclude')));

        return $sections !== [] ? $sections : JavaSalesExporter::ENTRY_SECTIONS;
    }

    private function newCurrencyFrom(): ?Carbon
    {
        $date = $this->option('new-currency-from');

        return $date !== null ? Carbon::parse((string) $date)->startOfDay() : null;
    }

    private function connect(string $database): ConnectionInterface
    {
        config(['database.connections.legacy.database' => $database]);
        DB::purge('legacy');

        $connection = DB::connection('legacy');
        $connection->select('select 1'); // fail here, with a clear message

        return $connection;
    }

    /**
     * Attaches a COPY of the .mdf (and its *_log.ldf when present) read-only.
     * SQL Server opens the files with the caller's Windows identity, so the
     * current user is granted access next to the service account.
     */
    private function attach(string $database, string $mdf): void
    {
        if (! is_file($mdf)) {
            throw new \RuntimeException("ملف mdf غير موجود: {$mdf}");
        }

        $master = $this->connect('master');

        if ($master->selectOne('SELECT DB_ID(?) AS id', [$database])->id !== null) {
            $this->line("قاعدة البيانات {$database} ملحقة أصلاً — تُقرأ كما هي.");

            return;
        }

        $workDir = 'C:\\LegacyData\\'.$database;

        if (! is_dir($workDir)) {
            mkdir($workDir, 0775, true);
        }

        $mdfCopy = $workDir.'\\'.basename($mdf);
        copy($mdf, $mdfCopy);

        $ldf = preg_replace('/\.mdf$/i', '_log.ldf', $mdf);
        $ldfCopy = null;

        if (is_string($ldf) && is_file($ldf)) {
            $ldfCopy = $workDir.'\\'.basename($ldf);
            copy($ldf, $ldfCopy);
        }

        $user = getenv('USERDOMAIN').'\\'.getenv('USERNAME');

        foreach (['NT Service\\MSSQL$SQLEXPRESS', $user] as $account) {
            exec('icacls '.escapeshellarg($workDir).' /grant '.escapeshellarg($account.':(OI)(CI)F').' /T', $out, $code);

            if ($code !== 0) {
                throw new \RuntimeException("تعذّر منح صلاحية الملفات لـ {$account}.");
            }
        }

        $quote = fn (string $path): string => str_replace("'", "''", $path);
        $files = "(FILENAME = N'{$quote($mdfCopy)}')".($ldfCopy !== null ? ", (FILENAME = N'{$quote($ldfCopy)}')" : '');
        $mode = $ldfCopy !== null ? 'FOR ATTACH' : 'FOR ATTACH_REBUILD_LOG';

        $master->statement("CREATE DATABASE [{$database}] ON {$files} {$mode}");
        $master->statement("ALTER DATABASE [{$database}] SET READ_ONLY");

        $this->line("تم إلحاق نسخة من الملف للقراءة فقط باسم {$database}.");
    }
}
