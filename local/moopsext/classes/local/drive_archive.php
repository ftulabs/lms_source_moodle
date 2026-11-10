<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Google Drive exam archive through rclone. The remote "archive" in RCLONE_CONF is rooted at
 * the archive folder (root_folder_id), so every path here is relative to it:
 *   <term folder>/<class folder>/<files>
 * Existing folders are matched loosely (their names are hand-made and inconsistent:
 * "2025-2026 - Kỳ 1 - Giai đoạn 1", "2026 - 2027- Kỳ 1 - Giai đoạn 1", "TIN314(2627-1)GD1.1 - Minh").
 */
class drive_archive {

    const RCLONE = '/usr/bin/rclone';
    const DEFAULT_CONF = '/etc/moopsext/rclone.conf';
    const REMOTE = 'archive:';

    private static function conf(): string {
        return get_config('local_moopsext', 'rcloneconf') ?: self::DEFAULT_CONF;
    }

    /** Run rclone; returns stdout, throws a user-facing error on failure. */
    private static function rclone(array $args, int $timeout = 600): string {
        $cmd = array_merge([self::RCLONE, '--config', self::conf(), '--contimeout', '15s', '--timeout', '60s'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw requester::error('Could not start rclone on the Moodle server.');
        }
        stream_set_timeout($pipes[1], $timeout);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0) {
            throw requester::error('Google Drive error: ' . trim(\core_text::substr($err, -300)));
        }
        return $out;
    }

    /** Sub-folders of a path: [name => id]. */
    public static function folders(string $path): array {
        try {
            $raw = self::rclone(['lsjson', '--dirs-only', self::REMOTE . $path], 60);
        } catch (\moodle_exception $e) {
            if (stripos($e->getMessage(), 'directory not found') !== false) {
                return [];  // Folder does not exist yet; upload() creates it.
            }
            throw $e;
        }
        $json = json_decode($raw, true) ?: [];
        $out = [];
        foreach ($json as $d) {
            $out[$d['Name']] = $d['ID'] ?? '';
        }
        return $out;
    }

    /** [term folder, class folder, existed?] for a course, matching existing folders when possible. */
    public static function target(\stdClass $course): array {
        $t = exam_content::term($course->shortname);
        $termname = null;
        foreach (array_keys(self::folders('')) as $name) {
            if (self::term_key($name) === [$t['y1'], $t['ky'], (int)$t['giaidoan']]) {
                $termname = $name;
                break;
            }
        }
        $termexists = $termname !== null;
        if (!$termexists) {
            if (!$t['y1'] || !$t['ky']) {
                throw requester::error("Cannot work out the term from short name '{$course->shortname}'; "
                    . 'give the Drive folder explicitly.');
            }
            $termname = $t['ky'] === 3
                ? sprintf('%d - %d- Kỳ 3 (kì hè) - Giai đoạn 3', $t['y1'], $t['y1'] + 1)
                : sprintf('%d - %d- Kỳ %d - Giai đoạn %s', $t['y1'], $t['y1'] + 1, $t['ky'], $t['giaidoan'] ?: '1');
        }
        $classname = null;
        if ($termexists) {
            $want = self::norm($course->shortname);
            foreach (array_keys(self::folders($termname)) as $name) {
                if (strpos(self::norm($name), $want) === 0) {
                    $classname = $name;
                    break;
                }
            }
        }
        $classexists = $classname !== null;
        $classname = $classname ?? trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $course->fullname));
        return [$termname, $classname, $termexists && $classexists];
    }

    /** Copy every file of $localdir into $remotepath (created if missing). Never deletes remote files. */
    public static function upload(string $localdir, string $remotepath): void {
        self::rclone(['copy', '--no-traverse', $localdir, self::REMOTE . $remotepath]);
    }

    /** Browser URL of a folder path, '' if unknown. */
    public static function folder_url(string $parent, string $name): string {
        $id = self::folders($parent)[$name] ?? '';
        return $id ? "https://drive.google.com/drive/folders/{$id}" : '';
    }

    private static function term_key(string $name): ?array {
        if (!preg_match('/(\d{4})\s*-\s*\d{4}/u', $name, $y) || !preg_match('/Kỳ\s*(\d)/iu', $name, $k)) {
            return null;
        }
        preg_match('/Giai\s*đoạn\s*(\d)/iu', $name, $g);
        return [(int)$y[1], (int)$k[1], (int)($g[1] ?? 0)];
    }

    /** "TIN314(2627-HK1)GD1.1" and "TIN314(2627-1)GD1.1 - Minh" normalise to a common prefix. */
    private static function norm(string $s): string {
        $s = \core_text::strtoupper($s);
        $s = str_replace(['Đ', 'HK', ' '], ['D', '', ''], $s);
        return preg_replace('/[^A-Z0-9().]/u', '', $s);
    }
}
