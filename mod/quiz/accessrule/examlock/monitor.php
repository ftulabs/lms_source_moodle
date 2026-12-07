<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Supervisor room view, attempt detail and messaging.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../../config.php');

use quizaccess_examlock\local\store;

$cmid = required_param('cmid', PARAM_INT);
$attemptid = optional_param('attemptid', 0, PARAM_INT);
$format = optional_param('format', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('quizaccess/examlock:monitor', $context);
$quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);

$url = new moodle_url('/mod/quiz/accessrule/examlock/monitor.php', ['cmid' => $cmid]);
$plugin = 'quizaccess_examlock';

// Live data for the room view's polling.
if ($format === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(store::room($quiz, $cmid));
    exit;
}

// Send a message.
if (optional_param('sendmsg', 0, PARAM_BOOL) && confirm_sesskey()) {
    $message = trim(required_param('message', PARAM_TEXT));
    $touser = optional_param('touser', 0, PARAM_INT);
    if ($message !== '') {
        $DB->insert_record('quizaccess_examlock_msg', (object) [
            'quizid' => $quiz->id, 'userid' => $touser, 'message' => core_text::substr($message, 0, 2000),
            'createdby' => $USER->id, 'timecreated' => time(),
        ]);
        redirect($url, get_string('messagesent', $plugin), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($url);
}

$PAGE->set_url($attemptid ? new moodle_url($url, ['attemptid' => $attemptid]) : $url);
$PAGE->set_title(format_string($quiz->name) . ': ' . get_string('roomview', $plugin));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->navbar->add(get_string('roomview', $plugin), $url);

if ($attemptid) {
    $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid, 'quiz' => $quiz->id], '*', MUST_EXIST);
    $student = core_user::get_user($attempt->userid, '*', MUST_EXIST);
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('attemptdetail', $plugin, fullname($student)));
    echo html_writer::link($url, '← ' . get_string('roomview', $plugin));

    $events = $DB->get_records('quizaccess_examlock_event', ['attemptid' => $attemptid], 'timestart ASC, id ASC');
    echo $OUTPUT->heading(get_string('events', $plugin), 3);
    if (!$events) {
        echo html_writer::div(get_string('noevents', $plugin), 'alert alert-info');
    } else {
        $table = new html_table();
        $table->head = [get_string('time'), get_string('event', $plugin), get_string('duration', $plugin),
            get_string('detail', $plugin)];
        foreach ($events as $e) {
            $table->data[] = [
                userdate($e->timestart, '%H:%M:%S %d/%m'),
                get_string('ev_' . $e->type, $plugin),
                $e->duration ? format_time($e->duration) : '',
                s($e->detail),
            ];
        }
        echo html_writer::table($table);
    }

    $ckpts = $DB->get_records('quizaccess_examlock_ckpt', ['attemptid' => $attemptid], 'id DESC',
        'id, data, timecreated', 0, 200);
    echo $OUTPUT->heading(get_string('checkpoints', $plugin), 3);
    if (!$ckpts) {
        echo html_writer::div(get_string('nocheckpoints', $plugin), 'alert alert-info');
    }
    foreach ($ckpts as $c) {
        $fields = json_decode($c->data, true) ?: [];
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= html_writer::tag('div', s($name), ['class' => 'small text-muted mt-2']);
            $body .= html_writer::tag('pre', s((string) $value), ['class' => 'examlock-ckpt']);
        }
        echo html_writer::tag('details',
            html_writer::tag('summary', userdate($c->timecreated, '%H:%M:%S %d/%m')) . $body);
    }
    echo $OUTPUT->footer();
    exit;
}

$data = store::room($quiz, $cmid);
$PAGE->requires->js_call_amd('quizaccess_examlock/room', 'init', [$url->out(false)]);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($quiz->name) . ' · ' . get_string('roomview', $plugin));

// Message form.
$options = [0 => get_string('everyone', $plugin)];
foreach ($data['rows'] as $row) {
    if ($row['status'] !== 'submitted') {
        $options[$row['userid']] = $row['name'];
    }
}
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'examlock-msgform']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sendmsg', 'value' => 1]);
echo html_writer::tag('label', get_string('sendmessage', $plugin), ['for' => 'examlock-message', 'class' => 'font-weight-bold']);
echo html_writer::start_div('d-flex flex-wrap gap-2');
echo html_writer::select($options, 'touser', 0, false, ['id' => 'examlock-touser', 'class' => 'custom-select mr-2 mb-2']);
echo html_writer::tag('textarea', '', ['name' => 'message', 'id' => 'examlock-message', 'rows' => 2,
    'class' => 'form-control mb-2', 'required' => 'required', 'maxlength' => 2000]);
echo html_writer::tag('button', get_string('send', $plugin), ['type' => 'submit', 'class' => 'btn btn-primary mb-2']);
echo html_writer::end_div();
echo html_writer::end_tag('form');

echo html_writer::div('', 'examlock-counts', ['id' => 'examlock-counts']);
$head = '';
foreach (['student', 'status', 'departuresh', 'timeaway', 'flagsh', 'lastsave', ''] as $k) {
    $head .= html_writer::tag('th', $k ? get_string($k, $plugin) : '');
}
echo html_writer::tag('table',
    html_writer::tag('thead', html_writer::tag('tr', $head)) .
    html_writer::tag('tbody', '', ['id' => 'examlock-rows']),
    ['class' => 'table table-sm examlock-room', 'data-initial' => json_encode($data)]);
echo html_writer::div(get_string('roomhelp', $plugin), 'small text-muted');
echo $OUTPUT->footer();
