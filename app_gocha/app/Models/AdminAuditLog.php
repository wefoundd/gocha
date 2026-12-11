<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * One admin action. Rows are only ever inserted (App\Admin\AdminAudit).
 * The model refuses update and delete, and so does the database through
 * triggers (see the migration).
 */
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'admin_audit_log';

    protected $guarded = [];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('The admin audit log is append-only: rows cannot be changed.');
        });

        static::deleting(function (): void {
            throw new LogicException('The admin audit log is append-only: rows cannot be deleted.');
        });
    }

    /** True when the database triggers that refuse UPDATE and DELETE exist. */
    public static function databaseGuardActive(): bool
    {
        try {
            $connection = DB::connection();

            $count = match ($connection->getDriverName()) {
                'sqlite' => $connection->table('sqlite_master')
                    ->where('type', 'trigger')
                    ->where('tbl_name', 'admin_audit_log')
                    ->count(),
                'mysql', 'mariadb' => $connection->table('information_schema.triggers')
                    ->where('event_object_schema', $connection->getDatabaseName())
                    ->where('event_object_table', $connection->getTablePrefix().'admin_audit_log')
                    ->count(),
                default => 0,
            };

            return $count >= 2;
        } catch (Throwable) {
            return false;
        }
    }
}
