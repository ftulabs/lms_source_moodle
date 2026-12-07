// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * "Run examples" in the student's browser: replaces CodeRunner's Check button for supported
 * question types and runs the visible example tests with Python/SQLite in a Web Worker.
 * Hidden tests stay on the server and run once, when the attempt is submitted.
 *
 * @module     quizaccess_examlock/browsercheck
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/str'], function(Ajax, Str) {
    'use strict';

    var ANSWER_TOKEN = '@@EXAMLOCK_STUDENT_ANSWER@@';
    var RUN_TIMEOUT_MS = 10000;
    var START_TIMEOUT_MS = 120000;
    var KEYS = ['js_runexamples', 'js_running', 'js_loadingpython', 'js_examplespassed', 'js_hiddennote',
        'js_test', 'js_expected', 'js_got', 'js_timeout', 'js_runnerfailed'];
    var S = {};
    var base = '';
    var version = '0';
    var worker = null;
    var warm = null;
    var needSql = false;
    var seq = 0;
    var pending = {};
    var busy = Promise.resolve();

    function fill(str, a) {
        return str.replace(/\{\$a->(\w+)\}/g, function(_, k) {
            return a[k];
        }).replace(/\{\$a\}/g, a);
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

    // ---- worker ----------------------------------------------------------------------------
    function newWorker() {
        if (worker) {
            worker.terminate();
        }
        worker = new Worker(base + 'worker.js?v=' + version);
        warm = null;
        worker.onerror = function(e) {
            // The runtime could not load (network, stale cache...): fail now instead of spinning.
            var msg = (e && e.message) || 'worker failed to start';
            Object.keys(pending).forEach(function(id) {
                var p = pending[id];
                delete pending[id];
                clearTimeout(p.timer);
                p.reject(new Error(msg));
            });
            worker = null;
            warm = null;
        };
        worker.onmessage = function(e) {
            var p = pending[e.data.id];
            if (p) {
                delete pending[e.data.id];
                clearTimeout(p.timer);
                if (e.data.ok) {
                    p.resolve(e.data.result);
                } else {
                    p.reject(new Error(e.data.error));
                }
            }
        };
    }

    function call(msg, timeoutMs) {
        if (!worker) {
            newWorker();
        }
        return new Promise(function(resolve, reject) {
            var id = ++seq;
            msg.id = id;
            pending[id] = {resolve: resolve, reject: reject, timer: setTimeout(function() {
                delete pending[id];
                // Infinite loop or hang: the only way to stop Python is to kill the worker.
                newWorker();
                var err = new Error('timeout');
                err.timeout = true;
                reject(err);
            }, timeoutMs)};
            worker.postMessage(msg);
        });
    }

    function warmUp() {
        if (!warm) {
            warm = call({op: 'warmup', sql: needSql}, START_TIMEOUT_MS);
            warm.catch(function() {
                warm = null;
            });
        }
        return warm;
    }

    // ---- page ------------------------------------------------------------------------------
    function questionNode(slot) {
        var nodes = document.querySelectorAll('.que');
        for (var i = 0; i < nodes.length; i++) {
            var m = /^question-\d+-(\d+)$/.exec(nodes[i].id || '');
            if (m && parseInt(m[1], 10) === slot) {
                return nodes[i];
            }
        }
        return null;
    }

    function answerOf(que) {
        var ed = que.querySelector('.ace_editor');
        if (ed && ed.env && ed.env.editor) {
            return ed.env.editor.getValue();
        }
        var ta = que.querySelector('textarea[name$="_answer"]');
        return ta ? ta.value : '';
    }

    function escapePy(s) {
        // Same as qtype_coderunner_escapers::python (Twig filter e('py')).
        return s.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    }

    function pre(text) {
        var p = make('pre', 'examlock-pre');
        p.textContent = text;
        return p;
    }

    function render(box, q, results, error) {
        box.textContent = '';
        if (error) {
            box.appendChild(make('div', 'alert alert-danger', error));
            return;
        }
        var table = make('table', 'table table-sm coderunner-test-results examlock-results');
        var head = make('tr');
        ['', S.js_test, S.js_expected, S.js_got, ''].forEach(function(h) {
            head.appendChild(make('th', '', h));
        });
        table.appendChild(head);
        results.forEach(function(r, i) {
            var ex = q.examples[i];
            var ok = r.fraction >= 1;
            var tr = make('tr', ok ? 'examlock-pass' : 'examlock-fail');
            tr.appendChild(make('td', '', ''));
            // Outputs keep their exact layout (SQL columns); only the test code may wrap.
            [ex.testcode, ex.expected, r.got].forEach(function(text, col) {
                var td = make('td');
                var p = pre(text);
                if (col === 0) {
                    p.classList.add('examlock-wrap');
                }
                td.appendChild(p);
                tr.appendChild(td);
            });
            tr.appendChild(make('td', 'examlock-mark', ok ? '\u2714' : '\u2718'));
            table.appendChild(tr);
        });
        box.appendChild(table);
    }

    function runQuestion(q, que, button, box) {
        busy = busy.then(function() {
            button.disabled = true;
            box.textContent = '';
            var status = make('div', 'examlock-status small text-muted', S.js_running);
            box.appendChild(status);
            return warmUp().then(function() {
                                var answer = answerOf(que);
                var limitMs = (q.timelimit || RUN_TIMEOUT_MS / 1000) * 1000;
                var results = [];
                var chain = Promise.resolve();
                q.examples.forEach(function(ex) {
                    chain = chain.then(function() {
                        var msg = q.kind === 'sql' ? {
                            op: 'sql', answer: answer, testcode: ex.testcode, extra: ex.extra,
                            expected: ex.expected, columnwidths: q.widths
                        } : {
                            op: 'python', answer: answer, program: ex.program.split(ANSWER_TOKEN).join(escapePy(answer)),
                            stdin: ex.stdin
                        };
                        var prepare = msg.op === 'python' ?
                            call({op: 'prepare', answer: answer}, START_TIMEOUT_MS) : Promise.resolve();
                        return prepare.then(function() {
                            return call(msg, limitMs);
                        }).then(function(r) {
                            results.push(r);
                        }, function(err) {
                            if (!err.timeout) {
                                throw err;
                            }
                            results.push({fraction: 0, got: fill(S.js_timeout, limitMs / 1000)});
                        });
                    });
                });
                return chain.then(function() {
                    render(box, q, results, null);
                });
            }).catch(function(err) {
                render(box, q, [], fill(S.js_runnerfailed, String(err.message || err)));
            }).then(function() {
                button.disabled = false;
            });
        });
    }

    function setup(questions) {
        var checks = [];
        questions.forEach(function(q) {
            var que = questionNode(q.slot);
            if (!que) {
                return;
            }
            q.widths = JSON.parse(q.columnwidths || '[]');
            needSql = needSql || q.kind === 'sql';
            var check = que.querySelector('[type=submit][name$="_-submit"]');
            // Same look and label as CodeRunner's own Check button.
            var button = make('button', (check ? check.className : 'btn btn-secondary') + ' examlock-runbtn',
                check ? undefined : S.js_runexamples);
            if (check) {
                // Copy the label markup so CodeRunner's screen-reader-only text stays hidden.
                button.innerHTML = check.innerHTML;
            }
            button.type = 'button';
            var box = make('div', 'examlock-runbox');
            if (check) {
                // The server Check would run hidden tests on Jobe; examples run here instead.
                // It is hidden only once the in-browser runner has started (see below), so a
                // student whose browser cannot run Pyodide still has a working Check.
                checks.push(check);
                check.parentNode.insertBefore(button, check);
                var controls = check.closest('.im-controls') || check.parentNode;
                controls.parentNode.insertBefore(box, controls.nextSibling);
            } else {
                var anchor = que.querySelector('.formulation') || que;
                anchor.appendChild(button);
                anchor.appendChild(box);
            }
            button.addEventListener('click', function() {
                runQuestion(q, que, button, box);
            });
        });
        if (questions.length) {
            // Start Python in the background so the first run is quick.
            setTimeout(function() {
                warmUp().then(function() {
                    checks.forEach(function(check) {
                        check.style.display = 'none';
                    });
                    return null;
                }).catch(function() {
                    // Runner failed: CodeRunner's own Check stays visible; the error is shown
                    // when the student runs examples.
                });
            }, 1500);
        }
    }

    return {
        init: function(attemptid, runnerBase, runnerVersion) {
            base = runnerBase;
            version = runnerVersion || '0';
            Str.get_strings(KEYS.map(function(k) {
                return {key: k, component: 'quizaccess_examlock'};
            })).then(function(list) {
                KEYS.forEach(function(k, i) {
                    S[k] = list[i];
                });
                return Ajax.call([{methodname: 'quizaccess_examlock_get_examples', args: {attemptid: attemptid}}])[0];
            }).then(function(res) {
                setup(res.questions || []);
                return null;
            }).catch(function() {
                // Leave CodeRunner's own Check buttons in place if anything fails.
            });
        }
    };
});
