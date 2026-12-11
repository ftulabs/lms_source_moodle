<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Strings for quizaccess_examlock.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Exam lock (browser monitoring)';
$string['examlock:monitor'] = 'Watch the exam room view and message students';
$string['enabled'] = 'Exam monitoring (no install)';
$string['enabled_help'] = 'Students take the quiz in fullscreen in their normal browser. Leaving fullscreen, switching tabs or windows, DevTools shortcuts and pastes from outside the exam are logged and shown live to supervisors. Answers are checkpointed every 20 seconds.';
$string['studentnotice'] = 'This exam is monitored. Leaving fullscreen or switching tabs/windows is recorded and your supervisor sees it live.';
$string['openroomview'] = 'Open exam room view';
$string['preflightheader'] = 'Exam monitoring';
$string['preflightinfo'] = 'Take this exam in fullscreen (click "Go fullscreen" at the top of the exam). Every time you leave fullscreen, switch to another tab or window, or open developer tools, it is recorded with the time and duration, and your supervisor sees it live. Pasting text from outside the exam is blocked. Allow notifications when the browser asks, so you are called back if you leave. Turn off Vietnamese typing (Unikey/EVKey) while writing code.';
$string['preflightagree'] = 'I understand that this exam is monitored';
$string['preflightrequired'] = 'You must accept the monitoring to start.';
$string['privacy:metadata:event'] = 'Monitoring events during a quiz attempt.';
$string['privacy:metadata:ckpt'] = 'Checkpoints of the answers during a quiz attempt.';
$string['privacy:metadata:state'] = 'Live monitoring status of a quiz attempt.';
$string['privacy:metadata:userid'] = 'The student.';
$string['privacy:metadata:type'] = 'What happened.';
$string['privacy:metadata:timestart'] = 'When it happened.';
$string['privacy:metadata:duration'] = 'How long it lasted.';
$string['privacy:metadata:detail'] = 'Extra detail, such as the start of blocked pasted text.';
$string['privacy:metadata:data'] = 'The answer fields at that moment.';

// Room view.
$string['roomview'] = 'Exam room view';
$string['attemptdetail'] = 'Monitoring log: {$a}';
$string['events'] = 'Events';
$string['noevents'] = 'Nothing recorded.';
$string['event'] = 'Event';
$string['duration'] = 'Duration';
$string['detail'] = 'Detail';
$string['checkpoints'] = 'Answer checkpoints (newest first)';
$string['nocheckpoints'] = 'No checkpoints yet.';
$string['everyone'] = 'Everyone';
$string['sendmessage'] = 'Message students';
$string['send'] = 'Send';
$string['messagesent'] = 'Message sent. Students see it within 10 seconds.';
$string['student'] = 'Student';
$string['status'] = 'Status';
$string['departuresh'] = 'Departures';
$string['timeaway'] = 'Time away';
$string['flagsh'] = 'Flags';
$string['lastsave'] = 'Last checkpoint';
$string['roomhelp'] = 'Updates every 5 seconds. "No signal" means no heartbeat for 30 seconds: closed tab or laptop, lost network, or JavaScript blocked. Flags count DevTools shortcuts, DevTools suspected, blocked pastes and signal gaps.';

// Event names.
$string['ev_hidden'] = 'Switched tab / minimised';
$string['ev_blur'] = 'Switched to another window';
$string['ev_fullscreen_exit'] = 'Left fullscreen';
$string['ev_left_page'] = 'Left the exam page (opened another page)';
$string['ev_devtools_key'] = 'DevTools / view-source shortcut';
$string['ev_devtools_suspect'] = 'DevTools probably open';
$string['ev_paste_blocked'] = 'Paste from outside blocked';
$string['ev_drop_blocked'] = 'Drag-and-drop from outside blocked';
$string['ev_nosignal'] = 'No signal (tab closed / offline)';
$string['ev_contextmenu'] = 'Right-click';
$string['ev_nofullscreen'] = 'Browser cannot go fullscreen';
$string['ev_fsfailed'] = 'Browser refused fullscreen';
$string['ev_restore_view'] = 'Opened saved copy';
$string['ev_checkpoint_too_large'] = 'Checkpoint too large';
$string['ev_jserror'] = 'Page script error';
$string['ev_submit'] = 'Submit button';
$string['ev_focusdebug'] = 'Focus diagnostics';

// Student side (loaded by JavaScript).
$string['js_monitored'] = 'Monitored';
$string['js_departures'] = 'departures';
$string['js_offline'] = 'Offline, saving on this device';
$string['js_submitted'] = 'Monitoring ended';
$string['js_starttitle'] = 'Exam monitoring is on';
$string['js_starttext'] = 'The exam runs in fullscreen. Leaving fullscreen or switching tabs/windows is recorded and your supervisor sees it live.';
$string['js_lefttitle'] = 'You left the exam';
$string['js_lefttext'] = 'You left at {$a->time} for {$a->duration}. This has been recorded ({$a->count} so far).';
$string['js_fsbutton'] = 'Go fullscreen';
$string['js_fsfailed'] = 'The browser refused fullscreen. Click the button again.';
$string['js_returntitle'] = '⚠ RETURN TO EXAM';
$string['js_notifybody'] = 'You have been away for {$a}. This is being recorded.';
$string['js_pasteblocked'] = 'Pasting from outside the exam is not allowed. This was recorded.';
$string['js_devtools'] = 'Developer tools are not allowed. This was recorded.';
$string['js_message'] = 'Message from your supervisor';
$string['js_dismiss'] = 'OK';
$string['js_savedcopy'] = 'Saved copy';
$string['js_savedcopytitle'] = 'Saved copy on this device ({$a})';
$string['js_savedcopyhelp'] = 'This is what you had typed earlier on this device. Copy what you need back into your answer.';
$string['js_close'] = 'Close';
$string['js_bannerstart'] = 'This exam is monitored and should be taken in fullscreen. Your supervisor can see you are not in fullscreen.';
$string['js_bannerrecorded'] = 'This is being recorded.';

// In-browser checking.
$string['browsercheck'] = 'Run "Check" in the student\'s browser';
$string['browsercheck_help'] = 'For CodeRunner Python (python3_ftds) and SQL (sql_AdventureWorksLT2019) questions, the Check button is replaced by "Run examples", which runs the student\'s code against the example tests on the student\'s own computer (Python and SQLite in the browser). Hidden tests never leave the server: each answer is graded once on the server when the attempt is submitted. Other question types keep the normal Check button.';
$string['js_runexamples'] = 'Check';
$string['js_running'] = 'Running…';
$string['js_loadingpython'] = 'Starting Python in your browser (first time only, about 10 seconds)…';
$string['js_examplespassed'] = '{$a->passed} of {$a->total} examples passed.';
$string['js_hiddennote'] = 'Only the examples run here. Your answer is graded on the server with more tests when you submit.';
$string['js_test'] = 'Test';
$string['js_expected'] = 'Expected';
$string['js_got'] = 'Got';
$string['js_timeout'] = 'Time limit exceeded ({$a} s): check for an infinite loop.';
$string['js_runnerfailed'] = 'The in-browser runner could not start: {$a}. Reload the page; if it persists, tell your supervisor.';
