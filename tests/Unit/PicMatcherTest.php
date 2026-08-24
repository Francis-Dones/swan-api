<?php

namespace Tests\Unit;

use App\Support\PicMatcher;
use Tests\TestCase;

/**
 * Parity lock for PicMatcher.
 *
 * The rules are a verbatim port of the Flutter app's _filterByPic
 * (dashboard_page.dart). The two implementations decide the same
 * questionnaire for the same rank, so every quirk asserted below is
 * deliberate: if a case here starts failing, the API has drifted away from
 * the mobile app and the questionnaire will disagree between them.
 *
 * matches() and picOptions() touch no database; the application is booted
 * only so picOptions() can resolve database_path().
 */
class PicMatcherTest extends TestCase
{
    /** Per-PIC question counts over the real question bank, captured from
     *  viq:audit-coverage before the logic was extracted out of it. */
    private const EXPECTED_COUNTS = [
        'Master' => 207,
        'Chief Officer' => 27,
        'Chief Engineer' => 55,
        'Master and Chief Engineer' => 12,
        'Master and Chief Officer' => 5,
        'Master and Officers' => 73,
        'Master and All' => 92,
        'Master and All Deck Staff' => 7,
        'Master and All Deck Officers' => 9,
        'Chief Officer and Officers' => 6,
        'Chief Engineer and Engineers' => 32,
        'All Officers and Engineers' => 1,
        'All Deck Staff' => 7,
        'All Crew' => 1,
        'Engineers' => 35,
        '2nd Engineer' => 1,
        // Known dead dropdown entry -- the mobile app shows an empty
        // questionnaire for it too. Not a bug to fix here.
        'Master and Ship Security Officer' => 0,
        'Chief Officer and 2nd Engineer' => 1,
    ];

    public function test_an_empty_pic_matches_nothing(): void
    {
        $this->assertFalse(PicMatcher::matches('Master', ''));
        $this->assertFalse(PicMatcher::matches('', ''));
    }

    public function test_exact_category_equality_matches(): void
    {
        $this->assertTrue(PicMatcher::matches('Master', 'Master'));
        $this->assertTrue(PicMatcher::matches('Engineers', 'Engineers'));
    }

    public function test_matching_is_case_sensitive(): void
    {
        $this->assertFalse(PicMatcher::matches('master', 'Master'));
        $this->assertFalse(PicMatcher::matches('MASTER AND ALL', 'Master'));
    }

    /**
     * The case-split category. 'Master and All Officers' (30 questions) and
     * 'Master and all Officers' (25 questions) are two different audiences to
     * a case-sensitive matcher, so the 'Master and Officers' special case
     * reaches only the first one.
     */
    public function test_the_case_split_officers_categories_are_not_interchangeable(): void
    {
        $this->assertTrue(PicMatcher::matches('Master and All Officers', 'Master and Officers'));
        $this->assertFalse(PicMatcher::matches('Master and all Officers', 'Master and Officers'));

        // Both are still reachable from 'Master' through the catch-all.
        $this->assertTrue(PicMatcher::matches('Master and All Officers', 'Master'));
        $this->assertTrue(PicMatcher::matches('Master and all Officers', 'Master'));
    }

    public function test_engineer_special_cases(): void
    {
        $this->assertTrue(PicMatcher::matches('Chief Engineer and Engineers', 'Chief Engineer'));
        $this->assertTrue(PicMatcher::matches('Chief Engineer and Engineers', 'Engineers'));
        $this->assertTrue(PicMatcher::matches('All Officers and Engineers', 'Engineers'));
        $this->assertFalse(PicMatcher::matches('Chief Engineer', 'Engineers'));
    }

    public function test_all_crew_only_reaches_the_master_and_all_crew_category(): void
    {
        $this->assertTrue(PicMatcher::matches('Master and All Crew', 'All Crew'));
        $this->assertFalse(PicMatcher::matches('Master and All', 'All Crew'));
    }

    /**
     * Branches keyed on literals that are not in the PIC dropdown. They can
     * never fire from the app, but they are part of the ported contract and
     * must keep behaving the same if anything ever passes those values in.
     */
    public function test_dead_dropdown_literals_still_behave_as_ported(): void
    {
        $this->assertTrue(PicMatcher::matches('Master and Chief Engineer', 'All'));
        $this->assertTrue(PicMatcher::matches('All Deck Staff', 'All'));
        $this->assertFalse(PicMatcher::matches('Chief Officer', 'All'));

        $this->assertTrue(PicMatcher::matches('Chief Officer and Officers', 'All Officers'));
        $this->assertTrue(PicMatcher::matches('Master and all Officers', 'All Officers'));

        $this->assertTrue(PicMatcher::matches('All Deck Officers', 'All Deck Officers'));
    }

    public function test_the_catch_all_substring_rule(): void
    {
        $this->assertTrue(PicMatcher::matches('Chief Officer and 2nd Engineer', '2nd Engineer'));
        $this->assertTrue(PicMatcher::matches('Master and All Deck Staff', 'All Deck Staff'));
        $this->assertFalse(PicMatcher::matches('Master', 'Chief Engineer'));
    }

    public function test_pic_options_are_the_eighteen_dropdown_ranks(): void
    {
        $this->assertSame(array_keys(self::EXPECTED_COUNTS), PicMatcher::picOptions());
    }

    /**
     * The whole question bank, rank by rank. This is the assertion that would
     * catch a "harmless" tidy-up of the rules.
     */
    public function test_per_pic_question_counts_over_the_real_bank(): void
    {
        $questions = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/database/data/viq_questions.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertCount(273, $questions);

        $actual = [];
        foreach (self::EXPECTED_COUNTS as $pic => $_) {
            $actual[$pic] = count(array_filter(
                $questions,
                fn (array $q) => PicMatcher::matches($q['category'], $pic)
            ));
        }

        $this->assertSame(self::EXPECTED_COUNTS, $actual);
    }

    /**
     * Every question is reachable from at least one dropdown rank. The upload
     * gate leans on this: a question no rank can answer would make can_upload
     * unsatisfiable forever.
     */
    public function test_every_question_is_reachable_from_some_pic(): void
    {
        $questions = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/database/data/viq_questions.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $unreachable = array_filter($questions, function (array $q) {
            foreach (PicMatcher::picOptions() as $pic) {
                if (PicMatcher::matches($q['category'], $pic)) {
                    return false;
                }
            }

            return true;
        });

        $this->assertSame([], array_values($unreachable));
    }
}
