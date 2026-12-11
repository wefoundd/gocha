<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Web admin sign-in (docs/design/admin.md). users.is_admin stays the API gate.
        Schema::create('admin_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('email')->unique();
            $table->string('role', 20);
            $table->string('password');
            $table->text('totp_secret')->nullable();
            $table->timestamp('totp_confirmed_at')->nullable();
            $table->unsignedBigInteger('totp_last_step')->nullable();
            $table->text('recovery_codes')->nullable();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            // Raised on password change, 2FA reset, role change and disable: older sessions end.
            $table->unsignedInteger('auth_version')->default(1);
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        // Append-only. No foreign keys: a row must outlive the admin and the target.
        Schema::create('admin_audit_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_account_id')->nullable();
            $table->string('actor_email')->nullable();
            $table->string('actor_role', 20)->nullable();
            $table->string('action', 100);
            $table->string('target_type', 100)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->text('before')->nullable();
            $table->text('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index(['admin_account_id', 'created_at']);
            $table->index(['target_type', 'target_id']);
            $table->index(['action', 'created_at']);
        });

        $this->addAppendOnlyGuard();
    }

    public function down(): void
    {
        foreach (['admin_audit_log_no_update', 'admin_audit_log_no_delete'] as $trigger) {
            try {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
            } catch (Throwable) {
                // Dropping the table removes its triggers anyway.
            }
        }

        Schema::dropIfExists('admin_audit_log');
        Schema::dropIfExists('admin_accounts');
    }

    /**
     * The database itself refuses UPDATE and DELETE on the audit table.
     * Creating a trigger can need a privilege the app's database user lacks
     * (MySQL/MariaDB with binary logging). Then the migration still succeeds,
     * the model-level guard still applies, and the audit page says the
     * database guard is missing (docs/design/admin.md, "Audit log").
     */
    private function addAppendOnlyGuard(): void
    {
        $driver = DB::connection()->getDriverName();

        $statements = match ($driver) {
            'sqlite' => [
                "CREATE TRIGGER admin_audit_log_no_update BEFORE UPDATE ON admin_audit_log
                 BEGIN SELECT RAISE(ABORT, 'admin_audit_log is append-only'); END",
                "CREATE TRIGGER admin_audit_log_no_delete BEFORE DELETE ON admin_audit_log
                 BEGIN SELECT RAISE(ABORT, 'admin_audit_log is append-only'); END",
            ],
            'mysql', 'mariadb' => [
                "CREATE TRIGGER admin_audit_log_no_update BEFORE UPDATE ON admin_audit_log
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_log is append-only'",
                "CREATE TRIGGER admin_audit_log_no_delete BEFORE DELETE ON admin_audit_log
                 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'admin_audit_log is append-only'",
            ],
            default => [],
        };

        foreach ($statements as $sql) {
            try {
                DB::unprepared($sql);
            } catch (Throwable $e) {
                Log::warning('admin_audit_log: could not create the append-only trigger', [
                    'driver' => $driver,
                    'error' => $e->getMessage(),
                ]);

                return;
            }
        }
    }
};
