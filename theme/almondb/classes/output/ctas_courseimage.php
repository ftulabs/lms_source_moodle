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
 * CTAS: generated cover for courses without an uploaded image.
 *
 * The left half is one of a fixed set of drawings (Python, SQL, a bar chart, a line chart, a network,
 * a terminal), chosen from the course name and category; the right half shows the first course
 * contact's picture and the course name. The tile is dark in both colour modes, like a photo.
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ctas_courseimage {

    /** Width and height of the SVG; cards show it at this aspect ratio. */
    const W = 800;
    /** @var int */
    const H = 300;

    /** Drawings, in the order used when no keyword matches (course id modulo count). */
    const ARTS = ['python', 'sql', 'bars', 'line', 'network', 'terminal'];

    /** Keyword patterns, tried in order against the unaccented, lower-case course and category names. */
    const KEYWORDS = [
        'sql' => '/\b(sql|database|databases|co so du lieu|csdl|data warehouse|nosql)\b/',
        'network' => '/\b(ai|machine learning|hoc may|deep learning|hoc sau|tri tue nhan tao|neural|nlp)\b/',
        'bars' => '/\b(thong ke|statistics?|xac suat|probability|kinh te luong|econometrics?)\b/',
        'line' => '/\b(du lieu|data|phan tich|analytics?|visuali[sz]ation|truc quan|forecast|du bao)\b/',
        'terminal' => '/\b(linux|he dieu hanh|operating systems?|mang may tinh|network(ing)?|devops|cloud)\b/',
        // No closing boundary: course codes often run words together ("NhapMonLapTrinh").
        'python' => '/\b(python|lap ?trinh|nhap ?mon|programming|tin hoc|coding|algorithms?|giai thuat|cau truc du lieu)/',
    ];

    /** Tile colours: near-black with greys, so the tile reads the same in light and dark mode. */
    const INK = '#0F0F10';
    /** @var string */
    const PANEL = '#1B1B1E';
    /** @var string */
    const LINE = '#34343A';
    /** @var string */
    const TEXT = '#EDEDEE';
    /** @var string */
    const MUTED = '#A3A3AA';
    /** @var string */
    const DIM = '#75757D';

    /**
     * URL of the generated cover; used by core_renderer::get_generated_image_for_id().
     *
     * @param int $courseid
     * @return string
     */
    public static function url(int $courseid): string {
        return (new \moodle_url('/theme/almondb/courseimage.php', ['id' => $courseid]))->out(false);
    }

    /**
     * Picks the drawing for a course.
     *
     * @param \stdClass $course
     * @return string one of self::ARTS
     */
    public static function art_for(\stdClass $course): string {
        $haystack = $course->fullname . ' ' . $course->shortname;
        if (!empty($course->category) && ($category = \core_course_category::get($course->category, IGNORE_MISSING, true))) {
            $haystack .= ' ' . $category->name;
        }
        $haystack = \core_text::strtolower(\core_text::specialtoascii($haystack));
        foreach (self::KEYWORDS as $art => $pattern) {
            if (preg_match($pattern, $haystack)) {
                return $art;
            }
        }
        return self::ARTS[$course->id % count(self::ARTS)];
    }

    /**
     * The complete SVG document for a course.
     *
     * @param \stdClass $course
     * @return string
     */
    public static function svg(\stdClass $course): string {
        $w = self::W;
        $h = self::H;
        $half = $w / 2;
        $art = self::art_for($course);
        $name = format_string($course->fullname, true, ['context' => \context_course::instance($course->id), 'escape' => false]);

        $out = "<svg xmlns='http://www.w3.org/2000/svg' xmlns:xlink='http://www.w3.org/1999/xlink' " .
            "viewBox='0 0 $w $h' width='$w' height='$h' role='img'>";
        $out .= '<title>' . s($name) . '</title>';
        $out .= "<rect width='$w' height='$h' fill='" . self::PANEL . "'/>";
        $out .= "<rect width='$half' height='$h' fill='" . self::INK . "'/>";
        $out .= "<line x1='$half' y1='0' x2='$half' y2='$h' stroke='" . self::LINE . "'/>";
        $method = 'art_' . $art;
        $out .= self::$method();
        $out .= self::right_half($course, $name);
        $out .= '</svg>';
        return $out;
    }

    /**
     * Right half: the first course contact's picture (or initials), then the course name.
     *
     * @param \stdClass $course
     * @param string $name formatted course name
     * @return string
     */
    protected static function right_half(\stdClass $course, string $name): string {
        $x = self::W / 2 + 36;
        $out = '';
        $contacts = (new \core_course_list_element($course))->get_course_contacts();
        $contact = $contacts ? reset($contacts) : null;
        $r = 30;
        $cx = $x + $r;
        $cy = 36 + $r;
        if ($contact) {
            $user = \core_user::get_user($contact['user']->id);
            $picture = $user ? self::picture_data_uri($user) : null;
            if ($picture) {
                $out .= "<clipPath id='a'><circle cx='$cx' cy='$cy' r='$r'/></clipPath>";
                $out .= "<image x='" . ($cx - $r) . "' y='" . ($cy - $r) . "' width='" . (2 * $r) . "' height='" . (2 * $r) .
                    "' preserveAspectRatio='xMidYMid slice' clip-path='url(#a)' xlink:href='$picture'/>";
            } else {
                $initials = $user ? \core_text::strtoupper(\core_text::substr($user->firstname, 0, 1) .
                    \core_text::substr($user->lastname, 0, 1)) : '';
                $out .= "<circle cx='$cx' cy='$cy' r='$r' fill='" . self::LINE . "'/>";
                $out .= "<text x='$cx' y='" . ($cy + 7) . "' text-anchor='middle' font-family='Inter,Arial,sans-serif' " .
                    "font-size='20' font-weight='700' fill='" . self::TEXT . "'>" . s($initials) . '</text>';
            }
            $out .= "<circle cx='$cx' cy='$cy' r='$r' fill='none' stroke='" . self::LINE . "' stroke-width='2'/>";
        }

        $lines = self::wrap($name, 17, 3);
        $size = 28;
        $lead = 34;
        $y = self::H - 36 - (count($lines) - 1) * $lead;
        foreach ($lines as $line) {
            $out .= "<text x='$x' y='$y' font-family='Inter,Arial,sans-serif' font-size='$size' font-weight='700' fill='" .
                self::TEXT . "'>" . s($line) . '</text>';
            $y += $lead;
        }
        return $out;
    }

    /**
     * The user's picture as a data URI, or null when they have none.
     *
     * @param \stdClass $user
     * @return string|null
     */
    protected static function picture_data_uri(\stdClass $user): ?string {
        if (empty($user->picture)) {
            return null;
        }
        $context = \context_user::instance($user->id, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        $fs = get_file_storage();
        foreach (['f1.png', 'f1.jpg', 'f1.gif'] as $filename) {
            $file = $fs->get_file($context->id, 'user', 'icon', 0, '/', $filename);
            if ($file && strpos($file->get_mimetype(), 'image/') === 0) {
                return 'data:' . $file->get_mimetype() . ';base64,' . base64_encode($file->get_content());
            }
        }
        return null;
    }

    /**
     * Greedy word wrap by character count; the last line gets an ellipsis when text is left over.
     *
     * @param string $text
     * @param int $width characters per line
     * @param int $maxlines
     * @return string[]
     */
    protected static function wrap(string $text, int $width, int $maxlines): array {
        // Break at spaces and after hyphens, underscores and closing brackets, which stay on the first line.
        $words = preg_split('/(?<=[-_)])|\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            while (\core_text::strlen($word) > $width) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = \core_text::substr($word, 0, $width);
                $word = \core_text::substr($word, $width);
            }
            $sep = ($line === '' || in_array(substr($line, -1), ['-', '_', ')'], true)) ? '' : ' ';
            if (\core_text::strlen($line . $sep . $word) <= $width) {
                $line .= $sep . $word;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        if (count($lines) > $maxlines) {
            $lines = array_slice($lines, 0, $maxlines);
            $last = \core_text::substr($lines[$maxlines - 1], 0, $width - 1);
            $lines[$maxlines - 1] = rtrim($last) . '…';
        }
        return $lines;
    }

    /**
     * Lines of code on the left half. Each line is a list of [text, colour] tokens.
     *
     * @param array $lines
     * @return string
     */
    protected static function code(array $lines): string {
        $out = self::window_dots();
        $y = 92;
        foreach ($lines as $tokens) {
            $out .= "<text x='36' y='$y' font-family='JetBrains Mono,Consolas,Menlo,monospace' font-size='17' xml:space='preserve'>";
            foreach ($tokens as [$text, $colour]) {
                $out .= "<tspan fill='$colour'>" . s($text) . '</tspan>';
            }
            $out .= '</text>';
            $y += 30;
        }
        return $out;
    }

    /**
     * Three window dots in the top left corner of the code panel.
     *
     * @return string
     */
    protected static function window_dots(): string {
        $out = '';
        foreach ([36, 56, 76] as $x) {
            $out .= "<circle cx='$x' cy='40' r='6' fill='" . self::LINE . "'/>";
        }
        return $out;
    }

    /**
     * Python drawing.
     *
     * @return string
     */
    protected static function art_python(): string {
        $k = self::TEXT;
        $m = self::MUTED;
        $d = self::DIM;
        return self::code([
            [['import', $k], [' pandas ', $m], ['as', $k], [' pd', $m]],
            [],
            [['scores', $m], [' = ', $d], ['pd.read_csv', $k], ['(', $d], ['"grades.csv"', $d], [')', $d]],
            [['by_class', $m], [' = ', $d], ['scores.groupby', $k], ['(', $d], ['"class"', $d], [')', $d]],
            [['print', $k], ['(', $d], ['by_class.mean', $m], ['())', $d]],
            [['# mean score by class', $d]],
        ]);
    }

    /**
     * SQL drawing.
     *
     * @return string
     */
    protected static function art_sql(): string {
        $k = self::TEXT;
        $m = self::MUTED;
        $d = self::DIM;
        return self::code([
            [['SELECT', $k], [' student, ', $m], ['AVG', $k], ['(score)', $m]],
            [['FROM', $k], [' submissions', $m]],
            [['WHERE', $k], [' graded ', $m], ['=', $d], [' TRUE', $k]],
            [['GROUP BY', $k], [' student', $m]],
            [['ORDER BY', $k], [' 2 ', $m], ['DESC', $k]],
            [['LIMIT', $k], [' 10', $m], [';', $d]],
        ]);
    }

    /**
     * Terminal drawing.
     *
     * @return string
     */
    protected static function art_terminal(): string {
        $k = self::TEXT;
        $m = self::MUTED;
        $d = self::DIM;
        return self::code([
            [['$ ', $d], ['ssh', $k], [' lab@server', $m]],
            [['$ ', $d], ['ls', $k], [' -l', $m], [' projects/', $m]],
            [['drwxr-x  report/', $d]],
            [['drwxr-x  src/', $d]],
            [['$ ', $d], ['make', $k], [' test', $m]],
            [['12 passed', $k], [' in 0.84s', $d]],
        ]);
    }

    /**
     * Bar chart drawing.
     *
     * @return string
     */
    protected static function art_bars(): string {
        $out = self::axes();
        $heights = [70, 120, 95, 160, 130, 190];
        $x = 76;
        foreach ($heights as $i => $bh) {
            $fill = $i === 5 ? self::TEXT : ($i % 2 ? self::MUTED : self::DIM);
            $out .= "<rect x='$x' y='" . (250 - $bh) . "' width='34' height='$bh' rx='4' fill='$fill'/>";
            $x += 50;
        }
        return $out;
    }

    /**
     * Line chart drawing.
     *
     * @return string
     */
    protected static function art_line(): string {
        $out = self::axes();
        $points = [[70, 210], [120, 180], [170, 195], [220, 140], [270, 150], [320, 95], [356, 70]];
        $path = implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $points));
        $area = "70,250 $path 356,250";
        $out .= "<polygon points='$area' fill='" . self::TEXT . "' fill-opacity='0.08'/>";
        $out .= "<polyline points='$path' fill='none' stroke='" . self::TEXT . "' stroke-width='3' stroke-linejoin='round'/>";
        foreach ($points as [$px, $py]) {
            $out .= "<circle cx='$px' cy='$py' r='5' fill='" . self::INK . "' stroke='" . self::TEXT . "' stroke-width='2'/>";
        }
        return $out;
    }

    /**
     * Neural network drawing: three layers of nodes and their edges.
     *
     * @return string
     */
    protected static function art_network(): string {
        $layers = [[90, [80, 150, 220]], [200, [60, 120, 180, 240]], [310, [115, 185]]];
        $out = '';
        for ($i = 0; $i < count($layers) - 1; $i++) {
            [$x1, $ys1] = $layers[$i];
            [$x2, $ys2] = $layers[$i + 1];
            foreach ($ys1 as $y1) {
                foreach ($ys2 as $y2) {
                    $out .= "<line x1='$x1' y1='$y1' x2='$x2' y2='$y2' stroke='" . self::LINE . "' stroke-width='2'/>";
                }
            }
        }
        foreach ($layers as $li => [$x, $ys]) {
            foreach ($ys as $y) {
                $fill = $li === 2 ? self::TEXT : self::INK;
                $out .= "<circle cx='$x' cy='$y' r='15' fill='$fill' stroke='" . self::MUTED . "' stroke-width='2'/>";
            }
        }
        return $out;
    }

    /**
     * Chart axes and light grid lines shared by the chart drawings.
     *
     * @return string
     */
    protected static function axes(): string {
        $out = '';
        foreach ([90, 130, 170, 210] as $gy) {
            $out .= "<line x1='60' y1='$gy' x2='364' y2='$gy' stroke='" . self::LINE . "' stroke-dasharray='4 6'/>";
        }
        $out .= "<line x1='60' y1='250' x2='364' y2='250' stroke='" . self::DIM . "' stroke-width='2'/>";
        $out .= "<line x1='60' y1='50' x2='60' y2='250' stroke='" . self::DIM . "' stroke-width='2'/>";
        return $out;
    }
}
