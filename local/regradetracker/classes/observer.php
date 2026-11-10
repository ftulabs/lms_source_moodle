<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Keeps the quiz overview report's regrade records in step with later manual grading.
 *
 * The overview report builds its "old / new" total from quiz_overview_regrades.newfraction
 * for every regraded slot. Moodle never updates that value when a grader changes the mark
 * by hand afterwards, so the report keeps showing the regrade-time score.
 *
 * A hand-graded change is also recorded as a regrade row (old = the mark before the first manual
 * grade), so the overview report crosses out the old mark and shows "Done", like a regrade.
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_regradetracker;

/**
 * Event observer and the shared sync routine.
 */
class observer {

    /**
     * A question was graded by hand (comment.php or the manual grading report).
     *
     * @param \mod_quiz\event\question_manually_graded $event
     */
    public static function question_manually_graded(\mod_quiz\event\question_manually_graded $event): void {
        global $DB;
        $usageid = $DB->get_field('quiz_attempts', 'uniqueid', ['id' => $event->other['attemptid']]);
        if ($usageid) {
            self::record_manual_change((int)$usageid, (int)$event->other['slot']);
            self::sync_regrade_rows((int)$usageid, (int)$event->other['slot']);
        }
    }

    /**
     * Add a regrade row for a hand-graded slot that has none, if the mark actually changed.
     *
     * @param int $usageid
     * @param int $slot
     * @return bool whether a row was added
     */
    public static function record_manual_change(int $usageid, int $slot): bool {
        global $DB;
        if ($DB->record_exists('quiz_overview_regrades', ['questionusageid' => $usageid, 'slot' => $slot])) {
            return false;
        }
        $steps = array_values($DB->get_records_sql(
            "SELECT s.id, s.state, s.fraction
               FROM {question_attempt_steps} s
               JOIN {question_attempts} qa ON qa.id = s.questionattemptid
              WHERE qa.questionusageid = ? AND qa.slot = ?
           ORDER BY s.sequencenumber", [$usageid, $slot]));
        $firstmanual = null;
        foreach ($steps as $i => $step) {
            if (strpos($step->state, 'mangr') === 0) {
                $firstmanual = $i;
                break;
            }
        }
        if ($firstmanual === null || $firstmanual === 0) {
            return false;
        }
        $old = $steps[$firstmanual - 1]->fraction;
        $new = end($steps)->fraction;
        if ($old === null || $new === null || abs((float)$old - (float)$new) < 1e-7) {
            return false;  // First grading of an ungraded answer, or no change: not a regrade.
        }
        $DB->insert_record('quiz_overview_regrades', (object)['questionusageid' => $usageid, 'slot' => $slot,
            'oldfraction' => $old, 'newfraction' => $new, 'regraded' => 1, 'timemodified' => time()]);
        return true;
    }

    /**
     * Backfill regrade rows for manual grades made since a time.
     *
     * @param int $since unix time
     * @return int rows added
     */
    public static function record_manual_changes_since(int $since): int {
        global $DB;
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT qa.questionusageid, qa.slot
               FROM {question_attempt_steps} s
               JOIN {question_attempts} qa ON qa.id = s.questionattemptid
               JOIN {quiz_attempts} qza ON qza.uniqueid = qa.questionusageid
              WHERE s.state LIKE 'mangr%' AND s.timecreated >= ?", [$since]);
        $added = 0;
        foreach ($rs as $r) {
            $added += self::record_manual_change((int)$r->questionusageid, (int)$r->slot) ? 1 : 0;
        }
        $rs->close();
        return $added;
    }

    /**
     * Set newfraction of completed regrade rows to the slot's current fraction.
     *
     * @param int|null $usageid one question usage, or null for all
     * @param int|null $slot one slot (with $usageid), or null for all
     * @return int number of rows changed
     */
    public static function sync_regrade_rows(?int $usageid = null, ?int $slot = null): int {
        global $DB;
        $conditions = ['regraded' => 1];
        if ($usageid !== null) {
            $conditions['questionusageid'] = $usageid;
        }
        if ($slot !== null) {
            $conditions['slot'] = $slot;
        }
        $changed = 0;
        $rows = $DB->get_records('quiz_overview_regrades', $conditions);
        foreach ($rows as $row) {
            $fraction = self::current_fraction((int)$row->questionusageid, (int)$row->slot);
            $same = $row->newfraction !== null && $fraction !== null
                && abs((float)$row->newfraction - $fraction) < 1e-7;
            if ($same || ($row->newfraction === null && $fraction === null)) {
                continue;
            }
            $DB->update_record('quiz_overview_regrades',
                (object)['id' => $row->id, 'newfraction' => $fraction, 'timemodified' => time()]);
            $changed++;
        }
        return $changed;
    }

    /**
     * Fraction of the latest step of a slot (what the quiz uses for the attempt total).
     *
     * @param int $usageid
     * @param int $slot
     * @return float|null
     */
    protected static function current_fraction(int $usageid, int $slot): ?float {
        global $DB;
        $steps = $DB->get_records_sql(
            "SELECT s.id, s.fraction
               FROM {question_attempt_steps} s
               JOIN {question_attempts} qa ON qa.id = s.questionattemptid
              WHERE qa.questionusageid = ? AND qa.slot = ?
           ORDER BY s.sequencenumber DESC", [$usageid, $slot], 0, 1);
        $step = reset($steps);
        return ($step && $step->fraction !== null) ? (float)$step->fraction : null;
    }
}
