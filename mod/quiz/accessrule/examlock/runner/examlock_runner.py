"""Browser-side runner for quizaccess_examlock (runs inside Pyodide in a Web Worker).

Mirrors the FTDS CodeRunner prototypes so "Run examples" agrees with Jobe:
- python3_ftds: the question's own Twig-expanded template is executed unchanged; it prints a
  JSON line {"fraction", "got"} exactly as on Jobe.
- sql_AdventureWorksLT2019: same steps as the prototype template (sqlglot T-SQL -> SQLite,
  sqlite3 shell in column mode with headers), compared like CodeRunner's EqualityGrader.
"""

import contextlib
import io
import json
import shutil
import sqlite3
import sys

import sqlcli

DB_MASTER = "/tmp/examlock_master.db"
DB_WORKING = "/tmp/examlock_working.db"


def clean(text: str) -> str:
    """CodeRunner's qtype_coderunner_util::clean: rstrip lines, drop trailing blank lines."""
    if text.strip() == "":
        return ""
    lines = [line.rstrip() for line in text.split("\n")]
    while lines and lines[-1] == "":
        lines.pop()
    return "\n".join(lines)


def run_python(program: str, stdin: str) -> dict:
    """Run one expanded python3_ftds test program; return {"fraction", "got"}."""
    out = io.StringIO()
    old_stdin = sys.stdin
    sys.stdin = io.StringIO(stdin or "")
    try:
        with contextlib.redirect_stdout(out):
            try:
                exec(compile(program, "__tester__.py", "exec"), {"__name__": "__main__"})
            except SystemExit:
                pass
    except BaseException as exc:  # noqa: BLE001 - report anything to the student
        return {"fraction": 0.0, "got": "***Error***\n" + type(exc).__name__ + ": " + str(exc)}
    finally:
        sys.stdin = old_stdin
    lines = [line for line in out.getvalue().splitlines() if line.strip()]
    try:
        result = json.loads(lines[-1])
        got = str(result.get("got", "")).replace("/lib/python312.zip/", "/usr/lib/python3.12/")
        return {"fraction": float(result.get("fraction", 0)), "got": got}
    except (IndexError, ValueError):
        return {"fraction": 0.0, "got": out.getvalue()}


def run_sql(answer: str, testcode: str, extra: str, expected: str, column_widths: list) -> dict:
    """Run one SQL example exactly like the sql_AdventureWorksLT2019 template."""
    student_answer = (answer or "").rstrip()
    if not student_answer.endswith(";"):
        student_answer += ";"
    try:
        import sqlglot  # noqa: PLC0415 - loaded lazily, only SQL questions need it

        student_answer = "\n".join(sqlglot.transpile(student_answer, read="tsql", write="sqlite"))
    except Exception:  # noqa: BLE001 - the template also falls back to the raw SQL
        pass
    controls = [".mode column", ".headers on"]
    if column_widths:
        controls.append(".width " + " ".join(str(w) for w in column_widths))
    prelude = "\n".join(controls) + "\n"
    script = "\n".join([prelude, extra or "", student_answer, testcode or ""])

    shutil.copyfile(DB_MASTER, DB_WORKING)
    conn = sqlite3.connect(DB_WORKING)
    try:
        stdout, stderr = sqlcli.run_script(conn, script)
    finally:
        conn.close()
    if stderr.strip():
        # The template raises "sqlite3 error" and the question scores 0 for this run.
        return {"fraction": 0.0, "got": "***Error***\n" + stderr.strip()}
    got = stdout + "\n"  # the template does print(output)
    return {"fraction": 1.0 if clean(got) == clean(expected) else 0.0, "got": got}
