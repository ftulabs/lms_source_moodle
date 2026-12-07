<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

/**
 * Checks every slot of an exam quiz (logic of tin314-course/verify_final_real.php):
 *  - coderunner: >= 1 hidden test, an example test, the 10-free-checks regime, and when the bank
 *    stores a reference answer: it scores 1.0 on Jobe and an empty stub scores < 1.0
 *  - multichoice: positive fractions sum to 1; truefalse: fine
 *  - anything else: flagged (not auto-graded by these rules)
 * Grading goes through question_engine (CLI grade_response() misreports "missing prototype").
 */
class exam_validator {

    const STUB = "def _nothing():\n    pass\n";

    public static function validate(int $quizid): array {
        global $DB;
        $rows = $DB->get_records_sql("
            SELECT s.slot, s.maxmark, q.id, q.name, q.qtype
              FROM {quiz_slots} s
              JOIN {question_references} r ON r.component = 'mod_quiz' AND r.questionarea = 'slot' AND r.itemid = s.id
              JOIN {question_versions} qv ON qv.questionbankentryid = r.questionbankentryid
              JOIN {question} q ON q.id = qv.questionid
             WHERE s.quizid = ?
               AND qv.version = COALESCE(r.version, (SELECT MAX(v2.version) FROM {question_versions} v2
                                                      WHERE v2.questionbankentryid = r.questionbankentryid))
          ORDER BY s.slot", [$quizid]);
        $out = [];
        $ok = 0;
        foreach ($rows as $row) {
            [$pass, $detail] = match ($row->qtype) {
                'coderunner' => self::check_coderunner((int)$row->id),
                'multichoice' => self::check_multichoice((int)$row->id),
                'truefalse' => [true, 'ok'],
                default => [false, "type {$row->qtype} is not covered by the exam rules"],
            };
            $ok += (int)$pass;
            $out[] = sprintf('%s slot %d [%s] %s: %s', $pass ? 'OK  ' : 'FAIL', $row->slot, $row->qtype,
                \core_text::substr($row->name, 0, 60), $detail);
        }
        return ['total' => count($rows), 'ok' => $ok, 'lines' => $out];
    }

    private static function check_multichoice(int $qid): array {
        global $DB;
        $answers = $DB->get_records('question_answers', ['question' => $qid], '', 'id, fraction');
        $pos = array_sum(array_map(fn($a) => max(0, (float)$a->fraction), $answers));
        if (count($answers) < 2) {
            return [false, 'fewer than 2 options'];
        }
        return abs($pos - 1.0) < 0.001 ? [true, count($answers) . ' options'] : [false, "correct options sum to {$pos}, not 1"];
    }

    public static function check_coderunner(int $qid, string $refoverride = ''): array {
        global $DB;
        $opts = $DB->get_record('question_coderunner_options', ['questionid' => $qid]);
        $tests = $DB->get_records('question_coderunner_tests', ['questionid' => $qid]);
        $problems = [];
        $hidden = count(array_filter($tests, fn($t) => $t->display === 'HIDE'));
        if ($hidden < 1) {
            $problems[] = 'no hidden test';
        }
        if (!array_filter($tests, fn($t) => (int)$t->useasexample === 1)) {
            $problems[] = 'no example test';
        }
        if (strpos((string)$opts->penaltyregime, '0, 0, 0, 0, 0, 0, 0, 0, 0, 10') !== 0) {
            $problems[] = "penalty regime '{$opts->penaltyregime}'";
        }
        $ref = trim($refoverride !== '' ? $refoverride : (string)$opts->answer);
        if ($ref === '') {
            $detail = count($tests) . " tests ({$hidden} hidden); no reference answer stored, Jobe check skipped";
            return [!$problems, $problems ? implode(', ', $problems) : $detail];
        }
        try {
            $good = self::grade($qid, $ref);
            $stub = self::grade($qid, self::STUB);
        } catch (\Throwable $e) {
            return [false, 'Jobe/grading error: ' . $e->getMessage()];
        }
        if (abs($good - 1.0) > 1e-9) {
            $problems[] = sprintf('reference answer scores %.2f', $good);
        }
        if ($stub >= 1.0) {
            $problems[] = 'an empty stub scores 1.0 (tests too weak)';
        }
        $detail = sprintf('%d tests (%d hidden), reference %.2f on Jobe, stub %.2f', count($tests), $hidden, $good, $stub);
        return [!$problems, $problems ? implode(', ', $problems) . " | {$detail}" : $detail];
    }

    private static function grade(int $qid, string $code): float {
        $quba = \question_engine::make_questions_usage_by_activity('local_moopsext', \context_system::instance());
        $quba->set_preferred_behaviour('deferredfeedback');
        $slot = $quba->add_question(\question_bank::load_question($qid), 1);
        $quba->start_question($slot);
        $quba->process_action($slot, ['answer' => $code, 'language' => 'python3', '-submit' => 1]);
        $quba->finish_question($slot);
        return (float)$quba->get_question_fraction($slot);
    }
}
