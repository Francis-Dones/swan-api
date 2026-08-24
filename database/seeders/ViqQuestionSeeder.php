<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Loads database/data/viq_questions.json into viq_questions.
 *
 * Upserts on question_id, so re-running is safe and non-destructive: existing
 * rows are updated in place, nothing is deleted, and is_active is left alone
 * for rows that already exist (an operator may have deactivated a question
 * deliberately).
 */
class ViqQuestionSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('viq_questions')) {
            $this->command?->error('viq_questions table does not exist -- run migrations first.');

            return;
        }

        $path = database_path('data/viq_questions.json');

        if (! is_file($path)) {
            throw new RuntimeException("Missing question bank: {$path}");
        }

        $questions = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($questions) || $questions === []) {
            throw new RuntimeException("Question bank is empty or malformed: {$path}");
        }

        $now = now();
        $before = DB::table('viq_questions')->count();

        $rows = [];

        foreach ($questions as $question) {
            foreach (['question_id', 'category', 'text'] as $key) {
                if (! isset($question[$key]) || $question[$key] === '') {
                    throw new RuntimeException(
                        "Question bank entry missing '{$key}': " . json_encode($question)
                    );
                }
            }

            $rows[] = [
                'question_id' => $question['question_id'],
                'category' => $question['category'],
                'text' => $question['text'],
                'section' => $question['section'] ?? explode('.', $question['question_id'])[0],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // is_active is deliberately NOT in the update column list -- inserts get
        // the column default (true), updates leave the operator's value intact.
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('viq_questions')->upsert(
                $chunk,
                ['question_id'],
                ['category', 'text', 'section', 'updated_at']
            );
        }

        $after = DB::table('viq_questions')->count();

        $this->command?->info(sprintf(
            'viq_questions: %d in file, %d rows before, %d rows after (%d inserted, %d updated).',
            count($rows),
            $before,
            $after,
            $after - $before,
            count($rows) - ($after - $before)
        ));
    }
}
