<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_builder;
use local_moopsext\local\question_picker;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or create an exam drawn from the course question bank: one quiz per paper
 * in the Midterm/Final section, all FTDS exam rules applied (1 attempt, deferred feedback,
 * review options, shuffle, 10 free coding checks, password, Safe Exam Browser).
 */
class build_exam extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'kind' => new external_value(PARAM_ALPHA, 'midterm | final'),
            'name' => new external_value(PARAM_TEXT, 'Quiz name, e.g. "Final Exam"'),
            'parts' => new external_multiple_structure(new external_single_structure([
                'categoryid' => new external_value(PARAM_INT, 'Question category id (course_overview)'),
                'type' => new external_value(PARAM_ALPHA, 'multichoice | truefalse | theory | coderunner'),
                'count' => new external_value(PARAM_INT, 'Questions per paper'),
                'mark' => new external_value(PARAM_FLOAT, 'Mark per question', VALUE_DEFAULT, 1),
            ])),
            'papers' => new external_value(PARAM_INT, 'Number of different papers (Đề 1, Đề 2, ...)', VALUE_DEFAULT, 1),
            'timelimit' => new external_value(PARAM_INT, 'Time limit in minutes', VALUE_DEFAULT, 90),
            'timeopen' => new external_value(PARAM_RAW_TRIMMED, 'Open at "YYYY-MM-DD HH:MM" or empty', VALUE_DEFAULT, ''),
            'password' => new external_value(PARAM_RAW_TRIMMED, 'Exam password (empty = generate)', VALUE_DEFAULT, ''),
            'quitpassword' => new external_value(PARAM_RAW_TRIMMED, 'SEB quit password (empty = generate)', VALUE_DEFAULT, ''),
            'seb' => new external_value(PARAM_BOOL, 'Require Safe Exam Browser instead of the browser exam (students must install SEB)', VALUE_DEFAULT, false),
            'browserexam' => new external_value(PARAM_BOOL, 'Browser exam (default): no install; fullscreen + departures monitored live in the exam room view; coding Check runs the example tests in the student browser, hidden tests graded once on the server at submit', VALUE_DEFAULT, true),
            'targetquizid' => new external_value(PARAM_INT, 'Empty exam quiz to fill for paper 1 (0 = new quiz)', VALUE_DEFAULT, 0),
            'seed' => new external_value(PARAM_INT, 'Draw seed from the preview (0 = new draw)', VALUE_DEFAULT, 0),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview only, 0 = create', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | created'),
            'seed' => new external_value(PARAM_INT, 'Pass this seed back to create exactly this draw'),
            'papers' => new external_value(PARAM_RAW, 'Questions per paper, one per line'),
            'warnings' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Warning')),
            'created' => new external_multiple_structure(new external_single_structure([
                'quizid' => new external_value(PARAM_INT, 'Quiz id'),
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_TEXT, 'Quiz name'),
                'url' => new external_value(PARAM_RAW, 'Quiz URL'),
                'password' => new external_value(PARAM_RAW, 'Exam password'),
                'log' => new external_value(PARAM_RAW, 'Rules applied'),
            ])),
            'summary' => new external_value(PARAM_RAW, 'Short summary for the chat'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $kind, $name, $parts, $papers = 1, $timelimit = 90,
            $timeopen = '', $password = '', $quitpassword = '', $seb = false, $browserexam = true, $targetquizid = 0,
            $seed = 0, $dryrun = true): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid', 'kind', 'name',
            'parts', 'papers', 'timelimit', 'timeopen', 'password', 'quitpassword', 'seb', 'browserexam', 'targetquizid', 'seed', 'dryrun'));
        [, $course] = ws::teacher_course($p['requesteremail'], $p['courseid']);
        if (!in_array($p['kind'], ['midterm', 'final'], true)) {
            throw requester::error("kind must be 'midterm' or 'final'.");
        }
        if (trim($p['name']) === '' || !$p['parts']) {
            throw requester::error('A quiz name and at least one part are required.');
        }
        if ($p['papers'] < 1 || $p['papers'] > 6 || $p['timelimit'] < 5 || $p['timelimit'] > 300) {
            throw requester::error('papers must be 1-6 and timelimit 5-300 minutes.');
        }
        foreach ($p['parts'] as $part) {
            if ($part['count'] < 1 || $part['count'] > 100 || $part['mark'] <= 0) {
                throw requester::error('Each part needs count 1-100 and a positive mark.');
            }
        }
        exam_builder::exam_section($course->id, $p['kind']);
        $seedvalue = $p['seed'] ?: random_int(1, 2000000000);
        $drawn = question_picker::draw($course->id, $p['parts'], $p['papers'], $seedvalue);

        [$lines, $warnings] = self::describe($drawn);
        $total = array_sum(array_column($drawn[0], 'mark'));
        $mode = $p['seb'] ? 'Safe Exam Browser' : ($p['browserexam'] ? 'browser exam (no install, in-browser Check)' : 'no lockdown');
        $summary = sprintf("%s '%s' in %s: %d paper(s) x %d questions, %s marks (scaled to 10), %d min, %s, 1 attempt.",
            $p['dryrun'] ? 'Preview' : 'Created', $p['name'], $course->shortname, $p['papers'], count($drawn[0]),
            format_float($total, 2), $p['timelimit'], $mode);

        $created = [];
        if (!$p['dryrun']) {
            $results = exam_builder::build([
                'courseid' => $course->id, 'kind' => $p['kind'], 'name' => trim($p['name']),
                'timelimit' => $p['timelimit'], 'timeopen' => ws::datetime($p['timeopen']),
                'password' => $p['password'], 'quitpassword' => $p['quitpassword'], 'seb' => $p['seb'],
                'browserexam' => $p['browserexam'],
                'targetquizid' => $p['targetquizid'],
            ], $drawn);
            foreach ($results as $r) {
                $created[] = $r + ['url' => (new \moodle_url('/mod/quiz/view.php', ['id' => $r['cmid']]))->out(false)];
                unset($created[count($created) - 1]['questions']);
            }
            $summary .= ' The exam section stays hidden until the teacher opens it.';
        }
        return [
            'status' => $p['dryrun'] ? 'preview' : 'created',
            'seed' => $seedvalue,
            'papers' => implode("\n", $lines),
            'warnings' => $warnings,
            'created' => $created,
            'summary' => $summary,
        ];
    }

    private static function describe(array $drawn): array {
        global $DB;
        $lines = [];
        $warnings = [];
        foreach ($drawn as $i => $paper) {
            $lines[] = 'Đề ' . ($i + 1) . ':';
            foreach ($paper as $j => $q) {
                $row = $DB->get_record_sql("SELECT q.name, q.qtype, qc.name AS cat
                                              FROM {question} q
                                              JOIN {question_versions} qv ON qv.questionid = q.id
                                              JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                                              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                                             WHERE q.id = ?", [$q['questionid']]);
                $flags = [];
                if ($row->qtype === 'coderunner') {
                    $o = $DB->get_record('question_coderunner_options', ['questionid' => $q['questionid']],
                        'coderunnertype, answer');
                    $hidden = $DB->count_records('question_coderunner_tests', ['questionid' => $q['questionid'], 'display' => 'HIDE']);
                    if ($o->coderunnertype !== 'python3') {
                        $flags[] = $o->coderunnertype;
                    }
                    if (!$hidden) {
                        $flags[] = 'no hidden test';
                        $warnings[] = "'{$row->name}' has no hidden test case.";
                    }
                    if (trim((string)$o->answer) === '') {
                        $flags[] = 'no reference answer';
                    }
                }
                $lines[] = sprintf('  %2d. [%s | %s | %s đ] %s%s', $j + 1, $row->qtype, $row->cat,
                    format_float($q['mark'], 2), \core_text::substr($row->name, 0, 70), $flags ? ' (' . implode(', ', $flags) . ')' : '');
            }
        }
        $noref = substr_count(implode("\n", $lines), 'no reference answer');
        if ($noref) {
            $warnings[] = "{$noref} coding question(s) have no stored reference answer: the answer key will list their test cases instead, and validate_exam cannot run them on Jobe.";
        }
        return [$lines, array_values(array_unique($warnings))];
    }
}
