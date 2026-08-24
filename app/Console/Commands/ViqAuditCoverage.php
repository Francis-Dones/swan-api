<?php

namespace App\Console\Commands;

use App\Support\PicMatcher;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Reports which VIQ question categories are reachable from the PIC dropdown.
 *
 * READ-ONLY. It does not re-tag, rewrite or persist anything -- it only reads
 * database/data/viq_questions.json and database/data/viq_pic_options.json and
 * prints what the Flutter app's own filter would select.
 *
 * The matching rules live in App\Support\PicMatcher -- a verbatim port of the
 * Flutter app's _filterByPic, which this command used to carry its own copy
 * of. The /viq endpoints and the upload gate use the same class, so the audit
 * can never report on rules that differ from the ones the API applies.
 */
class ViqAuditCoverage extends Command
{
    protected $signature = 'viq:audit-coverage
                            {--json : Emit the report as JSON instead of tables}';

    protected $description = 'Report VIQ question categories not reachable from any PIC dropdown option';

    public function handle(): int
    {
        $questions = $this->loadJson(database_path('data/viq_questions.json'));
        // Same file the API reads, through the same accessor.
        $pics = PicMatcher::picOptions();

        $categoryCounts = [];
        foreach ($questions as $question) {
            $category = $question['category'];
            $categoryCounts[$category] = ($categoryCounts[$category] ?? 0) + 1;
        }
        ksort($categoryCounts);

        // Per-PIC counts, and which categories each PIC reaches.
        $perPic = [];
        $reachedCategories = [];

        foreach ($pics as $pic) {
            $matchedCategories = [];
            $count = 0;

            foreach ($categoryCounts as $category => $n) {
                if (PicMatcher::matches($category, $pic)) {
                    $matchedCategories[] = $category;
                    $count += $n;
                    $reachedCategories[$category] = true;
                }
            }

            $perPic[$pic] = ['count' => $count, 'categories' => $matchedCategories];
        }

        $orphanCategories = [];
        foreach ($categoryCounts as $category => $n) {
            if (! isset($reachedCategories[$category])) {
                $orphanCategories[$category] = $n;
            }
        }

        $orphanQuestions = array_sum($orphanCategories);

        // The mirror-image gap: a dropdown option the user can pick that
        // returns an empty questionnaire.
        $emptyPics = array_keys(array_filter($perPic, fn ($data) => $data['count'] === 0));

        // Categories that differ only by letter case. _filterByPic is
        // case-sensitive throughout, so these are treated as unrelated
        // audiences and typically only the canonical spelling is reachable
        // from the PIC the author intended.
        $caseCollisions = [];
        foreach (array_keys($categoryCounts) as $category) {
            $caseCollisions[mb_strtolower($category)][] = $category;
        }
        $caseCollisions = array_filter($caseCollisions, fn ($group) => count($group) > 1);

        // Special-case rules whose `pic` literal is not in the dropdown at all,
        // so the branch can never fire from the UI.
        $deadRuleLiterals = [];
        foreach (['All', 'All Officers', 'All Deck Officers'] as $literal) {
            if (! in_array($literal, $pics, true)) {
                $deadRuleLiterals[] = $literal;
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'totals' => [
                    'questions' => count($questions),
                    'categories' => count($categoryCounts),
                    'pic_options' => count($pics),
                    'unreachable_categories' => count($orphanCategories),
                    'unreachable_questions' => $orphanQuestions,
                ],
                'per_pic' => $perPic,
                'unreachable_categories' => $orphanCategories,
                'pics_matching_nothing' => $emptyPics,
                'case_only_category_collisions' => array_values($caseCollisions),
                'dead_rule_literals' => $deadRuleLiterals,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('VIQ coverage audit');
        $this->line('Source: database/data/viq_questions.json + viq_pic_options.json');
        $this->line('Matching: verbatim port of _filterByPic (dashboard_page.dart:4367-4387)');
        $this->newLine();

        $this->line(sprintf('Questions ............ %d', count($questions)));
        $this->line(sprintf('Distinct categories .. %d', count($categoryCounts)));
        $this->line(sprintf('PIC options .......... %d', count($pics)));
        $this->newLine();

        $this->info('Per-PIC question counts');
        $this->table(
            ['PIC option', 'Questions', 'Categories reached'],
            array_map(
                fn ($pic, $data) => [$pic, $data['count'], implode(', ', $data['categories'])],
                array_keys($perPic),
                $perPic
            )
        );

        $this->info('All categories (question count, reachable?)');
        $this->table(
            ['Category', 'Questions', 'Reachable'],
            array_map(
                fn ($category, $n) => [$category, $n, isset($reachedCategories[$category]) ? 'yes' : 'NO'],
                array_keys($categoryCounts),
                $categoryCounts
            )
        );

        if ($orphanCategories === []) {
            $this->info('Every category is reachable from at least one PIC option.');
        } else {
            $this->error(sprintf(
                'UNREACHABLE: %d categor%s (%d question%s) cannot be selected by ANY PIC option.',
                count($orphanCategories),
                count($orphanCategories) === 1 ? 'y' : 'ies',
                $orphanQuestions,
                $orphanQuestions === 1 ? '' : 's'
            ));
            $this->table(
                ['Unreachable category', 'Questions'],
                array_map(
                    fn ($category, $n) => [$category, $n],
                    array_keys($orphanCategories),
                    $orphanCategories
                )
            );
        }

        if ($emptyPics !== []) {
            $this->newLine();
            $this->error(sprintf(
                'EMPTY PIC: %s selectable in the dropdown but match%s zero questions.',
                implode(', ', array_map(fn ($p) => "'{$p}'", $emptyPics)),
                count($emptyPics) === 1 ? 'es' : ''
            ));
        }

        if ($caseCollisions !== []) {
            $this->newLine();
            $this->warn('Categories differing only by case (matching is case-sensitive, so these do NOT behave as one):');
            foreach ($caseCollisions as $group) {
                $this->line('  ' . implode('  vs  ', array_map(
                    fn ($c) => "'{$c}' ({$categoryCounts[$c]})",
                    $group
                )));
            }
        }

        if ($deadRuleLiterals !== []) {
            $this->newLine();
            $this->warn(sprintf(
                'Dead special cases: _filterByPic branches keyed on %s, but %s not in _picOptions, so %s can never fire from the UI.',
                implode(', ', array_map(fn ($l) => "'{$l}'", $deadRuleLiterals)),
                count($deadRuleLiterals) === 1 ? 'that value is' : 'those values are',
                count($deadRuleLiterals) === 1 ? 'that branch' : 'those branches'
            ));
        }

        $this->newLine();
        $this->line('This command reports only. No question was re-tagged.');

        return $orphanCategories === [] ? self::SUCCESS : self::FAILURE;
    }

    private function loadJson(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Missing data file: {$path}");
        }

        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($data) || $data === []) {
            throw new RuntimeException("Empty or malformed data file: {$path}");
        }

        return $data;
    }
}
