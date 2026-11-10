<?php
// Standalone tests for \local_moopsext\local\schedule and section classification.
// Run with plain PHP (no Moodle needed):  php tests/schedule_standalone_test.php
// Exit code 0 = all passed.

require_once(__DIR__ . '/../classes/local/schedule.php');
require_once(__DIR__ . '/../classes/local/section_rules.php');

use local_moopsext\local\schedule;
use local_moopsext\local\section_rules;

$failures = 0;
$passes = 0;

function check(bool $cond, string $msg): void {
    global $failures, $passes;
    if ($cond) {
        $passes++;
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

function throws(callable $fn, string $msg): void {
    try {
        $fn();
        check(false, "{$msg} (expected exception)");
    } catch (\InvalidArgumentException $e) {
        check(true, $msg);
    }
}

$tz = new DateTimeZone('Asia/Ho_Chi_Minh');
$fmt = fn(int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d D H:i');

// Mon 09:15 + Thu 06:45 from Mon 2026-08-10 (the 2627-HK1 GD1.1 schedule).
$s = schedule::sessions('2026-08-10', [['weekday' => 4, 'time' => '06:45'], ['weekday' => 1, 'time' => '09:15']], 4, [], $tz);
check(array_map($fmt, $s) === [
    '2026-08-10 Mon 09:15', '2026-08-13 Thu 06:45', '2026-08-17 Mon 09:15', '2026-08-20 Thu 06:45',
], 'two slots per week, chronological, slot order independent');

// Start mid-week: first session is the next matching day, not the start date.
$s = schedule::sessions('2026-08-11', [['weekday' => 1, 'time' => '9:15']], 2, [], $tz);
check(array_map($fmt, $s) === ['2026-08-17 Mon 09:15', '2026-08-24 Mon 09:15'], 'start mid-week + H:MM accepted');

// Holidays are skipped and the session is pushed to the next slot.
$s = schedule::sessions('2026-08-31', [['weekday' => 2, 'time' => '06:45'], ['weekday' => 4, 'time' => '09:15']], 3,
    ['2026-09-01'], $tz);
check(array_map($fmt, $s) === ['2026-09-03 Thu 09:15', '2026-09-08 Tue 06:45', '2026-09-10 Thu 09:15'],
    'skipdates removes National Day session');

// Two slots on the same day are ordered by time.
$s = schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '15:15'], ['weekday' => 1, 'time' => '06:45']], 2, [], $tz);
check(array_map($fmt, $s) === ['2026-08-10 Mon 06:45', '2026-08-10 Mon 15:15'], 'same-day slots ordered by time');

// Timestamps are local time (UTC+7): 2026-08-10 09:15 +07 = 02:15 UTC.
$s = schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '09:15']], 1, [], $tz);
check($s[0] === gmmktime(2, 15, 0, 8, 10, 2026), 'timestamp is in the given timezone');

// Gate = local midnight two days before the session.
check(schedule::midnight_before($s[0], 2, $tz) === gmmktime(17, 0, 0, 8, 7, 2026), 'midnight_before -2d = 2026-08-08 00:00 +07');
check(schedule::midnight_of($s[0], $tz) === gmmktime(17, 0, 0, 8, 9, 2026), 'midnight_of = 2026-08-10 00:00 +07');

// Validation.
throws(fn() => schedule::sessions('2026-08-10', [], 3, [], $tz), 'no slots rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 8, 'time' => '09:15']], 3, [], $tz), 'weekday 8 rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '25:00']], 3, [], $tz), 'bad time rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '09:15'], ['weekday' => 1, 'time' => '9:15']], 3, [], $tz),
    'duplicate slot rejected');
throws(fn() => schedule::sessions('2026-02-30', [['weekday' => 1, 'time' => '09:15']], 3, [], $tz), 'impossible date rejected');
throws(fn() => schedule::sessions('10/08/2026', [['weekday' => 1, 'time' => '09:15']], 3, [], $tz), 'non-ISO date rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '09:15']], 0, [], $tz), 'zero sessions rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '09:15']], 61, [], $tz), '61 sessions rejected');
throws(fn() => schedule::sessions('2026-08-10', [['weekday' => 1, 'time' => '09:15']], 3, ['2026-13-01'], $tz), 'bad skipdate rejected');

// Section classification (names from templates 43 and 48).
$kinds = [
    'Lecture 01 - Course Introduction' => 'lecture',
    'Lecture 12 - AI/ML Trends & Use Cases' => 'lecture',
    'Bài 3: Hàm' => 'lecture',
    'Buổi 2' => 'lecture',
    'Week 4 - Pandas' => 'lecture',
    'Coding Exercises' => 'other',
    'Midterm' => 'exam',
    'Mid-term Exam' => 'exam',
    'Final' => 'exam',
    'Final Exam' => 'exam',
    'Thi giữa kỳ' => 'exam',
    'Thi cuối kỳ' => 'exam',
    'Sample Exam' => 'other',
    'Quiz' => 'other',
    'Slides' => 'other',
    'Lectures overview' => 'other',
    '' => 'other',
];
foreach ($kinds as $name => $want) {
    $got = section_rules::classify($name);
    check($got === $want, "classify('{$name}') = {$got}, want {$want}");
}

echo "{$passes} passed, {$failures} failed\n";
exit($failures ? 1 : 0);
