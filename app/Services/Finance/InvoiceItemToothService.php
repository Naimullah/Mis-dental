<?php

namespace App\Services\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Finance\InvoiceItem;
use App\Models\Teeth\ToothTranslation;
use App\Models\Users\User;
use App\Policies\InvoiceItemToothPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Teeth of manual invoice lines. Called by the invoice line service inside its transaction, with the draft invoice and
 * the line already locked. A billed procedure line takes no teeth of its own: it shows the procedure's. The whole set is
 * replaced in one call. Audit records the line and tooth ids only.
 */
final class InvoiceItemToothService
{
    public function __construct(private readonly InvoiceItemToothPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return list<int> The tooth ids linked to a line, ascending. */
    public function ids(InvoiceItem $line): array
    {
        $ids = DB::table('invoice_item_teeth')->where(['clinic_id' => $line->clinic_id, 'invoice_item_id' => $line->getKey()])->orderBy('tooth_id')->pluck('tooth_id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /** @param list<int> $wanted */
    public function sync(User $actor, ClinicBranch $branch, InvoiceItem $line, array $wanted): void
    {
        $wanted = array_values(array_unique($wanted));
        $existing = $this->ids($line);
        $add = array_values(array_diff($wanted, $existing));
        $remove = array_values(array_diff($existing, $wanted));
        $this->policy->authorize($actor, $branch, $add !== [], $remove !== []);
        if ($line->procedure_id !== null && $wanted !== []) {
            throw ValidationException::withMessages(['tooth_ids' => __('A billed procedure line takes its teeth from the procedure.')]);
        }
        if ($add !== [] && DB::table('teeth')->whereIn('id', $add)->count() !== count($add)) {
            throw ValidationException::withMessages(['tooth_ids' => __('Choose teeth from the tooth list.')]);
        }

        $this->remove($actor, $line, $remove);
        $now = now()->utc()->format('Y-m-d H:i:s');
        foreach ($add as $tooth) {
            DB::table('invoice_item_teeth')->insert(['invoice_item_id' => $line->getKey(), 'tooth_id' => $tooth, 'clinic_id' => $line->clinic_id,
                'created_by' => $actor->getKey(), 'created_at' => $now]);
            $this->record($actor, $line, 'added', [null, (string) $tooth]);
        }
    }

    /** Takes every tooth off a line that is being removed; the caller has checked the line's own update permission. */
    public function removeAll(User $actor, InvoiceItem $line): void
    {
        $this->remove($actor, $line, $this->ids($line));
    }

    /**
     * Gives each line `tooth_ids` (its own links) and `tooth_codes` in the clinic's numbering: the linked teeth of a
     * manual line, or the procedure's teeth of a billed one. Call only for a user who may view line teeth.
     *
     * @param  Collection<int, InvoiceItem>  $lines  All of one clinic.
     */
    public function attach(Collection $lines): void
    {
        $first = $lines->first();
        if ($first === null) {
            return;
        }
        $clinic = (int) $first->clinic_id;
        $own = $this->codes($clinic, 'invoice_item_teeth', 'invoice_item_id', $lines->pluck('id')->all());
        $procedures = $this->codes($clinic, 'procedure_teeth', 'procedure_id', $lines->pluck('procedure_id')->filter()->values()->all());
        foreach ($lines as $line) {
            $teeth = $line->procedure_id === null ? ($own[(int) $line->getKey()] ?? []) : ($procedures[$line->procedure_id] ?? []);
            $line->setAttribute('tooth_ids', $line->procedure_id === null ? array_column($teeth, 'id') : []);
            $line->setAttribute('tooth_codes', array_column($teeth, 'code'));
        }
    }

    /** @return list<array{id: int, tooth_code: string, tooth_name: string, dentition_type: string, display_code: string}> The catalog for a chooser. */
    public function options(int $clinicId): array
    {
        return array_values(DB::table('teeth as t')
            ->leftJoin('tooth_number_mappings as m', fn ($join) => $join->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $this->numbering($clinicId)))
            ->select(['t.id', 't.tooth_code', 't.tooth_name', 't.dentition_type', 'm.display_code'])
            ->addSelect(['localized_name' => ToothTranslation::query()->select('display_name')
                ->whereColumn('tooth_id', 't.id')->where('locale_code', app()->getLocale())])
            ->orderBy('t.tooth_code')->get()
            ->map(fn (object $tooth): array => ['id' => (int) $tooth->id, 'tooth_code' => (string) $tooth->tooth_code, 'tooth_name' => (string) ($tooth->localized_name ?? $tooth->tooth_name),
                'dentition_type' => (string) $tooth->dentition_type, 'display_code' => (string) ($tooth->display_code ?? $tooth->tooth_code)])->all());
    }

    /**
     * @param  array<int, mixed>  $owners
     * @return array<int, list<array{id: int, code: string}>>
     */
    private function codes(int $clinicId, string $table, string $key, array $owners): array
    {
        if ($owners === []) {
            return [];
        }
        $rows = DB::table($table.' as l')->join('teeth as t', 't.id', '=', 'l.tooth_id')
            ->leftJoin('tooth_number_mappings as m', fn ($join) => $join->on('m.tooth_id', '=', 't.id')->where('m.numbering_system_code', $this->numbering($clinicId)))
            ->where('l.clinic_id', $clinicId)->whereIn('l.'.$key, $owners)->orderBy('t.tooth_code')
            ->get(['l.'.$key.' as owner', 't.id', 't.tooth_code', 'm.display_code']);
        $codes = [];
        foreach ($rows as $row) {
            $codes[(int) $row->owner][] = ['id' => (int) $row->id, 'code' => (string) ($row->display_code ?? $row->tooth_code)];
        }

        return $codes;
    }

    private function numbering(int $clinicId): string
    {
        $code = DB::table('clinic_settings')->where('clinic_id', $clinicId)->value('default_dental_numbering_code');

        return is_string($code) && preg_match('/\A[a-z0-9_]{1,32}\z/', $code) === 1 ? $code : 'fdi';
    }

    /** @param list<int> $teeth */
    private function remove(User $actor, InvoiceItem $line, array $teeth): void
    {
        foreach ($teeth as $tooth) {
            DB::table('invoice_item_teeth')->where(['clinic_id' => $line->clinic_id, 'invoice_item_id' => $line->getKey(), 'tooth_id' => $tooth])->delete();
            $this->record($actor, $line, 'removed', [(string) $tooth, null]);
        }
    }

    /** @param array{0: string|null, 1: string|null} $change */
    private function record(User $actor, InvoiceItem $line, string $event, array $change): void
    {
        $auditId = $this->audit->record('invoice_item_tooth.'.$event, 'invoice_item_tooth', $line->getKey(), $actor, clinicId: (int) $line->clinic_id);
        $this->audit->recordChanges($auditId, ['tooth_id' => $change]);
    }
}
