<?php

namespace App\Console\Commands;

use App\Models\ViqAnswer;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The documented rollback for a VIQ upload.
 *
 * An upload is a one-way door for the crew: the answers close and the exams
 * go to shore. When an upload was a mistake (wrong vessel, premature
 * submission), this reopens the cycle exactly as it was and removes the exam
 * rows it created.
 *
 * Dry-run by default -- it prints what it would do and changes nothing until
 * --force is given.
 */
class ViqRevertBatch extends Command
{
    protected $signature = 'viq:revert-batch
                            {batch : the upload_batch_id to revert}
                            {--force : actually perform the revert (otherwise this is a dry run)}';

    protected $description = 'Reopen a VIQ upload batch: answers back to open, its tb_exam rows deleted';

    /** Postgres unique_violation. */
    private const UNIQUE_VIOLATION = '23505';

    public function handle(): int
    {
        $batch = trim((string) $this->argument('batch'));

        if ($batch === '') {
            $this->error('No upload_batch_id given.');

            return self::FAILURE;
        }

        $answers = ViqAnswer::query()->where('upload_batch_id', $batch);
        $exams = DB::table('tb_exam')->where('upload_batch_id', $batch);

        $answerCount = (clone $answers)->count();
        $examCount = (clone $exams)->count();

        $this->info('VIQ upload batch '.$batch);
        $this->line(sprintf('  viq_answers rows ..... %d', $answerCount));
        $this->line(sprintf('  tb_exam rows ......... %d', $examCount));

        $vessels = (clone $answers)->distinct()->pluck('vessel_name')->all();
        if ($vessels !== []) {
            $this->line('  vessel(s) ............ '.implode(', ', $vessels));
        }

        if ($answerCount === 0 && $examCount === 0) {
            $this->error('Nothing found for that upload_batch_id.');

            return self::FAILURE;
        }

        // Reopening a row whose question has already been answered again
        // would break viq_answers_open_unique. Better to say so than to fail
        // half way through a transaction.
        $blocked = $this->reopenConflicts($batch);

        if ($blocked !== []) {
            $this->error(sprintf(
                'Cannot revert: %d question(s) already have a newer open answer for the same vessel.',
                count($blocked)
            ));
            $this->table(
                ['Vessel', 'Question'],
                array_map(fn ($row) => [$row->vessel_name, $row->question_id], $blocked)
            );
            $this->line('Close or delete those open answers first, then re-run this command.');

            return self::FAILURE;
        }

        if (! $this->option('force')) {
            $this->newLine();
            $this->warn('Dry run -- nothing was changed. Re-run with --force to revert.');

            return self::SUCCESS;
        }

        try {
            [$reopened, $deleted] = DB::transaction(function () use ($batch) {
                $reopened = ViqAnswer::query()
                    ->where('upload_batch_id', $batch)
                    ->update([
                        'status' => ViqAnswer::STATUS_OPEN,
                        'upload_batch_id' => null,
                    ]);

                $deleted = DB::table('tb_exam')->where('upload_batch_id', $batch)->delete();

                return [$reopened, $deleted];
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === self::UNIQUE_VIOLATION
                || (string) ($e->errorInfo[0] ?? '') === self::UNIQUE_VIOLATION) {
                // Something opened an answer between the check above and here.
                $this->error('Cannot revert: a newer open answer appeared for one of these questions. Nothing was changed.');

                return self::FAILURE;
            }

            throw $e;
        }

        $this->newLine();
        $this->info(sprintf('Reverted: %d answer(s) reopened, %d exam row(s) deleted.', $reopened, $deleted));

        return self::SUCCESS;
    }

    /**
     * Uploaded rows in this batch whose (vessel, question) already has a
     * different open answer.
     *
     * @return list<object>
     */
    private function reopenConflicts(string $batch): array
    {
        return DB::table('viq_answers as uploaded')
            ->join('viq_answers as open', function ($join) {
                $join->on('open.vessel_name', '=', 'uploaded.vessel_name')
                    ->on('open.question_id', '=', 'uploaded.question_id')
                    ->on('open.id', '!=', 'uploaded.id')
                    ->where('open.status', '=', ViqAnswer::STATUS_OPEN);
            })
            ->where('uploaded.upload_batch_id', $batch)
            ->orderBy('uploaded.vessel_name')
            ->orderBy('uploaded.question_id')
            ->get(['uploaded.vessel_name', 'uploaded.question_id'])
            ->all();
    }
}
