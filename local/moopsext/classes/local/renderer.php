<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Runs the Python renderer (tools/moopsext_render/render.py, installed outside the web root at
 * /opt/moopsext/render.py) to turn JSON into an exam .docx or a grade-sheet .xlsx.
 */
class renderer {

    const DEFAULT_PATH = '/opt/moopsext/render.py';

    /** Render and return the file path inside a per-request temp directory. */
    public static function render(string $kind, array $data, string $filename): string {
        $script = get_config('local_moopsext', 'rendererpath') ?: self::DEFAULT_PATH;
        if (!is_readable($script)) {
            throw requester::error("Renderer {$script} is not installed on the Moodle server.");
        }
        $out = make_request_directory() . '/' . clean_filename($filename);
        $cmd = ['/usr/bin/python3', $script, $kind, $out];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw requester::error('Could not start the document renderer.');
        }
        fwrite($pipes[0], json_encode($data, JSON_UNESCAPED_UNICODE));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_file($out)) {
            debugging("render.py {$kind} failed ({$code}): {$stderr} {$stdout}", DEBUG_DEVELOPER);
            throw requester::error('Rendering the document failed: ' . trim(\core_text::substr($stderr, -300)));
        }
        return $out;
    }
}
