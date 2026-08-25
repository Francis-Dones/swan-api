<?php

namespace Tests\Feature;

use App\Models\TbExam;
use App\Models\User;
use App\Models\ViqAnswer;
use App\Models\ViqQuestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The offline-then-sync date fields: an optional client-supplied
 * `answered_at` on POST /viq/answers and `submitted_date` on POST
 * /viq/upload, so a questionnaire answered offline keeps the day it was
 * actually answered instead of the day it happened to reach the server.
 * Both fields are optional -- omitting either keeps the existing now()
 * behaviour, so older app builds are unaffected.
 */
class ViqOriginalDateTest extends TestCase
{
    use RefreshDatabase;

    private function crew(string $vessel): User
    {
        $user = new User();
        $user->username = 'crew'.Str::random(4);
        $user->email = 'crew'.Str::random(4).'@example.test';
        $user->vessel_name = $vessel;
        $user->role = 'user';
        $user->password = 'password';
        $user->save();

        return $user;
    }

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

    // -----------------------------------------------------------------
    // POST /viq/answers
    // -----------------------------------------------------------------

    public function test_store_answers_with_answered_at_uses_the_client_supplied_timestamp(): void
    {
        $this->seedQuestion('1.1.1');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/answers', [
            'vessel_name' => 'VESSEL A',
            'person_in_charge' => 'Master',
            'answered_at' => '2026-08-01T08:00:00Z',
            'answers' => ['1.1.1' => ['answer' => 'Yes', 'remarks' => '']],
        ])->assertStatus(200);

        $stored = ViqAnswer::where('vessel_name', 'VESSEL A')->where('question_id', '1.1.1')->firstOrFail();

        $this->assertTrue($stored->answered_at->equalTo(Carbon::parse('2026-08-01T08:00:00Z')));
    }

    public function test_store_answers_without_answered_at_falls_back_to_now(): void
    {
        $this->seedQuestion('1.1.2');
        Sanctum::actingAs($this->crew('VESSEL A'));

        Carbon::setTestNow(Carbon::parse('2026-08-24T12:00:00Z'));

        $this->postJson('/api/viq/answers', [
            'vessel_name' => 'VESSEL A',
            'person_in_charge' => 'Master',
            'answers' => ['1.1.2' => ['answer' => 'Yes', 'remarks' => '']],
        ])->assertStatus(200);

        $stored = ViqAnswer::where('vessel_name', 'VESSEL A')->where('question_id', '1.1.2')->firstOrFail();

        $this->assertTrue($stored->answered_at->equalTo(Carbon::parse('2026-08-24T12:00:00Z')));

        Carbon::setTestNow();
    }

    public function test_store_answers_rejects_a_malformed_answered_at(): void
    {
        $this->seedQuestion('1.1.3');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/answers', [
            'vessel_name' => 'VESSEL A',
            'person_in_charge' => 'Master',
            'answered_at' => 'not-a-date',
            'answers' => ['1.1.3' => ['answer' => 'Yes', 'remarks' => '']],
        ])->assertStatus(422);
    }

    public function test_answered_at_survives_the_round_trip_through_get_answers(): void
    {
        $this->seedQuestion('1.1.4');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/answers', [
            'vessel_name' => 'VESSEL A',
            'person_in_charge' => 'Master',
            'answered_at' => '2026-08-01T08:00:00Z',
            'answers' => ['1.1.4' => ['answer' => 'Yes', 'remarks' => '']],
        ])->assertStatus(200);

        $res = $this->getJson('/api/viq/answers?vessel_name=VESSEL%20A')->assertStatus(200);

        // question_id itself contains dots ("1.1.4"), so it is looked up as a
        // literal array key here rather than through json()'s dot notation.
        $this->assertSame(
            Carbon::parse('2026-08-01T08:00:00Z')->toIso8601String(),
            $res->json('data')['1.1.4']['answered_at']
        );
    }

    // -----------------------------------------------------------------
    // POST /viq/upload
    // -----------------------------------------------------------------

    private function seedOpenAnswer(string $vessel, string $questionId): void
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

    public function test_upload_with_submitted_date_uses_the_client_supplied_timestamp(): void
    {
        $this->seedQuestion('2.1.1');
        $this->seedOpenAnswer('VESSEL A', '2.1.1');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/upload', [
            'vessel_name' => 'VESSEL A',
            'submitted_by' => 'tester',
            'email' => 't@example.test',
            'submitted_date' => '2026-08-01T08:00:00Z',
        ])->assertStatus(201);

        $exam = TbExam::where('vessel_name', 'VESSEL A')->firstOrFail();

        $this->assertTrue($exam->submitted_date->equalTo(Carbon::parse('2026-08-01T08:00:00Z')));
    }

    public function test_upload_without_submitted_date_falls_back_to_now(): void
    {
        $this->seedQuestion('2.1.2');
        $this->seedOpenAnswer('VESSEL A', '2.1.2');
        Sanctum::actingAs($this->crew('VESSEL A'));

        Carbon::setTestNow(Carbon::parse('2026-08-24T12:00:00Z'));

        $this->postJson('/api/viq/upload', [
            'vessel_name' => 'VESSEL A',
            'submitted_by' => 'tester',
            'email' => 't@example.test',
        ])->assertStatus(201);

        $exam = TbExam::where('vessel_name', 'VESSEL A')->firstOrFail();

        $this->assertTrue($exam->submitted_date->equalTo(Carbon::parse('2026-08-24T12:00:00Z')));

        Carbon::setTestNow();
    }

    public function test_upload_rejects_a_malformed_submitted_date(): void
    {
        $this->seedQuestion('2.1.3');
        $this->seedOpenAnswer('VESSEL A', '2.1.3');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/upload', [
            'vessel_name' => 'VESSEL A',
            'submitted_by' => 'tester',
            'email' => 't@example.test',
            'submitted_date' => 'not-a-date',
        ])->assertStatus(422);
    }

    public function test_submitted_date_shows_up_in_exams_status(): void
    {
        $this->seedQuestion('2.1.4');
        $this->seedOpenAnswer('VESSEL A', '2.1.4');
        Sanctum::actingAs($this->crew('VESSEL A'));

        $this->postJson('/api/viq/upload', [
            'vessel_name' => 'VESSEL A',
            'submitted_by' => 'tester',
            'email' => 't@example.test',
            'submitted_date' => '2026-08-01T08:00:00Z',
        ])->assertStatus(201);

        $res = $this->getJson('/api/exams/status?vessel_name=VESSEL%20A')->assertStatus(200);

        $this->assertSame(
            Carbon::parse('2026-08-01T08:00:00Z')->toIso8601String(),
            $res->json('data.0.submitted_date')
        );
    }
}
