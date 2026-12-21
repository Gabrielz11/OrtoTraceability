<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Persistence-layer append-only & non-negative balance protection (BR-004, BR-015, AT-17).
 * Enforces immutability even when Eloquent models are bypassed via raw SQL / Query Builder.
 */
return new class extends Migration
{
    private array $appendOnlyTables = [
        'custody_events',
        'movement_lines',
        'audit_logs',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            foreach ($this->appendOnlyTables as $table) {
                DB::unprepared("DROP TRIGGER IF EXISTS `trg_{$table}_no_update`;");
                DB::unprepared("
                    CREATE TRIGGER `trg_{$table}_no_update`
                    BEFORE UPDATE ON `{$table}`
                    FOR EACH ROW
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Append-only violation: updates are forbidden on {$table}.';
                ");

                DB::unprepared("DROP TRIGGER IF EXISTS `trg_{$table}_no_delete`;");
                DB::unprepared("
                    CREATE TRIGGER `trg_{$table}_no_delete`
                    BEFORE DELETE ON `{$table}`
                    FOR EACH ROW
                    SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Append-only violation: deletes are forbidden on {$table}.';
                ");
            }

            DB::unprepared('DROP TRIGGER IF EXISTS `trg_balance_projections_no_negative_insert`;');
            DB::unprepared("
                CREATE TRIGGER `trg_balance_projections_no_negative_insert`
                BEFORE INSERT ON `balance_projections`
                FOR EACH ROW
                BEGIN
                    IF NEW.quantity < 0 THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Balance projection cannot be negative (BR-004).';
                    END IF;
                END;
            ");

            DB::unprepared('DROP TRIGGER IF EXISTS `trg_balance_projections_no_negative_update`;');
            DB::unprepared("
                CREATE TRIGGER `trg_balance_projections_no_negative_update`
                BEFORE UPDATE ON `balance_projections`
                FOR EACH ROW
                BEGIN
                    IF NEW.quantity < 0 THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Balance projection cannot be negative (BR-004).';
                    END IF;
                END;
            ");
        } elseif ($driver === 'sqlite') {
            foreach ($this->appendOnlyTables as $table) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$table}_no_update;");
                DB::unprepared("
                    CREATE TRIGGER trg_{$table}_no_update
                    BEFORE UPDATE ON {$table}
                    BEGIN
                        SELECT RAISE(ABORT, 'Append-only violation: updates are forbidden on {$table}.');
                    END;
                ");

                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$table}_no_delete;");
                DB::unprepared("
                    CREATE TRIGGER trg_{$table}_no_delete
                    BEFORE DELETE ON {$table}
                    BEGIN
                        SELECT RAISE(ABORT, 'Append-only violation: deletes are forbidden on {$table}.');
                    END;
                ");
            }

            DB::unprepared('DROP TRIGGER IF EXISTS trg_balance_projections_no_negative_insert;');
            DB::unprepared("
                CREATE TRIGGER trg_balance_projections_no_negative_insert
                BEFORE INSERT ON balance_projections
                WHEN NEW.quantity < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Balance projection cannot be negative (BR-004).');
                END;
            ");

            DB::unprepared('DROP TRIGGER IF EXISTS trg_balance_projections_no_negative_update;');
            DB::unprepared("
                CREATE TRIGGER trg_balance_projections_no_negative_update
                BEFORE UPDATE ON balance_projections
                WHEN NEW.quantity < 0
                BEGIN
                    SELECT RAISE(ABORT, 'Balance projection cannot be negative (BR-004).');
                END;
            ");
        }
    }

    public function down(): void
    {
        foreach ($this->appendOnlyTables as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS trg_{$table}_no_update;");
            DB::unprepared("DROP TRIGGER IF EXISTS trg_{$table}_no_delete;");
        }

        DB::unprepared('DROP TRIGGER IF EXISTS trg_balance_projections_no_negative_insert;');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_balance_projections_no_negative_update;');
    }
};
