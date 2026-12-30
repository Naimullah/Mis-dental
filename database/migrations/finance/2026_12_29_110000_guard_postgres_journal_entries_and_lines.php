<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION journal_line_fits(h journal_entries, l journal_entry_lines, check_active boolean)
            RETURNS boolean LANGUAGE sql STABLE SET search_path FROM CURRENT AS $$
                SELECT (h.branch_id IS NULL OR l.branch_id IS NOT DISTINCT FROM h.branch_id)
                    AND (l.branch_id IS NULL OR EXISTS (
                        SELECT FROM clinic_branches b WHERE b.clinic_id = h.clinic_id AND b.id = l.branch_id
                            AND b.legal_entity_id = h.legal_entity_id))
                    AND EXISTS (SELECT FROM currencies c WHERE c.code = h.currency_code
                        AND round(l.debit, c.minor_units) = l.debit AND round(l.credit, c.minor_units) = l.credit)
                    AND (NOT check_active OR EXISTS (
                        SELECT FROM chart_of_accounts a WHERE a.clinic_id = h.clinic_id AND a.id = l.account_id
                            AND a.is_active AND a.deleted_at IS NULL
                            AND NOT EXISTS (SELECT FROM chart_of_accounts child WHERE child.clinic_id = a.clinic_id
                                AND child.parent_id = a.id AND child.deleted_at IS NULL)))
                    AND (l.financial_account_id IS NULL OR EXISTS (
                        SELECT FROM financial_accounts f WHERE f.clinic_id = h.clinic_id AND f.id = l.financial_account_id
                            AND f.legal_entity_id = h.legal_entity_id AND f.currency_code = h.currency_code
                            AND (f.branch_id IS NULL OR f.branch_id = l.branch_id)
                            AND (NOT check_active OR (f.is_active AND f.deleted_at IS NULL))))
            $$;

            CREATE FUNCTION journal_guard_line() RETURNS trigger LANGUAGE plpgsql SET search_path FROM CURRENT AS $$
            DECLARE
                h journal_entries;
                l journal_entry_lines;
            BEGIN
                IF TG_OP = 'UPDATE' AND (OLD.id, OLD.clinic_id, OLD.journal_entry_id)
                    IS DISTINCT FROM (NEW.id, NEW.clinic_id, NEW.journal_entry_id) THEN
                    RAISE EXCEPTION 'Journal line identity is fixed' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'DELETE' THEN l := OLD; ELSE l := NEW; END IF;

                -- Give line edits and posting the same write conflict, even at repeatable read.
                UPDATE journal_entries SET status = status
                    WHERE clinic_id = l.clinic_id AND id = l.journal_entry_id AND status = 'draft'
                    RETURNING * INTO h;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'A journal line requires a draft in its clinic' USING ERRCODE = '23514';
                END IF;
                IF TG_OP <> 'DELETE' AND NOT journal_line_fits(h, l, h.reversal_of_id IS NULL) THEN
                    RAISE EXCEPTION 'Incompatible journal line' USING ERRCODE = '23514';
                END IF;
                RETURN l;
            END $$;

            CREATE TRIGGER journal_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON journal_entry_lines
                FOR EACH ROW EXECUTE FUNCTION journal_guard_line();

            CREATE FUNCTION journal_guard_header() RETURNS trigger LANGUAGE plpgsql SET search_path FROM CURRENT AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Journal entries are retained' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'draft' OR (NEW.reversal_of_id IS NOT NULL AND NOT EXISTS (
                        SELECT FROM journal_entries e WHERE e.clinic_id = NEW.clinic_id
                            AND e.id = NEW.reversal_of_id AND e.status = 'posted')) THEN
                        RAISE EXCEPTION 'Invalid initial journal state' USING ERRCODE = '23514';
                    END IF;
                ELSE
                    IF (OLD.id, OLD.clinic_id, OLD.journal_no, OLD.source_module, OLD.source_event_key,
                        OLD.created_by, OLD.created_at, OLD.reversal_of_id) IS DISTINCT FROM
                        (NEW.id, NEW.clinic_id, NEW.journal_no, NEW.source_module, NEW.source_event_key,
                        NEW.created_by, NEW.created_at, NEW.reversal_of_id) THEN
                        RAISE EXCEPTION 'Journal identity is fixed' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status = 'reversed' OR (OLD.status = 'posted' AND (
                        NEW.status <> 'reversed' OR (to_jsonb(OLD) - 'status') <> (to_jsonb(NEW) - 'status')
                        OR NOT EXISTS (SELECT FROM journal_entries r WHERE r.clinic_id = OLD.clinic_id
                            AND r.reversal_of_id = OLD.id AND r.status = 'posted'))) THEN
                        RAISE EXCEPTION 'A finalized entry requires a posted reversal' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.status = 'draft' AND NEW.status = 'reversed' AND NEW.posted_by IS NOT NULL THEN
                        RAISE EXCEPTION 'A voided draft has no posting' USING ERRCODE = '23514';
                    END IF;
                    IF (OLD.branch_id, OLD.legal_entity_id, OLD.currency_code) IS NOT DISTINCT FROM
                        (NEW.branch_id, NEW.legal_entity_id, NEW.currency_code) THEN
                        RETURN NEW;
                    END IF;
                    IF EXISTS (SELECT FROM journal_entry_lines l WHERE l.clinic_id = NEW.clinic_id
                        AND l.journal_entry_id = NEW.id AND NOT journal_line_fits(NEW, l, false)) THEN
                        RAISE EXCEPTION 'Journal header conflicts with its lines' USING ERRCODE = '23514';
                    END IF;
                END IF;
                IF NEW.branch_id IS NOT NULL AND NOT EXISTS (SELECT FROM clinic_branches b
                    WHERE b.clinic_id = NEW.clinic_id AND b.id = NEW.branch_id AND b.legal_entity_id = NEW.legal_entity_id) THEN
                    RAISE EXCEPTION 'Journal branch belongs to another entity' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER journal_header_guard BEFORE INSERT OR UPDATE OR DELETE ON journal_entries
                FOR EACH ROW EXECUTE FUNCTION journal_guard_header();

            CREATE FUNCTION journal_check_posting() RETURNS trigger LANGUAGE plpgsql SET search_path FROM CURRENT AS $$
            BEGIN
                IF NOT EXISTS (SELECT FROM accounting_periods p WHERE p.clinic_id = NEW.clinic_id
                    AND p.legal_entity_id = NEW.legal_entity_id AND p.status = 'open' AND p.deleted_at IS NULL
                    AND p.starts_on <= NEW.accounting_date AND (p.ends_on IS NULL OR p.ends_on >= NEW.accounting_date)
                    FOR SHARE) THEN
                    RAISE EXCEPTION 'Posting requires an open period' USING ERRCODE = '23514';
                END IF;
                IF NOT (SELECT count(*) >= 2 AND sum(l.debit) = sum(l.credit)
                    AND bool_and(journal_line_fits(NEW, l, NEW.reversal_of_id IS NULL))
                    FROM journal_entry_lines l WHERE l.clinic_id = NEW.clinic_id AND l.journal_entry_id = NEW.id) THEN
                    RAISE EXCEPTION 'Posting requires balanced eligible lines' USING ERRCODE = '23514';
                END IF;

                -- A reversal preserves retired account references and swaps each original line exactly once.
                IF NEW.reversal_of_id IS NOT NULL THEN
                    IF NOT EXISTS (SELECT FROM journal_entries e WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.reversal_of_id
                        AND e.status = 'reversed' AND e.posted_by IS NOT NULL AND e.currency_code = NEW.currency_code
                        AND e.legal_entity_id = NEW.legal_entity_id AND e.branch_id IS NOT DISTINCT FROM NEW.branch_id)
                    OR EXISTS (
                        SELECT account_id, financial_account_id, branch_id, description, debit, credit
                        FROM (
                            SELECT account_id, financial_account_id, branch_id, description, debit, credit, 1 AS delta
                                FROM journal_entry_lines WHERE clinic_id = NEW.clinic_id AND journal_entry_id = NEW.id
                            UNION ALL
                            SELECT account_id, financial_account_id, branch_id, description, credit, debit, -1
                                FROM journal_entry_lines WHERE clinic_id = NEW.clinic_id AND journal_entry_id = NEW.reversal_of_id
                        ) mirrored GROUP BY account_id, financial_account_id, branch_id, description, debit, credit
                        HAVING sum(delta) <> 0
                    ) THEN
                        RAISE EXCEPTION 'Reversal must mirror the original journal' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NULL;
            END $$;

            CREATE CONSTRAINT TRIGGER journal_entries_balance AFTER UPDATE ON journal_entries
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (OLD.status = 'draft' AND NEW.status = 'posted')
                EXECUTE FUNCTION journal_check_posting();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        if (DB::table('journal_entries')->where('status', '<>', 'draft')->exists()) {
            throw new RuntimeException('Cannot remove guards from finalized journal history.');
        }
        DB::unprepared(<<<'SQL'
            DROP TRIGGER journal_entries_balance ON journal_entries;
            DROP TRIGGER journal_header_guard ON journal_entries;
            DROP TRIGGER journal_lines_guard ON journal_entry_lines;
            DROP FUNCTION journal_check_posting();
            DROP FUNCTION journal_guard_header();
            DROP FUNCTION journal_guard_line();
            DROP FUNCTION journal_line_fits(journal_entries, journal_entry_lines, boolean);
            SQL);
    }
};
