<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

trait BuildsPrescriptionFixtures
{
    use BuildsExaminationFixtures, RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, bool $examiner = false, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'rx_'.$user->id, 'name' => 'Prescription staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        if ($examiner) {
            DB::table('employees')->where('clinic_id', $f['clinic'])->where('employee_no', 'E-1')->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** @return array{array<string,int>, User, string, array<string,mixed>} */
    private function setupBranch(): array
    {
        $this->withoutVite();
        $f = $this->fixture(51, true);
        $actor = $this->staff($f, true);
        $this->actingAs($actor);
        $url = "/clinics/51/branches/{$f['branch']}/prescriptions";
        $draft = ['prescription_no' => ' rx-42 ', 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'prescribed_at' => '2026-01-03 04:00:00', 'notes' => 'Private synthetic text', 'authored_locale_code' => null];

        return [$f, $actor, $url, $draft];
    }

    /** @return array{version:string} */
    private function version(string $url): array
    {
        return ['version' => $this->getJson($url)->assertOk()->json('version')];
    }

    private function rejected(callable $change): void
    {
        try {
            $change();
            $this->fail('Invalid SQL change was accepted.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }
}
