"""Emulate SQLite 3.45.1 CLI shell output for non-interactive scripts."""

import re
import sqlite3
import sys
import unicodedata
from typing import List, Optional, Tuple


AUTO_WRAP = 60


def _display_width(s: str) -> int:
    w = 0
    for ch in s:
        eaw = unicodedata.east_asian_width(ch)
        if eaw in ("W", "F"):
            w += 2
        elif unicodedata.category(ch).startswith("M"):
            w += 0
        else:
            w += 1
    return w


def _val_to_str(v: object) -> str:
    if v is None:
        return ""
    if isinstance(v, int):
        return str(v)
    if isinstance(v, float):
        # SQLite's "%!.15g": always a decimal point in the mantissa; zero has no sign.
        if v == 0:
            return "0.0"
        s = "%.15g" % v
        if "n" in s:  # inf / nan
            return s.replace("inf", "Inf")
        mantissa, _, exponent = s.partition("e")
        if "." not in mantissa:
            mantissa += ".0"
        return mantissa + ("e" + exponent if exponent else "")
    if isinstance(v, bytes):
        # The shell prints a BLOB as a C string: it stops at the first zero byte.
        return v.split(b"\x00", 1)[0].decode("utf-8", "replace")
    return str(v)


def _split_statements(chunk: str) -> List[str]:
    stmts: List[str] = []
    cur: List[str] = []
    i = 0
    n = len(chunk)
    in_sq = False
    in_dq = False
    in_br = False
    in_bt = False
    in_line_c = False
    in_block_c = False

    while i < n:
        c = chunk[i]
        nxt = chunk[i + 1] if i + 1 < n else ""

        if in_line_c:
            cur.append(c)
            if c == "\n":
                in_line_c = False
            i += 1
            continue

        if in_block_c:
            cur.append(c)
            if c == "*" and nxt == "/":
                cur.append(nxt)
                i += 2
                in_block_c = False
                continue
            i += 1
            continue

        if in_sq:
            cur.append(c)
            if c == "'":
                if nxt == "'":
                    cur.append(nxt)
                    i += 2
                    continue
                in_sq = False
            i += 1
            continue

        if in_dq:
            cur.append(c)
            if c == '"':
                if nxt == '"':
                    cur.append(nxt)
                    i += 2
                    continue
                in_dq = False
            i += 1
            continue

        if in_br:
            cur.append(c)
            if c == "]":
                in_br = False
            i += 1
            continue

        if in_bt:
            cur.append(c)
            if c == "`":
                in_bt = False
            i += 1
            continue

        if c == "-" and nxt == "-":
            in_line_c = True
            cur.append(c)
            i += 1
            continue

        if c == "/" and nxt == "*":
            in_block_c = True
            cur.append(c)
            cur.append(nxt)
            i += 2
            continue

        if c == "'":
            in_sq = True
            cur.append(c)
            i += 1
            continue

        if c == '"':
            in_dq = True
            cur.append(c)
            i += 1
            continue

        if c == "[":
            in_br = True
            cur.append(c)
            i += 1
            continue

        if c == "`":
            in_bt = True
            cur.append(c)
            i += 1
            continue

        if c == ";":
            stmt = "".join(cur).strip()
            if stmt:
                stmts.append(stmt)
            cur = []
            i += 1
            continue

        cur.append(c)
        i += 1

    tail = "".join(cur).strip()
    if tail:
        stmts.append(tail)
    return stmts


def _is_only_ws_or_comments(text: str) -> bool:
    t = text
    t = re.sub(r"--[^\n]*", "", t)
    t = re.sub(r"/\*.*?\*/", "", t, flags=re.DOTALL)
    return t.strip() == ""


def _print_result(
    cur: sqlite3.Cursor,
    headers_on: bool,
    widths: Optional[List[int]],
    out: List[str],
) -> None:
    if cur.description is None:
        return
    cols = [d[0] for d in cur.description]
    rows = cur.fetchall()
    if not rows:
        return

    n = len(cols)
    col_widths: List[int] = []
    for i in range(n):
        if widths is not None and i < len(widths) and widths[i] != 0:
            col_widths.append(abs(widths[i]))
        else:
            max_w = _display_width(cols[i])
            for r in rows:
                # A value with line breaks is shown on several lines: size by its longest line.
                for part in _val_to_str(r[i]).split("\n"):
                    max_w = max(max_w, _display_width(part))
            # sqlite 3.45 column mode wraps automatically sized columns at 60 characters.
            col_widths.append(min(max_w, AUTO_WRAP))

    def fixed(i: int) -> bool:
        return widths is not None and i < len(widths) and widths[i] != 0

    def pad(i: int, text: str) -> str:
        w = col_widths[i]
        if widths is not None and i < len(widths) and widths[i] < 0:
            return " " * max(0, w - _display_width(text)) + text
        return text + " " * max(0, w - _display_width(text))

    def chunks(i: int, text: str) -> List[str]:
        # The 3.45 shell wraps text wider than an explicit .width into width-sized pieces.
        w = col_widths[i]
        pieces: List[str] = []
        for part in text.split("\n"):
            if len(part) <= w:
                pieces.append(part)
            else:
                pieces.extend(part[k:k + w] for k in range(0, len(part), w))
        return pieces

    if headers_on:
        # Headers are cut to an explicit width, never wrapped.
        out.append("  ".join(pad(i, cols[i][:col_widths[i]] if fixed(i) else cols[i])
                             for i in range(n)) + "\n")
        out.append("  ".join("-" * w for w in col_widths) + "\n")
    blocks = []
    for r in rows:
        cells = [chunks(i, _val_to_str(v)) for i, v in enumerate(r)]
        height = max(len(c) for c in cells)
        lines = ["  ".join(pad(i, cells[i][k] if k < len(cells[i]) else "") for i in range(n)) + "\n"
                 for k in range(height)]
        blocks.append((height, "".join(lines)))
    # If any row wrapped, the shell separates every row with a blank line.
    sep = "\n" if any(h > 1 for h, _ in blocks) else ""
    out.append(sep.join(text for _, text in blocks))


def run_script(conn: sqlite3.Connection, script: str) -> Tuple[str, str]:
    out: List[str] = []
    err: List[str] = []
    mode = "list"
    headers_on = False
    widths: Optional[List[int]] = None
    buf = ""
    buf_start_line = 1
    lines = script.split("\n")

    for line_no, line in enumerate(lines, start=1):
        stripped = line.lstrip()
        if not buf and stripped.startswith("."):
            parts = stripped.split(None, 1)
            cmd = parts[0]
            args = parts[1] if len(parts) > 1 else ""
            if cmd == ".mode":
                if args.strip() == "column":
                    mode = "column"
            elif cmd == ".headers":
                headers_on = args.strip() == "on"
            elif cmd == ".width":
                try:
                    widths = [int(x) for x in args.split()]
                except ValueError:
                    pass
            continue

        if not buf:
            buf_start_line = line_no
        buf += line + "\n"

        if sqlite3.complete_statement(buf):
            if _is_only_ws_or_comments(buf):
                buf = ""
                continue
            stmts = _split_statements(buf)
            for stmt in stmts:
                try:
                    cur = conn.execute(stmt)
                    if mode == "column":
                        _print_result(cur, headers_on, widths, out)
                except sqlite3.Error as e:
                    msg = str(e)
                    if "syntax error" in msg.lower() or "near" in msg.lower():
                        err.append(f"Parse error near line {buf_start_line}: {msg}\n")
                    else:
                        err.append(f"Runtime error near line {buf_start_line}: {msg}\n")
            buf = ""

    if buf and not _is_only_ws_or_comments(buf):
        stmts = _split_statements(buf)
        for stmt in stmts:
            try:
                cur = conn.execute(stmt)
                if mode == "column":
                    _print_result(cur, headers_on, widths, out)
            except sqlite3.Error as e:
                msg = str(e)
                if "syntax error" in msg.lower() or "near" in msg.lower():
                    err.append(f"Parse error near line {buf_start_line}: {msg}\n")
                else:
                    err.append(f"Runtime error near line {buf_start_line}: {msg}\n")

    return "".join(out), "".join(err)


if __name__ == "__main__":
    if len(sys.argv) != 2:
        print("Usage: python3 sqlcli.py DB_PATH < script", file=sys.stderr)
        sys.exit(1)
    db_path = sys.argv[1]
    conn = sqlite3.connect(db_path)
    script = sys.stdin.read()
    stdout_text, stderr_text = run_script(conn, script)
    sys.stdout.write(stdout_text)
    sys.stderr.write(stderr_text)
    conn.close()
