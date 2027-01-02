<?php

namespace App\Services\Patients;

use App\Models\Patients\PatientDocument;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\TreatmentPlans\TreatmentPlanItemToothService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds and reads the teeth of a clinical document. Writes are called by the patient document service inside its
 * transaction, after it has checked permissions, clinic, branch, patient and the active state. Links are only added.
 * Audit records the document and tooth ids only.
 */
final class PatientDocumentToothService
{
    public function __construct(private readonly TreatmentPlanItemToothService $teeth, private readonly AuditTrail $audit) {}

    /** @return list<int> The tooth ids of a document, ascending. */
    public function ids(int $clinicId, int $documentId): array
    {
        $ids = DB::table('patient_document_teeth')->where(['clinic_id' => $clinicId, 'document_id' => $documentId])
            ->orderBy('tooth_id')->pluck('tooth_id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /** @param list<int|string> $wanted */
    public function add(User $actor, PatientDocument $document, array $wanted): void
    {
        $wanted = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $wanted)));
        if (DB::table('teeth')->whereIn('id', $wanted)->count() !== count($wanted)) {
            throw ValidationException::withMessages(['tooth_ids' => __('Choose teeth from the tooth list.')]);
        }
        $clinic = (int) $document->getAttribute('clinic_id');
        $id = (int) $document->getKey();
        foreach ($wanted as $tooth) {
            DB::table('patient_document_teeth')->insert(['document_id' => $id, 'tooth_id' => $tooth, 'clinic_id' => $clinic,
                'created_by' => $actor->id, 'created_at' => now()->utc()->toDateTimeString()]);
            $event = $this->audit->record('patient_document_tooth.added', 'patient_document_tooth', $id, $actor, clinicId: $clinic);
            $this->audit->recordChanges($event, ['tooth_id' => [null, (string) $tooth]]);
        }
    }

    /** @return list<array<string, mixed>> The whole tooth catalog, labelled with the clinic's numbering system. */
    public function catalog(int $clinicId): array
    {
        return $this->teeth->catalog($clinicId);
    }

    /**
     * @param  list<int>  $documentIds
     * @return array<int, list<array<string, mixed>>> Labelled teeth per document id (documents without teeth are absent).
     */
    public function labelled(int $clinicId, array $documentIds): array
    {
        $catalog = array_column($this->catalog($clinicId), null, 'id');
        $links = DB::table('patient_document_teeth')->where('clinic_id', $clinicId)->whereIn('document_id', $documentIds)->get(['document_id', 'tooth_id']);
        $result = [];
        foreach ($catalog as $id => $tooth) {
            foreach ($links->where('tooth_id', $id) as $link) {
                $result[(int) $link->document_id][] = $tooth;
            }
        }

        return $result;
    }
}
