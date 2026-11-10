<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Regrade tracker grid for one quiz: index.php?cmid=N[&show=pending][&slot=S][&download=csv].
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/csvlib.class.php');

use local_regradetracker\grid;
use local_regradetracker\view;

$cmid = required_param('cmid', PARAM_INT);
$show = optional_param('show', 'all', PARAM_ALPHA);
$slotfilter = optional_param('slot', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

$cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('local/regradetracker:use', $context);
require_capability('mod/quiz:grade', $context);

$grid = new grid($quiz, $context);
$slots = $grid->get_slots();
if (!in_array($show, ['all', 'pending'], true)) {
    $show = 'all';
}
if ($slotfilter && !isset($slots[$slotfilter])) {
    $slotfilter = 0;
}
$urlparams = ['cmid' => $cm->id];
if ($show === 'pending') {
    $urlparams['show'] = 'pending';
}
if ($slotfilter) {
    $urlparams['slot'] = $slotfilter;
}
$url = new moodle_url('/local/regradetracker/index.php', $urlparams);

$PAGE->set_cm($cm, $course, $quiz);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('pageheading', 'local_regradetracker', format_string($quiz->name)));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('local_regradetracker');

$visibleslots = $slotfilter ? [$slotfilter => $slots[$slotfilter]] : $slots;

// Actions (POST only, sesskey-protected). Never touch grades: only the tracker table.
if ($action !== '') {
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest');
    }
    require_sesskey();
    $attemptid = required_param('attemptid', PARAM_INT);
    switch ($action) {
        case 'mark':
            $grid->mark($attemptid, required_param('cellslot', PARAM_INT), (int)$USER->id);
            break;
        case 'unmark':
            $grid->unmark($attemptid, required_param('cellslot', PARAM_INT));
            break;
        case 'markrow':
            $grid->load();
            $grid->mark_row($attemptid, array_keys($visibleslots), (int)$USER->id);
            break;
        default:
            throw new moodle_exception('invalidrequest');
    }
    redirect(new moodle_url($url, null, 'rgt-a' . $attemptid));
}

$grid->load();
$allrows = $grid->get_rows();
$summary = view::summarise($allrows, $slots, $visibleslots);
$rows = $show === 'pending' ? view::filter_pending($allrows, $visibleslots) : $allrows;

if ($download === 'csv') {
    view::download_csv($grid, $quiz, $rows, $visibleslots);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pageheading', 'local_regradetracker', format_string($quiz->name)));

$unfinished = $grid->count_unfinished();
if ($unfinished) {
    echo $OUTPUT->notification(get_string('inprogressskipped', 'local_regradetracker', $unfinished),
        \core\output\notification::NOTIFY_WARNING);
}

echo view::filters_form($url, $show, $slotfilter, $slots);
echo view::summary_bar($summary, $slots, count($rows), count($allrows));
echo html_writer::div(get_string('legend', 'local_regradetracker'), 'small text-muted mb-2');

if (!$rows) {
    echo $OUTPUT->notification(get_string('noattempts', 'local_regradetracker'), \core\output\notification::NOTIFY_INFO);
} else {
    echo view::grid_table($grid, $quiz, $rows, $visibleslots, $url);
}

echo $OUTPUT->footer();
