<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Which VIQ questions belong to which person-in-charge.
 *
 * ===================================================================
 * SOURCE OF TRUTH -- _filterByPic, copied verbatim from
 * swan_app/lib/view/dashboard_page.dart (lines 4367-4387).
 * The mobile app filters its local question bank with that function; this
 * class decides the same thing server-side for the shared questionnaire and
 * the upload gate. The two MUST agree, so this port is literal.
 * ===================================================================
 *
 *   void _filterByPic(String? pic) {
 *     if (pic == null || pic.isEmpty) {
 *       setState(() => _filtered = []);
 *       return;
 *     }
 *     setState(() {
 *       _filtered = _questions.where((q) {
 *         if (q.category == pic) return true;
 *         if (pic == 'All' && (q.category.contains('All') || q.category.contains('Master'))) return true;
 *         if (pic == 'Master and Officers' && (q.category == 'Master and Officers' || q.category == 'Master and All Officers')) return true;
 *         if (pic == 'Chief Engineer' && q.category == 'Chief Engineer and Engineers') return true;
 *         if (pic == 'Engineers' && (q.category == 'Engineers' || q.category == 'Chief Engineer and Engineers')) return true;
 *         if (pic == 'All Officers' && q.category.contains('Officers')) return true;
 *         if (pic == 'All Deck Officers' && q.category == 'All Deck Officers') return true;
 *         if (pic == 'All Deck Staff' && q.category == 'All Deck Staff') return true;
 *         if (pic == 'All Crew' && q.category == 'Master and All Crew') return true;
 *         if (q.category.contains(pic)) return true;
 *         return false;
 *       }).toList();
 *     });
 *   }
 *
 * Notes on the port:
 *  - Dart's String.contains(String) is a case-SENSITIVE substring test,
 *    which is exactly PHP's str_contains(). No normalisation is applied
 *    anywhere in the Dart original, so none is applied here.
 *  - Rule order is preserved even though the rules are pure predicates
 *    OR-ed together, so that a future refactor cannot quietly reorder them.
 *  - The final catch-all `q.category.contains(pic)` is what makes most of
 *    the dropdown work; the explicit rules above it are special cases.
 *  - The known quirks -- the case-split 'Master and All Officers' vs
 *    'Master and all Officers', the 'Master and Ship Security Officer'
 *    option that matches nothing, and the 'All' / 'All Officers' /
 *    'All Deck Officers' branches whose literals are not in the dropdown --
 *    are NOT bugs to fix here. The app behaves the same way; changing one
 *    side alone would make the two disagree about the questionnaire.
 *    tests/Unit/PicMatcherTest.php locks all of it down.
 */
class PicMatcher
{
    /** @var list<string>|null */
    private static ?array $picOptions = null;

    /**
     * Does a question in $category belong to the rank $pic?
     */
    public static function matches(string $category, string $pic): bool
    {
        // if (pic == null || pic.isEmpty) -> selects nothing
        if ($pic === '') {
            return false;
        }

        // if (q.category == pic) return true;
        if ($category === $pic) {
            return true;
        }

        // if (pic == 'All' && (q.category.contains('All') || q.category.contains('Master'))) return true;
        if ($pic === 'All' && (str_contains($category, 'All') || str_contains($category, 'Master'))) {
            return true;
        }

        // if (pic == 'Master and Officers' && (q.category == 'Master and Officers' || q.category == 'Master and All Officers')) return true;
        if ($pic === 'Master and Officers'
            && ($category === 'Master and Officers' || $category === 'Master and All Officers')) {
            return true;
        }

        // if (pic == 'Chief Engineer' && q.category == 'Chief Engineer and Engineers') return true;
        if ($pic === 'Chief Engineer' && $category === 'Chief Engineer and Engineers') {
            return true;
        }

        // if (pic == 'Engineers' && (q.category == 'Engineers' || q.category == 'Chief Engineer and Engineers')) return true;
        if ($pic === 'Engineers'
            && ($category === 'Engineers' || $category === 'Chief Engineer and Engineers')) {
            return true;
        }

        // if (pic == 'All Officers' && q.category.contains('Officers')) return true;
        if ($pic === 'All Officers' && str_contains($category, 'Officers')) {
            return true;
        }

        // if (pic == 'All Deck Officers' && q.category == 'All Deck Officers') return true;
        if ($pic === 'All Deck Officers' && $category === 'All Deck Officers') {
            return true;
        }

        // if (pic == 'All Deck Staff' && q.category == 'All Deck Staff') return true;
        if ($pic === 'All Deck Staff' && $category === 'All Deck Staff') {
            return true;
        }

        // if (pic == 'All Crew' && q.category == 'Master and All Crew') return true;
        if ($pic === 'All Crew' && $category === 'Master and All Crew') {
            return true;
        }

        // if (q.category.contains(pic)) return true;
        if (str_contains($category, $pic)) {
            return true;
        }

        // return false;
        return false;
    }

    /**
     * The active question_ids this rank is responsible for, in question order.
     *
     * Matching happens in PHP, not SQL: the rules are substring tests with
     * hand-written special cases that no portable WHERE clause reproduces
     * faithfully. The bank is 273 rows, so one pass over it is cheap.
     *
     * @return list<string>
     */
    public static function questionIdsForPic(string $pic): array
    {
        if ($pic === '') {
            return [];
        }

        $ids = [];

        foreach (self::activeQuestions() as $question) {
            if (self::matches($question->category, $pic)) {
                $ids[] = $question->question_id;
            }
        }

        return $ids;
    }

    /**
     * The 18 ranks of the app's person-in-charge dropdown, in dropdown order.
     *
     * @return list<string>
     */
    public static function picOptions(): array
    {
        if (self::$picOptions !== null) {
            return self::$picOptions;
        }

        $path = database_path('data/viq_pic_options.json');

        if (! is_file($path)) {
            throw new RuntimeException("Missing data file: {$path}");
        }

        $options = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($options) || $options === []) {
            throw new RuntimeException("Empty or malformed data file: {$path}");
        }

        return self::$picOptions = array_values(array_map('strval', $options));
    }

    /**
     * @return \Illuminate\Support\Collection<int, object{question_id: string, category: string}>
     */
    private static function activeQuestions()
    {
        return DB::table('viq_questions')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['question_id', 'category']);
    }
}
