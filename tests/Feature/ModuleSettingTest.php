<?php

namespace Tests\Feature;

use App\Models\ModuleSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Per-vessel module on/off switches: default-enabled with no rows, developer
 * toggles, shore (admin) and crew are both refused write/list access, crew
 * is pinned to its own vessel for the plain GET.
 */
class ModuleSettingTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makeUser(?string $vessel, string $role): User
    {
        $this->seq++;
        $suffix = $this->seq.Str::random(4);

        $user = new User();
        $user->username = "u{$role}{$suffix}";
        $user->email = "u{$role}{$suffix}@example.test";
        $user->vessel_name = $vessel;
        $user->role = $role; // not fillable -- set directly, bypasses guard
        $user->password = 'password';
        $user->save();

        return $user;
    }

    private function crew(?string $vessel): User
    {
        return $this->makeUser($vessel, 'user');
    }

    private function shore(): User
    {
        return $this->makeUser('SHORE HQ', 'admin');
    }

    private function developer(): User
    {
        return $this->makeUser('SHORE HQ', 'developer');
    }

    // -----------------------------------------------------------------
    // GET /module-settings
    // -----------------------------------------------------------------

    public function test_default_all_true_when_no_rows(): void
    {
        Sanctum::actingAs($this->shore());

        $this->getJson('/api/module-settings?vessel_name=NEW VESSEL')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => [
                'viq' => true,
                'vessel_photos' => true,
                'drill' => true,
                'vessel_name' => 'NEW VESSEL',
            ]]);
    }

    public function test_developer_toggle_viq_off_then_get_reflects_it(): void
    {
        Sanctum::actingAs($this->developer());

        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL A',
            'module' => 'viq',
            'is_enabled' => false,
        ])->assertStatus(200)->assertJson(['success' => true, 'data' => [
            'viq' => false,
            'vessel_photos' => true,
            'drill' => true,
            'vessel_name' => 'VESSEL A',
        ]]);

        $this->getJson('/api/module-settings?vessel_name=VESSEL A')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => [
                'viq' => false,
                'vessel_photos' => true,
                'drill' => true,
                'vessel_name' => 'VESSEL A',
            ]]);
    }

    public function test_crew_get_is_forced_to_own_vessel(): void
    {
        ModuleSetting::create([
            'vessel_name' => 'VESSEL B',
            'module' => 'drill',
            'is_enabled' => false,
        ]);

        Sanctum::actingAs($this->crew('VESSEL A'));

        // Client asks for VESSEL B; server must answer for VESSEL A.
        $this->getJson('/api/module-settings?vessel_name=VESSEL B')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => [
                'viq' => true,
                'vessel_photos' => true,
                'drill' => true,
                'vessel_name' => 'VESSEL A',
            ]]);
    }

    public function test_crew_with_no_vessel_gets_403(): void
    {
        Sanctum::actingAs($this->crew(null));

        $this->getJson('/api/module-settings')
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    // -----------------------------------------------------------------
    // POST /module-settings
    // -----------------------------------------------------------------

    public function test_crew_cannot_post(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL A',
            'module' => 'viq',
            'is_enabled' => false,
        ])->assertStatus(403)->assertJson(['success' => false]);
    }

    public function test_admin_cannot_post(): void
    {
        Sanctum::actingAs($this->shore());

        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL A',
            'module' => 'viq',
            'is_enabled' => false,
        ])->assertStatus(403)->assertJson(['success' => false]);
    }

    public function test_unknown_module_is_rejected(): void
    {
        Sanctum::actingAs($this->developer());

        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL A',
            'module' => 'bogus',
            'is_enabled' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('module');
    }

    public function test_post_upserts_and_records_updated_by(): void
    {
        $developer = $this->developer();
        Sanctum::actingAs($developer);

        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL C',
            'module' => 'vessel_photos',
            'is_enabled' => false,
        ])->assertStatus(200);

        $this->assertDatabaseHas('module_settings', [
            'vessel_name' => 'VESSEL C',
            'module' => 'vessel_photos',
            'is_enabled' => false,
            'updated_by' => $developer->username,
        ]);
        $this->assertDatabaseCount('module_settings', 1);

        // A second toggle of the same (vessel, module) upserts in place.
        $this->postJson('/api/module-settings', [
            'vessel_name' => 'VESSEL C',
            'module' => 'vessel_photos',
            'is_enabled' => true,
        ])->assertStatus(200);

        $this->assertDatabaseCount('module_settings', 1);
        $this->assertDatabaseHas('module_settings', [
            'vessel_name' => 'VESSEL C',
            'module' => 'vessel_photos',
            'is_enabled' => true,
        ]);
    }

    // -----------------------------------------------------------------
    // GET /module-settings/all
    // -----------------------------------------------------------------

    public function test_crew_cannot_get_all(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson('/api/module-settings/all')
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_admin_cannot_get_all(): void
    {
        Sanctum::actingAs($this->shore());

        $this->getJson('/api/module-settings/all')
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_all_includes_vessels_known_only_from_users_table(): void
    {
        $this->crew('USERS ONLY VESSEL');
        Sanctum::actingAs($this->developer());

        $res = $this->getJson('/api/module-settings/all')->assertStatus(200);

        $row = collect($res->json('data'))->firstWhere('vessel_name', 'USERS ONLY VESSEL');
        $this->assertNotNull($row);
        $this->assertTrue($row['viq']);
        $this->assertTrue($row['vessel_photos']);
        $this->assertTrue($row['drill']);
    }

    public function test_all_reflects_toggles_and_supports_exact_filter(): void
    {
        ModuleSetting::create(['vessel_name' => 'VESSEL D', 'module' => 'drill', 'is_enabled' => false]);
        ModuleSetting::create(['vessel_name' => 'VESSEL E', 'module' => 'viq', 'is_enabled' => false]);
        Sanctum::actingAs($this->developer());

        $res = $this->getJson('/api/module-settings/all?vessel_name=VESSEL D')->assertStatus(200);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('VESSEL D', $data[0]['vessel_name']);
        $this->assertFalse($data[0]['drill']);
        $this->assertTrue($data[0]['viq']);
    }
}
