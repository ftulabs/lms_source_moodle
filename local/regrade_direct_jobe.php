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
 * Mirrors quiz_overview_report::regrade_attempt(): each slot is regraded against the
 * question version the quiz slot now points to (usually the latest), not the version
 * stored in the attempt. Without that, editing a question and pressing "Regrade all"
 * re-marks against the old version and changes nothing, while the stock dry run
 * (which does switch versions) shows the changes.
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

use mod_quiz\question\bank\qbank_helper;
use mod_quiz\quiz_attempt;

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

    $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, MUST_EXIST);
    $context = context_module::instance($cm->id);

    $transaction = $DB->start_delegated_transaction();

    // Load question usage and regrade via question engine (saves step data properly)
    $quba = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
    $versioninformation = qbank_helper::get_version_information_for_questions_in_attempt($attempt, $context);
    $finished = $attempt->state == quiz_attempt::FINISHED;
    $slots = $quba->get_slots();
    $slotresults = [];

    foreach ($slots as $slot) {
        $beforemark = $quba->get_question_mark($slot);
        $oldfraction = $quba->get_question_fraction($slot);
        $newquestion = question_bank::load_question($versioninformation[$slot]->newquestionid);

        $message = $quba->validate_can_regrade_with_other_version($slot, $newquestion);
        if ($message) {
            $slotresults[$slot] = ['mark' => $beforemark, 'before' => $beforemark, 'skipped' => $message];
            continue;
        }

        $quba->regrade_question($slot, $finished, null, $newquestion);
        $aftermark = $quba->get_question_mark($slot);
        $slotresults[$slot] = ['mark' => $aftermark, 'before' => $beforemark,
                'questionid' => (int) $newquestion->id];

        // Same bookkeeping as the stock regrade, so the report's "Regraded" markers show up.
        $newfraction = $quba->get_question_fraction($slot);
        if (abs($oldfraction - $newfraction) > 1e-7) {
            $DB->insert_record('quiz_overview_regrades', (object) [
                'questionusageid' => $quba->get_id(),
                'slot' => $slot,
                'oldfraction' => $oldfraction,
                'newfraction' => $newfraction,
                'regraded' => 1,
                'timemodified' => time(),
            ], false);
        }
    }

    // Save all step data back to DB (this fixes the review page)
    question_engine::save_questions_usage_by_activity($quba);

    // Update sumgrades
    $newsumgrades = round($quba->get_total_mark(), 5);
    $DB->set_field('quiz_attempts', 'sumgrades', $newsumgrades, ['id' => $attemptid]);

    \mod_quiz\event\attempt_regraded::create([
        'objectid' => $attempt->id,
        'relateduserid' => $attempt->userid,
        'context' => $context,
        'other' => ['quizid' => $attempt->quiz],
    ])->trigger();

    $transaction->allow_commit();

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
