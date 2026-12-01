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
 * CTAS: icon system of theme almondb.
 *
 * Same as core FontAwesome, but a few core icons are drawn with Material Symbols Rounded
 * (CSS in scss/ctas/_icons.scss). Core merges plugin icon maps with "+=", so the
 * get_fontawesome_icon_map() callback cannot replace core icons; a subclass is needed.
 * Enabled by $THEME->iconsystem in config.php. Revert: restore that line in config.php.
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class icon_system_fontawesome extends \core\output\icon_system_fontawesome {

    /**
     * @var array CTAS: core pix id => Material Symbols Rounded ligature (tên icon trên fonts.google.com/icons).
     * G1: search, notifications, message. G3 (29/11): các icon hay gặp trong khóa học, forum, quiz, sổ điểm.
     * Không đổi: icon xoay khi tải (i/loading*) và i/navigationitem (ô trống).
     */
    const CTAS_MATERIAL_ICONS = [
        'core:a/search' => 'search',
        'core:i/notifications' => 'notifications',
        'core:t/message' => 'chat',
        'core:t/collapsedchevron' => 'chevron_right',
        'core:t/collapsedchevron_rtl' => 'chevron_left',
        'core:t/expandedchevron' => 'expand_more',
        'core:t/collapsed' => 'arrow_right',
        'core:t/collapsed_empty' => 'arrow_right',
        'core:t/expanded' => 'arrow_drop_down',
        'core:i/menu' => 'more_vert',
        'core:i/moremenu' => 'more_horiz',
        'core:t/viewdetails' => 'list',
        'core:i/edit' => 'edit',
        'core:t/editstring' => 'edit',
        'core:t/editinline' => 'edit',
        'core:t/edit' => 'settings',
        'core:t/edit_menu' => 'settings',
        'core:i/settings' => 'settings',
        'core:t/delete' => 'delete',
        'core:i/trash' => 'delete',
        'core:t/hide' => 'visibility',
        'core:i/hide' => 'visibility',
        'core:t/show' => 'visibility_off',
        'core:i/show' => 'visibility_off',
        'core:t/preview' => 'zoom_in',
        'core:i/preview' => 'zoom_in',
        'core:t/move' => 'swap_vert',
        'core:i/move_2d' => 'open_with',
        'core:i/dragdrop' => 'open_with',
        'core:t/add' => 'add',
        'core:t/switch_plus' => 'add',
        'core:t/switch_minus' => 'remove',
        'core:i/addblock' => 'add_box',
        'core:i/withsubcat' => 'add_box',
        'core:t/copy' => 'content_copy',
        'core:t/reset' => 'replay',
        'core:t/reload' => 'refresh',
        'core:i/reload' => 'refresh',
        'core:i/checked' => 'check',
        'core:t/check' => 'check',
        'core:i/checkedcircle' => 'check_circle',
        'core:i/unchecked' => 'check_box_outline_blank',
        'core:i/info' => 'info',
        'core:i/warning' => 'warning text-warning',
        'core:a/help' => 'help text-info',
        'core:i/lock' => 'lock',
        'core:t/locked' => 'lock',
        'core:t/unlock' => 'lock',
        'core:i/unlock' => 'lock_open',
        'core:t/approve' => 'thumb_up',
        'core:t/block' => 'block',
        'core:i/marker' => 'radio_button_unchecked',
        'core:i/marked' => 'radio_button_checked ctas-ms-fill',
        'core:i/star' => 'star ctas-ms-fill',
        'core:i/star-o' => 'star',
        'core:t/emptystar' => 'star',
        'core:i/flagged' => 'flag ctas-ms-fill',
        'core:i/unflagged' => 'flag',
        'core:i/user' => 'person',
        'core:i/users' => 'group',
        'core:i/group' => 'group',
        'core:t/groups' => 'account_circle',
        'core:t/assignroles' => 'account_circle',
        'core:i/permissions' => 'admin_panel_settings',
        'core:t/email' => 'mail',
        'core:i/email' => 'mail',
        'core:i/news' => 'newspaper',
        'core:i/rss' => 'rss_feed',
        'core:e/emoticons' => 'mood',
        'core:i/calendar' => 'calendar_today',
        'core:i/scheduled' => 'event_available',
        'core:i/emojicategoryrecent' => 'schedule',
        'core:i/courseevent' => 'school',
        'core:i/course' => 'school',
        'core:i/categoryevent' => 'category',
        'core:i/home' => 'home',
        'core:i/dashboard' => 'dashboard',
        'core:i/section' => 'folder',
        'core:i/folder' => 'folder',
        'core:i/files' => 'description',
        'core:i/grades' => 'table_chart',
        'core:i/report' => 'bar_chart',
        'core:i/stats' => 'show_chart',
        'core:i/filter' => 'filter_list',
        'core:t/up' => 'arrow_upward',
        'core:t/down' => 'arrow_downward',
        'core:t/left' => 'arrow_back',
        'core:t/right' => 'arrow_forward',
        'core:t/sort_asc' => 'arrow_upward',
        'core:t/sort_desc' => 'arrow_downward',
        'core:t/sort' => 'unfold_more',
        'core:t/download' => 'download',
        'core:i/export' => 'download',
        'core:i/import' => 'upload',
        'core:i/backup' => 'archive',
        'core:i/restore' => 'unarchive',
        'core:t/print' => 'print',
        'core:i/externallink' => 'open_in_new',
        'core:t/index_drawer' => 'list',
        'core:a/view_list_active' => 'list',
        'core:t/blocks_drawer' => 'chevron_left',
        'core:t/blocks_drawer_rtl' => 'chevron_right',
        'core:i/previous' => 'chevron_left',
        'core:i/next' => 'chevron_right',
        'core:t/collapsedcaret' => 'arrow_right',
        'core:t/markasread' => 'done_all',
        'core:e/tick' => 'check',
        'core:e/cancel' => 'close',
        'core:t/completion_fail' => 'close',
        'core:i/window_close' => 'close',
        'core:t/dockclose' => 'close',
        'core:i/sendmessage' => 'send',
        'core:t/sendmessage' => 'send',
        'core:i/delete' => 'delete',
        'core:e/question' => 'help',
        'core:i/questions' => 'quiz',
        'core:book' => 'menu_book',
        'core:help' => 'help text-info',
        'core:docs' => 'info',
        'core:req' => 'error text-danger',
        'core:i/asterisk' => 'emergency',
        'core:i/grade_correct' => 'check text-success',
        'core:i/grade_incorrect' => 'close text-danger',
        'core:i/valid' => 'check text-success',
        'core:i/muted' => 'mic_off',
        'core:t/downlong' => 'arrow_downward',
        'core:t/uplong' => 'arrow_upward',
        'core:e/cancel_solid_circle' => 'cancel',
        'core:t/online' => 'circle ctas-ms-fill',
        'core:i/up' => 'arrow_upward',
        'core:i/down' => 'arrow_downward',
        'core:i/link' => 'link',
        'core:i/viewsection' => 'pageview',
        'core:t/groupv' => 'groups',
        'core:t/groupn' => 'group_off',
        'core:i/groupv' => 'groups',
        'core:i/groups' => 'groups',
        'core:i/groupn' => 'group_off',
        'core:i/uncheckedcircle' => 'radio_button_unchecked',
        'core:i/loading' => 'progress_activity fa-spin',
        'core:i/loading_small' => 'progress_activity fa-spin',
        'core:i/agg_sum' => 'functions',
        'core:i/checkpermissions' => 'lock_open',
        'core:t/unlocked' => 'lock_open',
        'enrol_self:withkey' => 'key',
        'enrol_guest:withpassword' => 'key',
        'enrol_guest:withoutpassword' => 'lock_open',
        'core:i/emojicategoryactivities' => 'sports_soccer',
        'core:i/emojicategoryanimalsnature' => 'eco',
        'core:i/emojicategoryflags' => 'flag',
        'core:i/emojicategoryfooddrink' => 'restaurant',
        'core:i/emojicategoryobjects' => 'lightbulb',
        'core:i/emojicategorypeoplebody' => 'person',
        'core:i/emojicategorysmileysemotion' => 'sentiment_satisfied',
        'core:i/emojicategorysymbols' => 'favorite',
        'core:i/emojicategorytravelplaces' => 'flight',
        'core:i/search' => 'search',
    ];

    /**
     * Core icon map with the CTAS Material Symbols icons replacing their FontAwesome versions.
     * Each entry becomes "ctas-ms ctas-ms-<ligature> [extra classes]" (CSS: scss/ctas/_icons.scss).
     *
     * @return array
     */
    public function get_core_icon_map() {
        $map = parent::get_core_icon_map();
        foreach (self::CTAS_MATERIAL_ICONS as $key => $spec) {
            $parts = explode(' ', $spec);
            $ligature = array_shift($parts);
            $map[$key] = trim('ctas-ms ctas-ms-' . $ligature . ' ' . implode(' ', $parts));
        }
        return $map;
    }
}
