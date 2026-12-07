<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->libdir . '/resourcelib.php');

/**
 * Course materials for the teacher assistant: list a course's sections and activities, copy
 * activities/resources (slides, tutorials, quizzes with their questions, folders, pages...) from
 * another course, and add files the teacher uploaded as File/Folder resources.
 *
 * Copies are Moodle's own activity backup/restore in import mode (no student data), the same
 * mechanism as "Duplicate" and course Import, except quizzes (quiz_copier: a quiz backup would carry
 * whole shared question banks). Copied items land in the target section with the
 * same name as their source section, or in a new section with that name placed before the exam
 * sections. An item already in the target (same type and name) is skipped, except an empty quiz
 * shell without attempts, which is replaced so it keeps its place.
 */
class course_content {

    public const MAX_ITEMS = 60;
    public const MAX_FILES = 30;
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;
    /** Announcements forums are per course; copying one would duplicate the news forum. */
    private const NEVER_COPY = ['forum' => '/^(announcements|news forum|thông báo)$/iu'];

    /** Sections with their activities, for listing and for choosing what to copy. */
    public static function outline(int $courseid): array {
        global $DB;
        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);
        $slots = $DB->get_records_sql_menu("SELECT q.id, COUNT(s.id) FROM {quiz} q LEFT JOIN {quiz_slots} s ON s.quizid = q.id
                                             WHERE q.course = ? GROUP BY q.id", [$courseid]);
        $quizzes = $DB->get_records('quiz', ['course' => $courseid], '', 'id, timeopen, timeclose, timelimit, attempts, grademethod');
        $gm = [1 => 'highest', 2 => 'average', 3 => 'first', 4 => 'last'];
        $fmt = fn(int $t): string => $t ? userdate($t, '%d/%m/%Y %H:%M', 'Asia/Ho_Chi_Minh') : 'none';
        $out = [];
        foreach ($modinfo->get_section_info_all() as $s) {
            $items = [];
            foreach ($modinfo->sections[$s->section] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                if ($cm->deletioninprogress) {
                    continue;
                }
                $detail = '';
                if ($cm->modname === 'quiz') {
                    $detail = (int)($slots[$cm->instance] ?? 0) . ' questions';
                    if ($q = $quizzes[$cm->instance] ?? null) {
                        $detail .= sprintf(', quiz id %d, open %s, close %s%s, attempts %s, limit %s, grade %s', $q->id,
                            $fmt((int)$q->timeopen), $fmt((int)$q->timeclose),
                            ($q->timeclose && $q->timeclose < time()) ? ' (CLOSED)' : '',
                            $q->attempts ? (string)$q->attempts : 'unlimited',
                            $q->timelimit ? ($q->timelimit / 60) . ' min' : 'none', $gm[(int)$q->grademethod] ?? '?');
                    }
                } else if (in_array($cm->modname, ['resource', 'folder'], true)) {
                    $detail = self::file_count($cm->context->id, 'mod_' . $cm->modname) . ' file(s)';
                }
                $items[] = ['cmid' => (int)$cm->id, 'modname' => $cm->modname, 'name' => $cm->name,
                    'visible' => (int)$cm->visible, 'detail' => $detail];
            }
            $out[] = ['section' => (int)$s->section, 'name' => get_section_name($course, $s),
                'visible' => (int)$s->visible, 'items' => $items];
        }
        return $out;
    }

    /**
     * What a copy would do. Nothing is written.
     *
     * @param int[] $cmids activities to copy (any section)
     * @param int[] $sections source section numbers whose activities are all copied
     * @param string $targetsection '' = section with the same name as the source section; a number = that
     *     existing section; a name = that section (created if missing)
     */
    public static function plan_copy(\stdClass $source, \stdClass $target, array $cmids, array $sections,
            string $targetsection): array {
        if ((int)$source->id === (int)$target->id) {
            throw requester::error('Source and target are the same course; use Moodle\'s Duplicate for that.');
        }
        $smod = get_fast_modinfo($source);
        $tmod = get_fast_modinfo($target);
        $warnings = [];
        $picked = [];
        foreach ($sections as $num) {
            if (!isset($smod->get_section_info_all()[(int)$num])) {
                throw requester::error("'{$source->shortname}' has no section {$num}.");
            }
            foreach ($smod->sections[(int)$num] ?? [] as $cmid) {
                $picked[$cmid] = true;
            }
        }
        foreach ($cmids as $cmid) {
            if (!isset($smod->cms[(int)$cmid])) {
                throw requester::error("Activity {$cmid} is not in '{$source->shortname}'.");
            }
            $picked[(int)$cmid] = true;
        }
        if (!$picked) {
            throw requester::error('Nothing to copy: give section numbers and/or activity ids (cmid) of the source course.');
        }
        if (count($picked) > self::MAX_ITEMS) {
            throw requester::error(count($picked) . ' items selected; at most ' . self::MAX_ITEMS . ' per copy. Copy fewer sections at a time.');
        }

        $existing = self::existing_by_name($tmod);
        $rows = [];
        // Course order (get_cms() follows sections and their sequence), so new sections are created in order.
        foreach (array_filter(array_keys($smod->get_cms()), fn($id) => isset($picked[$id])) as $cmid) {
            $cm = $smod->cms[$cmid];
            if ($cm->deletioninprogress) {
                continue;
            }
            $fromsection = $smod->get_section_info($cm->sectionnum);
            $row = ['cmid' => (int)$cm->id, 'modname' => $cm->modname, 'name' => $cm->name,
                'from' => get_section_name($source, $fromsection), 'replacecmid' => 0, 'note' => ''];
            if (isset(self::NEVER_COPY[$cm->modname]) && preg_match(self::NEVER_COPY[$cm->modname], trim($cm->name))) {
                $rows[] = ['action' => 'skip', 'to' => '', 'tonum' => -1,
                    'note' => 'every course has its own announcements forum'] + $row;
                continue;
            }
            if (!plugin_supports('mod', $cm->modname, FEATURE_BACKUP_MOODLE2)) {
                $rows[] = ['action' => 'skip', 'to' => '', 'tonum' => -1, 'note' => 'this activity type cannot be copied'] + $row;
                continue;
            }
            $key = self::name_key($cm->modname, $cm->name);
            $same = $existing[$key] ?? null;
            if ($same && !self::is_empty_quiz($same)) {
                $rows[] = ['action' => 'skip', 'to' => get_section_name($target, $tmod->get_section_info($same->sectionnum)),
                    'tonum' => (int)$same->sectionnum, 'note' => 'already in the target course'] + $row;
                continue;
            }
            if ($same) {
                $rows[] = ['action' => 'replace', 'replacecmid' => (int)$same->id,
                    'to' => get_section_name($target, $tmod->get_section_info($same->sectionnum)), 'tonum' => (int)$same->sectionnum,
                    'note' => "replaces the empty quiz there (id {$same->instance}, 0 questions)"] + $row;
                continue;
            }
            [$tonum, $toname] = self::target_section($target, $tmod, $targetsection, $fromsection->section,
                get_section_name($source, $fromsection));
            $rows[] = ['action' => 'copy', 'to' => $toname, 'tonum' => $tonum,
                'note' => $tonum < 0 ? 'new section' : ''] + $row;
        }
        foreach ($rows as $r) {
            if ($r['action'] !== 'skip' && in_array($r['modname'], ['assign', 'lesson', 'workshop', 'forum'], true)) {
                $warnings[] = "'{$r['name']}' keeps the source course's due/open dates; check them after copying.";
            }
        }
        $counts = array_count_values(array_column($rows, 'action'));
        return ['rows' => $rows, 'counts' => $counts, 'warnings' => $warnings];
    }

    /** Run a fresh plan. Each item is its own backup/restore, so a failure leaves earlier copies in place. */
    public static function apply_copy(\stdClass $source, \stdClass $target, array $cmids, array $sections,
            string $targetsection, int $userid): array {
        $plan = self::plan_copy($source, $target, $cmids, $sections, $targetsection);
        quiz_copier::reset();
        $created = [];
        foreach ($plan['rows'] as &$row) {
            if ($row['action'] === 'skip') {
                continue;
            }
            try {
                if ($row['tonum'] < 0) {
                    $created[$row['to']] = $created[$row['to']] ?? self::create_section($target, $row['to']);
                    $row['tonum'] = $created[$row['to']];
                }
                $newcmid = $row['modname'] === 'quiz'
                    ? quiz_copier::copy($row['cmid'], $target, $row['tonum'])
                    : self::copy_cm($row['cmid'], (int)$target->id, $userid);
                self::place($target, $newcmid, $row['tonum'], $row['replacecmid']);
                if ($row['replacecmid']) {
                    course_delete_module($row['replacecmid']);
                }
                $row['newcmid'] = $newcmid;
                $row['done'] = true;
            } catch (\Throwable $e) {
                $row['done'] = false;
                $row['note'] = trim($row['note'] . '; FAILED: ' . $e->getMessage(), '; ');
            }
        }
        unset($row);
        rebuild_course_cache((int)$target->id, true);
        return $plan;
    }

    /**
     * Turn files the bot uploaded to its draft area (webservice/upload.php) into resources: one File
     * resource per file, or one Folder holding them all when $foldername is given.
     *
     * @return array{section: string, items: array}
     */
    public static function add_files(\stdClass $course, int $draftitemid, string $section, string $foldername,
            bool $visible): array {
        global $USER;
        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $files = array_values(array_filter($fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'filename', false),
            fn($f) => !$f->is_directory()));
        usort($files, fn($a, $b) => strnatcasecmp(self::title_from_filename($a->get_filename()),
            self::title_from_filename($b->get_filename())));
        if (!$files) {
            throw requester::error('No uploaded files found (draft area is empty or expired). Upload them again.');
        }
        if (count($files) > self::MAX_FILES) {
            throw requester::error(count($files) . ' files; at most ' . self::MAX_FILES . ' per call.');
        }
        $modinfo = get_fast_modinfo($course);
        [$num, $name] = self::target_section($course, $modinfo, $section, -1, $section);
        if ($num < 0) {
            $num = self::create_section($course, $name);
        }
        $items = [];
        if ($foldername !== '') {
            $info = self::add_module($course, $num, 'folder', $foldername, $visible, $draftitemid, 'files');
            $items[] = ['cmid' => $info->coursemodule, 'name' => $foldername, 'modname' => 'folder',
                'files' => implode(', ', array_map(fn($f) => $f->get_filename(), $files))];
        } else {
            foreach ($files as $f) {
                // A File resource shows its main file; give each its own draft area holding just that file.
                $itemid = file_get_unused_draft_itemid();
                $fs->create_file_from_storedfile(['contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
                    'itemid' => $itemid, 'filepath' => '/'], $f);
                $title = self::title_from_filename($f->get_filename());
                $info = self::add_module($course, $num, 'resource', $title, $visible, $itemid, 'files');
                $items[] = ['cmid' => $info->coursemodule, 'name' => $title, 'modname' => 'resource', 'files' => $f->get_filename()];
            }
        }
        $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftitemid);
        rebuild_course_cache((int)$course->id, true);
        return ['section' => $name, 'sectionnum' => $num, 'items' => $items];
    }

    /**
     * Receive one chunk of an upload (web requests here are capped at 8 MB, so the assistant sends
     * files in pieces). Chunks must arrive in order; the last one moves the file into the caller's
     * draft area $draftitemid (0 = a new one), which add_files() then turns into resources.
     *
     * @return array{draftitemid: int, size: int}
     */
    public static function store_chunk(string $uploadkey, string $filename, int $offset, string $data, bool $final,
            int $draftitemid): array {
        global $USER;
        if (!preg_match('/^[a-f0-9]{16,64}$/', $uploadkey)) {
            throw requester::error('Bad upload key.');
        }
        $filename = clean_param($filename, PARAM_FILE);
        if ($filename === '') {
            throw requester::error('Bad file name.');
        }
        $path = make_temp_directory("local_moopsext/upload/{$USER->id}/{$uploadkey}") . '/data';
        $size = $offset === 0 ? 0 : (is_file($path) ? filesize($path) : -1);
        if ($size !== $offset) {
            throw requester::error("Upload chunks out of order for {$filename} (have {$size} bytes, got offset {$offset}).");
        }
        if ($offset + strlen($data) > self::MAX_FILE_BYTES) {
            fulldelete(dirname($path));
            throw requester::error("{$filename} is larger than " . display_size(self::MAX_FILE_BYTES) . '.');
        }
        file_put_contents($path, $data, $offset === 0 ? 0 : FILE_APPEND);
        clearstatcache(true, $path);
        $size = filesize($path);
        if (!$final) {
            return ['draftitemid' => $draftitemid, 'size' => $size];
        }
        $draftitemid = $draftitemid ?: file_get_unused_draft_itemid();
        $record = ['contextid' => \context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftitemid, 'filepath' => '/', 'filename' => $filename];
        $fs = get_file_storage();
        if ($old = $fs->get_file($record['contextid'], 'user', 'draft', $draftitemid, '/', $filename)) {
            $old->delete();
        }
        $fs->create_file_from_pathname($record, $path);
        fulldelete(dirname($path));
        return ['draftitemid' => $draftitemid, 'size' => $size];
    }

    /** "Lecture_3_Python_Basics.pptx" -> "Lecture 3 Python Basics". */
    public static function title_from_filename(string $filename): string {
        $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $filename);
        $title = trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', $base)));
        return $title !== '' ? $title : $filename;
    }

    // ------------------------------------------------------------------ internals

    private static function add_module(\stdClass $course, int $sectionnum, string $modname, string $name, bool $visible,
            int $draftitemid, string $field): \stdClass {
        global $DB;
        $data = [
            'modulename' => $modname, 'module' => $DB->get_field('modules', 'id', ['name' => $modname], MUST_EXIST),
            'course' => $course->id, 'section' => $sectionnum, 'name' => $name, 'visible' => $visible ? 1 : 0,
            'visibleoncoursepage' => 1, 'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            'showdescription' => 0, $field => $draftitemid,
        ];
        $data += $modname === 'resource'
            ? ['display' => RESOURCELIB_DISPLAY_AUTO, 'printintro' => 0, 'showsize' => 1, 'showtype' => 1, 'filterfiles' => 0]
            : ['display' => 0, 'showexpanded' => 1, 'showdownloadfolder' => 1, 'forcedownload' => 1];
        return add_moduleinfo((object)$data, $course);
    }

    private static function copy_cm(int $cmid, int $targetcourseid, int $userid): int {
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $cmid, \backup::FORMAT_MOODLE, \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT, $userid);
        $backupid = $bc->get_backupid();
        $basepath = $bc->get_plan()->get_basepath();
        $bc->execute_plan();
        $bc->destroy();
        $rc = new \restore_controller($backupid, $targetcourseid, \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $userid,
            \backup::TARGET_CURRENT_ADDING);
        try {
            if (!$rc->execute_precheck()) {
                $errors = $rc->get_precheck_results()['errors'] ?? [];
                if ($errors) {
                    throw requester::error('Copy precheck failed: ' . implode('; ', $errors));
                }
            }
            $rc->execute_plan();
            $newcmid = 0;
            foreach ($rc->get_plan()->get_tasks() as $task) {
                if ($task instanceof \restore_activity_task) {
                    $newcmid = (int)$task->get_moduleid();
                }
            }
        } finally {
            $rc->destroy();
            fulldelete($basepath);
        }
        if (!$newcmid) {
            throw requester::error('The copy produced no activity.');
        }
        return $newcmid;
    }

    /** Move the copy into its section (in place of the item it replaces); quizzes open with their section. */
    private static function place(\stdClass $course, int $newcmid, int $sectionnum, int $beforecmid): void {
        global $DB;
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => $sectionnum], '*', MUST_EXIST);
        $before = $beforecmid ? get_coursemodule_from_id('', $beforecmid, $course->id, false, MUST_EXIST) : null;
        moveto_module(get_coursemodule_from_id('', $newcmid, $course->id, false, MUST_EXIST), $section, $before);
        $cm = get_coursemodule_from_id('', $newcmid, $course->id, false, MUST_EXIST);
        if ($cm->modname === 'quiz') {
            // The source course's session dates mean nothing here; the section's own release date applies.
            $DB->update_record('quiz', (object)['id' => $cm->instance, 'timeopen' => 0, 'timeclose' => 0]);
            quiz_update_events($DB->get_record('quiz', ['id' => $cm->instance]));
        }
    }

    /** [section number, section name]; number -1 = a new section to create with that name. */
    private static function target_section(\stdClass $course, \course_modinfo $modinfo, string $wanted, int $fromnum,
            string $fromname): array {
        $wanted = trim($wanted);
        $all = $modinfo->get_section_info_all();
        if ($wanted !== '' && ctype_digit($wanted)) {
            if (!isset($all[(int)$wanted])) {
                throw requester::error("'{$course->shortname}' has no section {$wanted}.");
            }
            return [(int)$wanted, get_section_name($course, $all[(int)$wanted])];
        }
        $name = $wanted !== '' ? $wanted : $fromname;
        $key = self::norm($name);
        foreach ($all as $s) {
            if (self::norm(get_section_name($course, $s)) === $key) {
                return [(int)$s->section, get_section_name($course, $s)];
            }
        }
        if ($wanted === '' && $fromnum === 0) {
            return [0, get_section_name($course, $all[0])];
        }
        if ($name === '') {
            throw requester::error('Say which section the files go to (number or name).');
        }
        return [-1, $name];
    }

    /** New named section, placed before the first Midterm/Final section so lectures stay ahead of exams. */
    private static function create_section(\stdClass $course, string $name): int {
        global $DB;
        $position = 0;
        foreach ($DB->get_records('course_sections', ['course' => $course->id], 'section', 'section, name') as $s) {
            if ($s->section > 0 && section_rules::classify((string)$s->name) === section_rules::EXAM) {
                $position = (int)$s->section;
                break;
            }
        }
        $section = course_create_section($course, $position);
        // $name comes from get_section_name(), which is HTML-escaped ("&" -> "&amp;"); store the raw text.
        course_update_section($course, $section, ['name' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')]);
        return (int)$section->section;
    }

    /** name key => cm_info of the target's activities (first one wins). */
    private static function existing_by_name(\course_modinfo $modinfo): array {
        $out = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->deletioninprogress) {
                $out[self::name_key($cm->modname, $cm->name)] = $out[self::name_key($cm->modname, $cm->name)] ?? $cm;
            }
        }
        return $out;
    }

    private static function is_empty_quiz(\cm_info $cm): bool {
        global $DB;
        return $cm->modname === 'quiz'
            && !$DB->record_exists('quiz_slots', ['quizid' => $cm->instance])
            && !$DB->record_exists('quiz_attempts', ['quiz' => $cm->instance, 'preview' => 0]);
    }

    private static function name_key(string $modname, string $name): string {
        return $modname . '|' . self::norm($name);
    }

    private static function norm(string $s): string {
        return \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES))));
    }

    private static function file_count(int $contextid, string $component): int {
        global $DB;
        return $DB->count_records_select('files', "contextid = ? AND component = ? AND filearea = 'content' AND filename <> '.'",
            [$contextid, $component]);
    }
}
