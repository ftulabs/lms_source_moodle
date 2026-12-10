<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_coderun\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_quiz\quiz_attempt;
use moodle_exception;

defined('MOODLE_INTERNAL') || die();

// The question engine first: CodeRunner's question class extends behaviour classes defined there.
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/type/coderunner/question.php');

/**
 * Runs a student's code for one CodeRunner question of their own quiz attempt, on the same
 * Jobe server, with the same limits and support files as grading, but without grading it.
 *
 * Nothing is written to the attempt, so a run never counts as a try or costs marks.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run extends external_api {

    /** Largest answer, scratch code or input accepted, in bytes. */
    const MAX_CODE_BYTES = 100000;

    /** Output beyond this many bytes per stream is cut off before it reaches the browser. */
    const MAX_OUTPUT_BYTES = 65536;

    /** Maps Jobe's result codes to the statuses the panel shows. */
    const STATUSES = [
        \qtype_coderunner_sandbox::RESULT_SUCCESS => 'ok',
        \qtype_coderunner_sandbox::RESULT_COMPILATION_ERROR => 'compile',
        \qtype_coderunner_sandbox::RESULT_RUNTIME_ERROR => 'runtime',
        \qtype_coderunner_sandbox::RESULT_ILLEGAL_SYSCALL => 'runtime',
        \qtype_coderunner_sandbox::RESULT_TIME_LIMIT => 'timeout',
        \qtype_coderunner_sandbox::RESULT_MEMORY_LIMIT => 'memory',
        \qtype_coderunner_sandbox::RESULT_SERVER_OVERLOAD => 'busy',
    ];

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt id'),
            'slot' => new external_value(PARAM_INT, 'Slot of the question in the attempt'),
            'code' => new external_value(PARAM_RAW, 'The answer as it is in the editor'),
            'stdin' => new external_value(PARAM_RAW, 'Standard input', VALUE_DEFAULT, ''),
            'extra' => new external_value(PARAM_RAW, 'Scratch code run after the answer', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Runs the code.
     *
     * @param int $attemptid
     * @param int $slot
     * @param string $code
     * @param string $stdin
     * @param string $extra
     * @return array
     */
    public static function execute(int $attemptid, int $slot, string $code, string $stdin = '',
            string $extra = ''): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), compact('attemptid', 'slot', 'code',
            'stdin', 'extra'));

        $attemptobj = quiz_attempt::create($params['attemptid']);
        $context = $attemptobj->get_quizobj()->get_context();
        self::validate_context($context);

        if (!get_config('local_coderun', 'enabled')) {
            throw new moodle_exception('disabled', 'local_coderun');
        }
        // Only the student's own attempt, and only while it can still be changed.
        if ($attemptobj->get_userid() != $USER->id || $attemptobj->get_state() !== quiz_attempt::IN_PROGRESS) {
            throw new moodle_exception('notyourattempt', 'local_coderun');
        }
        $question = $attemptobj->get_question_attempt($params['slot'])->get_question();
        if (!($question instanceof \qtype_coderunner_question)) {
            throw new moodle_exception('notcoderunner', 'local_coderun');
        }
        foreach (['code', 'stdin', 'extra'] as $field) {
            if (strlen($params[$field]) > self::MAX_CODE_BYTES) {
                return self::result('toolarge');
            }
        }

        $wait = self::seconds_until_allowed($USER->id);
        if ($wait > 0) {
            return self::result('throttled', ['retryafter' => $wait]);
        }

        $sandboxparams = $question->get_sandbox_params();
        $limit = (float) ($sandboxparams['cputime'] ?? \qtype_coderunner_sandbox::$defaultcputime);
        $issql = self::is_sql($question);
        if ($issql) {
            $program = self::sql_program($question, $params['code']);
            $stdin = '';
        } else {
            $program = $params['code'];
            if (trim($params['extra']) !== '') {
                $program .= "\n" . $params['extra'];
            }
            $stdin = $params['stdin'];
        }
        $language = $question->get_language();

        $start = microtime(true);
        $sandbox = $question->get_sandbox();
        $run = $sandbox->execute($program, $language, $stdin, $question->get_files(), $sandboxparams, false);
        $sandbox->close();
        $seconds = microtime(true) - $start;

        if ($run->error !== \qtype_coderunner_sandbox::OK) {
            $status = 'error';
        } else {
            $status = self::STATUSES[$run->result] ?? 'error';
        }

        $DB->insert_record('local_coderun_run', [
            'userid' => $USER->id,
            'contextid' => $context->id,
            'quizattemptid' => $params['attemptid'],
            'slot' => $params['slot'],
            'questionid' => $question->id,
            'language' => substr((string) $language, 0, 40),
            'codebytes' => strlen($program),
            'inputbytes' => strlen($stdin),
            'status' => $status,
            'durationms' => (int) round($seconds * 1000),
            'timecreated' => time(),
        ]);

        [$stdout, $cutout] = self::cut((string) ($run->output ?? ''));
        [$stderr, $cuterr] = self::cut((string) ($run->stderr ?? ''));
        [$cmpinfo, $cutcmp] = self::cut((string) ($run->cmpinfo ?? ''));
        return self::result($status, [
            'stdout' => $stdout,
            'stderr' => $status === 'error' ? \qtype_coderunner_sandbox::error_string($run) : $stderr,
            'cmpinfo' => $cmpinfo,
            'seconds' => round($seconds, 2),
            'limit' => $limit,
            'sql' => $issql,
            'truncated' => $cutout || $cuterr || $cutcmp,
        ]);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA,
                'ok, compile, runtime, timeout, memory, busy, error, throttled or toolarge'),
            'stdout' => new external_value(PARAM_RAW, 'Standard output'),
            'stderr' => new external_value(PARAM_RAW, 'Standard error, or the sandbox error'),
            'cmpinfo' => new external_value(PARAM_RAW, 'Compiler messages'),
            'seconds' => new external_value(PARAM_FLOAT, 'Time the run took on the grader'),
            'limit' => new external_value(PARAM_FLOAT, 'CPU time limit of the question, in seconds'),
            'sql' => new external_value(PARAM_BOOL, 'Whether this was an SQL query'),
            'truncated' => new external_value(PARAM_BOOL, 'Whether some output was cut off'),
            'retryafter' => new external_value(PARAM_INT, 'Seconds to wait before the next run'),
        ]);
    }

    /**
     * How long this user must wait before running again, from the site's rate limits.
     *
     * @param int $userid
     * @return int seconds, 0 if a run is allowed now
     */
    private static function seconds_until_allowed(int $userid): int {
        global $DB;
        $now = time();
        $gap = (int) get_config('local_coderun', 'mininterval');
        $perhour = (int) get_config('local_coderun', 'maxperhour');

        $last = (int) $DB->get_field_sql('SELECT MAX(timecreated) FROM {local_coderun_run} WHERE userid = ?',
            [$userid]);
        $wait = $last ? $last + $gap - $now : 0;
        if ($perhour > 0) {
            $times = $DB->get_fieldset_sql('SELECT timecreated FROM {local_coderun_run}
                                             WHERE userid = ? AND timecreated > ?
                                          ORDER BY timecreated DESC', [$userid, $now - HOURSECS], 0, $perhour);
            if (count($times) >= $perhour) {
                // The oldest of the last $perhour runs has to leave the one-hour window first.
                $wait = max($wait, (int) end($times) + HOURSECS - $now + 1);
            }
        }
        return max(0, $wait);
    }

    /**
     * Whether the question is one of the SQL types, which run a query instead of a program.
     *
     * @param \qtype_coderunner_question $question
     * @return bool
     */
    private static function is_sql(\qtype_coderunner_question $question): bool {
        return strpos((string) $question->coderunnertype, 'sql_') === 0;
    }

    /**
     * Builds the Python program that runs an SQL answer the way the SQL question template does:
     * the same T-SQL to SQLite conversion, the same column output and widths, and the first test's
     * setup code, but without the test code.
     *
     * @param \qtype_coderunner_question $question
     * @param string $answer
     * @return string
     */
    private static function sql_program(\qtype_coderunner_question $question, string $answer): string {
        $templateparams = json_decode($question->templateparamsevald ?? $question->templateparams ?? '', true);
        $widths = array_values(array_map('intval', (array) ($templateparams['columnwidths'] ?? [])));
        $setup = '';
        if (!empty($question->testcases)) {
            $setup = (string) (reset($question->testcases)->extra ?? '');
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $literal = fn($value) => json_encode($value, $flags);

        return 'import os, shutil, subprocess, sys
student_answer = ' . $literal(rtrim($answer)) . '
setup = ' . $literal($setup) . '
column_widths = ' . $literal($widths) . '
if not student_answer.endswith(";"):
    student_answer += ";"
try:
    import sqlglot
    student_answer = "\n".join(sqlglot.transpile(student_answer, read="tsql", write="sqlite"))
except Exception:
    pass
db_files = [f for f in os.listdir() if f.endswith(".db")]
if len(db_files) != 1:
    sys.exit("Expected exactly one database file, found %d" % len(db_files))
db_working = db_files[0][:-3]
shutil.copyfile(db_files[0], db_working)
controls = [".mode column", ".headers on"]
if column_widths:
    controls.append(".width " + " ".join(str(w) for w in column_widths))
commands = "\n".join(["\n".join(controls) + "\n", setup, student_answer])
done = subprocess.run(["sqlite3", db_working], input=commands, capture_output=True, text=True)
sys.stdout.write(done.stdout)
sys.stderr.write(done.stderr)
sys.exit(done.returncode)
';
    }

    /**
     * Cuts text that is too long to send back.
     *
     * @param string $text
     * @return array the text, and whether it was cut
     */
    private static function cut(string $text): array {
        if (strlen($text) <= self::MAX_OUTPUT_BYTES) {
            return [$text, false];
        }
        // Cut on a character boundary, so Vietnamese text is never split inside a letter.
        return [mb_strcut($text, 0, self::MAX_OUTPUT_BYTES, 'UTF-8'), true];
    }

    /**
     * A result with every field present.
     *
     * @param string $status
     * @param array $fields
     * @return array
     */
    private static function result(string $status, array $fields = []): array {
        return array_merge(['status' => $status, 'stdout' => '', 'stderr' => '', 'cmpinfo' => '', 'seconds' => 0.0,
            'limit' => 0.0, 'sql' => false, 'truncated' => false, 'retryafter' => 0], $fields);
    }
}
