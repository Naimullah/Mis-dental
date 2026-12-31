<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->preflightSqlite(40, 180);
            $this->rebuildSqlite(40, 180, 40);

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->preflightPostgres(40, 180);
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN code TYPE VARCHAR(40)');
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN name TYPE VARCHAR(180)');
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN status TYPE VARCHAR(40)');

            return;
        }

        throw ValidationException::withMessages([
            'database' => ['Table 197 subscription plan widening supports in-memory SQLite and PostgreSQL only.'],
        ]);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->preflightSqlite(32, 160);
            $this->rebuildSqlite(32, 160, 12);

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->preflightPostgres(32, 160);
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN code TYPE VARCHAR(32)');
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN name TYPE VARCHAR(160)');
            DB::statement('ALTER TABLE subscription_plans ALTER COLUMN status TYPE VARCHAR(12)');

            return;
        }
    }

    private function preflightSqlite(int $codeLimit, int $nameLimit): void
    {
        $invalid = DB::table('subscription_plans')
            ->where(function ($query) use ($codeLimit, $nameLimit): void {
                $query->whereRaw('length(code) > ?', [$codeLimit])
                    ->orWhereRaw('length(name) > ?', [$nameLimit])
                    ->orWhereNotIn('status', ['draft', 'active', 'retired']);
            })
            ->exists();

        if ($invalid) {
            throw ValidationException::withMessages([
                'subscription_plans' => ["Cannot widen or restore subscription plans: incompatible code, name or status values exist."],
            ]);
        }

        $duplicate = DB::table('subscription_plans')
            ->select('code')
            ->groupBy('code')
            ->havingRaw('count(*) > 1')
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'subscription_plans' => ['Cannot widen subscription plans because duplicate codes exist.'],
            ]);
        }
    }

    private function preflightPostgres(int $codeLimit, int $nameLimit): void
    {
        $invalid = DB::table('subscription_plans')
            ->where(function ($query) use ($codeLimit, $nameLimit): void {
                $query->whereRaw('length(code) > ?', [$codeLimit])
                    ->orWhereRaw('length(name) > ?', [$nameLimit])
                    ->orWhereNotIn('status', ['draft', 'active', 'retired']);
            })
            ->exists();
        if ($invalid) {
            throw ValidationException::withMessages([
                'subscription_plans' => ['Cannot change subscription plan limits because incompatible rows exist.'],
            ]);
        }
    }

    private function rebuildSqlite(int $codeLimit, int $nameLimit, int $statusLimit): void
    {
        DB::statement('PRAGMA foreign_keys=OFF');

        DB::unprepared('DROP TRIGGER IF EXISTS subscription_plans_guard_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS subscription_plans_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS subscription_plans_guard_delete');
        foreach ([
            'plan_entitlements_guard_insert',
            'plan_entitlements_guard_update',
            'plan_entitlements_guard_delete',
            'clinic_subscriptions_guard_insert',
            'clinic_subscriptions_guard_update',
            'clinic_subscriptions_guard_delete',
            'subscription_plan_translations_insert',
            'subscription_plan_translations_update',
            'subscription_plan_translations_delete',
            'subscription_plan_translations_identity',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }

        Schema::dropIfExists('subscription_plans_197_new');
        DB::statement(<<<SQL
            CREATE TABLE subscription_plans_197_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR({$codeLimit}) NOT NULL UNIQUE
                    CHECK (length(code) BETWEEN 1 AND {$codeLimit} AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9-]*'),
                name VARCHAR({$nameLimit}) NOT NULL CHECK (length(trim(name)) BETWEEN 1 AND {$nameLimit}),
                status VARCHAR({$statusLimit}) NOT NULL DEFAULT 'draft'
                    CHECK (status IN ('draft', 'active', 'retired')),
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        DB::statement('INSERT INTO subscription_plans_197_new (id, code, name, status, created_at)
            SELECT id, code, name, status, created_at FROM subscription_plans');

        Schema::drop('subscription_plans');
        Schema::rename('subscription_plans_197_new', 'subscription_plans');
        DB::statement('CREATE INDEX subscription_plans_status_id_idx ON subscription_plans (status, id)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plans_guard_insert BEFORE INSERT ON subscription_plans
            WHEN NEW.status <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invalid subscription plan lifecycle change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plans_guard_update BEFORE UPDATE ON subscription_plans
            WHEN OLD.id <> NEW.id OR OLD.code <> NEW.code OR OLD.created_at <> NEW.created_at
                OR (OLD.status = 'retired' AND (NEW.status <> 'retired' OR NEW.name <> OLD.name))
                OR (OLD.status = 'active' AND NEW.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Invalid subscription plan lifecycle change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plans_guard_delete BEFORE DELETE ON subscription_plans
            BEGIN SELECT RAISE(ABORT, 'Subscription plans cannot be deleted'); END
            SQL);
        $this->recreateDependentSqliteTriggers();

        DB::statement('PRAGMA foreign_keys=ON');
    }

    private function recreateDependentSqliteTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER plan_entitlements_guard_insert BEFORE INSERT ON plan_entitlements
            WHEN (SELECT status FROM subscription_plans WHERE id = NEW.plan_id) <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invalid plan entitlement change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER plan_entitlements_guard_update BEFORE UPDATE ON plan_entitlements
            WHEN (SELECT status FROM subscription_plans WHERE id = NEW.plan_id) <> 'draft'
                OR OLD.id <> NEW.id OR OLD.plan_id <> NEW.plan_id OR OLD.feature_code <> NEW.feature_code
            BEGIN SELECT RAISE(ABORT, 'Invalid plan entitlement change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER plan_entitlements_guard_delete BEFORE DELETE ON plan_entitlements
            WHEN (SELECT status FROM subscription_plans WHERE id = OLD.plan_id) <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invalid plan entitlement change'); END
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinic_subscriptions_guard_insert BEFORE INSERT ON clinic_subscriptions
            WHEN NEW.status <> 'confirmed'
                OR (SELECT status FROM subscription_plans WHERE id = NEW.plan_id) <> 'active'
                OR EXISTS (
                    SELECT 1 FROM clinic_subscriptions s
                    WHERE s.clinic_id = NEW.clinic_id AND s.status = 'confirmed'
                    AND s.starts_at < NEW.expires_at AND s.expires_at > NEW.starts_at
                )
            BEGIN SELECT RAISE(ABORT, 'Invalid clinic subscription change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinic_subscriptions_guard_update BEFORE UPDATE ON clinic_subscriptions
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.plan_id <> NEW.plan_id
                OR OLD.starts_at <> NEW.starts_at OR OLD.created_at <> NEW.created_at
                OR OLD.status = 'cancelled' OR NEW.expires_at > OLD.expires_at
            BEGIN SELECT RAISE(ABORT, 'Invalid clinic subscription change'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinic_subscriptions_guard_delete BEFORE DELETE ON clinic_subscriptions
            BEGIN SELECT RAISE(ABORT, 'Clinic subscriptions retain their history'); END
            SQL);

        $retired = "EXISTS (SELECT 1 FROM subscription_plans WHERE id = NEW.plan_id AND status = 'retired')";
        DB::unprepared(<<<SQL
            CREATE TRIGGER subscription_plan_translations_insert BEFORE INSERT ON subscription_plan_translations
            WHEN {$retired}
            BEGIN SELECT RAISE(ABORT, 'Translations of a retired plan are frozen.'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plan_translations_update BEFORE UPDATE ON subscription_plan_translations
            WHEN EXISTS (SELECT 1 FROM subscription_plans WHERE id = OLD.plan_id AND status = 'retired')
            BEGIN SELECT RAISE(ABORT, 'Translations of a retired plan are frozen.'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plan_translations_delete BEFORE DELETE ON subscription_plan_translations
            WHEN EXISTS (SELECT 1 FROM subscription_plans WHERE id = OLD.plan_id AND status = 'retired')
            BEGIN SELECT RAISE(ABORT, 'Translations of a retired plan are frozen.'); END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_plan_translations_identity BEFORE UPDATE ON subscription_plan_translations
            WHEN OLD.plan_id <> NEW.plan_id OR OLD.locale_code <> NEW.locale_code
            BEGIN SELECT RAISE(ABORT, 'A translation cannot move.'); END
            SQL);
    }
};
