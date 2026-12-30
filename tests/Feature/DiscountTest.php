<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\Discount;
use App\Models\Finance\Invoice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DiscountTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const BILLING = [Permission::VIEW_INVOICES, Permission::CREATE_INVOICES, Permission::ISSUE_INVOICES, Permission::VOID_INVOICES,
        Permission::VIEW_INVOICE_ITEMS, Permission::CREATE_INVOICE_ITEMS, Permission::UPDATE_INVOICE_ITEMS];

    private const DISCOUNTS = [Permission::VIEW_DISCOUNTS, Permission::CREATE_DISCOUNTS, Permission::UPDATE_DISCOUNTS, Permission::APPROVE_DISCOUNTS];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 04:00:00');
        foreach (['AFN' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    public function test_request_edit_approve_and_revoke_drive_the_totals_and_are_audited(): void
    {
        $f = $this->office(61);
        [$asker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->invoice($f, $asker, '200');

        $this->send($asker, 'post', $this->url($f, $invoice), $this->ask('percentage', '10', 'SECRETREASON hardship'))->assertStatus(303);
        $discount = Discount::query()->firstOrFail();
        $this->assertSame(['requested', '20.0000', $asker->id], [$discount->status->value, $discount->applied_amount_snapshot, $discount->requested_by]);
        $this->assertSame(['200.0000', '0.0000', '200.0000'], $this->totals($invoice));

        $url = $this->url($f, $invoice, "/{$discount->id}");
        $this->send($asker, 'put', $url, $this->ask('fixed', '25.5', 'SECRETREASON hardship'))->assertStatus(303);
        $this->send($asker, 'put', $url, $this->ask('fixed', '25.50', 'SECRETREASON hardship'))->assertStatus(303);
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->assertSame(['200.0000', '25.5000', '174.5000'], $this->totals($invoice));
        $this->assertSame($approver->id, $discount->fresh()->approved_by);

        $this->send($approver, 'patch', $url.'/revoke')->assertStatus(303);
        $this->assertSame(['200.0000', '0.0000', '200.0000'], $this->totals($invoice));
        $this->assertSame(['rejected', null, null], [$discount->fresh()->status->value, $discount->fresh()->approved_by, $discount->fresh()->approved_at]);

        foreach (['requested', 'updated', 'approved', 'revoked'] as $event) {
            $this->assertSame(1, AuditLog::where('action', 'discount.'.$event)->count(), $event);
        }
        $dump = (string) json_encode(DB::table('audit_log_changes')->get());
        foreach (['SECRETREASON', '25.5', '20.0'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $dump);
        }
    }

    public function test_an_approved_discount_is_issued_and_frozen_and_a_requested_one_blocks_issue(): void
    {
        $f = $this->office(61);
        [$asker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->invoice($f, $asker, '200');
        $issue = "/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/issue";
        $this->send($asker, 'post', $this->url($f, $invoice), $this->ask('fixed', '50'))->assertStatus(303);
        $url = $this->url($f, $invoice, '/'.Discount::query()->value('id'));

        $this->send($asker, 'post', $issue)->assertJsonValidationErrors('invoice');
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($asker, 'post', $issue)->assertStatus(303);
        $this->assertSame(['200.0000', '50.0000', '150.0000'], $this->totals($invoice));

        $this->send($approver, 'patch', $url.'/revoke')->assertJsonValidationErrors('discount');
        $this->send($asker, 'post', $this->url($f, $invoice), $this->ask('fixed', '5'))->assertJsonValidationErrors('discount');
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->update(['status' => 'rejected', 'approved_by' => null, 'approved_at' => null]));
    }

    public function test_invalid_moves_are_refused_by_the_service_and_the_database(): void
    {
        $f = $this->office(61);
        [$asker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->invoice($f, $asker, '100');
        $this->send($approver, 'post', $this->url($f, $invoice), $this->ask('fixed', '10'))->assertStatus(303);
        $id = (int) Discount::query()->value('id');
        $url = $this->url($f, $invoice, "/{$id}");

        // Self-approval.
        $this->send($approver, 'patch', $url.'/approve')->assertJsonValidationErrors('discount');
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => '2026-12-20 04:00:00']));
        // A second live discount.
        $this->send($asker, 'post', $this->url($f, $invoice), $this->ask('fixed', '1'))->assertJsonValidationErrors('discount');
        $this->send($approver, 'patch', $url.'/revoke')->assertJsonValidationErrors('discount');

        $this->send($asker, 'patch', $url.'/approve')->assertStatus(303);
        foreach (['approve', 'reject', 'archive'] as $action) {
            $this->send($asker, 'patch', $url.'/'.$action)->assertJsonValidationErrors('discount');
        }
        $this->send($asker, 'put', $url, $this->ask('fixed', '1'))->assertJsonValidationErrors('discount');
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->update(['applied_amount_snapshot' => 1]));
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->update(['deleted_at' => '2026-12-20 04:00:00']));
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->delete());

        $this->send($asker, 'patch', $url.'/revoke')->assertStatus(303);
        foreach (['approve', 'reject', 'revoke'] as $action) {
            $this->send($asker, 'patch', $url.'/'.$action)->assertJsonValidationErrors('discount');
        }
        $this->assertDatabaseRefuses(fn () => DB::table('discounts')->update(['status' => 'requested']));
    }

    public function test_archive_and_restore_keep_the_row_and_refuse_a_conflict(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user, '100');
        $this->send($user, 'post', $this->url($f, $invoice), $this->ask('percentage', '10'))->assertStatus(303);
        $first = (int) Discount::query()->value('id');
        $this->send($user, 'patch', $this->url($f, $invoice, "/{$first}/archive"))->assertStatus(303);

        // Lines are free again, and the restored amount follows them.
        $line = (int) DB::table('invoice_items')->value('id');
        $this->send($user, 'put', "/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/items/{$line}",
            ['description_snapshot' => 'Cleaning', 'quantity' => '1', 'unit_price_snapshot' => '300'])->assertStatus(303);

        $this->send($user, 'post', $this->url($f, $invoice), $this->ask('fixed', '5'))->assertStatus(303);
        $second = (int) Discount::query()->value('id');
        $this->send($user, 'patch', $this->url($f, $invoice, "/{$first}/restore"))->assertJsonValidationErrors('discount');
        $this->send($user, 'patch', $this->url($f, $invoice, "/{$second}/archive"))->assertStatus(303);
        $this->send($user, 'patch', $this->url($f, $invoice, "/{$first}/restore"))->assertStatus(303);
        $this->assertSame('30.0000', Discount::findOrFail($first)->applied_amount_snapshot);
        $this->assertSame([2, 1], [AuditLog::where('action', 'discount.archived')->count(), AuditLog::where('action', 'discount.restored')->count()]);
    }

    public function test_lines_are_locked_while_a_discount_is_live(): void
    {
        $f = $this->office(61);
        [$asker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->invoice($f, $asker, '100');
        $items = "/clinics/61/branches/{$f['branch']}/invoices/{$invoice}/items";
        $line = $items.'/'.DB::table('invoice_items')->value('id');
        $new = ['description_snapshot' => 'Extra', 'quantity' => '1', 'unit_price_snapshot' => '10'];
        $this->send($asker, 'post', $this->url($f, $invoice), $this->ask('fixed', '10'))->assertStatus(303);
        $url = $this->url($f, $invoice, '/'.Discount::query()->value('id'));

        foreach ([null, 'approve'] as $action) {
            if ($action !== null) {
                $this->send($approver, 'patch', $url.'/'.$action)->assertStatus(303);
            }
            $this->send($asker, 'post', $items, $new)->assertJsonValidationErrors('invoice');
            $this->send($asker, 'put', $line, $new)->assertJsonValidationErrors('invoice');
            $this->send($asker, 'delete', $line)->assertJsonValidationErrors('invoice');
        }
        $this->send($approver, 'patch', $url.'/revoke')->assertStatus(303);
        $this->send($asker, 'post', $items, $new)->assertStatus(303);
        $this->assertSame(['110.0000', '0.0000', '110.0000'], $this->totals($invoice));
    }

    public function test_amounts_follow_the_currency_and_bad_input_is_refused(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        foreach ([['AFN', '10.01', '12.5', '1.2500'], ['JPY', '101', '12.5', '13.0000'], ['KWD', '1.125', '50', '0.5630']] as [$currency, $price, $percent, $amount]) {
            $invoice = $this->invoice($f, $user, $price, $currency);
            $this->send($user, 'post', $this->url($f, $invoice), $this->ask('percentage', $percent))->assertStatus(303);
            $this->assertSame($amount, Discount::query()->where('invoice_id', $invoice)->value('applied_amount_snapshot'), $currency);
        }

        $invoice = $this->invoice($f, $user, '100', 'JPY');
        foreach ([['percentage', '100.0001'], ['fixed', '0'], ['fixed', '101'], ['fixed', '1.5'], ['fixed', '1e2'], ['fixed', '-1'], ['other', '1']] as [$type, $value]) {
            $this->send($user, 'post', $this->url($f, $invoice), $this->ask($type, $value))->assertStatus(422);
        }
        $this->send($user, 'post', $this->url($f, $invoice), $this->ask('fixed', '1') + ['status' => 'approved'])->assertJsonValidationErrors('request');

        $empty = $this->invoice($f, $user, null);
        $this->send($user, 'post', $this->url($f, $empty), $this->ask('percentage', '10'))->assertJsonValidationErrors('discount');

        $tax = DB::table('tax_codes')->insertGetId(['country_code' => 'AF', 'code' => 'VAT', 'description' => 'Value tax', 'rate_percent' => '10', 'effective_from' => '2020-01-01']);
        $taxed = $this->invoice($f, $user, '100', 'AFN', $tax);
        $this->send($user, 'post', $this->url($f, $taxed), $this->ask('percentage', '10'))->assertJsonValidationErrors('discount');
        $this->assertSame(3, Discount::query()->count());
    }

    public function test_other_clinics_branches_and_missing_permissions_are_refused(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $user = $this->staff($f);
        $stranger = $this->staff($other);
        $invoice = $this->invoice($f, $user, '100');
        $this->send($user, 'post', $this->url($f, $invoice), $this->ask('fixed', '10'))->assertStatus(303);
        $id = (int) Discount::query()->value('id');

        // Another clinic's user on this clinic's address, and on their own address with this clinic's records.
        $this->send($stranger, 'get', $this->url($f, $invoice))->assertForbidden();
        $this->send($stranger, 'patch', $this->url($f, $invoice, "/{$id}/reject"))->assertForbidden();
        $this->send($stranger, 'get', $this->url($other, $invoice))->assertNotFound();
        foreach (['approve', 'reject', 'revoke', 'archive', 'restore'] as $action) {
            $this->send($stranger, 'patch', $this->url($other, $invoice, "/{$id}/{$action}"))->assertNotFound();
        }
        $this->send($stranger, 'put', $this->url($other, $invoice, "/{$id}"), $this->ask('fixed', '1'))->assertNotFound();
        $mine = $this->invoice($other, $stranger, '100');
        $this->send($stranger, 'patch', $this->url($other, $mine, "/{$id}/reject"))->assertNotFound();

        $viewer = $this->staff($f, [Permission::VIEW_DISCOUNTS]);
        $this->send($viewer, 'get', $this->url($f, $invoice))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->send($viewer, 'post', $this->url($f, $invoice), $this->ask('fixed', '1'))->assertForbidden();
        $this->send($viewer, 'put', $this->url($f, $invoice, "/{$id}"), $this->ask('fixed', '1'))->assertForbidden();
        foreach (['approve', 'reject', 'revoke', 'archive', 'restore'] as $action) {
            $this->send($viewer, 'patch', $this->url($f, $invoice, "/{$id}/{$action}"))->assertForbidden();
        }
        $this->send($this->staff($f, []), 'get', $this->url($f, $invoice))->assertForbidden();
        $this->assertSame('requested', Discount::findOrFail($id)->status->value);
    }

    public function test_the_invoice_page_sends_the_reason_only_with_the_view_permission(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->invoice($f, $user, '100');
        $this->send($user, 'post', $this->url($f, $invoice), $this->ask('fixed', '10', 'SECRETREASON'))->assertStatus(303);
        $page = "/clinics/61/branches/{$f['branch']}/invoices?invoice={$invoice}";

        $this->actingAs($user)->get($page)->assertInertia(fn (AssertableInertia $props) => $props
            ->where('discounts.0.reason', 'SECRETREASON')->where('discounts.0.own', true)->where('discountAbilities.approve', true)->where('linesLocked', true));

        $plain = $this->staff($f, []);
        $response = $this->actingAs($plain)->get($page)->assertOk();
        $response->assertInertia(fn (AssertableInertia $props) => $props->where('discounts', null)->where('discountAbilities.view', false)->where('linesLocked', true));
        $this->assertStringNotContainsString('SECRETREASON', (string) $response->getContent());
    }

    /** @return array<string, int> */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update([
            'legal_entity_id' => $entity, 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul',
        ]);
        $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $f['branch'])->state(['document_type' => 'invoice', 'prefix' => 'INV'])->create();
        DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>|null  $discounts  The discount permissions, on top of billing; null gives all of them.
     */
    private function staff(array $f, ?array $discounts = null): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'dc_'.$user->id, 'name' => 'Billing staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ([...self::BILLING, ...$discounts ?? self::DISCOUNTS] as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** A draft with one line at this price; no line when the price is null. */
    private function invoice(array $f, User $user, ?string $price, string $currency = 'AFN', ?int $tax = null): int
    {
        $base = "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices";
        $this->send($user, 'post', $base, ['patient_id' => $f['patient'], 'currency_code' => $currency])->assertStatus(303);
        $id = (int) Invoice::query()->max('id');
        if ($price !== null) {
            $this->send($user, 'post', "{$base}/{$id}/items", ['description_snapshot' => 'Cleaning', 'quantity' => '1', 'unit_price_snapshot' => $price]
                + ($tax === null ? [] : ['tax_code_id' => $tax]))->assertStatus(303);
        }

        return $id;
    }

    /** @param array<string, int> $f */
    private function url(array $f, int $invoice, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices/{$invoice}/discounts".$tail;
    }

    /** @return array<string, string> */
    private function ask(string $type, string $value, ?string $reason = null): array
    {
        return ['discount_type' => $type, 'discount_value' => $value] + ($reason === null ? [] : ['reason' => $reason]);
    }

    /** @param array<string, mixed> $data */
    private function send(User $user, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($user)->json(strtoupper($method), $url, $data);
    }

    /** @return array{string, string, string} subtotal, discount, grand */
    private function totals(int $invoice): array
    {
        $i = Invoice::findOrFail($invoice);

        return [$i->subtotal_snapshot, $i->discount_total_snapshot, $i->grand_total_snapshot];
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it must refuse.');
    }
}
