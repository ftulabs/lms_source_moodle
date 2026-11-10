<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Runs teacher-assistant Python on the Jobe cluster (no network, no Moodle secrets, throw-away dir).
 *
 * Input files, the pure-Python spreadsheet libraries (sandbox/pylibs.zip: openpyxl, xlrd, xlsxwriter;
 * Jobe already has pandas/numpy/matplotlib) and the code are embedded in one program, so nothing
 * depends on which Jobe node the load balancer picks. The code runs in ./work; every file it creates
 * or changes there comes back base64 after a marker line on stdout.
 */
class sandbox {

    /** Total input bytes accepted (inputs travel base64 inside the Jobe source). */
    const MAX_INPUT = 6 * 1024 * 1024;
    /** Output files larger than this (all together) are dropped with a note. */
    const MAX_OUTPUT = 6 * 1024 * 1024;
    const MARKER = '<<<MOOPSEXT_FILES_7f3a>>>';

    /**
     * @param string $code Python source
     * @param array $files [filename => bytes]
     * @param int $cputime seconds (1..50)
     * @return array {ok, outcome, stdout, stderr, files: [filename => bytes]}
     */
    public static function run(string $code, array $files, int $cputime = 30): array {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/coderunner/classes/sandbox.php');
        require_once($CFG->dirroot . '/question/type/coderunner/classes/jobesandbox.php');

        $inputs = [];
        $total = 0;
        foreach ($files as $name => $bytes) {
            $name = clean_param($name, PARAM_FILE);
            if ($name === '' || $name[0] === '.') {
                throw requester::error("Bad input file name '{$name}'.");
            }
            $total += strlen($bytes);
            $inputs[$name] = base64_encode($bytes);
        }
        if ($total > self::MAX_INPUT) {
            throw requester::error('Input files too large for the sandbox (max 6 MB together).');
        }
        $libs = base64_encode(file_get_contents(__DIR__ . '/../../sandbox/pylibs.zip'));
        $program = self::program(base64_encode($code), base64_encode(json_encode((object)$inputs)), $libs);

        $jobe = new \qtype_coderunner_jobesandbox();
        $params = ['cputime' => max(1, min(50, $cputime)), 'memorylimit' => 1000, 'streamsize' => 10,
            'numprocs' => 20];
        $r = $jobe->execute($program, 'python3', '', null, $params, false);
        if (!empty($r->error)) {
            throw requester::error('Sandbox unavailable (Jobe error ' . $r->error . '): ' . substr((string)($r->stderr ?? ''), 0, 300));
        }
        [$stdout, $outfiles] = self::split_output((string)$r->output);
        $limits = [13 => 'time limit exceeded', 17 => 'memory limit exceeded', 30 => 'output limit exceeded',
            19 => 'illegal system call', 31 => 'abnormal termination'];
        $stderr = (string)($r->stderr ?? '');
        if (isset($limits[(int)$r->result])) {
            $stderr = trim($stderr . "\n[sandbox: " . $limits[(int)$r->result] . ']');
        }
        return ['ok' => $stderr === '' && (int)$r->result === 15, 'outcome' => (int)$r->result,
            'stdout' => $stdout, 'stderr' => $stderr, 'files' => $outfiles];
    }

    /** [stdout without the marker block, [filename => bytes]] */
    public static function split_output(string $out): array {
        $pos = strrpos($out, self::MARKER);
        if ($pos === false) {
            return [$out, []];
        }
        $decoded = json_decode(trim(substr($out, $pos + strlen(self::MARKER))), true);
        $files = [];
        foreach (is_array($decoded) ? $decoded : [] as $name => $b64) {
            $bytes = base64_decode((string)$b64, true);
            if ($bytes !== false) {
                $files[(string)$name] = $bytes;
            }
        }
        return [rtrim(substr($out, 0, $pos), "\n"), $files];
    }

    private static function program(string $codeb64, string $inputsb64, string $libsb64): string {
        $marker = self::MARKER;
        $maxout = self::MAX_OUTPUT;
        return <<<PY
import base64, json, os, sys, traceback
os.environ["MPLBACKEND"] = "Agg"
os.environ["MPLCONFIGDIR"] = os.path.abspath(".mpl")
with open("_pylibs.zip", "wb") as _f:
    _f.write(base64.b64decode("{$libsb64}"))
sys.path.insert(0, os.path.abspath("_pylibs.zip"))
os.makedirs("work", exist_ok=True)
os.chdir("work")
for _n, _b in json.loads(base64.b64decode("{$inputsb64}").decode()).items():
    with open(_n, "wb") as _f:
        _f.write(base64.b64decode(_b))
_before = {}
for _r, _d, _fs in os.walk("."):
    for _n in _fs:
        _p = os.path.join(_r, _n)
        _before[_p] = (os.path.getmtime(_p), os.path.getsize(_p))
try:
    exec(compile(base64.b64decode("{$codeb64}").decode("utf-8"), "code.py", "exec"), {"__name__": "__main__"})
except SystemExit:
    pass
except BaseException:
    traceback.print_exc()
sys.stdout.flush()
sys.stderr.flush()
_out, _size, _dropped = {}, 0, []
for _r, _d, _fs in os.walk("."):
    _d[:] = [x for x in _d if not x.startswith((".", "__pycache__"))]
    for _n in sorted(_fs):
        _p = os.path.join(_r, _n)
        if _before.get(_p) == (os.path.getmtime(_p), os.path.getsize(_p)):
            continue
        _rel = os.path.relpath(_p, ".").replace(os.sep, "_")
        _s = os.path.getsize(_p)
        if _size + _s > {$maxout}:
            _dropped.append(_rel)
            continue
        _size += _s
        with open(_p, "rb") as _f:
            _out[_rel] = base64.b64encode(_f.read()).decode()
if _dropped:
    print("[sandbox: output files too large, dropped: " + ", ".join(_dropped) + "]")
print("\\n{$marker}" + json.dumps(_out))
PY;
    }
}
