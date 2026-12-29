<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ciqp_agency_clearances', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ciqp_record_id')
                ->constrained('ciqp_records')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->string('agency_code', 32); // BEA_CUKAI, IMIGRASI, KARANTINA, SYAHBANDAR
            $table->boolean('is_required')->default(true);
            $table->string('status', 24)->default('PENDING'); // PENDING, IN_PROGRESS, CLEARED, REJECTED
            $table->string('document_number')->nullable();
            $table->string('valid_until')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->foreignUlid('updated_by')
                ->nullable()
                ->constrained('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['ciqp_record_id', 'agency_code']);
        });

        Schema::create('ciqp_agency_photos', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ciqp_agency_clearance_id')
                ->constrained('ciqp_agency_clearances')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->foreignUlid('report_photo_id')
                ->constrained('report_photos')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['ciqp_agency_clearance_id', 'report_photo_id'], 'ciqp_agency_photo_unique');
        });

        // Backfill existing ciqp_records so active sessions remain consistent
        $records = DB::table('ciqp_records')->get();
        $agencies = ['BEA_CUKAI', 'IMIGRASI', 'KARANTINA', 'SYAHBANDAR'];
        $now = now();

        foreach ($records as $record) {
            $status = strtoupper((string) ($record->status ?? 'PENDING'));
            if (!in_array($status, ['PENDING', 'IN_PROGRESS', 'CLEARED', 'REJECTED'], true)) {
                $status = 'PENDING';
            }

            foreach ($agencies as $code) {
                DB::table('ciqp_agency_clearances')->insert([
                    'id'              => (string) Str::ulid(),
                    'ciqp_record_id'  => $record->id,
                    'agency_code'     => $code,
                    'is_required'     => true,
                    'status'          => $status,
                    'document_number' => null,
                    'valid_until'     => null,
                    'notes'           => null,
                    'cleared_at'      => $status === 'CLEARED' ? ($record->cleared_at ?? $now) : null,
                    'updated_by'      => $record->created_by,
                    'created_at'      => $record->created_at ?? $now,
                    'updated_at'      => $record->updated_at ?? $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ciqp_agency_photos');
        Schema::dropIfExists('ciqp_agency_clearances');
    }
};
