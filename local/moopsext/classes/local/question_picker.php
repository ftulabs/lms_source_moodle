<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Reads a course's question bank (course context + its course-category context) and draws
 * questions for an exam. Draws are seeded, so a dry-run preview and the real build pick the
 * same questions when given the same seed.
 */
class question_picker {

    /** Question types the exam builder may draw, keyed by the name teachers use. */
    const TYPES = [
        'multichoice' => ['multichoice'],
        'truefalse' => ['truefalse'],
        'coderunner' => ['coderunner'],
        'theory' => ['multichoice', 'truefalse'],
    ];

    /** Context ids whose banks a course may draw from. */
    public static function contexts(int $courseid): array {
        global $DB;
        $category = $DB->get_field('course', 'category', ['id' => $courseid], MUST_EXIST);
        return [\context_course::instance($courseid)->id, \context_coursecat::instance($category)->id];
    }

    /** Categories that hold at least one usable question, with counts per type. */
    public static function categories(int $courseid): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(self::contexts($courseid));
        $rows = $DB->get_records_sql("
            SELECT qc.id, qc.name, qc.contextid, q.qtype, COUNT(*) AS n,
                   SUM(CASE WHEN o.answer IS NOT NULL AND o.answer <> '' THEN 1 ELSE 0 END) AS withref
              FROM {question_categories} qc
              JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id
              JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id AND qv.status = 'ready'
                   AND qv.version = (SELECT MAX(v2.version) FROM {question_versions} v2 WHERE v2.questionbankentryid = qbe.id)
              JOIN {question} q ON q.id = qv.questionid AND q.parent = 0
         LEFT JOIN {question_coderunner_options} o ON o.questionid = q.id
             WHERE qc.contextid {$insql}
          GROUP BY qc.id, qc.name, qc.contextid, q.qtype
          ORDER BY qc.contextid, qc.id", $params);
        $out = [];
        foreach ($rows as $r) {
            $c = $out[$r->id] ?? ['id' => (int)$r->id, 'name' => $r->name, 'shared' => 0,
                'multichoice' => 0, 'truefalse' => 0, 'coderunner' => 0, 'other' => 0, 'coderunnerwithref' => 0];
            $c['shared'] = (int)($r->contextid != \context_course::instance($courseid)->id);
            $key = array_key_exists($r->qtype, $c) && $r->qtype !== 'other' ? $r->qtype : 'other';
            if (in_array($r->qtype, ['random', 'description'], true)) {
                continue;
            }
            $c[$key] += (int)$r->n;
            if ($r->qtype === 'coderunner') {
                $c['coderunnerwithref'] += (int)$r->withref;
            }
            $out[$r->id] = $c;
        }
        return array_values(array_filter($out,
            fn($c) => $c['multichoice'] + $c['truefalse'] + $c['coderunner'] + $c['other'] > 0));
    }

    /** Usable question ids (latest ready version) in a category, filtered by type. */
    public static function candidates(int $courseid, int $categoryid, string $type): array {
        global $DB;
        if (!isset(self::TYPES[$type])) {
            throw requester::error("Unknown question type '{$type}'. Use multichoice, truefalse, theory or coderunner.");
        }
        $contextid = $DB->get_field('question_categories', 'contextid', ['id' => $categoryid]);
        if (!$contextid || !in_array((int)$contextid, self::contexts($courseid))) {
            throw requester::error("Question category {$categoryid} is not in this course's question bank.");
        }
        [$typesql, $params] = $DB->get_in_or_equal(self::TYPES[$type]);
        return array_map('intval', $DB->get_fieldset_sql("
            SELECT q.id
              FROM {question_bank_entries} qbe
              JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id AND qv.status = 'ready'
                   AND qv.version = (SELECT MAX(v2.version) FROM {question_versions} v2 WHERE v2.questionbankentryid = qbe.id)
              JOIN {question} q ON q.id = qv.questionid AND q.parent = 0
             WHERE qbe.questioncategoryid = ? AND q.qtype {$typesql}
          ORDER BY q.id", array_merge([$categoryid], $params)));
    }

    /**
     * Draw $papers disjoint papers. $parts = [['categoryid', 'type', 'count', 'mark'], ...].
     * Returns [paper index => [['questionid', 'mark', 'part'], ...]], theory parts first.
     */
    public static function draw(int $courseid, array $parts, int $papers, int $seed): array {
        mt_srand($seed);
        $pools = [];
        $out = array_fill(0, $papers, []);
        usort($parts, fn($a, $b) => (int)($a['type'] === 'coderunner') <=> (int)($b['type'] === 'coderunner'));
        foreach ($parts as $i => $part) {
            $key = $part['categoryid'] . '/' . $part['type'];
            if (!isset($pools[$key])) {
                $pool = self::candidates($courseid, (int)$part['categoryid'], $part['type']);
                for ($j = count($pool) - 1; $j > 0; $j--) {
                    $k = mt_rand(0, $j);
                    [$pool[$j], $pool[$k]] = [$pool[$k], $pool[$j]];
                }
                $pools[$key] = $pool;
            }
            $need = (int)$part['count'] * $papers;
            if (count($pools[$key]) < $need) {
                throw requester::error(sprintf('Category %d has only %d unused %s question(s); %d needed (%d per paper x %d papers).',
                    $part['categoryid'], count($pools[$key]), $part['type'], $need, $part['count'], $papers));
            }
            for ($p = 0; $p < $papers; $p++) {
                foreach (array_splice($pools[$key], 0, (int)$part['count']) as $qid) {
                    $out[$p][] = ['questionid' => $qid, 'mark' => (float)$part['mark'],
                        'part' => $part['type'] === 'coderunner' ? 'coding' : 'theory'];
                }
            }
        }
        return $out;
    }
}
