<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('template_fields', function (Blueprint $table) {
            $table->string('scope', 20)->default('MOVEMENT')->after('template_id'); // 'CHECKPOINT', 'MOVEMENT'
            $table->string('movement_type', 20)->nullable()->after('scope');       // 'TONGKANG', 'TRUCK'
            $table->string('input_type', 30)->default('text')->after('field_type'); // text, textarea, number, datetime, dropdown, checklist, milestone, photo_multi, readonly, trigger
            $table->boolean('is_required')->default(true)->after('required');
            $table->boolean('allow_multiple')->default(false)->after('is_required');
            $table->boolean('is_repeatable')->default(false)->after('allow_multiple');
            $table->string('options_source')->nullable()->after('options');
            $table->jsonb('options_json')->nullable()->after('options_source');
            $table->string('gate_rule')->nullable()->after('options_json');
            $table->boolean('is_active')->default(true)->after('sort_order');
            $table->string('replaced_by')->nullable()->after('is_active');

            $table->index(['template_id', 'is_active', 'sort_order'], 'idx_tf_template_active_sort');
            $table->index(['scope', 'movement_type'], 'idx_tf_scope_movement_type');
            $table->index('action_key', 'idx_tf_action_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('template_fields', function (Blueprint $table) {
            $table->dropIndex('idx_tf_template_active_sort');
            $table->dropIndex('idx_tf_scope_movement_type');
            $table->dropIndex('idx_tf_action_key');

            $table->dropColumn([
                'scope',
                'movement_type',
                'input_type',
                'is_required',
                'allow_multiple',
                'is_repeatable',
                'options_source',
                'options_json',
                'gate_rule',
                'is_active',
                'replaced_by',
            ]);
        });
    }
};
