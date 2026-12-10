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
/**
 * Parent theme: boost
 *
 * @package   theme_almondb
 * @copyright 2022 ThemesAlmond  - http://themesalmond.com
 * @author    ThemesAlmond - Developer Team
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace theme_almondb\output;
/**
 * Core render
 *
 */
class core_renderer extends \core_renderer {
    /**
     * See if this is the first view of the current cm in the session if it has fake blocks.
     *
     * (We track up to 100 cms so as not to overflow the session.)
     * This is done for drawer regions containing fake blocks so we can show blocks automatically.
     *
     * @return boolean true if the page has fakeblocks and this is the first visit.
     */
    public function firstview_fakeblocks(): bool {
        global $SESSION;

        $firstview = false;
        if ($this->page->cm) {
            if (!$this->page->blocks->region_has_fakeblocks('side-pre')) {
                return false;
            }
            if (!property_exists($SESSION, 'firstview_fakeblocks')) {
                $SESSION->firstview_fakeblocks = [];
            }
            if (array_key_exists($this->page->cm->id, $SESSION->firstview_fakeblocks)) {
                $firstview = false;
            } else {
                $SESSION->firstview_fakeblocks[$this->page->cm->id] = true;
                $firstview = true;
                if (count($SESSION->firstview_fakeblocks) > 100) {
                    array_shift($SESSION->firstview_fakeblocks);
                }
            }
        }
        return $firstview;
    }

    // CTAS (G2): dark/light mode + announcement banner. Logic in ctas_ui.php; remove these methods to revert.

    /**
     * CTAS: add data-theme to <html> when the user saved a mode (no flash, works without JS).
     *
     * @return string
     */
    public function htmlattributes() {
        $mode = ctas_ui::mode();
        return parent::htmlattributes() . ($mode ? ' data-theme="' . $mode . '"' : '');
    }

    /**
     * CTAS: early inline script that sets the mode before the page is painted.
     *
     * @return string
     */
    public function standard_head_html() {
        return ctas_ui::head_script() . ctas_ui::ui_script() . ctas_ui::chart_script() . parent::standard_head_html();
    }

    /**
     * CTAS: search button + dark/light toggle after the plugin icons (notifications, messages, assistant).
     *
     * @return string
     */
    public function navbar_plugin_output() {
        return parent::navbar_plugin_output() . ctas_ui::search_html($this) . ctas_ui::toggle_html($this); // CTAS 01/12: + search
    }

    /**
     * CTAS: announcement banner at the top of the body (site home prints it from frontpage.mustache,
     * because almondb puts the top-of-body output of site home inside a hidden modal).
     *
     * @return string
     */
    public function standard_top_of_body_html() {
        $banner = $this->page->pagelayout === 'frontpage' ? '' : ctas_ui::announcement_html($this);
        return $banner . parent::standard_top_of_body_html();
    }

    /**
     * CTAS: announcement banner for templates (site home).
     *
     * @return string
     */
    public function ctas_announcement() {
        return ctas_ui::announcement_html($this);
    }

    /**
     * CTAS (01/12): landing sections under the home page hero (frontpage/frontpage_1.mustache).
     *
     * @return string
     */
    public function ctas_landing() {
        return ctas_ui::landing_html($this);
    }

    /**
     * CTAS: assistant and colour mode rows for the phone navigation drawer.
     *
     * @return string
     */
    public function ctas_drawer_tools() {
        return ctas_ui::drawer_tools_html($this);
    }

    /**
     * CTAS: page heading from ctas_ui::page_heading() (course search, assessment activities).
     *
     * @return string
     */
    public function header() {
        $heading = ctas_ui::page_heading($this->page);
        if ($heading !== null) {
            $this->page->set_heading($heading);
        }
        return parent::header();
    }

    /**
     * CTAS: courses without an uploaded image get a generated cover (code or a chart, the teacher's picture
     * and the course name) instead of core's colour pattern.
     *
     * @param int $id course id
     * @return string image URL
     */
    public function get_generated_image_for_id($id) {
        return ctas_courseimage::url((int) $id);
    }

    /**
     * CTAS: login form. Same context as core, plus a flag on Google sign-in so the template can show
     * the Google mark (issuers configured without an image would otherwise show a bare name).
     *
     * @param \core_auth\output\login $form
     * @return string
     */
    public function render_login(\core_auth\output\login $form) {
        global $SITE;

        $context = $form->export_for_template($this);
        $context->errorformatted = $this->error_text($context->error);
        $url = $this->get_logo_url();
        $context->logourl = $url ? $url->out(false) : null;
        $context->sitename = format_string($SITE->fullname, true,
            ['context' => \context_course::instance(SITEID), 'escape' => false]);

        foreach ($context->identityproviders ?? [] as $i => $idp) {
            $idp = (array) $idp;
            $idp['isgoogle'] = false;
            parse_str((string) parse_url($idp['url'], PHP_URL_QUERY), $query);
            if (!empty($query['id']) && strpos($idp['url'], '/auth/oauth2/login.php') !== false) {
                try {
                    $issuer = \core\oauth2\api::get_issuer((int) $query['id']);
                    $idp['isgoogle'] = $issuer->get('servicetype') === 'google';
                } catch (\Throwable $e) {
                    $idp['isgoogle'] = false;
                }
            }
            $context->identityproviders[$i] = $idp;
        }

        return $this->render_from_template('core/loginform', $context);
    }
}
