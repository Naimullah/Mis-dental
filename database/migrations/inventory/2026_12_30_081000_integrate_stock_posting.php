<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->install(true);
    }

    public function down(): void
    {
        if (DB::table('stock_transactions')->whereNotNull('posted_at')->exists()) {
            throw new RuntimeException('Posted stock history requires its source guards.');
        }
        $this->install(false);
    }

    private function install(bool $enable): void
    {
        // Keep the original draft and approval checks verbatim on upgrade and rollback.
        $orders = require __DIR__.'/2026_12_29_150000_create_purchase_order_items_table.php';
        $receipts = require __DIR__.'/2026_12_29_170000_create_goods_receipts_table.php';
        $usage = require __DIR__.'/2026_12_29_210000_create_treatment_material_usages_table.php';
        $rules = [
            'purchase_orders_workflow' => ['purchase_orders', $orders->workflow(true), $this->orderProgress()],
            'goods_receipts_edit' => ['goods_receipts', $receipts->guards()['goods_receipts_edit'][2], $this->source('goods_receipt_id')],
            'material_usage_edit' => ['treatment_material_usages', $usage->guards()['material_usage_edit'][2], $this->source('treatment_usage_id')],
        ];
        foreach ($rules as $name => [$table,$guard,$exception]) {
            $check = $enable ? "({$guard}) AND NOT COALESCE(({$exception}), FALSE)" : $guard;
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("DROP TRIGGER {$name}");
                DB::statement("CREATE TRIGGER {$name} BEFORE UPDATE ON {$table} WHEN {$check}
                    BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            } else {
                DB::statement("CREATE OR REPLACE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN IF {$check} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                    RETURN NEW; END; \$\$");
            }
        }
    }

    private function source(string $field): string
    {
        $receipt = $field === 'goods_receipt_id';
        $keep = $receipt
            ? ['branch_id', 'purchase_order_id', 'supplier_id', 'receipt_no']
            : ['session_id', 'procedure_id', 'item_id', 'lot_id', 'stock_location_id', 'quantity_base', 'unit_cost_snapshot'];
        $fixed = implode(' AND ', array_map(fn ($column) => "OLD.{$column} IS NOT DISTINCT FROM NEW.{$column}", ['id', 'clinic_id', ...$keep]));
        $stamp = $receipt ? 'NEW.received_at=h.posted_at AND NEW.received_by=h.posted_by' : 'NEW.posted_at=h.posted_at';

        return "{$fixed} AND EXISTS (SELECT 1 FROM stock_transactions h WHERE h.clinic_id=OLD.clinic_id AND h.{$field}=OLD.id
            AND h.posted_at IS NOT NULL AND {$stamp} AND (
                (OLD.status='draft' AND NEW.status='posted') OR
                (OLD.status='posted' AND NEW.status='reversed' AND EXISTS (SELECT 1 FROM stock_transactions r
                    WHERE r.clinic_id=h.clinic_id AND r.reversal_of_id=h.id AND r.posted_at IS NOT NULL))))";
    }

    private function orderProgress(): string
    {
        $received = 'SELECT COALESCE(round(SUM(d.quantity_base),4),0) FROM goods_receipt_items d
            JOIN goods_receipts g ON g.clinic_id=d.clinic_id AND g.id=d.goods_receipt_id
            WHERE g.clinic_id=OLD.clinic_id AND g.purchase_order_id=OLD.id AND g.status=\'posted\' AND d.purchase_order_item_id=l.id';
        $lines = 'SELECT 1 FROM purchase_order_items l WHERE l.clinic_id=OLD.clinic_id AND l.purchase_order_id=OLD.id AND l.deleted_at IS NULL';

        return "OLD.status IN ('approved','partly_received','received') AND NEW.status<>OLD.status
            AND NEW.supplier_id IS NOT DISTINCT FROM OLD.supplier_id AND NEW.approved_by=OLD.approved_by
            AND NEW.currency_code=OLD.currency_code AND NEW.ordered_at=OLD.ordered_at AND NEW.deleted_at IS NULL
            AND NOT EXISTS ({$lines} AND ({$received})>l.quantity)
            AND NEW.status=CASE WHEN NOT EXISTS ({$lines} AND ({$received})>0) THEN 'approved'
                WHEN EXISTS ({$lines} AND ({$received})<l.quantity) THEN 'partly_received' ELSE 'received' END";
    }
};
