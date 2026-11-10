<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Where a quiz_overview_regrades row came from: an automatic regrade, manual grading, or both.
 *
 * Rows do not store their source, so it is read from the step history of the slot:
 *  - manual: the slot has a manual-grade (mangr*) step;
 *  - auto: the row's old mark differs from the mark just before the first manual grade
 *    (or there is no manual grade at all), i.e. an automatic regrade changed the mark.
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_regradetracker;

/**
 * Regrade source per attempt.
 */
class regrade_source {

    /** @var string mark changed by an automatic regrade only */
    const AUTO = 'auto';
    /** @var string mark changed by manual grading only */
    const MANUAL = 'manual';
    /** @var string both */
    const BOTH = 'both';

    /**
     * Source of every regraded attempt in a quiz.
     *
     * @param int $quizid
     * @return array attempt id => self::AUTO | self::MANUAL | self::BOTH
     */
    public static function for_quiz(int $quizid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT r.id, r.questionusageid, r.slot, r.oldfraction, qza.id AS attemptid
               FROM {quiz_overview_regrades} r
               JOIN {quiz_attempts} qza ON qza.uniqueid = r.questionusageid
              WHERE qza.quiz = ? AND r.regraded = 1", [$quizid]);
        if (!$rows) {
            return [];
        }
        // Step history of the regraded slots, oldest first.
        $steps = [];
        $rs = $DB->get_recordset_sql(
            "SELECT s.id, qa.questionusageid, qa.slot, s.state, s.fraction
               FROM {question_attempt_steps} s
               JOIN {question_attempts} qa ON qa.id = s.questionattemptid
               JOIN {quiz_attempts} qza ON qza.uniqueid = qa.questionusageid
              WHERE qza.quiz = ?
                AND EXISTS (SELECT 1 FROM {quiz_overview_regrades} r
                             WHERE r.questionusageid = qa.questionusageid AND r.slot = qa.slot AND r.regraded = 1)
           ORDER BY qa.questionusageid, qa.slot, s.sequencenumber", [$quizid]);
        foreach ($rs as $step) {
            $steps[$step->questionusageid . ':' . $step->slot][] = $step;
        }
        $rs->close();

        $sources = [];
        foreach ($rows as $row) {
            [$auto, $manual] = self::classify($row->oldfraction, $steps[$row->questionusageid . ':' . $row->slot] ?? []);
            $prev = $sources[$row->attemptid] ?? [false, false];
            $sources[$row->attemptid] = [$prev[0] || $auto, $prev[1] || $manual];
        }
        return array_map(fn($s) => $s[0] && $s[1] ? self::BOTH : ($s[1] ? self::MANUAL : self::AUTO), $sources);
    }

    /**
     * Whether one regraded slot was changed automatically and/or by hand.
     *
     * @param string|null $oldfraction the row's old fraction
     * @param array $steps the slot's steps, oldest first
     * @return bool[] [auto, manual]
     */
    protected static function classify(?string $oldfraction, array $steps): array {
        foreach ($steps as $i => $step) {
            if (strpos($step->state, 'mangr') === 0) {
                $before = $i > 0 ? $steps[$i - 1]->fraction : null;
                $auto = $before !== null && ($oldfraction === null || abs((float)$oldfraction - (float)$before) > 1e-7);
                return [$auto, true];
            }
        }
        return [true, false];
    }
}
