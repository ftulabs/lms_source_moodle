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

use renderer_base;

/**
 * CTAS: one primary menu for the landing page and every other page.
 *
 * The landing page used to have its own menu from the theme setting "frontpagenavlink", while the rest of the
 * site showed Moodle's primary navigation. This class appends the setting's entries to Moodle's items, the
 * same way core appends the site's custom menu:
 *
 * - An entry whose link is already a primary item (Dashboard, My courses) is left out.
 * - A link to a landing section ("#block01") becomes an absolute link to that section of the landing page,
 *   so it works from every page.
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ctas_primary extends \core\navigation\output\primary {

    /** @var \moodle_page */
    protected $ctaspage;

    /**
     * Constructor.
     *
     * @param \moodle_page $page
     */
    public function __construct($page) {
        parent::__construct($page);
        $this->ctaspage = $page;
    }

    /**
     * Site custom menu followed by the theme's landing menu entries.
     *
     * @param renderer_base $output
     * @return array
     */
    protected function get_custom_menu(renderer_base $output): array {
        $nodes = parent::get_custom_menu($output);
        $text = self::landing_menu_text(get_config('theme_almondb', 'frontpagenavlink') ?: '', $this->primary_paths());
        if ($text === '') {
            return $nodes;
        }
        foreach (\custom_menu::convert_text_to_menu_nodes($text, current_language()) as $node) {
            $nodes[] = $node->export_for_template($output);
        }
        return $nodes;
    }

    /**
     * A link to a landing section never marks its entry as current: core compares links without their
     * anchor, so on the landing page every section link would match and the Home item would lose its mark.
     *
     * @param object $node exported custom menu node
     * @param bool $expandedmenu
     * @return bool whether the node or one of its children is current
     */
    protected function flag_active_nodes(object $node, bool $expandedmenu = false): bool {
        if (!empty($node->url) && strpos((string) $node->url, '#') !== false) {
            $node->isactive = false;
            return false;
        }
        return parent::flag_active_nodes($node, $expandedmenu);
    }

    /**
     * Paths of Moodle's primary items, for leaving out entries that would repeat them.
     *
     * @return string[]
     */
    protected function primary_paths(): array {
        $paths = [];
        foreach ($this->ctaspage->primarynav->children as $node) {
            if ($node->action() instanceof \moodle_url) {
                $paths[] = self::path_key($node->action());
            }
        }
        return $paths;
    }

    /**
     * Rewrites the "frontpagenavlink" setting for the shared menu.
     *
     * @param string $text the setting, in custom menu syntax
     * @param string[] $skippaths keys from path_key() of links already in the menu
     * @return string the setting without repeated top-level entries (and their children), with section links made absolute
     */
    public static function landing_menu_text(string $text, array $skippaths): string {
        $lines = [];
        $skipping = false;
        foreach (preg_split('/\R/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $istop = strpos(ltrim($line), '-') !== 0;
            $bits = explode('|', $line);
            $url = isset($bits[1]) ? trim($bits[1]) : '';
            if ($istop) {
                $skipping = $url !== '' && strpos($url, '#') !== 0 && in_array(self::path_key(new \moodle_url($url)), $skippaths, true);
            }
            if ($skipping) {
                continue;
            }
            if (strpos($url, '#') === 0) {
                $bits[1] = (new \moodle_url('/', ['redirect' => 0], substr($url, 1)))->out(false);
                $line = implode('|', $bits);
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * Compares links by path only: "/my/", "/my/index.php" and "/my/?x=1" are the same page.
     *
     * @param \moodle_url $url
     * @return string
     */
    protected static function path_key(\moodle_url $url): string {
        $path = preg_replace('~/index\.php$~', '/', $url->get_path(false));
        return rtrim($path, '/') . '/';
    }
}
