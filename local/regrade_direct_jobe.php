<?php
/**
 * Direct Jobe regrade for damaged CodeRunner attempts.
 *
 * For each damaged attempt:
 * 1. Gets the student answer from DB
 * 2. Uses Moodle's question engine to expand the Twig template
 * 3. Sends directly to Jobe via native PHP curl (low memory)
 * 4. Parses results and updates the DB
 *
 * Handles one attempt per process invocation to avoid memory buildup.
 *
 * Usage:
 *   sudo -u www-data php regrade_direct_jobe.php <attempt_id>
 */
define('CLI_SCRIPT', true);
ini_set('memory_limit', '256M');

require('/var/www/html/moodle/config.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir  . '/questionlib.php');

global $DB;

$attemptid = (int) ($argv[1] ?? 0);
if (!$attemptid) {
    die(json_encode(['error' => 'No attempt ID']) . "\n");
}

$JOBE_HOST = get_config('qtype_coderunner', 'jobe_host');
$JOBE_APIKEY = get_config('qtype_coderunner', 'jobe_apikey');

try {
    $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', MUST_EXIST);
    $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz], '*', MUST_EXIST);

    // Load question usage and regrade via question engine (saves step data properly)
    $quba = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
    $slots = $quba->get_slots();
    $slotresults = [];

    foreach ($slots as $slot) {
        $beforemark = $quba->get_question_mark($slot);
        $quba->regrade_question($slot, true);
        $aftermark = $quba->get_question_mark($slot);
        $slotresults[$slot] = ['mark' => $aftermark, 'before' => $beforemark];
    }

    // Save all step data back to DB (this fixes the review page)
    question_engine::save_questions_usage_by_activity($quba);

    // Update sumgrades
    $newsumgrades = round($quba->get_total_mark(), 5);
    $DB->set_field('quiz_attempts', 'sumgrades', $newsumgrades, ['id' => $attemptid]);

    $scaled = $quiz->sumgrades > 0 ? round($newsumgrades / $quiz->sumgrades * $quiz->grade, 2) : 0;

    echo json_encode([
        'attempt_id' => $attemptid,
        'userid' => $attempt->userid,
        'new_grade' => $scaled,
        'slots' => $slotresults,
        'status' => 'ok',
    ]) . "\n";

} catch (Throwable $e) {
    echo json_encode([
        'attempt_id' => $attemptid,
        'error' => $e->getMessage(),
        'status' => 'error',
    ]) . "\n";
    exit(1);
}
