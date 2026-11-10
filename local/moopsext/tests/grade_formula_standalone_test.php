<?php
// Standalone tests for \local_moopsext\local\grade_formula. Run: php tests/grade_formula_standalone_test.php

require_once(__DIR__ . '/../classes/local/grade_formula.php');

use local_moopsext\local\grade_formula;

$failures = 0;
$passes = 0;

function check(bool $cond, string $msg): void {
    global $failures, $passes;
    $cond ? $passes++ : $failures++;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

// One student's grades, already on a 0..10 scale; null = no grade.
$grades = [
    'Quiz 1 - Introduction' => 10.0, 'Quiz 2 - Data' => 8.0, 'Quiz 3 - Functions' => null, 'Quiz 4 - Pandas' => 6.0,
    'Midterm Real Test' => 7.5, 'Final Exam' => 9.0, 'Final Exam - Coding' => 8.0, 'Project' => null,
];
$lookup = function(string $pattern) use ($grades): array {
    $re = '/^' . str_replace('\*', '.*', preg_quote(mb_strtolower($pattern), '/')) . '$/u';
    $out = [];
    foreach ($grades as $name => $v) {
        if (preg_match($re, mb_strtolower($name))) {
            $out[$name] = $v;
        }
    }
    return $out;
};
$ev = function(string $f) use ($lookup) {
    return (new grade_formula($lookup))->evaluate($f);
};
$near = fn($a, $b) => abs($a - $b) < 1e-9;

check($near($ev('[Final Exam]'), 9.0), 'single item');
check($near($ev('[final exam]'), 9.0), 'case-insensitive');
check($near($ev('avg([Quiz *])'), 6.0), 'avg counts missing as 0: (10+8+0+6)/4');
check($near($ev('avgdone([Quiz *])'), 8.0), 'avgdone ignores missing: (10+8+6)/3');
check($near($ev('count([Quiz *]) / 4 * 10'), 7.5), 'completion-based CC: 3 of 4 attempted');
check($near($ev('0.2*[Final Exam] + 0.8*[Final Exam - Coding]'), 8.2), 'weighted final');
check($near($ev('0,3*[Final Exam] + 0,7*[Project]'), 2.7), 'comma decimals + missing project = 0');
check($near($ev('min(10, [Final Exam] + 2)'), 10.0), 'cap at 10');
check($near($ev('max([Quiz 1 - Introduction], [Quiz 2 - Data])'), 10.0), 'max of scalars');
check($near($ev('round(2.345, 2)'), 2.35) || $near($ev('round(2.345, 2)'), 2.34), 'round');
check($near($ev('-(2) + 12'), 10.0), 'unary minus and parens');
check($near($ev('10'), 10.0), 'constant (e.g. everyone gets full CC)');
check($near($ev('5 / 0'), 0.0), 'division by zero gives 0');

$f = new grade_formula($lookup);
$f->evaluate('0.3*[Final Exam] + 0.7*[Project]');
check(isset($f->missing['Project']), 'missing single item is reported');
check(isset($f->used['Final Exam'], $f->used['Project']), 'used items are reported');

$f = new grade_formula($lookup);
$f->evaluate('max([Quiz *])');
check(isset($f->missing['Quiz 3 - Functions']), 'missing inside max() is reported');
$f = new grade_formula($lookup);
$f->evaluate('avgdone([Quiz *]) + count([Quiz *])');
check(!$f->missing, 'avgdone/count do not report missing');

foreach (['[Nope]', '[Quiz *] + 1', 'avg([Quiz *]', 'foo(1)', '2 +', '1 ; drop', '[Final Exam] [Project]'] as $bad) {
    try {
        $ev($bad);
        check(false, "should reject: {$bad}");
    } catch (\InvalidArgumentException $e) {
        check(true, $bad);
    }
}

echo "{$passes} passed, {$failures} failed\n";
exit($failures ? 1 : 0);
