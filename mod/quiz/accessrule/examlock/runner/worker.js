/* Web Worker for quizaccess_examlock "Run examples": Python/SQLite in the browser (Pyodide).
 *
 * Messages in:  {id, op: 'warmup'|'python'|'sql', ...args}
 * Messages out: {id, ok: true, result: {fraction, got}} or {id, ok: false, error}
 * The page terminates this worker if a run takes too long (infinite loop).
 */
/* eslint-disable no-restricted-globals */
'use strict';

const BASE = new URL('./', self.location.href).href;
// Versioned paths: a new runtime or runner never mixes with cached old files.
const VERSION = new URL(self.location.href).searchParams.get('v') || '0';
const PY = 'py-0.26.4/';
const SQLGLOT_WHEEL = PY + 'extras/sqlglot-29.0.1-py3-none-any.whl';
// Pure-Python libraries Jobe has that Pyodide does not ship, at Jobe's exact versions.
const EXTRAS = {
    dill: 'dill-0.3.8-py3-none-any.whl',
    toml: 'toml-0.10.2-py2.py3-none-any.whl',
    tomlkit: 'tomlkit-0.12.4-py3-none-any.whl',
    chardet: 'chardet-5.2.0-py3-none-any.whl',
    colorama: 'colorama-0.4.6-py2.py3-none-any.whl',
    appdirs: 'appdirs-1.4.4-py2.py3-none-any.whl',
    sqlglot: 'sqlglot-29.0.1-py3-none-any.whl',
};
const DB_FILE = 'AdventureWorksLT2019.db';

let pyodideReady = null;
let sqlReady = null;

function startPython() {
    if (!pyodideReady) {
        pyodideReady = (async () => {
            importScripts(BASE + PY + 'pyodide.js');
            // eslint-disable-next-line no-undef
            const py = await loadPyodide({indexURL: BASE + PY});
            for (const name of ['sqlcli.py', 'examlock_runner.py']) {
                const text = await (await fetch(BASE + name + '?v=' + VERSION)).text();
                py.FS.writeFile('/home/pyodide/' + name, text);
            }
            // Reading past the test's stdin must give EOFError, as on Jobe.
            py.setStdin({stdin: () => null});
            await py.loadPackage('sqlite3');
            // Like Jobe: no display, so matplotlib must use its file-only backend.
            py.runPython('import os, sys; os.environ["MPLBACKEND"] = "Agg"; '
                + 'sys.path.insert(0, "/home/pyodide"); import examlock_runner');
            return py;
        })();
    }
    return pyodideReady;
}

function startSql() {
    if (!sqlReady) {
        sqlReady = (async () => {
            const py = await startPython();
            await py.loadPackage(BASE + SQLGLOT_WHEEL);
            const resp = await fetch(BASE + DB_FILE, {cache: 'force-cache'});
            if (!resp.ok) {
                throw new Error('database download failed (' + resp.status + ')');
            }
            py.FS.writeFile('/tmp/examlock_master.db', new Uint8Array(await resp.arrayBuffer()));
            return py;
        })();
    }
    return sqlReady;
}

async function run(msg) {
    if (msg.op === 'warmup') {
        await (msg.sql ? startSql() : startPython());
        return {fraction: 0, got: ''};
    }
    const py = msg.op === 'sql' ? await startSql() : await startPython();
    if (msg.op === 'prepare' || msg.op === 'python') {
        // Load libraries the code imports (e.g. numpy) from ftds.online; unknown ones raise
        // ImportError in the program itself, like on Jobe.
        try {
            const code = msg.answer || msg.program;
            const names = py.pyodide_py.code.find_imports(code).toJs();
            for (const name of names) {
                if (EXTRAS[name]) {
                    await py.loadPackage(BASE + PY + 'extras/' + EXTRAS[name]);
                }
            }
            await py.loadPackagesFromImports(code);
        } catch (e) {
            // Not available in the browser: the run reports the ImportError.
        }
    }
    if (msg.op === 'prepare') {
        return {fraction: 0, got: ''};
    }
    py.globals.set('EXAMLOCK_ARGS', JSON.stringify(msg));
    const out = py.runPython(`
import json, examlock_runner as R
_a = json.loads(EXAMLOCK_ARGS)
json.dumps(R.run_python(_a["program"], _a.get("stdin", "")) if _a["op"] == "python"
           else R.run_sql(_a["answer"], _a.get("testcode", ""), _a.get("extra", ""),
                          _a.get("expected", ""), _a.get("columnwidths") or []))
`);
    return JSON.parse(out);
}

self.onmessage = async (event) => {
    const msg = event.data || {};
    try {
        self.postMessage({id: msg.id, ok: true, result: await run(msg)});
    } catch (e) {
        self.postMessage({id: msg.id, ok: false, error: String((e && e.message) || e).slice(0, 500)});
    }
};
