<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Data loading for the regrade tracker grid (fixed number of queries, no per-cell queries).
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_regradetracker;

use context_module;
use mod_quiz\question\bank\qbank_helper;
use moodle_exception;
use stdClass;

/**
 * Builds rows (finished attempts) x columns (non-description slots) with a status per cell.
 */
class grid {

    /** @var string Latest step is a manual-grading step (counts as reviewed). */
    public const STATUS_MANUAL = 'manual';
    /** @var string A tracker row exists. */
    public const STATUS_REVIEWED = 'reviewed';
    /** @var string Nobody has looked yet. */
    public const STATUS_PENDING = 'pending';

    /** @var string Tracker table name. */
    public const TABLE = 'local_regradetracker_review';

    /** @var stdClass quiz record */
    protected $quiz;
    /** @var context_module */
    protected $context;
    /** @var stdClass[]|null slot number => {slot, number, maxmark, qtype, name} */
    protected $slots = null;
    /** @var stdClass[] attempt id => row */
    protected $rows = [];
    /** @var stdClass[] user id => user (name fields) for graders */
    protected $graders = [];

    /**
     * Constructor.
     *
     * @param stdClass $quiz
     * @param context_module $context
     */
    public function __construct(stdClass $quiz, context_module $context) {
        $this->quiz = $quiz;
        $this->context = $context;
    }

    /**
     * Gradable slots of the quiz (description slots removed), numbered Q1..Qn.
     *
     * @return stdClass[] indexed by slot number
     */
    public function get_slots(): array {
        if ($this->slots !== null) {
            return $this->slots;
        }
        $this->slots = [];
        $number = 0;
        foreach (qbank_helper::get_question_structure($this->quiz->id, $this->context) as $slotdata) {
            if ($slotdata->qtype === 'description') {
                continue;
            }
            $number++;
            $this->slots[(int)$slotdata->slot] = (object)[
                'slot' => (int)$slotdata->slot,
                'number' => $number,
                'maxmark' => (float)$slotdata->maxmark,
                'qtype' => $slotdata->qtype,
                'name' => $slotdata->name,
                'names' => [],
            ];
        }
        return $this->slots;
    }

    /**
     * Number of attempts not yet submitted (skipped by the grid).
     *
     * @return int
     */
    public function count_unfinished(): int {
        global $DB;
        return $DB->count_records_select('quiz_attempts',
            'quiz = :quizid AND preview = 0 AND state IN (:s1, :s2)',
            ['quizid' => $this->quiz->id, 's1' => 'inprogress', 's2' => 'overdue']);
    }

    /**
     * Load everything: 4 queries (attempts, latest steps, tracker rows, grader names).
     *
     * @return void
     */
    public function load(): void {
        global $DB;
        $slots = $this->get_slots();
        $base = ['quizid' => $this->quiz->id, 'finished' => 'finished'];

        // 1. Finished attempts with student names.
        $namesql = \core_user\fields::for_name()->get_sql('u', true, '', 'userid', true);
        $sql = "SELECT quiza.id AS attemptid, quiza.uniqueid, quiza.attempt, quiza.sumgrades, quiza.timefinish,
                       u.username, u.idnumber {$namesql->selects}
                  FROM {quiz_attempts} quiza
                  JOIN {user} u ON u.id = quiza.userid
                 WHERE quiza.quiz = :quizid AND quiza.state = :finished AND quiza.preview = 0
              ORDER BY u.firstname, u.lastname, u.username, quiza.attempt";
        $this->rows = [];
        foreach ($DB->get_records_sql($sql, $base + $namesql->params) as $row) {
            $row->cells = [];
            $this->rows[(int)$row->attemptid] = $row;
        }

        // 2. Latest step of every question attempt in those attempts.
        $sql = "SELECT qa.id AS qaid, quiza.id AS attemptid, qa.slot, qa.maxmark,
                       q.qtype, q.name AS questionname,
                       qas.state, qas.fraction, qas.userid AS stepuserid, qas.timecreated AS steptime
                  FROM {quiz_attempts} quiza
                  JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
                  JOIN {question} q ON q.id = qa.questionid
                  JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
                       AND qas.sequencenumber = (SELECT MAX(s2.sequencenumber)
                                                   FROM {question_attempt_steps} s2
                                                  WHERE s2.questionattemptid = qa.id)
                 WHERE quiza.quiz = :quizid AND quiza.state = :finished AND quiza.preview = 0";
        $steps = $DB->get_records_sql($sql, $base);

        // 3. Tracker rows for this quiz.
        $sql = "SELECT r.id, r.quizattemptid, r.slot, r.userid, r.timecreated, r.note
                  FROM {" . self::TABLE . "} r
                  JOIN {quiz_attempts} quiza ON quiza.id = r.quizattemptid
                 WHERE quiza.quiz = :quizid";
        $tracked = [];
        foreach ($DB->get_records_sql($sql, ['quizid' => $this->quiz->id]) as $rec) {
            $tracked[$rec->quizattemptid . '-' . $rec->slot] = $rec;
        }

        // Build the cells.
        $graderids = [];
        foreach ($steps as $step) {
            $attemptid = (int)$step->attemptid;
            $slot = (int)$step->slot;
            if (!isset($this->rows[$attemptid]) || !isset($slots[$slot]) || $step->qtype === 'description') {
                continue;
            }
            $slots[$slot]->names[$step->questionname] = true;
            $cell = (object)[
                'attemptid' => $attemptid,
                'slot' => $slot,
                'maxmark' => (float)$step->maxmark,
                'mark' => $step->fraction === null ? null : (float)$step->fraction * (float)$step->maxmark,
                'state' => $step->state,
                'status' => self::STATUS_PENDING,
                'byuserid' => 0,
                'time' => 0,
                'note' => '',
                'tracked' => false,
            ];
            $key = $attemptid . '-' . $slot;
            if (isset($tracked[$key])) {
                $cell->tracked = true;
                $cell->note = (string)$tracked[$key]->note;
            }
            // States mangrright/mangrpartial/mangrwrong/manfinished/mangaveup = manual grading/comment.
            if (strpos($step->state, 'man') === 0) {
                $cell->status = self::STATUS_MANUAL;
                $cell->byuserid = (int)$step->stepuserid;
                $cell->time = (int)$step->steptime;
            } else if ($cell->tracked) {
                $cell->status = self::STATUS_REVIEWED;
                $cell->byuserid = (int)$tracked[$key]->userid;
                $cell->time = (int)$tracked[$key]->timecreated;
            }
            if ($cell->byuserid) {
                $graderids[$cell->byuserid] = $cell->byuserid;
            }
            $this->rows[$attemptid]->cells[$slot] = $cell;
        }

        // 4. Grader names.
        $this->graders = [];
        if ($graderids) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            $this->graders = $DB->get_records_list('user', 'id', array_values($graderids), '', $fields);
        }
    }

    /**
     * Rows indexed by attempt id (call load() first).
     *
     * @return stdClass[]
     */
    public function get_rows(): array {
        return $this->rows;
    }

    /**
     * Display name of a grader.
     *
     * @param int $userid
     * @return string
     */
    public function grader_name(int $userid): string {
        if (isset($this->graders[$userid])) {
            return fullname($this->graders[$userid]);
        }
        return $userid ? '#' . $userid : '';
    }

    /**
     * Header tooltip for a slot: question name, or the list of names for a random slot.
     *
     * @param stdClass $slot
     * @return string
     */
    public static function slot_tooltip(stdClass $slot): string {
        $names = array_keys($slot->names);
        if ($slot->qtype === 'random') {
            return get_string('randomslot', 'local_regradetracker', implode(' | ', $names));
        }
        return count($names) > 1 ? implode(' | ', $names) : (string)$slot->name;
    }

    /**
     * Throw unless the attempt is a finished, non-preview attempt of this quiz and the slot is gradable.
     *
     * @param int $attemptid
     * @param int $slot
     * @return void
     */
    public function validate_cell(int $attemptid, int $slot): void {
        global $DB;
        $ok = isset($this->get_slots()[$slot]) && $DB->record_exists('quiz_attempts',
            ['id' => $attemptid, 'quiz' => $this->quiz->id, 'state' => 'finished', 'preview' => 0]);
        if (!$ok) {
            throw new moodle_exception('invalidcell', 'local_regradetracker');
        }
    }

    /**
     * Mark one cell reviewed by $userid (no-op if already tracked).
     *
     * @param int $attemptid
     * @param int $slot
     * @param int $userid
     * @param string|null $note
     * @return bool true if a row was inserted
     */
    public function mark(int $attemptid, int $slot, int $userid, ?string $note = null): bool {
        global $DB;
        $this->validate_cell($attemptid, $slot);
        if ($DB->record_exists(self::TABLE, ['quizattemptid' => $attemptid, 'slot' => $slot])) {
            return false;
        }
        try {
            $DB->insert_record(self::TABLE, (object)[
                'quizattemptid' => $attemptid,
                'slot' => $slot,
                'userid' => $userid,
                'timecreated' => time(),
                'note' => $note === null || $note === '' ? null : \core_text::substr($note, 0, 255),
            ]);
        } catch (\dml_write_exception $e) {
            // Another grader marked the same cell a moment ago (unique index): treat as done.
            return false;
        }
        return true;
    }

    /**
     * Remove the tracker row for a cell. Never touches grades or question steps.
     *
     * @param int $attemptid
     * @param int $slot
     * @return void
     */
    public function unmark(int $attemptid, int $slot): void {
        global $DB;
        $this->validate_cell($attemptid, $slot);
        $DB->delete_records(self::TABLE, ['quizattemptid' => $attemptid, 'slot' => $slot]);
    }

    /**
     * Mark every pending cell of an attempt among the given slots (call load() first).
     *
     * @param int $attemptid
     * @param int[] $slots
     * @param int $userid
     * @return int number of rows inserted
     */
    public function mark_row(int $attemptid, array $slots, int $userid): int {
        if (!isset($this->rows[$attemptid])) {
            throw new moodle_exception('invalidcell', 'local_regradetracker');
        }
        $count = 0;
        foreach ($slots as $slot) {
            $cell = $this->rows[$attemptid]->cells[$slot] ?? null;
            if ($cell && $cell->status === self::STATUS_PENDING && $this->mark($attemptid, $slot, $userid)) {
                $count++;
            }
        }
        return $count;
    }
}
