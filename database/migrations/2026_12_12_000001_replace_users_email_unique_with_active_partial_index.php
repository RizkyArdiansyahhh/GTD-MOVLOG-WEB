<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace the full-table users.email unique constraint with a case-insensitive
     * partial unique index covering active (non-soft-deleted) users only.
     *
     * This allows soft-deleted accounts to retain their email for historical/audit
     * integrity while freeing the email address for new accounts.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        // Guard against pre-existing case-insensitive duplicates among active accounts.
        $activeDuplicates = DB::table('users')
            ->selectRaw('LOWER(TRIM(email)) AS normalized_email, COUNT(*) AS aggregate')
            ->whereNull('deleted_at')
            ->groupByRaw('LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('normalized_email')
            ->all();

        if (! empty($activeDuplicates)) {
            throw new RuntimeException(
                'Cannot create active case-insensitive email index because duplicate active emails exist: '
                . implode(', ', $activeDuplicates)
            );
        }

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_email_unique;');
            DB::statement('DROP INDEX IF EXISTS users_email_unique;');
            DB::statement('UPDATE users SET email = LOWER(TRIM(email)) WHERE email <> LOWER(TRIM(email));');
            DB::statement('
                CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique_active
                ON users (LOWER(email))
                WHERE deleted_at IS NULL;
            ');

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS users_email_unique;');
            DB::statement('UPDATE users SET email = LOWER(TRIM(email)) WHERE email <> LOWER(TRIM(email));');
            DB::statement('
                CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique_active
                ON users (LOWER(email))
                WHERE deleted_at IS NULL;
            ');

            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_email_unique');
        });
        DB::statement('UPDATE users SET email = LOWER(TRIM(email)) WHERE email <> LOWER(TRIM(email));');
    }

    /**
     * Reverse the migration cleanly when no duplicate emails exist across all rows.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        $allDuplicates = DB::table('users')
            ->selectRaw('email, COUNT(*) AS aggregate')
            ->groupBy('email')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('email')
            ->all();

        if (! empty($allDuplicates)) {
            throw new RuntimeException(
                'Cannot restore full-table users_email_unique constraint because duplicate emails exist across active/soft-deleted rows: '
                . implode(', ', $allDuplicates)
            );
        }

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS users_email_unique_active;');
            DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_unique UNIQUE (email);');

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS users_email_unique_active;');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique ON users (email);');

            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('email', 'users_email_unique');
        });
    }
};
