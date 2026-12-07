<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_description;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Generic Moodle web-service access for the teacher assistant, limited to the teacher's own courses.
 *
 * Three layers: (1) only course-level components are callable (ALLOW minus DENY); (2) every course,
 * module, context, section, group, enrolment, user and activity id found in the arguments must resolve
 * into a course where the teacher holds editingteacher/manager (site-admin status does NOT widen this);
 * (3) the call runs AS the teacher, so Moodle's own capability checks apply. Site admins would pass
 * every capability check, so for them an id key we cannot resolve is refused instead of trusted.
 */
class course_scope {

    const ALLOW = ['core_course_', 'core_enrol_', 'enrol_manual_', 'enrol_self_', 'enrol_guest_', 'core_group_',
        'core_grades_', 'gradereport_', 'gradingform_', 'core_completion_', 'core_calendar_', 'core_question_',
        'qbank_', 'mod_', 'core_notes_', 'core_role_assign_roles', 'core_role_unassign_roles',
        'core_files_get_files', 'core_user_get_course_user_profiles', 'report_'];
    const DENY = ['core_course_create_courses', 'core_course_delete_courses', 'core_course_duplicate_course',
        'core_course_create_categories', 'core_course_update_categories', 'core_course_delete_categories',
        'core_course_get_courses', 'core_course_get_courses_by_field', 'core_course_search_courses',
        'core_enrol_get_users_courses', 'core_course_get_recent_courses', 'core_course_get_enrolled_courses_by_timeline_classification',
        'core_calendar_get_calendar_events', 'core_calendar_get_action_events_by_timesort', 'core_course_get_user_navigation_options',
        'core_course_get_user_administration_options'];
    /** Id keys that never point at course data. */
    const HARMLESS = ['roleid', 'itemid', 'draftitemid', 'itemnumber', 'attemptnumber', 'timezone', 'lang',
        'sortorder', 'page', 'perpage', 'limitfrom', 'limitnum'];
    /** Per-function meaning of a bare "id" (anywhere else a bare id is unverifiable). */
    const ID_MEANS = ['core_course_update_courses' => 'course', 'core_course_edit_module' => 'cm',
        'core_course_edit_section' => 'section', 'core_group_update_groups' => 'group',
        'core_course_get_course_module' => 'cm'];

    /** Course ids where the user holds editingteacher or manager (course level, or manager above it). */
    public static function courses(int $userid): array {
        global $DB;
        $direct = $DB->get_fieldset_sql("
            SELECT DISTINCT ctx.instanceid FROM {role_assignments} ra
              JOIN {role} r ON r.id = ra.roleid AND r.shortname IN ('editingteacher', 'manager')
              JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = ?
             WHERE ra.userid = ?", [CONTEXT_COURSE, $userid]);
        $catpaths = $DB->get_fieldset_sql("
            SELECT ctx.path FROM {role_assignments} ra
              JOIN {role} r ON r.id = ra.roleid AND r.shortname = 'manager'
              JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = ?
             WHERE ra.userid = ?", [CONTEXT_COURSECAT, $userid]);
        $ids = array_map('intval', $direct);
        foreach ($catpaths as $path) {
            $ids = array_merge($ids, array_map('intval', $DB->get_fieldset_sql(
                "SELECT instanceid FROM {context} WHERE contextlevel = ? AND path LIKE ?", [CONTEXT_COURSE, $path . '/%'])));
        }
        return array_values(array_diff(array_unique($ids), [SITEID]));
    }

    /**
     * Site admins listed in local_moopsext/fullaccessemails: every function, every course, no id guard
     * (writes still need the teacher's confirmation).
     */
    public static function full_access(\stdClass $user): bool {
        $list = array_filter(array_map(fn($e) => \core_text::strtolower(trim($e)),
            explode(',', (string)get_config('local_moopsext', 'fullaccessemails'))));
        return is_siteadmin($user->id) && in_array(\core_text::strtolower(trim((string)$user->email)), $list, true);
    }

    public static function allowed(string $function, bool $full = false): bool {
        if (str_starts_with($function, 'local_moopsext_')) {
            return false;   // Dedicated assistant tools exist; also prevents call_function recursion.
        }
        if ($full) {
            return true;
        }
        if (in_array($function, self::DENY, true)) {
            return false;
        }
        foreach (self::ALLOW as $prefix) {
            if (str_starts_with($function, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** All allowed functions: name => [description, type], from each component's db/services.php. */
    public static function catalogue(bool $full = false): array {
        global $DB, $CFG;
        $rows = $DB->get_records('external_functions', null, 'name', 'name, component');
        $bycomp = [];
        foreach ($rows as $r) {
            if (self::allowed($r->name, $full)) {
                $bycomp[$r->component][] = $r->name;
            }
        }
        $out = [];
        foreach ($bycomp as $component => $names) {
            $dir = $component === 'moodle' ? $CFG->libdir : \core_component::get_component_directory($component);
            $functions = [];
            if ($dir && is_readable("{$dir}/db/services.php")) {
                include("{$dir}/db/services.php");
            }
            foreach ($names as $n) {
                $out[$n] = [(string)($functions[$n]['description'] ?? ''), (string)($functions[$n]['type'] ?? 'read')];
            }
        }
        ksort($out);
        return $out;
    }

    /** Best matches for a free-text query (words matched against name + description). */
    public static function search(string $query, int $limit, bool $full = false): array {
        $cat = self::catalogue($full);
        $q = trim(\core_text::strtolower($query));
        if (isset($cat[$q])) {
            return [self::describe($q, $cat[$q], true)];
        }
        // Crude stemming so "grades"/"attempts" also hit get_user_best_grade / attempt functions.
        $words = array_map(fn($w) => strlen($w) > 3 ? preg_replace('/(es|s)$/', '', $w) : $w,
            array_filter(preg_split('/[\s_,]+/', $q), fn($w) => strlen($w) > 1));
        $scored = [];
        foreach ($cat as $name => [$desc, $type]) {
            $hay = \core_text::strtolower($desc);
            if (str_contains($hay, 'deprecated')) {
                continue;
            }
            $score = 0;
            $hits = 0;
            foreach ($words as $w) {
                $s = (str_contains($name, $w) ? 3 : 0) + (str_contains($hay, $w) ? 1 : 0);
                $score += $s;
                $hits += $s > 0 ? 1 : 0;
            }
            if ($score > 0) {
                $scored[$name] = $score + ($hits === count($words) ? 5 : 0) - strlen($name) / 100;
            }
        }
        arsort($scored);
        $out = [];
        foreach (array_slice(array_keys($scored), 0, $limit) as $name) {
            $out[] = self::describe($name, $cat[$name], false);
        }
        return $out;
    }

    private static function describe(string $name, array $meta, bool $full): array {
        try {
            $info = external_api::external_function_info($name);
            $params = self::signature($info->parameters_desc, $full, 0);
            $returns = $full && $info->returns_desc ? self::signature($info->returns_desc, false, 0) : '';
        } catch (\Throwable $e) {
            $params = '(unavailable)';
            $returns = '';
        }
        return ['name' => $name, 'type' => $meta[1], 'description' => $meta[0], 'params' => $params, 'returns' => $returns];
    }

    /** Compact one-line signature, e.g. {courseid:int, options?:[{name:alpha, value:raw}]} */
    public static function signature(external_description $d, bool $withdesc, int $depth): string {
        if ($depth > 5) {
            return '…';
        }
        if ($d instanceof external_value) {
            $t = strtolower(str_replace('PARAM_', '', (string)$d->type));
            return $withdesc && $d->desc ? "{$t} /*{$d->desc}*/" : $t;
        }
        if ($d instanceof external_multiple_structure) {
            return '[' . self::signature($d->content, $withdesc, $depth + 1) . ']';
        }
        if ($d instanceof external_single_structure) {
            $parts = [];
            foreach ($d->keys as $k => $sub) {
                $opt = $sub->required == VALUE_REQUIRED ? '' : '?';
                $parts[] = $k . $opt . ':' . self::signature($sub, $withdesc, $depth + 1);
            }
            return '{' . implode(', ', $parts) . '}';
        }
        return '?';
    }

    /**
     * Throws unless every id in $args resolves into $allowed courses. Returns the course ids touched.
     * @param array $allowed course ids the teacher may act on
     */
    public static function guard(string $function, array $args, array $allowed, bool $strict): array {
        $touched = [];
        $unknown = [];
        self::walk($function, $args, $allowed, $touched, $unknown);
        if ($strict && $unknown) {
            throw requester::error('Cannot verify that ' . implode(', ', array_unique($unknown)) . " in {$function} " .
                'stays inside your courses (site-admin accounts get no exceptions here). Use a function that takes ' .
                'courseid/cmid, or do it in the Moodle web interface.');
        }
        return array_values(array_unique($touched));
    }

    private static function walk(string $fn, $node, array $allowed, array &$touched, array &$unknown): void {
        if (!is_array($node)) {
            return;
        }
        if (isset($node['contextlevel'], $node['instanceid']) && !is_array($node['instanceid'])) {
            $levels = ['system' => CONTEXT_SYSTEM, 'user' => CONTEXT_USER, 'coursecat' => CONTEXT_COURSECAT,
                'course' => CONTEXT_COURSE, 'module' => CONTEXT_MODULE, 'block' => CONTEXT_BLOCK];
            $level = is_numeric($node['contextlevel']) ? (int)$node['contextlevel'] : ($levels[$node['contextlevel']] ?? -1);
            $ctx = \context::instance_by_id(self::ctxid($level, (int)$node['instanceid']), IGNORE_MISSING);
            self::check_context($ctx ?: null, "contextlevel/instanceid", $allowed, $touched);
        }
        foreach ($node as $key => $value) {
            if (is_array($value) && !self::is_id_list($value)) {
                self::walk($fn, $value, $allowed, $touched, $unknown);
                continue;
            }
            if (!is_string($key)) {
                continue;
            }
            $k = strtolower($key);
            $ids = array_filter(array_map('intval', is_array($value) ? $value : [$value]));
            if (!$ids || !preg_match('/(^id|id|ids)$/', $k) || $k === 'instanceid' && isset($node['contextlevel'])) {
                continue;
            }
            $kind = ($k === 'id' ? (self::ID_MEANS[$fn] ?? null) : null) ?? self::kind($fn, $k);
            if ($kind === null) {
                if (!in_array($k, self::HARMLESS, true)) {
                    $unknown[] = $key;
                }
                continue;
            }
            foreach ($ids as $id) {
                foreach (self::resolve($kind, $id) as $courseid) {
                    if (!in_array($courseid, $allowed, true)) {
                        throw requester::error("{$key}={$id} belongs to a course you do not teach.");
                    }
                    $touched[] = $courseid;
                }
            }
        }
    }

    private static function is_id_list(array $v): bool {
        return $v === [] || array_is_list($v) && !array_filter($v, fn($x) => !is_scalar($x));
    }

    private static function ctxid(int $level, int $instance): int {
        global $DB;
        return (int)$DB->get_field('context', 'id', ['contextlevel' => $level, 'instanceid' => $instance]);
    }

    /** Kind of object an id key names, or null if unknown. */
    private static function kind(string $fn, string $k): ?string {
        $base = preg_replace('/ids?$/', '', $k);
        $map = ['course' => 'course', 'courses' => 'course', 'importfrom' => 'course', 'importto' => 'course',
            'cm' => 'cm', 'cmi' => 'cm', 'coursemodule' => 'cm', 'module' => 'cm', 'context' => 'context',
            'section' => 'section', 'group' => 'group', 'grouping' => 'grouping', 'user' => 'user',
            'relateduser' => 'user', 'enrol' => 'enrol', 'discussion' => 'discussion', 'post' => 'post',
            'assignment' => 'mod:assign', 'assign' => 'mod:assign', 'database' => 'mod:data', 'grade' => null];
        if (in_array($k, ['importfrom', 'importto'], true)) {
            return 'course';
        }
        if (isset($map[$base])) {
            return $map[$base];
        }
        if ($base === 'attempt' && str_starts_with($fn, 'mod_quiz_')) {
            return 'quizattempt';
        }
        if ($base === 'instance' && str_starts_with($fn, 'enrol_')) {
            return 'enrol';
        }
        if (\core_component::is_valid_plugin_name('mod', $base) && \core_component::get_component_directory('mod_' . $base)) {
            return 'mod:' . $base;
        }
        return null;
    }

    /** Course ids an object belongs to (throws if it does not exist). */
    private static function resolve(string $kind, int $id): array {
        global $DB;
        $sql = [
            'cm' => 'SELECT course FROM {course_modules} WHERE id = ?',
            'section' => 'SELECT course FROM {course_sections} WHERE id = ?',
            'group' => 'SELECT courseid FROM {groups} WHERE id = ?',
            'grouping' => 'SELECT courseid FROM {groupings} WHERE id = ?',
            'enrol' => 'SELECT courseid FROM {enrol} WHERE id = ?',
            'discussion' => 'SELECT course FROM {forum_discussions} WHERE id = ?',
            'post' => 'SELECT d.course FROM {forum_posts} p JOIN {forum_discussions} d ON d.id = p.discussion WHERE p.id = ?',
            'quizattempt' => 'SELECT q.course FROM {quiz_attempts} a JOIN {quiz} q ON q.id = a.quiz WHERE a.id = ?',
        ];
        if ($kind === 'course') {
            return [$id];
        }
        if ($kind === 'user') {
            return self::user_courses($id);
        }
        if ($kind === 'context') {
            $ctx = \context::instance_by_id($id, IGNORE_MISSING);
            $touched = [];
            self::check_context($ctx ?: null, "contextid={$id}", null, $touched);
            return $touched;
        }
        if (str_starts_with($kind, 'mod:')) {
            $table = substr($kind, 4);
            $course = $DB->get_manager()->table_exists($table) ? $DB->get_field($table, 'course', ['id' => $id]) : false;
        } else {
            $course = $DB->get_field_sql($sql[$kind], [$id]);
        }
        if (!$course) {
            throw requester::error("No {$kind} with id {$id}.");
        }
        return [(int)$course];
    }

    /** A user id is in scope if it is the teacher or someone enrolled in one of the teacher's courses. */
    private static function user_courses(int $userid): array {
        global $DB, $USER;
        if ($userid == $USER->id) {
            return [];
        }
        $ids = array_map('intval', $DB->get_fieldset_sql('SELECT DISTINCT e.courseid FROM {user_enrolments} ue
            JOIN {enrol} e ON e.id = ue.enrolid WHERE ue.userid = ?', [$userid]));
        $mine = self::$current ?? [];
        $inter = array_values(array_intersect($ids, $mine));
        if (!$inter) {
            throw requester::error("userid={$userid} is not enrolled in any course you teach.");
        }
        return [$inter[0]];
    }

    /** Set by call() so user ids can be matched against the teacher's courses. */
    private static ?array $current = null;

    private static function check_context(?\context $ctx, string $what, ?array $allowed, array &$touched): void {
        $course = $ctx ? $ctx->get_course_context(false) : false;
        if (!$course) {
            throw requester::error("{$what} is not inside a course.");
        }
        if ($allowed !== null && !in_array((int)$course->instanceid, $allowed, true)) {
            throw requester::error("{$what} belongs to a course you do not teach.");
        }
        $touched[] = (int)$course->instanceid;
    }

    /**
     * Refuse calls that cannot succeed BEFORE the teacher is asked to confirm them: Moodle's own parameter
     * validation, plus known traps. Without this a bad write is confirmed, fails, and the assistant retries
     * the same call (one confirmation dialog per retry).
     */
    public static function precheck(string $function, array $args): void {
        $info = external_api::external_function_info($function);
        try {
            external_api::validate_parameters($info->parameters_desc, $args);
        } catch (\invalid_parameter_exception $e) {
            throw requester::error("{$function}: invalid arguments ({$e->debuginfo}). Nothing was changed; fix the "
                . 'arguments (see search_moodle_functions for the signature) instead of retrying the same call.');
        }
        if ($function === 'mod_quiz_save_overrides') {
            foreach (($args['data']['overrides'] ?? []) as $i => $o) {
                $u = (int)($o['userid'] ?? 0);
                $g = (int)($o['groupid'] ?? 0);
                if (($u > 0) === ($g > 0) && empty($o['id'])) {
                    throw requester::error("mod_quiz_save_overrides: override #{$i} must name exactly one student (userid) "
                        . 'or one group (groupid). To change the open/close time or time limit of the WHOLE quiz use '
                        . 'set_quiz_timing instead. Nothing was changed.');
                }
                foreach (['timeclose', 'timelimit'] as $k) {
                    if (array_key_exists($k, $o) && $o[$k] !== null && (int)$o[$k] === 0) {
                        throw requester::error("mod_quiz_save_overrides: {$k}=0 would REMOVE the {$k} for this student/"
                            . "group. Leave {$k} out to keep the quiz's own value. Nothing was changed.");
                    }
                }
            }
        }
    }

    /**
     * Run $function as the teacher. Writes need $confirm (the assistant shows the teacher a dialog first).
     * @return array {status: preview|done, type, result (JSON), truncated}
     */
    public static function call(\stdClass $teacher, \stdClass $course, string $function, array $args, bool $confirm): array {
        global $USER;
        $function = trim($function);
        $full = self::full_access($teacher);
        if (!self::allowed($function, $full)) {
            throw requester::error("{$function} is not available to the assistant (only course-level functions). " .
                'Use search_moodle_functions to find one.');
        }
        $cat = self::catalogue($full);
        if (!isset($cat[$function])) {
            throw requester::error("Unknown function {$function}.");
        }
        $allowed = self::courses((int)$teacher->id);
        if (!$full && !in_array((int)$course->id, $allowed, true)) {
            throw requester::error("You are not an editing teacher of '{$course->fullname}'.");
        }
        self::$current = $allowed;
        $bot = $USER;
        try {
            \core\session\manager::set_user($teacher);
            if (!$full) {
                self::guard($function, $args, $allowed, is_siteadmin($teacher->id));
            }
            $type = $cat[$function][1];
            self::precheck($function, $args);
            if ($type !== 'read' && !$confirm) {
                return ['status' => 'preview', 'type' => $type, 'result' => '', 'truncated' => false];
            }
            $r = external_api::call_external_function($function, $args);
        } finally {
            \core\session\manager::set_user($bot);
            self::$current = null;
        }
        if (!empty($r['error'])) {
            $e = $r['exception'] ?? null;
            $msg = is_object($e) ? ($e->message ?? '') . (empty($e->debuginfo) ? '' : ' — ' . $e->debuginfo) : 'error';
            throw requester::error("{$function} failed: " . strip_tags($msg));
        }
        if ($type !== 'read') {
            error_log("local_moopsext api_call" . ($full ? ' FULL' : '') . " user={$teacher->id} course={$course->id} fn={$function} args=" .
                substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 2000));
        }
        $json = json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $max = 4 * 1024 * 1024;
        return ['status' => 'done', 'type' => $type, 'result' => strlen($json) > $max ? substr($json, 0, $max) : $json,
            'truncated' => strlen($json) > $max];
    }
}
