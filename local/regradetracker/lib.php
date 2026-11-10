<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Navigation hook: adds "Regrade tracker" to the quiz secondary navigation ("More" menu).
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Add the tracker link under the quiz module settings node.
 *
 * Nodes under 'modulesettings' that the secondary navigation does not map explicitly
 * are rendered in the quiz "More" menu.
 *
 * @param settings_navigation $nav
 * @param context $context
 * @return void
 */
function local_regradetracker_extend_settings_navigation(settings_navigation $nav, context $context): void {
    if (!($context instanceof context_module)) {
        return;
    }
    $cm = $nav->get_page()->cm;
    if (!$cm || $cm->modname !== 'quiz') {
        return;
    }
    if (!has_capability('local/regradetracker:use', $context) || !has_capability('mod/quiz:grade', $context)) {
        return;
    }
    $modnode = $nav->find('modulesettings', navigation_node::TYPE_SETTING);
    if (!$modnode) {
        return;
    }
    $url = new moodle_url('/local/regradetracker/index.php', ['cmid' => $cm->id]);
    $node = navigation_node::create(get_string('navlink', 'local_regradetracker'), $url,
        navigation_node::TYPE_SETTING, null, 'local_regradetracker', new pix_icon('i/grades', ''));
    $modnode->add_node($node);
}
