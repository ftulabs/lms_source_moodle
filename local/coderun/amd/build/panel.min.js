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
 * Run panel under each CodeRunner question of a quiz attempt: runs the code on the grader with
 * the student's own input and shows the output, without counting as a try.
 *
 * @module     local_coderun/panel
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/str'], function(Ajax, Str) {
    'use strict';

    var KEYS = ['run', 'runquery', 'notgraded', 'custominput', 'inputhelp', 'scratch', 'scratchhelp',
        'running', 'done', 'nooutput', 'compileerror', 'runtimeerror', 'timeout', 'memory', 'busy', 'error',
        'throttled', 'toolarge', 'stdout', 'stderr', 'truncated'];
    var S = {};
    var attemptid = 0;
    var uid = 0;

    var ICONS = {
        play: '<path d="M5 3.5v9l7.5-4.5z"/>',
        ok: '<path d="M6.5 11.2 3.3 8l-1.1 1.1 4.3 4.3 8-8-1.1-1.1z"/>',
        bad: '<path d="M8 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zm-.75 3h1.5v5h-1.5zm0 6h1.5v1.5h-1.5z"/>',
        clock: '<path d="M8 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zm0 1.5a5 5 0 1 1 0 10A5 5 0 0 1 8 3zm-.75 1.5v4.1l3.2 1.9.75-1.3-2.45-1.45V4.5z"/>',
        spin: ''
    };

    function icon(name) {
        var span = document.createElement('span');
        span.className = 'local-coderun-icon local-coderun-icon-' + name;
        span.setAttribute('aria-hidden', 'true');
        if (ICONS[name]) {
            span.innerHTML = '<svg viewBox="0 0 16 16" width="16" height="16" fill="currentColor">' +
                ICONS[name] + '</svg>';
        }
        return span;
    }

    function make(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) {
            n.className = cls;
        }
        if (text !== undefined) {
            n.textContent = text;
        }
        return n;
    }

    function fill(str, value) {
        return str.replace(/\{\$a\}/g, value);
    }

    // Seconds with the decimal separator of the page language (a comma in Vietnamese).
    function secs(value) {
        var lang = document.documentElement.lang || undefined;
        return Number(value).toLocaleString(lang, {maximumFractionDigits: 2});
    }

    function answerOf(que) {
        var ed = que.querySelector('.ace_editor');
        if (ed && ed.env && ed.env.editor) {
            return ed.env.editor.getValue();
        }
        var ta = que.querySelector('textarea.coderunner-answer');
        return ta ? ta.value : '';
    }

    // Open or closed state of the input and test code boxes, per question, for this browser tab.
    function remembered(key) {
        try {
            return window.sessionStorage.getItem(key) === '1';
        } catch (e) {
            return false;
        }
    }

    function remember(key, open) {
        try {
            window.sessionStorage.setItem(key, open ? '1' : '0');
        } catch (e) {
            // Storage unavailable: the box simply starts closed next time.
        }
    }

    // A labelled text box behind a toggle button.
    function field(panel, actions, slot, name, label, help) {
        var id = 'local-coderun-' + (++uid);
        var toggle = make('button', 'local-coderun-toggle', label);
        toggle.type = 'button';
        toggle.setAttribute('aria-controls', id);
        var box = make('div', 'local-coderun-field');
        box.id = id;
        var lab = make('label', 'local-coderun-label', label);
        lab.htmlFor = id + '-text';
        var text = make('textarea', 'local-coderun-text');
        text.id = id + '-text';
        text.rows = 4;
        text.spellcheck = false;
        text.setAttribute('autocomplete', 'off');
        // No name: the box is never part of the quiz form, so nothing in it is saved.
        var hint = make('div', 'local-coderun-help', help);
        hint.id = id + '-help';
        text.setAttribute('aria-describedby', hint.id);
        box.appendChild(lab);
        box.appendChild(text);
        box.appendChild(hint);
        var key = 'local_coderun_' + attemptid + '_' + slot + '_' + name;
        function show(open) {
            box.hidden = !open;
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        show(remembered(key));
        toggle.addEventListener('click', function() {
            var open = box.hidden;
            show(open);
            remember(key, open);
        });
        actions.appendChild(toggle);
        panel.appendChild(box);
        return text;
    }

    function block(parent, label, text, cls) {
        var wrap = make('div', 'local-coderun-block' + (cls ? ' ' + cls : ''));
        if (label) {
            wrap.appendChild(make('div', 'local-coderun-blocklabel', label));
        }
        wrap.appendChild(make('pre', 'local-coderun-pre', text));
        parent.appendChild(wrap);
    }

    function setStatus(view, kind, iconname, text) {
        view.status.className = 'local-coderun-status local-coderun-' + kind;
        view.status.textContent = '';
        view.status.appendChild(icon(iconname));
        view.status.appendChild(make('span', 'local-coderun-statustext', text));
    }

    function render(view, res) {
        var out = view.output;
        out.textContent = '';
        out.classList.toggle('local-coderun-sql', !!res.sql);
        var hasout = res.stdout !== '';
        switch (res.status) {
            case 'ok':
                setStatus(view, 'success', 'ok', fill(S.done, secs(res.seconds)));
                block(out, null, hasout ? res.stdout : S.nooutput, hasout ? '' : 'local-coderun-empty');
                if (res.stderr) {
                    block(out, S.stderr, res.stderr, 'local-coderun-stderr');
                }
                break;
            case 'compile':
                setStatus(view, 'danger', 'bad', S.compileerror);
                block(out, null, res.cmpinfo || res.stderr);
                break;
            case 'runtime':
            case 'memory':
                setStatus(view, 'danger', 'bad', res.status === 'memory' ? S.memory : S.runtimeerror);
                if (hasout) {
                    block(out, S.stdout, res.stdout);
                }
                if (res.stderr) {
                    block(out, S.stderr, res.stderr, 'local-coderun-stderr');
                }
                break;
            case 'timeout':
                setStatus(view, 'warning', 'clock', fill(S.timeout, secs(res.limit)));
                if (hasout) {
                    block(out, S.stdout, res.stdout);
                }
                break;
            case 'busy':
                setStatus(view, 'warning', 'clock', S.busy);
                break;
            case 'toolarge':
                setStatus(view, 'warning', 'bad', S.toolarge);
                break;
            default:
                setStatus(view, 'danger', 'bad', S.error);
                if (res.stderr) {
                    block(out, null, res.stderr);
                }
        }
        if (res.truncated) {
            out.appendChild(make('div', 'local-coderun-help', S.truncated));
        }
    }

    // Keeps the button disabled and counts down until the server accepts runs again.
    function countdown(view, seconds) {
        var left = Math.max(1, seconds);
        view.button.disabled = true;
        var tick = function() {
            if (left <= 0) {
                view.button.disabled = false;
                view.result.hidden = view.output.childNodes.length === 0;
                view.status.textContent = '';
                return;
            }
            setStatus(view, 'warning', 'clock', fill(S.throttled, left));
            left--;
            window.setTimeout(tick, 1000);
        };
        tick();
    }

    function run(view) {
        var button = view.button;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        view.result.hidden = false;
        view.output.classList.add('local-coderun-stale');
        setStatus(view, 'running', 'spin', S.running);

        Ajax.call([{methodname: 'local_coderun_run', args: {
            attemptid: attemptid,
            slot: view.slot,
            code: answerOf(view.que),
            stdin: view.input ? view.input.value : '',
            extra: view.scratch ? view.scratch.value : ''
        }}])[0].then(function(res) {
            view.output.classList.remove('local-coderun-stale');
            button.removeAttribute('aria-busy');
            if (res.status === 'throttled') {
                countdown(view, res.retryafter);
                return null;
            }
            render(view, res);
            button.disabled = false;
            return null;
        }).catch(function(err) {
            view.output.classList.remove('local-coderun-stale');
            button.removeAttribute('aria-busy');
            button.disabled = false;
            view.output.textContent = '';
            setStatus(view, 'danger', 'bad', S.error);
            // Moodle rejects with the exception's translated text in message, or in error for
            // some failures; show whichever is there so the student sees the reason.
            var reason = err && (err.message || err.error);
            if (reason) {
                block(view.output, null, reason);
            }
        });
    }

    function setup(que, slot) {
        var ta = que.querySelector('textarea.coderunner-answer');
        if (!ta || ta.readOnly) {
            return;
        }
        var sql = (ta.getAttribute('data-lang') || '').toLowerCase() === 'sql';

        var panel = make('div', 'local-coderun');
        var actions = make('div', 'local-coderun-actions');
        var button = make('button', 'local-coderun-run');
        button.type = 'button';
        button.appendChild(icon('play'));
        button.appendChild(make('span', null, sql ? S.runquery : S.run));
        actions.appendChild(button);
        actions.appendChild(make('span', 'local-coderun-note', S.notgraded));
        panel.appendChild(actions);

        var view = {que: que, slot: slot, button: button, input: null, scratch: null};
        if (!sql) {
            view.input = field(panel, actions, slot, 'input', S.custominput, S.inputhelp);
            view.scratch = field(panel, actions, slot, 'scratch', S.scratch, S.scratchhelp);
        }
        view.result = make('div', 'local-coderun-result');
        view.result.hidden = true;
        view.status = make('div', 'local-coderun-status');
        view.status.setAttribute('aria-live', 'polite');
        view.output = make('div', 'local-coderun-output');
        view.result.appendChild(view.status);
        view.result.appendChild(view.output);
        panel.appendChild(view.result);

        button.addEventListener('click', function() {
            run(view);
        });

        // Below the editor, in its own row, away from CodeRunner's Check button.
        var anchor = ta.closest('.answer') || ta.parentNode;
        anchor.parentNode.insertBefore(panel, anchor.nextSibling);
    }

    return {
        init: function(attempt) {
            attemptid = attempt;
            var ques = [];
            document.querySelectorAll('.que.coderunner').forEach(function(que) {
                var m = /^question-\d+-(\d+)$/.exec(que.id || '');
                if (m) {
                    ques.push([que, parseInt(m[1], 10)]);
                }
            });
            if (!ques.length) {
                return;
            }
            Str.get_strings(KEYS.map(function(k) {
                return {key: k, component: 'local_coderun'};
            })).then(function(strings) {
                KEYS.forEach(function(k, i) {
                    S[k] = strings[i];
                });
                ques.forEach(function(q) {
                    setup(q[0], q[1]);
                });
                return null;
            }).catch(function() {
                // Without its strings the panel is not shown; the question works as before.
            });
        }
    };
});
