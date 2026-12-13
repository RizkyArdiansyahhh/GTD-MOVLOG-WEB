<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('template_fields')) {
            return;
        }

        $columns = [
            'action_key' => fn (Blueprint $table) =>
                $table->string('action_key')->nullable()->default('operational'),

            'scope' => fn (Blueprint $table) =>
                $table->string('scope', 20)->default('MOVEMENT'),

            'movement_type' => fn (Blueprint $table) =>
                $table->string('movement_type', 20)->nullable(),

            'input_type' => fn (Blueprint $table) =>
                $table->string('input_type', 30)->default('text'),

            'is_required' => fn (Blueprint $table) =>
                $table->boolean('is_required')->default(true),

            'allow_multiple' => fn (Blueprint $table) =>
                $table->boolean('allow_multiple')->default(false),

            'is_repeatable' => fn (Blueprint $table) =>
                $table->boolean('is_repeatable')->default(false),

            'options_source' => fn (Blueprint $table) =>
                $table->string('options_source')->nullable(),

            'options_json' => fn (Blueprint $table) =>
                $table->jsonb('options_json')->nullable(),

            'gate_rule' => fn (Blueprint $table) =>
                $table->string('gate_rule')->nullable(),

            'is_active' => fn (Blueprint $table) =>
                $table->boolean('is_active')->default(true),

            'replaced_by' => fn (Blueprint $table) =>
                $table->string('replaced_by')->nullable(),
        ];

        foreach ($columns as $column => $definition) {
            if (!Schema::hasColumn('template_fields', $column)) {
                Schema::table('template_fields', function (Blueprint $table) use ($definition) {
                    $definition($table);
                });
            }
        }

        DB::statement('
            CREATE INDEX IF NOT EXISTS idx_tf_template_active_sort
            ON template_fields (template_id, is_active, sort_order)
        ');

        DB::statement('
            CREATE INDEX IF NOT EXISTS idx_tf_scope_movement_type
            ON template_fields (scope, movement_type)
        ');

        DB::statement('
            CREATE INDEX IF NOT EXISTS idx_tf_action_key
            ON template_fields (action_key)
        ');
    }

    public function down(): void
    {
        // Intentionally non-destructive.
        // Preserve existing template metadata and data.
    }
};
