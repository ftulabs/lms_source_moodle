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
 * - Moodle's "My courses" item moves into the entry that lists the course pages (All courses, Course search),
 *   so there is one Courses menu instead of a link and a menu side by side.
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ctas_primary extends \core\navigation\output\primary {

    /** @var \moodle_page */
    protected $ctaspage;

    /** @var string|null the landing menu entries, built once per page */
    protected $ctasmenu = null;

    /** @var bool|null whether "My courses" moved into the Courses entry */
    protected $ctasmoved = null;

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
        $text = $this->ctas_menu_text();
        if ($text === '') {
            return $nodes;
        }
        foreach (\custom_menu::convert_text_to_menu_nodes($text, current_language()) as $node) {
            $nodes[] = $node->export_for_template($output);
        }
        return $nodes;
    }

    /**
     * Moodle's items, without "My courses" when the landing menu has taken it in.
     *
     * @param \navigation_node|null $parent
     * @return array
     */
    protected function get_primary_nav($parent = null): array {
        $nodes = parent::get_primary_nav($parent);
        if ($parent !== null || !$this->courses_menu_takes_mycourses()) {
            return $nodes;
        }
        return array_values(array_filter($nodes, fn($node) => ($node['key'] ?? '') !== 'mycourses'));
    }

    /**
     * The landing menu entries, rewritten for the shared menu.
     *
     * @return string custom menu syntax
     */
    protected function ctas_menu_text(): string {
        if ($this->ctasmenu === null) {
            $mycourses = $this->mycourses_node();
            $this->ctasmenu = self::landing_menu_text(get_config('theme_almondb', 'frontpagenavlink') ?: '',
                $this->primary_paths(), $mycourses ? [(string) $mycourses->text, $mycourses->action()->out_as_local_url(false)] : null,
                $this->ctasmoved);
        }
        return $this->ctasmenu;
    }

    /**
     * Whether the landing menu has an entry for the course pages that "My courses" moves into.
     *
     * @return bool
     */
    protected function courses_menu_takes_mycourses(): bool {
        $this->ctas_menu_text();
        return (bool) $this->ctasmoved;
    }

    /**
     * Moodle's "My courses" item, if this user has one.
     *
     * @return \navigation_node|null
     */
    protected function mycourses_node(): ?\navigation_node {
        $node = $this->ctaspage->primarynav->get('mycourses');
        return ($node && $node->action() instanceof \moodle_url) ? $node : null;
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
        $active = parent::flag_active_nodes($node, $expandedmenu);
        // Inside a course nothing in the menu links to the page, and core then leaves Home marked. The Courses
        // menu is where the course was opened from, so it carries the mark instead.
        if (!$active && !$expandedmenu && $this->in_course() && self::lists_course_pages($node)) {
            $node->isactive = true;
            $active = true;
        }
        return $active;
    }

    /**
     * Whether the page belongs to a course (the course page, its activities, its reports).
     *
     * @return bool
     */
    protected function in_course(): bool {
        return !empty($this->ctaspage->course->id) && $this->ctaspage->course->id != SITEID;
    }

    /**
     * Whether an exported custom menu node is the entry that lists the course pages.
     *
     * @param object $node
     * @return bool
     */
    protected static function lists_course_pages(object $node): bool {
        foreach ($node->children ?? [] as $child) {
            $url = (string) ($child->url ?? '');
            if ($url !== '' && strpos($url, '#') === false
                    && in_array(self::path_key(new \moodle_url($url)), self::COURSE_PAGES, true)) {
                return true;
            }
        }
        return false;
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

    /** @var string[] path_key() of the course pages that identify the Courses entry */
    const COURSE_PAGES = ['/course/', '/course/search.php/'];

    /**
     * Rewrites the "frontpagenavlink" setting for the shared menu.
     *
     * @param string $text the setting, in custom menu syntax
     * @param string[] $skippaths keys from path_key() of links already in the menu
     * @param array|null $mycourses [label, local URL] of Moodle's "My courses" item, to put first in the entry that
     *     lists the course pages; null to leave the entries as they are
     * @param bool|null $moved set to whether "My courses" was moved in
     * @return string the setting without repeated top-level entries (and their children), with section links made
     *     absolute and "My courses" moved in
     */
    public static function landing_menu_text(string $text, array $skippaths, ?array $mycourses = null,
            ?bool &$moved = null): string {
        // Group each top-level line with the child lines under it.
        $groups = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $istop = strpos(ltrim($line), '-') !== 0;
            if ($istop || !$groups) {
                $groups[] = [];
            }
            $groups[count($groups) - 1][] = $line;
        }
        $lines = [];
        $moved = false;
        foreach ($groups as $group) {
            $url = self::line_url($group[0]);
            if ($url !== '' && strpos($url, '#') !== 0
                    && in_array(self::path_key(new \moodle_url($url)), $skippaths, true)) {
                continue;
            }
            $listscourses = false;
            foreach (array_slice($group, 1) as $child) {
                $childurl = self::line_url($child);
                if ($childurl !== '' && strpos($childurl, '#') !== 0
                        && in_array(self::path_key(new \moodle_url($childurl)), self::COURSE_PAGES, true)) {
                    $listscourses = true;
                }
            }
            foreach ($group as $i => $line) {
                $u = self::line_url($line);
                if (strpos($u, '#') === 0) {
                    $bits = explode('|', $line);
                    $bits[1] = (new \moodle_url('/', ['redirect' => 0], substr($u, 1)))->out(false);
                    $line = implode('|', $bits);
                }
                $lines[] = $line;
                if ($i === 0 && $listscourses && $mycourses && !$moved) {
                    $lines[] = '-' . str_replace('|', ' ', $mycourses[0]) . '|' . $mycourses[1];
                    $moved = true;
                }
            }
        }
        return implode("\n", $lines);
    }

    /**
     * The link of a custom menu line.
     *
     * @param string $line
     * @return string
     */
    protected static function line_url(string $line): string {
        $bits = explode('|', $line);
        return isset($bits[1]) ? trim($bits[1]) : '';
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
