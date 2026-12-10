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

/**
 * English strings.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Run code';
$string['busy'] = 'The grader is busy. Try again in a moment.';
$string['compileerror'] = 'Compile error';
$string['custominput'] = 'Custom input';
$string['disabled'] = 'Running code is turned off on this site.';
$string['done'] = 'Finished · {$a} s on the grader';
$string['enabled'] = 'Enabled';
$string['enabled_desc'] = 'Show a Run button under CodeRunner questions during quiz attempts.';
$string['error'] = 'Could not run the code';
$string['inputhelp'] = 'Text your program reads from standard input.';
$string['keepdays'] = 'Keep run records for (days)';
$string['keepdays_desc'] = 'Records of who ran code and when are deleted after this many days. The code itself is never stored.';
$string['maxperhour'] = 'Runs per student per hour';
$string['maxperhour_desc'] = 'Most runs one student can make in any hour. 0 means no hourly limit.';
$string['memory'] = 'Memory limit exceeded';
$string['mininterval'] = 'Seconds between runs';
$string['mininterval_desc'] = 'Shortest time a student must wait between two runs.';
$string['nooutput'] = '(No output)';
$string['notcoderunner'] = 'This question cannot be run.';
$string['notgraded'] = 'Does not count as a try';
$string['notyourattempt'] = 'You can only run code in your own attempt while it is in progress.';
$string['privacy:metadata:run'] = 'One record per time a student ran code on a CodeRunner question. The code and input are not stored.';
$string['privacy:metadata:run:codebytes'] = 'Size of the code that was run';
$string['privacy:metadata:run:inputbytes'] = 'Size of the input that was given';
$string['privacy:metadata:run:language'] = 'Programming language';
$string['privacy:metadata:run:questionid'] = 'The question';
$string['privacy:metadata:run:quizattemptid'] = 'The quiz attempt';
$string['privacy:metadata:run:status'] = 'How the run ended';
$string['privacy:metadata:run:timecreated'] = 'When the code was run';
$string['privacy:metadata:run:userid'] = 'The student who ran the code';
$string['run'] = 'Run';
$string['running'] = 'Running…';
$string['runquery'] = 'Run query';
$string['runtimeerror'] = 'Runtime error';
$string['scratch'] = 'Test code';
$string['scratchhelp'] = 'Code run after your answer, for example calls to your function. It is not saved or graded.';
$string['stderr'] = 'Error output';
$string['stdout'] = 'Output';
$string['taskpurgeruns'] = 'Delete old run records';
$string['throttled'] = 'You are running too often. Try again in {$a} s.';
$string['timeout'] = 'Time limit exceeded (limit {$a} s)';
$string['toolarge'] = 'The code or input is too large to run.';
$string['truncated'] = 'The output was too long and has been cut off.';
