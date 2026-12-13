<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow users.email to be nullable (for Customer accounts created without a personal email)
     * and create the dedicated single-use user_activation_tokens table.
     *
     * Preserves the partial unique index `users_email_unique_active` on PostgreSQL
     * (`LOWER(email) WHERE deleted_at IS NULL`), which naturally permits multiple NULLs.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE users ALTER COLUMN email DROP NOT NULL;');
        } else {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('email')->nullable()->change();
            });
        }

        if (! Schema::hasTable('user_activation_tokens')) {
            Schema::create('user_activation_tokens', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('user_id')
                    ->constrained('users')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();
                $table->string('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'used_at', 'expires_at'], 'user_activation_tokens_user_state_idx');
            });
        }
    }

    /**
     * Reverse the migration safely.
     * Refuses rollback if any user records currently have a NULL email.
     */
    public function down(): void
    {
        $nullEmailCount = DB::table('users')->whereNull('email')->count();

        if ($nullEmailCount > 0) {
            throw new RuntimeException(
                "Cannot rollback users.email to NOT NULL because {$nullEmailCount} user record(s) have a NULL email."
            );
        }

        Schema::dropIfExists('user_activation_tokens');

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE users ALTER COLUMN email SET NOT NULL;');
        } else {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('email')->nullable(false)->change();
            });
        }
    }
};
