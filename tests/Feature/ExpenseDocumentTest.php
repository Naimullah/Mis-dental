<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseDocument;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\ExpenseDocumentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ExpenseDocumentTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/expenses';

    private const CODES = ['clinic.expenses.view', 'clinic.expense_documents.view', 'clinic.expense_documents.create', 'clinic.expense_documents.update'];

    private Expense $parent;

    private string $url;

    private User $actor;

    private int $branch;

    private int $second;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', 'clinic.expenses.update', ...self::CODES);
        $this->actingAs($this->actor);
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->second = $this->branch(50, 'TWO');
        $this->category = $this->category(50, 'RENT');
        $this->parent = $this->expense(['expense_no' => 'DEMO-001']);
        $this->url = self::URL.'/'.$this->parent->id.'/documents';
        Storage::fake('local');
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function branch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en',
            'legal_entity_id' => $this->legalEntity($clinic),
        ]);
    }

    private function legalEntity(int $clinic): int
    {
        $id = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id');

        return (int) ($id ?? DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-'.$clinic,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function category(int $clinic, string $code): int
    {
        return DB::table('expense_categories')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => ucfirst(strtolower($code))]);
    }

    /** A user with a role at one branch only, who is not a clinic administrator. */
    private function branchUser(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        $role = DB::table('roles')->insertGetId(['code' => 'exp_'.$user->id, 'name' => 'Expense '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
        $this->grant('exp_'.$user->id, ...$codes);

        return $user;
    }

    /** @param array<string,mixed> $overrides */
    private function expense(array $overrides = []): Expense
    {
        return Expense::factory()->create($overrides + ['clinic_id' => 50, 'branch_id' => $this->branch, 'category_id' => $this->category, 'created_by' => $this->actor->id]);
    }

    /** @return array{document_type:string,file:UploadedFile} */
    private function input(): array
    {
        return ['document_type' => 'receipt', 'file' => UploadedFile::fake()->createWithContent('confidential-name.pdf', "%PDF-1.4\n% synthetic receipt\n%%EOF")];
    }

    private function upload(): ExpenseDocument
    {
        $this->post($this->url, $this->input())->assertRedirect($this->url)->assertSessionHasNoErrors();

        return ExpenseDocument::sole();
    }

    public function test_private_upload_type_change_download_and_signed_audit(): void
    {
        DB::enableQueryLog();
        $row = $this->upload();
        $key = $row->storage_key;
        $this->assertNotEmpty($key);
        $this->assertArrayNotHasKey('storage_key', $row->toArray());
        $this->assertSame([$this->parent->id, 50, $this->actor->id], [$row->expense_id, $row->clinic_id, $row->uploaded_by]);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $url = $this->url.'/'.$row->id;
        $this->put($url, ['document_type' => 'invoice'])->assertSessionHasNoErrors();
        $this->assertSame('invoice', $row->refresh()->document_type->value);
        $this->assertSame($key, $row->storage_key);
        $page = $this->get($this->url)->assertOk()->assertInertia(fn (Assert $p) => $p->component('clinic/expenses/documents')
            ->where('documents.data.0.document_type', 'invoice')->where('documents.data.0.uploader', $this->actor->name)
            ->missing('documents.data.0.storage_key')->where('canUpdate', true)->where('canCreate', true));
        $download = $this->get($url.'/download')->assertOk()->assertDownload('invoice-'.$row->id.'.pdf')
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame($this->input()['file']->getContent(), $download->getContent());
        $logs = AuditLog::query()->where('entity_type', 'expense_document')->get();
        $this->assertEqualsCanonicalizing(['clinic.expense_document_uploaded', 'clinic.expense_document_type_changed', 'clinic.expense_document_downloaded'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'document_type', 'old_value' => 'receipt', 'new_value' => 'invoice']);
        $changes = DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->get();
        $visible = json_encode([$logs, $changes, $download->headers->all(), DB::getQueryLog()], JSON_THROW_ON_ERROR).$page->getContent();
        DB::disableQueryLog();
        $this->assertStringNotContainsString($key, $visible);
        $this->assertStringNotContainsString('confidential-name.pdf', $visible);
    }

    public function test_validation_rejects_spoofing_bad_types_extensions_content_and_size(): void
    {
        foreach (['storage_key' => 'path', 'expense_id' => 1, 'clinic_id' => 50, 'uploaded_by' => 1, 'created_at' => 'now', 'deleted_at' => 'now', 'document_type' => 'wrong'] as $field => $value) {
            $this->post($this->url, [$field => $value] + $this->input())->assertSessionHasErrors($field);
        }
        foreach ([
            UploadedFile::fake()->createWithContent('x.pdf', 'not a PDF'),
            UploadedFile::fake()->createWithContent('x.png', "%PDF-1.4\n%%EOF"),
            UploadedFile::fake()->createWithContent('x.exe', "%PDF-1.4\n%%EOF"),
            UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n".str_repeat('x', 2097152)),
        ] as $bad) {
            $this->post($this->url, ['file' => $bad] + $this->input())->assertSessionHasErrors('file');
        }
        $this->assertDatabaseCount('expense_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $row = $this->upload();
        $this->put($this->url.'/'.$row->id, $this->input())->assertSessionHasErrors('file');
    }

    public function test_default_deny_expense_view_and_document_permissions_are_all_branch_scoped(): void
    {
        $row = $this->upload();
        $url = $this->url.'/'.$row->id;
        foreach ([[], [self::CODES[0]], [self::CODES[1], self::CODES[2]]] as $grants) {
            $this->actingAs($this->branchUser($this->branch, ...$grants))->get($this->url)->assertForbidden()
                ->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('documents'));
            $this->post($this->url, $this->input())->assertForbidden();
            $this->get($url.'/download')->assertForbidden();
        }
        $viewer = $this->branchUser($this->branch, self::CODES[0], self::CODES[1]);
        $this->actingAs($viewer)->get($this->url)->assertInertia(fn (Assert $p) => $p->where('canCreate', false)->where('canUpdate', false));
        $this->get($url.'/download')->assertOk();
        $this->post($this->url, $this->input())->assertForbidden();
        $this->put($url, ['document_type' => 'contract'])->assertForbidden();
        $this->delete($url)->assertForbidden();
        $this->post($url.'/restore')->assertForbidden();
        $this->actingAs($this->branchUser($this->second, ...self::CODES))->get($this->url)->assertNotFound();
        $this->get($url.'/download')->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($this->url, $this->input())->assertNotFound();
        $this->actingAs($this->actor)->get(self::URL)->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.can_view_documents', true));
        $this->actingAs($this->branchUser($this->branch, self::CODES[0]))->get(self::URL)
            ->assertInertia(fn (Assert $p) => $p->where('expenses.data.0.can_view_documents', false));
    }

    public function test_cross_clinic_and_mismatched_parent_are_denied(): void
    {
        $row = $this->upload();
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $foreign = $this->expense(['clinic_id' => 51, 'branch_id' => $this->branch(51, 'OTHER'), 'category_id' => $this->category(51, 'OTHER')]);
        $this->get('/clinic/51/expenses/'.$foreign->id.'/documents')->assertForbidden();
        $foreignUrl = self::URL.'/'.$foreign->id.'/documents';
        $this->post($foreignUrl, $this->input())->assertNotFound();
        $this->get($foreignUrl)->assertNotFound();
        $this->actingAs($this->branchUser($this->branch, ...self::CODES));
        $other = self::URL.'/'.$this->expense()->id.'/documents';
        foreach ([$foreignUrl, $other] as $base) {
            $url = $base.'/'.$row->id;
            $this->get($url.'/download')->assertNotFound();
            $this->put($url, ['document_type' => 'contract'])->assertNotFound();
            $this->delete($url)->assertNotFound();
            $this->post($url.'/restore')->assertNotFound();
        }
        $this->assertDatabaseCount('expense_documents', 1);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY');
        ExpenseDocument::factory()->create(['clinic_id' => 50, 'expense_id' => $foreign->id, 'uploaded_by' => $this->actor->id]);
    }

    public function test_archive_restore_holds_missing_file_and_parent_history(): void
    {
        $doc = $this->upload();
        $url = $this->url.'/'.$doc->id;
        config(['expense_documents.held_ids' => [$doc->id]]);
        $this->delete($url)->assertSessionHasErrors('document');
        config(['expense_documents.held_ids' => [], 'expenses.protected_codes.50' => [$this->parent->expense_no]]);
        $this->delete($url)->assertSessionHasErrors('document');
        config(['expenses.protected_codes.50' => []]);
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($doc);
        $this->get($url.'/download')->assertNotFound();
        $this->put($url, ['document_type' => 'other'])->assertNotFound();
        $this->delete(self::URL.'/'.$this->parent->id)->assertSessionHasErrors('expense');
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('documents.total', 0));
        $this->get($this->url.'?state=archived')->assertInertia(fn (Assert $p) => $p->where('documents.total', 1));
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($doc);
        $this->post($url.'/restore')->assertSessionHasErrors('document');
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.expense_document_archived']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.expense_document_restored']);
        Storage::disk('local')->delete(Storage::disk('local')->allFiles());
        $this->get($url.'/download')->assertNotFound();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->post($url.'/restore')->assertSessionHasErrors('document');
        $this->assertSoftDeleted($doc);
    }

    public function test_failed_audit_rolls_back_row_and_file(): void
    {
        DB::unprepared("CREATE TRIGGER refuse_document_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'expense_document'
            BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post($this->url, $this->input());
            $this->fail('Upload saved without audit.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Audit unavailable', $error->getMessage());
        }
        $this->assertDatabaseCount('expense_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_search_filters_sort_pagination_and_seed(): void
    {
        $this->seed(ExpenseDocumentSeeder::class);
        $this->seed(ExpenseDocumentSeeder::class);
        $row = ExpenseDocument::sole();
        $this->get($this->url.'/'.$row->id.'/download')->assertDownload('other-'.$row->id.'.png');
        ExpenseDocument::factory()->count(20)->create(['expense_id' => $this->parent->id]);
        $this->get($this->url.'?sort=document_type&dir=asc')->assertInertia(fn (Assert $p) => $p->has('documents.data', 20)
            ->where('documents.total', 21)->where('documents.data.0.document_type', 'other'));
        $this->get($this->url.'?page=2')->assertInertia(fn (Assert $p) => $p->has('documents.data', 1));
        foreach (['type=receipt' => 20, 'q=othe' => 1, 'q=%25' => 0, 'type=contract' => 0, 'q='.urlencode($this->actor->name) => 21] as $query => $count) {
            $this->get($this->url.'?'.$query)->assertInertia(fn (Assert $p) => $p->where('documents.total', $count));
        }
    }

    public function test_localized_type_search(): void
    {
        ExpenseDocument::factory()->create(['expense_id' => $this->parent->id, 'document_type' => 'contract']);
        ExpenseDocument::factory()->create(['expense_id' => $this->parent->id, 'document_type' => 'invoice']);
        foreach (['fa-AF' => 'قرارداد', 'ps-AF' => 'تړون'] as $locale => $term) {
            $this->withSession(['locale' => $locale])->get($this->url.'?q='.urlencode($term))
                ->assertInertia(fn (Assert $p) => $p->where('direction', 'rtl')->where('documents.total', 1)
                    ->where('documents.data.0.document_type', 'contract'));
        }
    }

    public function test_database_guards_and_archived_parent(): void
    {
        $this->assertCount(8, DB::select('PRAGMA table_info(expense_documents)'));
        $other = $this->expense();
        $this->delete(self::URL.'/'.$other->id)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($other);
        $this->post(self::URL.'/'.$other->id.'/documents', $this->input())->assertNotFound();
        $row = $this->upload();
        $target = fn () => DB::table('expense_documents')->where('id', $row->id);
        foreach ([
            fn () => $target()->delete(),
            fn () => $target()->update(['storage_key' => str_repeat('a', 32)]),
            fn () => $target()->update(['expense_id' => $other->id]),
            fn () => $target()->update(['document_type' => 'unknown']),
            fn () => $target()->update(['created_at' => '2020-01-01']),
            fn () => $target()->update(['uploaded_by' => $this->branchUser($this->branch)->id]),
        ] as $write) {
            try {
                $write();
                $this->fail('Invalid change accepted.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(expense_documents)'));
    }
}
