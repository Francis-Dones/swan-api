<?php

namespace Tests\Feature;

use App\Models\InspectionImage;
use App\Models\TbExam;
use App\Models\User;
use App\Models\ViqAnswer;
use App\Models\ViqQuestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cross-vessel access control (finding 1), the exam list filtering + vessels
 * endpoint (finding 4), the review role gate + server-derived reviewer
 * (finding 2), and the drill-question write gate (finding 3).
 *
 * The vessel model: role='admin' is SHORE (unrestricted); any other role is
 * CREW, scoped to its own users.vessel_name.
 */
class VesselAccessControlTest extends TestCase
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
        $user->role = $role;          // not fillable -- set directly, bypasses guard
        $user->password = 'password'; // hashed by the model cast on save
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

    private function makeExam(string $vessel, array $overrides = []): TbExam
    {
        return TbExam::create(array_merge([
            'exam_id' => 'CQ-'.Str::random(8),
            'vessel_name' => $vessel,
            'person_in_charge' => 'Master',
            'submitted_date' => now(),
            'submitted_by' => 'tester',
            'email' => 'e@example.test',
            'answers' => ['1.1' => 'Yes'],
            'review_status' => 'pending',
        ], $overrides));
    }

    private function makeImage(string $vessel, int $vesselId, string $inspectionId): InspectionImage
    {
        return InspectionImage::create([
            'vessel_id' => $vesselId,
            'vessel_name' => $vessel,
            'inspection_id' => $inspectionId,
            'image_name' => 'x.jpg',
            'image_data' => base64_encode('binary'),
            'image_mime_type' => 'image/jpeg',
            'image_size' => 6,
            'inspection_date' => now(),
            'is_active' => true,
        ]);
    }

    // ---------------------------------------------------------------------
    // Finding 1 -- exams
    // ---------------------------------------------------------------------

    public function test_crew_cannot_read_another_vessels_exam(): void
    {
        $examB = $this->makeExam('VESSEL B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/exams/{$examB->id}")
            ->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    public function test_crew_can_read_its_own_exam(): void
    {
        $examA = $this->makeExam('VESSEL A');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/exams/{$examA->id}")
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => ['id' => $examA->id]]);
    }

    public function test_crew_exam_index_lists_only_its_own_vessel(): void
    {
        $this->makeExam('VESSEL A');
        $this->makeExam('VESSEL A');
        $this->makeExam('VESSEL B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $res = $this->getJson('/api/exams')->assertStatus(200);
        $vessels = collect($res->json('data'))->pluck('vessel_name')->unique()->values()->all();

        $this->assertSame(['VESSEL A'], $vessels);
        $this->assertSame(2, $res->json('meta.total'));
    }

    public function test_crew_cannot_delete_another_vessels_exam(): void
    {
        $examB = $this->makeExam('VESSEL B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->deleteJson("/api/exams/{$examB->id}")->assertStatus(404);
        $this->assertDatabaseHas('tb_exam', ['id' => $examB->id]);
    }

    public function test_crew_cannot_update_another_vessels_exam(): void
    {
        $examB = $this->makeExam('VESSEL B', ['person_in_charge' => 'Master']);
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->putJson("/api/exams/{$examB->id}", ['person_in_charge' => 'Hacked'])
            ->assertStatus(404);
        $this->assertDatabaseHas('tb_exam', ['id' => $examB->id, 'person_in_charge' => 'Master']);
    }

    public function test_crew_cannot_reassign_its_exam_to_another_vessel(): void
    {
        $examA = $this->makeExam('VESSEL A');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->putJson("/api/exams/{$examA->id}", [
            'vessel_name' => 'VESSEL B',
            'person_in_charge' => 'Chief',
        ])->assertStatus(200);

        // person_in_charge updated, but vessel_name change was dropped.
        $this->assertDatabaseHas('tb_exam', [
            'id' => $examA->id,
            'vessel_name' => 'VESSEL A',
            'person_in_charge' => 'Chief',
        ]);
    }

    public function test_crew_cannot_store_an_exam_for_another_vessel(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Client claims VESSEL B; the exam must be stored under VESSEL A.
        $this->postJson('/api/exams', [
            'exam_id' => 'CQ-STORE-1',
            'vessel_name' => 'VESSEL B',
            'person_in_charge' => 'Master',
            'submitted_by' => 'crew',
            'email' => 'c@example.test',
            'answers' => ['1.1' => 'Yes'],
        ])->assertStatus(201);

        $this->assertDatabaseHas('tb_exam', ['exam_id' => 'CQ-STORE-1', 'vessel_name' => 'VESSEL A']);
        $this->assertDatabaseMissing('tb_exam', ['exam_id' => 'CQ-STORE-1', 'vessel_name' => 'VESSEL B']);
    }

    public function test_shore_can_store_an_exam_for_any_vessel(): void
    {
        Sanctum::actingAs($this->shore());

        $this->postJson('/api/exams', [
            'exam_id' => 'CQ-STORE-2',
            'vessel_name' => 'VESSEL B',
            'person_in_charge' => 'Master',
            'submitted_by' => 'shore',
            'email' => 's@example.test',
            'answers' => ['1.1' => 'Yes'],
        ])->assertStatus(201);

        $this->assertDatabaseHas('tb_exam', ['exam_id' => 'CQ-STORE-2', 'vessel_name' => 'VESSEL B']);
    }

    public function test_shore_can_read_any_vessels_exam(): void
    {
        $examB = $this->makeExam('VESSEL B');
        Sanctum::actingAs($this->shore());

        $this->getJson("/api/exams/{$examB->id}")->assertStatus(200);
    }

    public function test_crew_with_no_vessel_is_forbidden(): void
    {
        $this->makeExam('VESSEL A');
        Sanctum::actingAs($this->crew(null));

        $this->getJson('/api/exams')
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    // ---------------------------------------------------------------------
    // Finding 1 -- inspection images
    // ---------------------------------------------------------------------

    public function test_crew_cannot_read_another_vessels_image(): void
    {
        $imageB = $this->makeImage('VESSEL B', 2, 'INS-B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/inspection-images/{$imageB->id}")->assertStatus(404);
    }

    public function test_crew_can_read_its_own_image(): void
    {
        $imageA = $this->makeImage('VESSEL A', 1, 'INS-A');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson("/api/inspection-images/{$imageA->id}")->assertStatus(200);
    }

    public function test_crew_cannot_delete_another_vessels_image(): void
    {
        $imageB = $this->makeImage('VESSEL B', 2, 'INS-B');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->deleteJson("/api/inspection-images/{$imageB->id}")->assertStatus(404);
        $this->assertDatabaseHas('inspection_images', ['id' => $imageB->id, 'is_active' => true]);
    }

    public function test_crew_get_by_inspection_hides_other_vessels(): void
    {
        $this->makeImage('VESSEL A', 1, 'SHARED');
        $this->makeImage('VESSEL B', 2, 'SHARED');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $res = $this->getJson('/api/inspection-images/inspection/SHARED')->assertStatus(200);
        $this->assertSame(1, $res->json('meta.total'));
        $this->assertSame('VESSEL A', $res->json('data.0.vessel_name'));
    }

    public function test_crew_cannot_probe_another_vessels_has_images(): void
    {
        $this->makeImage('VESSEL B', 2, 'SHARED');
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Another vessel's inspection reads as empty for crew.
        $this->getJson('/api/inspection-images/check/SHARED')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'has_images' => false, 'total_images' => 0]);
    }

    public function test_crew_has_images_sees_its_own_vessel(): void
    {
        $this->makeImage('VESSEL A', 1, 'OWN');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->getJson('/api/inspection-images/check/OWN')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'has_images' => true, 'total_images' => 1]);
    }

    public function test_shore_can_read_any_vessels_image(): void
    {
        $imageB = $this->makeImage('VESSEL B', 2, 'INS-B');
        Sanctum::actingAs($this->shore());

        $this->getJson("/api/inspection-images/{$imageB->id}")->assertStatus(200);
    }

    /** A 1x1 PNG data URI -- small enough to upload in a test. */
    private const TINY_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function test_crew_upload_is_stored_under_its_own_vessel(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Client forges VESSEL B; the row must land under VESSEL A.
        $id = $this->postJson('/api/inspection-images/upload', [
            'vessel_id' => 999,
            'vessel_name' => 'VESSEL B',
            'inspection_id' => 'INS-FORGE',
            'image' => self::TINY_PNG,
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('inspection_images', ['id' => $id, 'vessel_name' => 'VESSEL A']);
        $this->assertDatabaseMissing('inspection_images', ['id' => $id, 'vessel_name' => 'VESSEL B']);
    }

    public function test_crew_group_upload_is_stored_under_its_own_vessel(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/inspection-images/upload-group', [
            'vessel_id' => 999,
            'vessel_name' => 'VESSEL B',
            'inspection_id' => 'INS-GROUP-FORGE',
            'images' => [['image' => self::TINY_PNG]],
        ])->assertStatus(201);

        $this->assertDatabaseHas('inspection_images', [
            'inspection_id' => 'INS-GROUP-FORGE',
            'vessel_name' => 'VESSEL A',
        ]);
        $this->assertDatabaseMissing('inspection_images', [
            'inspection_id' => 'INS-GROUP-FORGE',
            'vessel_name' => 'VESSEL B',
        ]);
    }

    public function test_shore_upload_may_target_any_vessel(): void
    {
        Sanctum::actingAs($this->shore());

        $id = $this->postJson('/api/inspection-images/upload', [
            'vessel_id' => 42,
            'vessel_name' => 'VESSEL B',
            'inspection_id' => 'INS-SHORE',
            'image' => self::TINY_PNG,
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('inspection_images', ['id' => $id, 'vessel_name' => 'VESSEL B']);
    }

    // ---------------------------------------------------------------------
    // Finding 1 -- VIQ answers
    // ---------------------------------------------------------------------

    private function seedQuestion(string $questionId): void
    {
        ViqQuestion::create([
            'question_id' => $questionId,
            'category' => 'Master',
            'text' => 'Q '.$questionId,
            'section' => '1',
            'is_active' => true,
        ]);
    }

    private function seedAnswer(string $vessel, string $questionId): void
    {
        ViqAnswer::create([
            'vessel_name' => $vessel,
            'question_id' => $questionId,
            'answer' => 'Yes',
            'answered_by_pic' => 'Master',
            'answered_by_user' => 'someone',
            'answered_at' => now(),
            'status' => ViqAnswer::STATUS_OPEN,
        ]);
    }

    public function test_crew_viq_answers_are_forced_to_own_vessel(): void
    {
        $this->seedAnswer('VESSEL A', '1.1.1');
        $this->seedAnswer('VESSEL B', '2.2.2');
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Ask for VESSEL B; the request is pinned to VESSEL A regardless.
        $res = $this->getJson('/api/viq/answers?vessel_name=VESSEL%20B')->assertStatus(200);
        $data = $res->json('data');

        $this->assertArrayHasKey('1.1.1', $data);
        $this->assertArrayNotHasKey('2.2.2', $data);
    }

    public function test_crew_viq_store_writes_under_own_vessel(): void
    {
        $this->seedQuestion('1.1.1');
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Client claims VESSEL B; server must store under VESSEL A.
        $this->postJson('/api/viq/answers', [
            'vessel_name' => 'VESSEL B',
            'person_in_charge' => 'Master',
            'answers' => ['1.1.1' => ['answer' => 'Yes', 'remarks' => '']],
        ])->assertStatus(200);

        $this->assertDatabaseHas('viq_answers', ['vessel_name' => 'VESSEL A', 'question_id' => '1.1.1']);
        $this->assertDatabaseMissing('viq_answers', ['vessel_name' => 'VESSEL B', 'question_id' => '1.1.1']);
    }

    public function test_shore_viq_answers_may_target_any_vessel(): void
    {
        $this->seedAnswer('VESSEL B', '2.2.2');
        Sanctum::actingAs($this->shore());

        $res = $this->getJson('/api/viq/answers?vessel_name=VESSEL%20B')->assertStatus(200);
        $this->assertArrayHasKey('2.2.2', $res->json('data'));
    }

    // ---------------------------------------------------------------------
    // Finding 4 -- server-side exam filtering + vessels list
    // ---------------------------------------------------------------------

    public function test_shore_can_filter_exams_by_review_status_and_search(): void
    {
        $this->makeExam('ALPHA', ['review_status' => 'approved', 'person_in_charge' => 'Master']);
        $this->makeExam('ALPHA', ['review_status' => 'pending', 'person_in_charge' => 'Chief']);
        $this->makeExam('BRAVO', ['review_status' => 'approved', 'person_in_charge' => 'Master']);
        Sanctum::actingAs($this->shore());

        $res = $this->getJson('/api/exams?review_status=approved&search=ALPHA')->assertStatus(200);
        $this->assertSame(1, $res->json('meta.total'));
        $this->assertSame('ALPHA', $res->json('data.0.vessel_name'));
        $this->assertSame('approved', $res->json('data.0.review_status'));
    }

    public function test_search_escapes_like_wildcards(): void
    {
        $this->makeExam('REAL VESSEL', ['person_in_charge' => 'Master']);
        $this->makeExam('OTHER', ['person_in_charge' => 'Master']);
        Sanctum::actingAs($this->shore());

        // A literal '%' must match nothing, not act as a wildcard.
        $res = $this->getJson('/api/exams?search=%25')->assertStatus(200);
        $this->assertSame(0, $res->json('meta.total'));
    }

    public function test_crew_exam_filter_cannot_escape_its_vessel(): void
    {
        $this->makeExam('VESSEL A', ['review_status' => 'approved']);
        $this->makeExam('VESSEL B', ['review_status' => 'approved']);
        Sanctum::actingAs($this->crew('VESSEL A'));

        // Shore-style vessel_name filter is ignored for crew.
        $res = $this->getJson('/api/exams?vessel_name=VESSEL%20B&review_status=approved')
            ->assertStatus(200);
        $this->assertSame(1, $res->json('meta.total'));
        $this->assertSame('VESSEL A', $res->json('data.0.vessel_name'));
    }

    public function test_vessels_endpoint_scopes_to_caller(): void
    {
        $this->makeExam('ALPHA');
        $this->makeExam('BRAVO');

        Sanctum::actingAs($this->crew('ALPHA'));
        $this->getJson('/api/exams/vessels')
            ->assertStatus(200)
            ->assertJson(['success' => true, 'data' => ['ALPHA']]);

        Sanctum::actingAs($this->shore());
        $res = $this->getJson('/api/exams/vessels')->assertStatus(200);
        $this->assertEqualsCanonicalizing(['ALPHA', 'BRAVO'], $res->json('data'));
    }

    // ---------------------------------------------------------------------
    // Finding 2 -- review role gate + server-derived reviewer
    // ---------------------------------------------------------------------

    public function test_crew_cannot_review_an_exam(): void
    {
        $exam = $this->makeExam('VESSEL A');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson("/api/exams/{$exam->id}/review", ['action' => 'approve'])
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_shore_can_approve_and_reviewer_is_the_authenticated_user(): void
    {
        $exam = $this->makeExam('VESSEL A');
        $shore = $this->shore();
        Sanctum::actingAs($shore);

        // Even a spoofed reviewed_by in the body is ignored.
        $this->postJson("/api/exams/{$exam->id}/review", [
            'action' => 'approve',
            'reviewed_by' => 'SOMEONE ELSE',
        ])->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('tb_exam', [
            'id' => $exam->id,
            'review_status' => 'approved',
            'reviewed_by' => $shore->username,
        ]);
    }

    public function test_developer_can_approve_an_exam_review_too(): void
    {
        // Developer is a superset of shore for every admin-gated feature
        // except module-settings -- exam review is one of them.
        $exam = $this->makeExam('VESSEL A');
        $developer = $this->developer();
        Sanctum::actingAs($developer);

        $this->postJson("/api/exams/{$exam->id}/review", ['action' => 'approve'])
            ->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('tb_exam', [
            'id' => $exam->id,
            'review_status' => 'approved',
            'reviewed_by' => $developer->username,
        ]);
    }

    public function test_shore_reject_requires_remarks(): void
    {
        $exam = $this->makeExam('VESSEL A');
        Sanctum::actingAs($this->shore());

        $this->postJson("/api/exams/{$exam->id}/review", ['action' => 'reject'])
            ->assertStatus(422);

        $this->postJson("/api/exams/{$exam->id}/review", [
            'action' => 'reject',
            'remarks' => 'Incomplete.',
        ])->assertStatus(200);

        $this->assertDatabaseHas('tb_exam', ['id' => $exam->id, 'review_status' => 'rejected']);
    }

    public function test_shore_batch_review_updates_the_whole_batch(): void
    {
        $batch = (string) Str::uuid();
        $this->makeExam('VESSEL A', ['upload_batch_id' => $batch]);
        $this->makeExam('VESSEL A', ['upload_batch_id' => $batch]);
        $shore = $this->shore();
        Sanctum::actingAs($shore);

        $this->postJson("/api/exams/batch/{$batch}/review", ['action' => 'approve'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'updated' => 2]);

        $this->assertSame(2, TbExam::where('upload_batch_id', $batch)
            ->where('review_status', 'approved')
            ->where('reviewed_by', $shore->username)
            ->count());
    }

    public function test_crew_cannot_batch_review(): void
    {
        $batch = (string) Str::uuid();
        $this->makeExam('VESSEL A', ['upload_batch_id' => $batch]);
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson("/api/exams/batch/{$batch}/review", ['action' => 'approve'])
            ->assertStatus(403);
    }

    public function test_batch_review_rejects_non_uuid_batch_id(): void
    {
        Sanctum::actingAs($this->shore());

        $this->postJson('/api/exams/batch/not-a-uuid/review', ['action' => 'approve'])
            ->assertStatus(422);
    }

    // ---------------------------------------------------------------------
    // Finding 3 -- drill-question write gate
    // ---------------------------------------------------------------------

    public function test_crew_cannot_create_drill_question(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/drill-questions', [
            'question' => 'Q?',
            'option_a' => 'a',
            'option_b' => 'b',
            'correct_answer' => 'A',
        ])->assertStatus(403);
    }

    public function test_shore_can_create_drill_question(): void
    {
        Sanctum::actingAs($this->shore());

        $this->postJson('/api/drill-questions', [
            'question' => 'Q?',
            'option_a' => 'a',
            'option_b' => 'b',
            'correct_answer' => 'A',
        ])->assertStatus(201);

        $this->assertDatabaseHas('drill_questions', ['question' => 'Q?']);
    }

    public function test_crew_can_still_read_drill_questions(): void
    {
        Sanctum::actingAs($this->crew('VESSEL A'));
        $this->getJson('/api/drill-questions')->assertStatus(200);
    }

    public function test_crew_cannot_delete_drill_question(): void
    {
        Sanctum::actingAs($this->shore());
        $created = $this->postJson('/api/drill-questions', [
            'question' => 'Q?',
            'option_a' => 'a',
            'option_b' => 'b',
            'correct_answer' => 'A',
        ])->json('data.id');

        Sanctum::actingAs($this->crew('VESSEL A'));
        $this->deleteJson("/api/drill-questions/{$created}")->assertStatus(403);
        $this->assertDatabaseHas('drill_questions', ['id' => $created]);
    }
}
