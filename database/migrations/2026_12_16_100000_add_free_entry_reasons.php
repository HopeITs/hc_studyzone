<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The reasons list now serves two kinds of entry: «reduced» (reduced
 * daily) and «free». Each reason carries a short note on when to pick it,
 * and a name is unique within its kind. The free entries recorded before
 * keep no reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discount_reasons', function (Blueprint $table): void {
            $table->string('kind', 16)->default('reduced')->after('id');
            $table->string('description', 255)->nullable()->after('name');
            $table->dropUnique(['name']);
            $table->unique(['kind', 'name']);
        });

        $now = now();
        DB::table('discount_reasons')->insert(array_map(
            fn (array $reason): array => [
                'kind' => 'free',
                'name' => $reason[0],
                'description' => $reason[1],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                ['متطوع / عضو فريق', 'متطوع أو عضو في فريق المركز يدرس فيه.'],
                ['ظرف مادي / حالة إنسانية', 'طالب لا يستطيع الدفع حالياً.'],
                ['مستفيد من برنامج أو شريك', 'طالب قادم ضمن مشروع أو منحة أو جهة شريكة تتكفّل به.'],
                ['زيارة تعريفية / أول مرة', 'طالب يجرّب المكان قبل أن يقرر الاشتراك.'],
                ['مكافأة / تفوّق', 'طالب ملتزم أو متفوق، والدخول المجاني مكافأة له.'],
                ['تعويض عن خلل', 'تعويض عن يوم فات الطالب بسبب انقطاع الكهرباء أو الإنترنت أو خلل في المركز.'],
            ],
        ));
    }

    public function down(): void
    {
        if (DB::table('student_entries')->whereIn('discount_reason_id', DB::table('discount_reasons')->where('kind', 'free')->select('id'))->exists()) {
            throw new RuntimeException('Free entries already use the free reasons; they cannot be removed.');
        }

        DB::table('discount_reasons')->where('kind', 'free')->delete();

        Schema::table('discount_reasons', function (Blueprint $table): void {
            $table->dropUnique(['kind', 'name']);
            $table->unique('name');
            $table->dropColumn(['kind', 'description']);
        });
    }
};
