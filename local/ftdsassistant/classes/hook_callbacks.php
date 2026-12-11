<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant;

use core\hook\output\before_footer_html_generation;

/**
 * Injects the drawer markup + JS for site admins.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /** Page layouts where the drawer must never appear (exam, popups, embedded...). */
    private const SKIP_LAYOUTS = ['embedded', 'popup', 'print', 'secure', 'maintenance', 'redirect', 'frametop'];

    /**
     * Whether the current request/page should get the assistant at all.
     *
     * @return bool
     */
    public static function should_show(): bool {
        global $PAGE, $CFG;
        if (during_initial_install() || !empty($CFG->upgraderunning) || CLI_SCRIPT || AJAX_SCRIPT) {
            return false;
        }
        if (!isloggedin() || isguestuser() || !is_siteadmin()) {
            return false;
        }
        if (!get_config('local_ftdsassistant', 'enabled')) {
            return false;
        }
        if (\core\session\manager::is_loggedinas()) {
            return false;
        }
        return !in_array($PAGE->pagelayout, self::SKIP_LAYOUTS, true);
    }

    /**
     * Add the drawer before the footer.
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $PAGE;
        if (!self::should_show()) {
            return;
        }
        $c = 'local_ftdsassistant';
        $html = $hook->renderer->render_from_template('local_ftdsassistant/drawer', [
            'title' => get_string('drawertitle', $c),
            'subtitle' => get_string('drawersubtitle', $c),
        ]);
        $hook->add_html($html);

        $keys = ['you', 'assistant', 'thinking', 'connecting', 'welcome', 'example1', 'confirmheading', 'confirmyes',
            'confirmno', 'confirmsent_yes', 'confirmsent_no', 'newconversationdone', 'busy', 'emptymessage', 'uploading', 'removefile', 'err_uploading', 'attachedonly', 'history', 'historyempty', 'historyback', 'openinowui', 'deleteconv', 'currentconv', 'turnscount'];
        $strings = [];
        foreach ($keys as $k) {
            $strings[$k] = get_string($k, $c);
        }
        $PAGE->requires->js_call_amd('local_ftdsassistant/drawer', 'init', [['strings' => $strings,
            'uploadurl' => (new \moodle_url('/local/ftdsassistant/upload.php'))->out(false),
            'maxfiles' => \local_ftdsassistant\local\attachments::MAXFILES]]);
    }
}
