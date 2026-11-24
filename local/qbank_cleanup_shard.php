<?php
// Delete unused duplicate questions from bloated categories via the Moodle API.
// usage: php qbank_cleanup.php <catid,catid,...> [--limit=N] [--apply]
// Keeps: any question whose bank entry is in a quiz slot (question_references), any question with attempts,
// any entry referenced by a random-question filter, and one copy per distinct stamp (oldest id) when none is kept.
define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->libdir . '/questionlib.php');
$cats = array_map('intval', explode(',', $argv[1] ?? ''));
$limit = 0; $apply = false; $shard = null; $reverse = false;
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--limit=(\d+)$/', $a, $m)) { $limit = (int)$m[1]; }
    if ($a === "--apply") { $apply = true; }
    if (preg_match("/^--shard=(\d+)\/(\d+)$/", $a, $m)) { $shard = [(int)$m[1], (int)$m[2]]; }
    if ($a === "--reverse") { $reverse = true; }
}
if (!$cats || !$cats[0]) { fwrite(STDERR, "need category ids\n"); exit(2); }
[$in, $p] = $DB->get_in_or_equal($cats);
$rows = $DB->get_records_sql("
    SELECT q.id, q.stamp, be.id AS beid, be.questioncategoryid AS cat,
           (SELECT COUNT(1) FROM {question_references} r WHERE r.questionbankentryid = be.id) AS inslot,
           (SELECT COUNT(1) FROM {question_attempts} qa WHERE qa.questionid = q.id) AS attempted
      FROM {question} q
      JOIN {question_versions} v ON v.questionid = q.id
      JOIN {question_bank_entries} be ON be.id = v.questionbankentryid
     WHERE be.questioncategoryid $in AND q.parent = 0
  ORDER BY q.id", $p);
$randomcats = [];
foreach ($DB->get_records_select('question_set_references', "filtercondition IS NOT NULL", null, '', 'id, filtercondition') as $r) {
    $fc = json_decode($r->filtercondition, true);
    $c = $fc['questioncategoryid'] ?? ($fc['filter']['category']['values'][0] ?? null);
    if ($c) { $randomcats[(int)$c] = true; }
}
$keepstamp = []; $keep = 0; $del = [];
foreach ($rows as $r) { if ($r->inslot || $r->attempted) { $keepstamp[$r->stamp] = true; } }
foreach ($rows as $r) {
    if ($r->inslot || $r->attempted || isset($randomcats[(int)$r->cat])) { $keep++; continue; }
    if (!isset($keepstamp[$r->stamp])) { $keepstamp[$r->stamp] = true; $keep++; continue; }
    $del[] = (int)$r->id;
}
echo json_encode(['total' => count($rows), 'keep' => $keep, 'delete' => count($del),
                  'random_cats_hit' => array_values(array_intersect($cats, array_keys($randomcats)))]) . "\n";
if (!$apply) { exit(0); }
if ($shard) { $del = array_values(array_filter($del, fn($i) => $i % $shard[1] === $shard[0])); }
if ($reverse) { $del = array_reverse($del); }
if ($limit) { $del = array_slice($del, 0, $limit); }
$t0 = microtime(true); $n = 0;
foreach ($del as $id) {
    question_delete_question($id);
    $n++;
    if ($n % 500 === 0) { printf("progress %d/%d %.1fs\n", $n, count($del), microtime(true) - $t0); }
}
printf("done %d in %.1fs\n", $n, microtime(true) - $t0);
