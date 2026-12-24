<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Employees\EmployeeDocument;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 106 employee_documents: private files, clinic scope, permissions, audit and database guards. */
class EmployeeDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $employee;

    private int $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->employee = $this->hire(50);
        $this->otherEmployee = $this->hire(51);
    }

    private function hire(int $clinic): int
    {
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Surgery']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead']);

        return DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Zahra', 'last_name' => 'Ahmadi', 'hire_date' => '2030-01-01',
            'employment_type' => 'permanent', 'status' => 'active']);
    }

    private function url(int $clinic = 50, ?int $employee = null): string
    {
        return "/platform/tenants/clinics/{$clinic}/employees/".($employee ?? $this->employee).'/documents';
    }

    private function pdf(string $name = 'secret-contract.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    /** A real temporary file: Laravel's fake files report the type of their name, not of their content. */
    private function real(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    /** @param array<string, mixed> $override */
    private function upload(array $override = []): EmployeeDocument
    {
        $this->actingAs($this->owner)->post($this->url(), ['document_type' => 'contract', 'file' => $this->pdf(), ...$override])
            ->assertSessionHasNoErrors();

        return EmployeeDocument::query()->latest('id')->firstOrFail();
    }

    public function test_upload_retype_archive_restore_and_download_succeed_and_are_audited_without_secrets(): void
    {
        $document = $this->upload();
        $this->assertSame(['contract', 'application/pdf', 50, $this->employee, $this->owner->id],
            [$document->document_type->value, $document->mime_type, $document->clinic_id, $document->employee_id, $document->uploaded_by]);
        $this->assertMatchesRegularExpression('#\Aemployee-documents/50/'.$this->employee.'/[0-9a-f-]{36}\z#', $document->storage_key);
        Storage::disk('local')->assertExists($document->storage_key);

        $url = $this->url().'/'.$document->id;
        $this->patch($url, ['document_type' => 'identity'])->assertSessionHasNoErrors();
        $this->patch($url, ['document_type' => 'identity'])->assertSessionHasNoErrors();
        $download = $this->get($url.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('identity-'.$document->id.'.pdf', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $download->streamedContent());

        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted('employee_documents', ['id' => $document->id]);
        Storage::disk('local')->assertExists($document->storage_key);
        $this->get($url.'/download')->assertNotFound();
        $this->patch($url, ['document_type' => 'other'])->assertNotFound();
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->post($url.'/restore')->assertNotFound();
        $this->assertNotSoftDeleted('employee_documents', ['id' => $document->id]);

        $logs = AuditLog::where('entity_type', 'employee_document')->get();
        $this->assertEqualsCanonicalizing(['employee.document_uploaded', 'employee.document_type_changed', 'employee.document_downloaded',
            'employee.document_archived', 'employee.document_restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $recorded = DB::table('audit_logs')->get()->toJson().DB::table('audit_log_changes')->get()->toJson();
        $this->assertStringNotContainsString('employee-documents', $recorded);
        $this->assertStringNotContainsString('secret-contract', $recorded);
    }

    public function test_the_list_is_scoped_filtered_paginated_and_never_sends_the_storage_key(): void
    {
        $document = $this->upload();
        $this->upload(['document_type' => 'identity', 'file' => UploadedFile::fake()->image('id.png')]);

        $response = $this->get($this->url().'?type=contract')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/employees/documents')
            ->has('documents.data', 1)->where('documents.data.0.id', $document->id)
            ->missing('documents.data.0.storage_key')->where('canManage', true)->has('types', 5));
        $this->assertStringNotContainsString($document->storage_key, (string) json_encode($response->viewData('page')));
        $this->get($this->url().'?state=archived')->assertInertia(fn (Assert $page) => $page->has('documents.data', 0));
        $this->get($this->url().'?type=nonsense&direction=asc')->assertInertia(fn (Assert $page) => $page
            ->has('documents.data', 2)->where('documents.data.0.id', $document->id)->where('filters.type', ''));
        EmployeeDocument::factory()->count(20)->create(['clinic_id' => 50, 'employee_id' => $this->employee]);
        $this->get($this->url().'?page=2')->assertInertia(fn (Assert $page) => $page->has('documents.data', 2));
    }

    public function test_invalid_files_and_fields_are_refused_and_nothing_is_stored(): void
    {
        $this->actingAs($this->owner);
        $post = fn (array $input) => $this->post($this->url(), ['document_type' => 'contract', ...$input]);

        $post([])->assertSessionHasErrors('file');
        $post(['file' => $this->real('virus.pdf', '<?php echo 1;')])->assertSessionHasErrors('file');
        $post(['file' => $this->real('page.html', "%PDF-1.4\n%%EOF")])->assertSessionHasErrors('file');
        $post(['file' => UploadedFile::fake()->create('big.pdf', 2049, 'application/pdf')])->assertSessionHasErrors('file');
        $post(['file' => $this->pdf(), 'document_type' => 'payslip'])->assertSessionHasErrors('document_type');
        $post(['file' => $this->pdf(), 'clinic_id' => 51, 'employee_id' => 1, 'storage_key' => 'x', 'mime_type' => 'image/png', 'uploaded_by' => 1])
            ->assertSessionHasErrors(['clinic_id', 'employee_id', 'storage_key', 'mime_type', 'uploaded_by']);

        $this->assertDatabaseCount('employee_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_another_clinics_records_cannot_be_linked_read_or_changed(): void
    {
        $document = $this->upload();
        $wrong = [$this->url(51, $this->employee), $this->url(50, $this->otherEmployee), $this->url(51, $this->otherEmployee)];

        foreach (array_slice($wrong, 0, 2) as $url) {
            $this->get($url)->assertNotFound();
            $this->post($url, ['document_type' => 'other', 'file' => $this->pdf()])->assertNotFound();
        }
        foreach ($wrong as $url) {
            $this->get("{$url}/{$document->id}/download")->assertNotFound();
            $this->patch("{$url}/{$document->id}", ['document_type' => 'other'])->assertNotFound();
            $this->delete("{$url}/{$document->id}")->assertNotFound();
            $this->post("{$url}/{$document->id}/restore")->assertNotFound();
        }
        $this->get($this->url(51, $this->otherEmployee))->assertInertia(fn (Assert $page) => $page->has('documents.data', 0));

        $this->assertDatabaseCount('employee_documents', 1);
        $this->assertNotSoftDeleted('employee_documents', ['id' => $document->id, 'document_type' => 'contract']);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        $document = $this->upload();
        $url = $this->url().'/'.$document->id;
        auth()->logout();
        $this->get($this->url())->assertRedirect(route('login'));

        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $this->actingAs($user)->get($this->url())->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->get($url.'/download')->assertForbidden();
        $this->post($this->url(), ['document_type' => 'other', 'file' => $this->pdf()])->assertForbidden();

        $role = DB::table('roles')->insertGetId(['code' => 'hr_reader', 'name' => 'HR reader', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_EMPLOYEE_DOCUMENTS)->value('id')]);
        $this->actingAs($user->fresh());
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->get($url.'/download')->assertOk();
        $this->patch($url, ['document_type' => 'other'])->assertForbidden();
        $this->delete($url)->assertForbidden();
        $this->post($url.'/restore')->assertForbidden();
        $this->post($this->url(), ['document_type' => 'other', 'file' => $this->pdf()])->assertForbidden();
        $this->assertDatabaseCount('employee_documents', 1);
    }

    public function test_a_closed_clinic_is_read_only_and_a_terminated_employee_still_takes_documents(): void
    {
        DB::table('employees')->where('id', $this->employee)->update(['status' => 'terminated']);
        $document = $this->upload();
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);

        $this->post($this->url(), ['document_type' => 'other', 'file' => $this->pdf()])->assertSessionHasErrors('status');
        $this->delete($this->url().'/'.$document->id)->assertSessionHasErrors('status');
        $this->get($this->url().'/'.$document->id.'/download')->assertOk();
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_a_failed_audit_removes_the_stored_file_and_the_row(): void
    {
        DB::unprepared("CREATE TRIGGER stop_document_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'employee_document' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->actingAs($this->owner)->post($this->url(), ['document_type' => 'contract', 'file' => $this->pdf()])->assertServerError();

        $this->assertDatabaseCount('employee_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_database_keeps_files_fixed_and_refuses_other_clinics_and_deletes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(employee_documents)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'employee_id', 'document_type', 'storage_key', 'mime_type', 'uploaded_by', 'created_at', 'deleted_at'], $columns);
        $row = ['clinic_id' => 50, 'employee_id' => $this->employee, 'document_type' => 'other', 'storage_key' => 'k1',
            'mime_type' => 'application/pdf', 'uploaded_by' => $this->owner->id, 'created_at' => now()];
        $id = DB::table('employee_documents')->insertGetId($row);
        $query = fn () => DB::table('employee_documents')->where('id', $id);

        foreach ([
            fn () => DB::table('employee_documents')->insert([...$row, 'storage_key' => 'k2', 'employee_id' => $this->otherEmployee]),
            fn () => DB::table('employee_documents')->insert($row),
            fn () => DB::table('employee_documents')->insert([...$row, 'storage_key' => 'k3', 'document_type' => 'payslip']),
            fn () => DB::table('employee_documents')->insert([...$row, 'storage_key' => 'k4', 'mime_type' => 'text/html']),
            fn () => $query()->update(['storage_key' => 'moved']),
            fn () => $query()->update(['employee_id' => $this->otherEmployee, 'clinic_id' => 51]),
            fn () => $query()->update(['mime_type' => 'image/png']),
            fn () => $query()->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('employee_documents', 1);
            }
        }
    }
}
