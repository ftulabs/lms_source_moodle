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

namespace theme_almondb\output;

/**
 * CTAS (G2): dark/light mode toggle and announcement banner.
 *
 * All CTAS PHP logic; core_renderer.php only calls these methods (marked "// CTAS").
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ctas_ui {

    /** @var string User preference holding the chosen mode. */
    const PREF_MODE = 'theme_almondb_mode';

    // Cookies, not localStorage: Moodle's core/storagewrapper clears the whole of localStorage
    // whenever its sUserLogintime marker changes (every guest page load), which erased the
    // guest's mode and the dismissed banner and made the theme flip back on the next page.

    /** @var string Cookie holding the mode (guests, and to avoid a flash before the preference loads). */
    const STORAGE_MODE = 'ctas_theme_mode';

    /** @var string Cookie holding the id of the dismissed announcement. */
    const STORAGE_ANNOUNCE = 'ctas_announce_dismissed';

    /** @var string[] Layouts without a full navbar: no toggle there. */
    const NO_TOGGLE_LAYOUTS = ['embedded', 'popup', 'print', 'secure', 'maintenance', 'redirect', 'frametop'];

    /** @var string[] Page types that always render in light mode: quiz attempt, summary, review and question preview. */
    const LIGHT_ONLY_PAGETYPES = ['mod-quiz-attempt', 'mod-quiz-summary', 'mod-quiz-review',
        'question-bank-previewquestion-preview'];

    /**
     * Mode chosen by the current user: 'light', 'dark' or '' when nothing is stored (light).
     *
     * Exam pages always return 'light', whatever the user chose.
     *
     * @return string
     */
    public static function mode(): string {
        global $PAGE;
        if (during_initial_install()) {
            return '';
        }
        if (in_array($PAGE->pagetype, self::LIGHT_ONLY_PAGETYPES, true)) {
            return 'light';
        }
        if (!isloggedin() || isguestuser()) {
            $mode = $_COOKIE[self::STORAGE_MODE] ?? '';
            return in_array($mode, ['light', 'dark'], true) ? $mode : '';
        }
        $mode = get_user_preferences(self::PREF_MODE, '');
        return in_array($mode, ['light', 'dark'], true) ? $mode : '';
    }

    /**
     * Early <head> script: sets data-theme before paint (no flash), hides a dismissed announcement.
     *
     * @return string
     */
    public static function head_script(): string {
        $modekey = json_encode(self::STORAGE_MODE);
        $announcekey = json_encode(self::STORAGE_ANNOUNCE);
        $announceid = json_encode(self::announcement_id());
        $js = "(function(){var d=document.documentElement,m=d.getAttribute('data-theme');" .
            "function c(k){var r=document.cookie.match(new RegExp('(?:^|; )'+k+'=([^;]*)'));" .
            "return r?decodeURIComponent(r[1]):null;}" .
            "try{if(!m){m=c($modekey);}" .
            "var a=$announceid;if(a&&c($announcekey)===a){d.classList.add('ctas-announce-dismissed');}" .
            "}catch(e){}" .
            "if(m!=='light'&&m!=='dark'){m='light';}" .
            "d.setAttribute('data-theme',m);})();";
        return \html_writer::script($js);
    }

    /**
     * UI helpers (event delegation): course index tooltips, one popover at a time, Timeline due chips.
     *
     * @return string
     */
    public static function ui_script(): string {
        $labels = json_encode([
            'today' => get_string('ctasduetoday', 'theme_almondb'),
            'tomorrow' => get_string('ctasduetomorrow', 'theme_almondb'),
            'days' => get_string('ctasdueindays', 'theme_almondb', '__N__'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $js = "(function(){function t(e){var a=e.target&&e.target.closest&&e.target.closest('.courseindex-link');" .
            "if(a&&!a.hasAttribute('title')){a.setAttribute('title',a.textContent.replace(/\\s+/g,' ').trim());}}" .
            "document.addEventListener('mouseover',t);document.addEventListener('focusin',t);" .
            "document.addEventListener('click',function(e){var g=e.target&&e.target.closest;if(!g){return;}" .
            "if(e.target.closest('.popover-region-notifications .popover-region-toggle')){" .
            "var c=document.querySelector('[data-region=\"right-hand-drawer\"]:not(.hidden) [data-region=\"message-drawer\"] [data-action=\"closedrawer\"]');" .
            "if(c){c.click();}}" .
            "if(e.target.closest('[data-region=\"popover-region-messages\"] .popover-region-toggle')){" .
            "var n=document.querySelector('.popover-region-notifications:not(.collapsed) .popover-region-toggle');" .
            "if(n){n.click();}}},true);" .
            "var L=" . $labels . ";" .
            "function chips(){var t0=new Date();t0.setHours(0,0,0,0);var now=Date.now()/1000;" .
            "document.querySelectorAll('.ctas-tl-item:not([data-ctas-done])').forEach(function(li){li.setAttribute('data-ctas-done','1');" .
            "var c=li.querySelector('[data-region=\"ctas-chip\"]'),due=parseInt(li.getAttribute('data-ctas-due'),10);if(!c||!due||due<now){return;}" .
            "var d=new Date(due*1000);d.setHours(0,0,0,0);var n=Math.round((d-t0)/86400000),x='';" .
            "if(n===0){x=L.today;}else if(n===1){x=L.tomorrow;}else if(n<=3){x=L.days.replace('__N__',n);}" .
            "if(x){c.textContent=x;c.classList.add('ctas-chip-soon');c.hidden=false;}});" .
            "}" .
            "if(window.MutationObserver){new MutationObserver(chips).observe(document.documentElement,{childList:true,subtree:true});}" .
            "document.addEventListener('DOMContentLoaded',chips);})();";
        return \html_writer::script($js);
    }

    /**
     * 01/12: landing sections under the home page hero (photo = hero slider image 1).
     *
     * @param \renderer_base $output
     * @return string
     */
    public static function landing_html(\renderer_base $output): string {
        global $PAGE;
        $image = $PAGE->theme->setting_file_url('sliderimage1', 'sliderimage1');
        $features = [];
        foreach (['pull_request', 'lock_clock', 'menu_book', 'smart_toy'] as $i => $icon) {
            $n = $i + 1;
            $features[] = [
                'icon' => $icon,
                'title' => get_string("ctaslandingf{$n}title", 'theme_almondb'),
                'text' => get_string("ctaslandingf{$n}text", 'theme_almondb'),
            ];
        }
        return $output->render_from_template('theme_almondb/ctas/landing', [
            'imageurl' => $image ? (string) $image : '',
            'features' => $features,
            'loggedin' => isloggedin() && !isguestuser(),
            'loginurl' => get_login_url(),
            'dashboardurl' => (new \moodle_url('/my/'))->out(false),
        ]);
    }

    /**
     * 01/12: course search results page (course/search.php) — form, result cards, highlight, paging.
     *
     * @param \renderer_base $output course renderer
     * @param array $criteria search criteria ('search' only; other criteria fall back to core)
     * @return string
     */
    public static function course_search_html(\renderer_base $output, array $criteria): string {
        global $CFG, $OUTPUT;
        $search = trim((string) ($criteria['search'] ?? ''));
        $data = ['search' => $search, 'action' => (new \moodle_url('/course/search.php'))->out(false),
            'hassearch' => $search !== '', 'courses' => []];
        if ($search !== '') {
            $perpage = optional_param('perpage', 0, PARAM_RAW);
            $options = ['sort' => ['displayname' => 1]];
            if ($perpage !== 'all') {
                $perpage = ((int) $perpage <= 0) ? (int) $CFG->coursesperpage : (int) $perpage;
                $page = optional_param('page', 0, PARAM_INT);
                $options += ['limit' => $perpage, 'offset' => $perpage * $page];
            }
            $courses = \core_course_category::search_courses($criteria, $options);
            $total = \core_course_category::search_courses_count($criteria);
            foreach ($courses as $course) {
                $category = \core_course_category::get($course->category, IGNORE_MISSING);
                $teachers = array_unique(array_map(fn($c) => $c['username'], $course->get_course_contacts()));
                $meta = array_filter(array_merge([$category ? $category->get_formatted_name() : ''], $teachers));
                $icons = '';
                foreach (enrol_get_course_info_icons($course) as $icon) {
                    $icons .= $OUTPUT->render($icon);
                }
                $context = \context_course::instance($course->id);
                $data['courses'][] = [
                    'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
                    'name' => self::highlight($search, format_string(get_course_display_name_for_list($course), true,
                        ['context' => $context, 'escape' => false])),
                    'meta' => s(implode(' · ', $meta)),
                    'summary' => self::highlight($search, trim(content_to_text($course->summary, $course->summaryformat))),
                    'icons' => $icons,
                ];
            }
            $data['total'] = $total;
            $data['emptytext'] = get_string('ctassearchnone', 'theme_almondb', $search);
            $data['summarytext'] = get_string($total == 1 ? 'ctassearchresult' : 'ctassearchresults', 'theme_almondb',
                (object) ['count' => $total, 'search' => $search]);
            if ($perpage !== 'all' && $total > $perpage) {
                $url = new \moodle_url('/course/search.php', ['search' => $search, 'perpage' => $perpage]);
                $data['paging'] = $OUTPUT->paging_bar($total, $page, $perpage, $url);
            }
        }
        return $output->render_from_template('theme_almondb/ctas/course_search', $data);
    }

    /**
     * 01/12: escape plain text and wrap each search term (case-insensitive) in <mark class="ctas-hit">.
     *
     * @param string $search search string (terms separated by spaces)
     * @param string $text plain text
     * @return string safe HTML
     */
    public static function highlight(string $search, string $text): string {
        $terms = array_filter(preg_split('/\s+/u', trim($search)), fn($t) => \core_text::strlen($t) > 0);
        if (!$terms) {
            return s($text);
        }
        $pattern = '/(' . implode('|', array_map(fn($t) => preg_quote($t, '/'), $terms)) . ')/iu';
        $out = '';
        foreach (preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
            $out .= ($i % 2) ? '<mark class="ctas-hit">' . s($part) . '</mark>' : s($part);
        }
        return $out;
    }

    /**
     * 01/12: navbar search button (Material "search") linking to the course search page.
     *
     * @param \renderer_base $output
     * @return string
     */
    public static function search_html(\renderer_base $output): string {
        global $PAGE;
        if (in_array($PAGE->pagelayout, self::NO_TOGGLE_LAYOUTS, true)) {
            return '';
        }
        return $output->render_from_template('theme_almondb/ctas/navbar_search',
            ['url' => (new \moodle_url('/course/search.php'))->out(false)]);
    }

    /**
     * Navbar button that switches light/dark.
     *
     * @param \renderer_base $output
     * @return string
     */
    public static function toggle_html(\renderer_base $output): string {
        global $PAGE;
        if (in_array($PAGE->pagelayout, self::NO_TOGGLE_LAYOUTS, true)
                || in_array($PAGE->pagetype, self::LIGHT_ONLY_PAGETYPES, true)) {
            return '';
        }
        $context = [
            'canstore' => isloggedin() && !isguestuser(),
            'pref' => self::PREF_MODE,
            'storagekey' => self::STORAGE_MODE,
        ];
        return $output->render_from_template('theme_almondb/ctas/theme_toggle', $context);
    }

    /**
     * Assistant and colour mode rows for the phone navigation drawer; empty when neither applies.
     *
     * @param \renderer_base $output
     * @return string
     */
    public static function drawer_tools_html(\renderer_base $output): string {
        $assistant = '';
        if (class_exists('\\local_ftdsassistant\\hook_callbacks') && \local_ftdsassistant\hook_callbacks::should_show()) {
            $assistant = get_string('drawertitle', 'local_ftdsassistant');
        }
        // The drawer row relies on the navbar toggle's script, so it only appears where that toggle does.
        $modetoggle = self::toggle_html($output) !== '';
        if ($assistant === '' && !$modetoggle) {
            return '';
        }
        return $output->render_from_template('theme_almondb/ctas/drawer_tools',
            ['assistant' => $assistant, 'modetoggle' => $modetoggle]);
    }

    /**
     * Announcement settings, or null when the banner is off or empty.
     *
     * @return array|null
     */
    protected static function announcement_settings(): ?array {
        $config = get_config('theme_almondb');
        if (empty($config->ctasannounceenabled)) {
            return null;
        }
        $settings = [
            'text' => trim($config->ctasannouncetext ?? ''),
            'level' => ($config->ctasannouncelevel ?? 'info') === 'important' ? 'important' : 'info',
            'imagedesktop' => $config->ctasannounceimagedesktop ?? '',
            'imagemobile' => $config->ctasannounceimagemobile ?? '',
            'linkurl' => trim($config->ctasannouncelinkurl ?? ''),
            'linktext' => trim($config->ctasannouncelinktext ?? ''),
        ];
        if ($settings['text'] === '' && $settings['imagedesktop'] === '') {
            return null;
        }
        return $settings;
    }

    /**
     * Id of the current announcement: changes whenever the admin edits it, so a new notice shows again.
     *
     * @return string Empty when there is no banner.
     */
    public static function announcement_id(): string {
        $settings = self::announcement_settings();
        return $settings ? substr(sha1(json_encode($settings)), 0, 12) : '';
    }

    /**
     * Announcement banner HTML.
     *
     * @param \renderer_base $output
     * @return string
     */
    public static function announcement_html(\renderer_base $output): string {
        global $PAGE;
        $settings = self::announcement_settings();
        if (!$settings || in_array($PAGE->pagelayout, ['embedded', 'popup', 'print', 'redirect', 'frametop'], true)) {
            return '';
        }
        $theme = \theme_config::load('almondb');
        $desktop = $settings['imagedesktop'] !== '' ?
            $theme->setting_file_url('ctasannounceimagedesktop', 'imgctasannouncedesktop') : '';
        $mobile = $settings['imagemobile'] !== '' ?
            $theme->setting_file_url('ctasannounceimagemobile', 'imgctasannouncemobile') : '';
        $context = [
            'id' => self::announcement_id(),
            'storagekey' => self::STORAGE_ANNOUNCE,
            'important' => $settings['level'] === 'important',
            'text' => format_text($settings['text'], FORMAT_HTML, ['context' => \context_system::instance()]),
            'hasimage' => $desktop !== '',
            'imagedesktop' => $desktop ? (string) $desktop : '',
            'imagemobile' => $mobile ? (string) $mobile : '',
            'imagealt' => format_string(strip_tags($settings['text'])),
            'linkurl' => $settings['linkurl'],
            'linktext' => $settings['linktext'] !== '' ? format_string($settings['linktext']) :
                get_string('ctasannouncelinkdefault', 'theme_almondb'),
        ];
        return $output->render_from_template('theme_almondb/ctas/announcement', $context);
    }

    /**
     * Review 30/11: hide site admins and usernames in setting block08hideusers from the Teachers block.
     *
     * @param \stdClass $user
     * @return bool
     */
    public static function block08_hidden(\stdClass $user): bool {
        if (is_siteadmin($user->id)) {
            return true;
        }
        $list = (string) get_config('theme_almondb', 'block08hideusers');
        $names = array_filter(array_map('trim', preg_split('/[\s,]+/', \core_text::strtolower($list))));
        return in_array(\core_text::strtolower($user->username), $names, true);
    }

    /**
     * Review 30/11 (B10): initials for a user without a picture ("Nguyễn Văn An" → "NA").
     *
     * @param \stdClass $user
     * @return string
     */
    public static function initials(\stdClass $user): string {
        $first = \core_text::substr(trim((string) $user->firstname), 0, 1);
        $last = \core_text::substr(trim((string) $user->lastname), 0, 1);
        return \core_text::strtoupper($first . $last);
    }

    /**
     * CTAS 07/12: page heading chosen by the theme, or null to keep Moodle's (the course name).
     *
     * The only place that decides the big page title; core_renderer::header() just applies it.
     * - Assessment activities (pink icon: quiz, assignment, workshop): the activity name,
     *   on every page of the activity (start, attempt, summary, review, submission...).
     *   Core sets the course name there and the theme hides the activity title (config.php notitle),
     *   so the activity name was shown nowhere while taking a quiz.
     * - Course search: "Search courses" instead of the site name (01/12).
     * To revert one rule, delete its block.
     *
     * @param \moodle_page $page
     * @return string|null
     */
    public static function page_heading(\moodle_page $page): ?string {
        if ($page->pagetype === 'course-search') {
            return get_string('searchcourses');
        }
        $cm = $page->cm;
        if ($cm && plugin_supports('mod', $cm->modname, FEATURE_MOD_PURPOSE) === MOD_PURPOSE_ASSESSMENT) {
            return $cm->get_formatted_name();
        }
        return null;
    }
}
