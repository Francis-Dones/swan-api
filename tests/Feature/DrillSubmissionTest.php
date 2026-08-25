<?php

namespace Tests\Feature;

use App\Models\DrillSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SIRE Readiness Drill submissions backend: crew is bound to its own vessel
 * on store and scoped to it on read, shore sees everything, and the score
 * bounds are validated server-side.
 */
class DrillSubmissionTest extends TestCase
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

    private function makeSubmission(string $vessel, array $overrides = []): DrillSubmission
    {
        return DrillSubmission::create(array_merge([
            'vessel_name' => $vessel,
            'rank' => 'Third Officer',
            'submitted_by' => 'tester',
            'email' => 'e@example.test',
            'score' => 7,
            'total' => 10,
            'percentage' => 70,
            'answers' => [
                ['question_id' => 1, 'question_type' => 'topic', 'chosen_text' => 'A', 'correct_text' => 'A', 'is_correct' => true],
            ],
            'submitted_date' => now(),
        ], $overrides));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'vessel_name' => 'VESSEL A',
            'rank' => 'Third Officer',
            'submitted_by' => 'crew member',
            'email' => 'crew@example.test',
            'score' => 8,
            'total' => 10,
            'answers' => [
                [
                    'question_id' => 12,
                    'question_type' => 'topic',
                    'chosen_text' => 'Correct answer text',
                    'correct_text' => 'Correct answer text',
                    'is_correct' => true,
                ],
                [
                    'question_id' => 34,
                    'question_type' => 'requirement',
                    'chosen_text' => 'Wrong answer text',
                    'correct_text' => 'Right answer text',
                    'is_correct' => false,
                ],
            ],
        ], $overrides);
    }

    // -----------------------------------------------------------------
    // POST /drill-submissions
    // -----------------------------------------------------------------

    public function test_crew_submission_binds_own_vessel_and_stores(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Client claims VESSEL B; server must store under VESSEL A.
        $res = $this->postJson('/api/drill-submissions', $this->payload(['vessel_name' => 'VESSEL B']))
            ->assertStatus(201)
            ->assertJson(['success' => true]);

        $id = $res->json('data.id');

        $this->assertDatabaseHas('drill_submissions', [
            'id' => $id,
            'vessel_name' => 'VESSEL A',
            'score' => 8,
            'total' => 10,
            'percentage' => 80,
        ]);
        $this->assertDatabaseMissing('drill_submissions', ['id' => $id, 'vessel_name' => 'VESSEL B']);
    }

    public function test_crew_with_no_vessel_cannot_submit(): void
    {
        Sanctum::actingAs($this->crew(null));

        $this->postJson('/api/drill-submissions', $this->payload())
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_shore_may_submit_for_any_vessel(): void
    {
        Sanctum::actingAs($this->shore());

        $this->postJson('/api/drill-submissions', $this->payload(['vessel_name' => 'VESSEL B']))
            ->assertStatus(201);

        $this->assertDatabaseHas('drill_submissions', ['vessel_name' => 'VESSEL B']);
    }

    public function test_validation_rejects_score_greater_than_total(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/drill-submissions', $this->payload(['score' => 11, 'total' => 10]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('score');
    }

    public function test_validation_rejects_bad_question_type(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $payload = $this->payload();
        $payload['answers'][0]['question_type'] = 'bogus';

        $this->postJson('/api/drill-submissions', $payload)->assertStatus(422);
    }

    // -----------------------------------------------------------------
    // GET /drill-submissions, GET /drill-submissions/{id}
    // -----------------------------------------------------------------

    public function test_crew_index_lists_only_its_own_vessel(): void
    {
        $this->makeSubmission('VESSEL A');
        $this->makeSubmission('VESSEL A');
        $this->makeSubmission('VESSEL B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $res = $this->getJson('/api/drill-submissions')->assertStatus(200);

        $this->assertSame(2, $res->json('meta.total'));
        $vessels = collect($res->json('data'))->pluck('vessel_name')->unique()->values()->all();
        $this->assertSame(['VESSEL A'], $vessels);
    }

    public function test_crew_cannot_read_another_vessels_submission(): void
    {
        $submissionB = $this->makeSubmission('VESSEL B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/drill-submissions/{$submissionB->id}")
            ->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    public function test_crew_can_read_its_own_submission_with_full_answers(): void
    {
        $submission = $this->makeSubmission('VESSEL A');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/drill-submissions/{$submission->id}")
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => ['id' => $submission->id]])
            ->assertJsonCount(1, 'data.answers');
    }

    public function test_shore_sees_all_vessels(): void
    {
        $this->makeSubmission('VESSEL A');
        $this->makeSubmission('VESSEL B');
        Sanctum::actingAs($this->shore());

        $res = $this->getJson('/api/drill-submissions')->assertStatus(200);
        $this->assertSame(2, $res->json('meta.total'));
    }

    public function test_index_is_newest_first(): void
    {
        $this->makeSubmission('VESSEL A', ['submitted_date' => now()->subDay(), 'rank' => 'Older']);
        $this->makeSubmission('VESSEL A', ['submitted_date' => now(), 'rank' => 'Newer']);
        Sanctum::actingAs($this->crew('VESSEL A'));

        $res = $this->getJson('/api/drill-submissions')->assertStatus(200);
        $this->assertSame('Newer', $res->json('data.0.rank'));
        $this->assertSame('Older', $res->json('data.1.rank'));
    }
}
