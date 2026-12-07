<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

/**
 * Copy a quiz into another course without Moodle backup/restore. An activity backup carries the
 * WHOLE question bank of every context the quiz draws from; for quizzes using the shared FTDS
 * course-category bank that is thousands of questions (minutes, and a bank-sized duplicate when
 * the restore cannot match them). Here the quiz settings and slots are cloned and each question
 * reference is kept when the target course can see that bank (system / course-category banks
 * above it). Questions private to another course or quiz are copied ONCE, through Moodle XML, into
 * the nearest course-category bank above both courses ("Shared from <course>: <category>") and
 * recorded in local_moopsext_qshare; every later copy to any course under that category reuses
 * them, so copying the same quiz into many classes does not grow the question bank. A source
 * question edited since (newer version) is shared again on the next copy.
 */
class quiz_copier {

    private const SHARE_TABLE = 'local_moopsext_qshare';

    /** Source category id => shared category id, for this run. */
    private static array $catmap = [];

    public static function reset(): void {
        self::$catmap = [];
    }

    /** @return int new cmid, in section $sectionnum of $target, hidden dates (timeopen/timeclose = 0) */
    public static function copy(int $cmid, \stdClass $target, int $sectionnum): int {
        global $DB;
        $cm = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $srcctx = \context_module::instance($cm->id);
        $targetctx = \context_course::instance($target->id);
        $visible = array_flip($targetctx->get_parent_context_ids(true));
        $sharectx = self::share_context(\context_course::instance($cm->course), $targetctx);
        $source = get_course($cm->course);

        $transaction = $DB->start_delegated_transaction();
        try {
            $new = clone $quiz;
            unset($new->id);
            $new->course = $target->id;
            $new->timeopen = 0;
            $new->timeclose = 0;
            $new->timecreated = $new->timemodified = time();
            $new->id = $DB->insert_record('quiz', $new);

            $newcm = (object)['course' => $target->id, 'module' => $cm->module, 'instance' => $new->id, 'section' => $sectionnum,
                'idnumber' => '', 'added' => time()];
            foreach (['visible', 'visibleoncoursepage', 'showdescription', 'groupmode', 'completion', 'completionview',
                    'completionpassgrade', 'completiongradeitemnumber', 'downloadcontent'] as $f) {
                if (property_exists($cm, $f)) {
                    $newcm->$f = $cm->$f;
                }
            }
            $newcm->id = add_course_module($newcm);
            course_add_cm_to_section($target, $newcm->id, $sectionnum);
            $ctx = \context_module::instance($newcm->id);
            self::copy_files($srcctx->id, $ctx->id, 'intro', [0 => 0]);

            foreach ($DB->get_records('quiz_sections', ['quizid' => $quiz->id], 'firstslot') as $s) {
                unset($s->id);
                $s->quizid = $new->id;
                $DB->insert_record('quiz_sections', $s);
            }
            $feedbackmap = [];
            foreach ($DB->get_records('quiz_feedback', ['quizid' => $quiz->id], 'id') as $f) {
                $old = $f->id;
                unset($f->id);
                $f->quizid = $new->id;
                $feedbackmap[$old] = $DB->insert_record('quiz_feedback', $f);
            }
            self::copy_files($srcctx->id, $ctx->id, 'feedback', $feedbackmap);
            $gradeitemmap = [];
            foreach ($DB->get_records('quiz_grade_items', ['quizid' => $quiz->id], 'sortorder') as $g) {
                $old = $g->id;
                unset($g->id);
                $g->quizid = $new->id;
                $gradeitemmap[$old] = $DB->insert_record('quiz_grade_items', $g);
            }

            foreach ($DB->get_records('quiz_slots', ['quizid' => $quiz->id], 'slot') as $slot) {
                $oldslot = $slot->id;
                unset($slot->id);
                $slot->quizid = $new->id;
                $slot->quizgradeitemid = $slot->quizgradeitemid ? ($gradeitemmap[$slot->quizgradeitemid] ?? null) : null;
                $slot->id = $DB->insert_record('quiz_slots', $slot);
                $where = ['component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $oldslot];
                if ($ref = $DB->get_record('question_references', $where)) {
                    [$entryid, $copied] = self::entry_for($ref, $visible, $source, $sharectx);
                    $DB->insert_record('question_references', (object)['usingcontextid' => $ctx->id, 'component' => 'mod_quiz',
                        'questionarea' => 'slot', 'itemid' => $slot->id, 'questionbankentryid' => $entryid,
                        'version' => $copied ? null : $ref->version]);
                }
                if ($set = $DB->get_record('question_set_references', $where)) {
                    $DB->insert_record('question_set_references', self::set_for($set, $visible, $source, $sharectx, $ctx->id,
                        (int)$newcm->id, (int)$slot->id, $target));
                }
            }

            if ($seb = $DB->get_record('quizaccess_seb_quizsettings', ['quizid' => $quiz->id])) {
                unset($seb->id);
                $seb->quizid = $new->id;
                $seb->cmid = $newcm->id;
                $seb->usermodified = get_admin()->id;
                $seb->timecreated = $seb->timemodified = time();
                $DB->insert_record('quizaccess_seb_quizsettings', $seb);
            }
            // Browser exam (quizaccess_examlock) travels with the quiz.
            if ($DB->get_manager()->table_exists('quizaccess_examlock')
                    && ($lock = $DB->get_record('quizaccess_examlock', ['quizid' => $quiz->id]))) {
                unset($lock->id);
                $lock->quizid = $new->id;
                $DB->insert_record('quizaccess_examlock', $lock);
            }

            $new = $DB->get_record('quiz', ['id' => $new->id], '*', MUST_EXIST);
            $new->cmidnumber = '';
            quiz_grade_item_update($new);
            quiz_update_events($new);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            self::$catmap = [];
            $transaction->rollback($e);
        }
        rebuild_course_cache($target->id, true);
        \core\event\course_module_created::create_from_cm(get_coursemodule_from_id('quiz', $newcm->id))->trigger();
        return (int)$newcm->id;
    }

    /** Nearest course-category bank above both courses (else above the target), else the target course itself. */
    private static function share_context(\context $sourcectx, \context $targetctx): \context {
        $sourceparents = array_flip($sourcectx->get_parent_context_ids());
        $fallback = null;
        foreach ($targetctx->get_parent_contexts() as $ctx) {
            if ($ctx->contextlevel != CONTEXT_COURSECAT) {
                continue;
            }
            $fallback = $fallback ?? $ctx;
            if (isset($sourceparents[$ctx->id])) {
                return $ctx;
            }
        }
        return $fallback ?? $targetctx;
    }

    /** [entry id to reference, whether it is a shared copy]. */
    private static function entry_for(\stdClass $ref, array $visible, \stdClass $source, \context $sharectx): array {
        global $DB;
        $entry = $DB->get_record('question_bank_entries', ['id' => $ref->questionbankentryid], '*', MUST_EXIST);
        $cat = $DB->get_record('question_categories', ['id' => $entry->questioncategoryid], '*', MUST_EXIST);
        if (isset($visible[$cat->contextid])) {
            return [(int)$entry->id, false];
        }
        $version = $ref->version ?: (int)$DB->get_field('question_versions', 'MAX(version)', ['questionbankentryid' => $entry->id]);
        $key = ['kind' => 'entry', 'sourceid' => $entry->id, 'contextid' => $sharectx->id];
        $share = $DB->get_record(self::SHARE_TABLE, $key);
        if ($share && (int)$share->sourceversion === (int)$version
                && $DB->record_exists('question_bank_entries', ['id' => $share->sharedid])) {
            return [(int)$share->sharedid, true];
        }
        $qid = $DB->get_field('question_versions', 'questionid', ['questionbankentryid' => $entry->id, 'version' => $version],
            MUST_EXIST);
        $new = self::import_questions([(int)$qid], self::share_category($cat, $source, $sharectx), $source);
        if (!$new) {
            throw requester::error("Could not copy question {$qid} (hidden or not exportable).");
        }
        self::remember($share ?: null, $key + ['sourceversion' => $version, 'sharedid' => reset($new)]);
        return [reset($new), true];
    }

    /** New question_set_references row; a random slot over a private category draws from its shared copy. */
    private static function set_for(\stdClass $set, array $visible, \stdClass $source, \context $sharectx, int $usingctx,
            int $newcmid, int $slotid, \stdClass $target): \stdClass {
        global $DB;
        $filter = json_decode($set->filtercondition, true) ?: [];
        $catid = (int)($filter['filter']['category']['values'][0] ?? 0);
        $contextid = (int)$set->questionscontextid;
        if ($catid && !isset($visible[$contextid])) {
            $key = ['kind' => 'category', 'sourceid' => $catid, 'contextid' => $sharectx->id];
            $share = $DB->get_record(self::SHARE_TABLE, $key);
            if (!$share || !$DB->record_exists('question_categories', ['id' => $share->sharedid])) {
                $cat = $DB->get_record('question_categories', ['id' => $catid], '*', MUST_EXIST);
                $shared = self::share_category($cat, $source, $sharectx, true);
                $qids = $DB->get_fieldset_sql("SELECT qv.questionid FROM {question_bank_entries} qbe
                    JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
                    JOIN (SELECT questionbankentryid, MAX(version) AS v FROM {question_versions} GROUP BY questionbankentryid) lv
                         ON lv.questionbankentryid = qbe.id AND lv.v = qv.version
                    JOIN {question} q ON q.id = qv.questionid
                   WHERE qbe.questioncategoryid = ? AND q.parent = 0 AND qv.status = 'ready' ORDER BY q.id", [$catid]);
                self::import_questions(array_map('intval', $qids), $shared, $source);
                self::remember($share ?: null, $key + ['sourceversion' => 0, 'sharedid' => (int)$shared->id]);
                $share = (object)['sharedid' => $shared->id];
            }
            $catid = (int)$share->sharedid;
            $contextid = $sharectx->id;
            $filter['filter']['category']['values'] = [(string)$catid];
            $filter['cat'] = "{$catid},{$contextid}";
        }
        $filter['cmid'] = $newcmid;
        $filter['courseid'] = (int)$target->id;
        return (object)['usingcontextid' => $usingctx, 'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slotid,
            'questionscontextid' => $contextid, 'filtercondition' => json_encode($filter)];
    }

    private static function remember(?\stdClass $existing, array $fields): void {
        global $DB;
        if ($existing) {
            $DB->update_record(self::SHARE_TABLE, (object)(['id' => $existing->id, 'timecreated' => time()] + $fields));
        } else {
            $DB->insert_record(self::SHARE_TABLE, (object)($fields + ['timecreated' => time()]));
        }
    }

    /**
     * "Shared from <source course>: <category>" in the shared bank. $own = a category of its own for one
     * random-slot source category (its contents are the draw pool), else one per source category.
     */
    private static function share_category(\stdClass $srccat, \stdClass $source, \context $sharectx, bool $own = false): \stdClass {
        global $DB;
        if (!$own && isset(self::$catmap[$srccat->id])) {
            return $DB->get_record('question_categories', ['id' => self::$catmap[$srccat->id]], '*', MUST_EXIST);
        }
        $default = question_make_default_categories([$sharectx]);
        $label = $srccat->name === 'top' || str_starts_with($srccat->name, 'Default for ') ? 'questions' : $srccat->name;
        $name = \core_text::substr("Shared from {$source->shortname}: {$label}", 0, 255);
        $cat = $own ? null : $DB->get_record('question_categories', ['contextid' => $sharectx->id, 'parent' => $default->id,
            'name' => $name], '*', IGNORE_MULTIPLE);
        if (!$cat) {
            $cat = (object)['name' => $name, 'contextid' => $sharectx->id, 'info' => (string)$srccat->info,
                'infoformat' => (int)$srccat->infoformat, 'stamp' => make_unique_id_code(), 'parent' => $default->id,
                'sortorder' => 999, 'idnumber' => null];
            $cat->id = $DB->insert_record('question_categories', $cat);
        }
        if (!$own) {
            self::$catmap[$srccat->id] = (int)$cat->id;
        }
        return $cat;
    }

    /**
     * Copy questions into $category with Moodle XML (export, then import). Hidden and random
     * questions are not exported. @return int[] new question bank entry ids, in input order
     */
    private static function import_questions(array $questionids, \stdClass $category, \stdClass $target): array {
        global $DB;
        $questions = [];
        foreach ($questionids as $qid) {
            $data = clone \question_bank::load_question_data($qid);
            if ($data->qtype !== 'random' && $data->status !== \core_question\local\bank\question_version_status::QUESTION_STATUS_HIDDEN) {
                $questions[] = $data;
            }
        }
        if (!$questions) {
            return [];
        }
        $export = new \qformat_xml();
        $export->setQuestions($questions);
        $export->setCourse($target);
        $export->setCattofile(false);
        $export->setContexttofile(false);
        $xml = $export->exportprocess(false);

        $path = make_request_directory() . '/copy.xml';
        file_put_contents($path, $xml);
        $import = new \qformat_xml();
        $import->setCategory($category);
        $import->setContexts([\context::instance_by_id($category->contextid)]);
        $import->setCourse($target);
        $import->setFilename($path);
        $import->setRealfilename('copy.xml');
        $import->setMatchgrades('nearest');
        $import->setCatfromfile(false);
        $import->setContextfromfile(false);
        $import->setStoponerror(true);
        ob_start();
        try {
            $ok = $import->importpreprocess() && $import->importprocess() && $import->importpostprocess();
        } finally {
            $output = ob_get_clean();
        }
        if (!$ok || count($import->questionids) !== count($questions)) {
            throw requester::error('Copying questions failed: ' . trim(strip_tags((string)$output)));
        }
        return array_map(fn($id) => (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $id],
            MUST_EXIST), $import->questionids);
    }

    private static function copy_files(int $fromctx, int $toctx, string $area, array $itemmap): void {
        $fs = get_file_storage();
        foreach ($itemmap as $old => $new) {
            foreach ($fs->get_area_files($fromctx, 'mod_quiz', $area, $old, 'id', false) as $f) {
                $fs->create_file_from_storedfile(['contextid' => $toctx, 'itemid' => $new], $f);
            }
        }
    }
}
