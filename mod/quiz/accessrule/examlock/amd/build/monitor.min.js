// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Student-side exam monitor: fullscreen gate, departure logging, call-back,
 * paste control, checkpoints and supervisor messages.
 *
 * Written as a plain AMD module so the build file is a straight copy.
 *
 * @module     quizaccess_examlock/monitor
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/str'], function(Ajax, Str) {
    'use strict';

    var HEARTBEAT_MS = 10000;
    var CHECKPOINT_MIN_MS = 20000;
    var DEPART_MIN_MS = 500;
    var NOTIFY_EVERY_MS = 20000;
    var SHORT_PASTE = 12;
    var STRING_KEYS = ['js_monitored', 'js_departures', 'js_offline', 'js_submitted', 'js_starttitle',
        'js_starttext', 'js_lefttitle', 'js_lefttext', 'js_fsbutton', 'js_fsfailed', 'js_returntitle',
        'js_notifybody', 'js_pasteblocked', 'js_devtools', 'js_message', 'js_dismiss', 'js_savedcopy',
        'js_savedcopytitle', 'js_savedcopyhelp', 'js_close', 'js_bannerstart', 'js_bannerrecorded'];

    var S = {};
    var attemptid = 0;
    var prefix = '';
    var timers = [];
    var el = {};
    var st = {
        entered: false, resumeUntil: 0, examNav: 0, away: false, reason: '', since: 0, leaving: false, finished: false,
        departures: 0, lastDeparture: null, queue: [], lastmsgid: 0, inflight: false, online: true,
        lastSentCkpt: '', lastSentAt: 0, lastLocalCkpt: '', fsSupported: true, devtoolsOpen: false,
        lastContextLog: 0, originalTitle: document.title, notification: null, lastNotify: 0
    };

    // ---- storage -------------------------------------------------------------------------
    function save(k, v) {
        try {
            window.localStorage.setItem(prefix + k, JSON.stringify(v));
        } catch (e) {
            // Storage full or blocked: monitoring still works, only offline backup is lost.
        }
    }
    function load(k, dflt) {
        try {
            var v = window.localStorage.getItem(prefix + k);
            return v === null ? dflt : JSON.parse(v);
        } catch (e) {
            return dflt;
        }
    }

    // ---- helpers -------------------------------------------------------------------------
    function fmtDur(ms) {
        var s = Math.max(0, Math.round(ms / 1000));
        var m = Math.floor(s / 60);
        s = s % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }
    function fmtTime(t) {
        return new Date(t).toLocaleTimeString();
    }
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
    function isFullscreen() {
        return !!(document.fullscreenElement || document.webkitFullscreenElement);
    }

    function notFullscreen() {
        return st.fsSupported && !isFullscreen() && !inPageGrace();
    }

    // Browsers always leave fullscreen when a new page loads (next question, review...).
    var PAGE_GRACE_MS = 20000;
    function fsKey() {
        return 'examlock:fs:' + attemptid;
    }

    function inPageGrace() {
        return st.resumeUntil > Date.now();
    }

    // Is this URL one of the exam's own pages (another question, the summary, submitting)?
    function isExamUrl(href) {
        try {
            var u = new URL(href, window.location.href);
            if (u.origin !== window.location.origin) {
                return false;
            }
            if (!/\/mod\/quiz\/(attempt|summary|processattempt|review)\.php$/.test(u.pathname)) {
                return false;
            }
            var a = u.searchParams.get('attempt');
            return !a || parseInt(a, 10) === attemptid;
        } catch (e) {
            return false;
        }
    }

    function watchExamNavigation() {
        // Record the intent just before a navigation: exam pages are not departures, anything else is.
        document.addEventListener('click', function(e) {
            var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
            if (a && isExamUrl(a.href)) {
                st.examNav = Date.now();
            }
        }, true);
        document.addEventListener('submit', function(e) {
            var f = e.target;
            if (f && f.action && isExamUrl(f.action)) {
                st.examNav = Date.now();
            }
        }, true);
    }

    function rememberLeave() {
        var inside = Date.now() - st.examNav < 10000;
        try {
            window.sessionStorage.setItem(fsKey(), JSON.stringify({t: Date.now(), fs: isFullscreen(), inside: inside}));
        } catch (e) {
            // Private mode: nothing to carry over.
        }
    }

    function navigationType() {
        try {
            var n = window.performance.getEntriesByType('navigation')[0];
            return n ? n.type : '';
        } catch (e) {
            return '';
        }
    }

    function resumeFullscreenOnInput() {
        var was = null;
        try {
            was = JSON.parse(window.sessionStorage.getItem(fsKey()) || 'null');
            window.sessionStorage.removeItem(fsKey());
        } catch (e) {
            return;
        }
        if (!was || !was.t) {
            return;
        }
        var away = Date.now() - was.t;
        var inside = was.inside || navigationType() === 'reload';
        if (!inside && away < 12 * 3600 * 1000) {
            // Went to another page (course content, slides, another site...) and came back.
            st.departures++;
            save('departures', st.departures);
            logEvent('left_page', away, '');
            setTimeout(function() {
                toast(S.js_lefttitle, fill(S.js_lefttext, {
                    time: fmtTime(was.t), duration: fmtDur(away), count: st.departures
                }), 'warn');
            }, 500);
            return;
        }
        if (!inside || !was.fs || away > 60000 || !st.fsSupported) {
            return;
        }
        // Moved between exam pages while in fullscreen: the first click or key press on this page
        // (a user gesture) restores fullscreen; until then nothing is shown or reported.
        st.resumeUntil = Date.now() + PAGE_GRACE_MS;
        var events = ['mousedown', 'keydown', 'touchend'];
        var resume = function(e) {
            if (e.type === 'keydown' && e.key === 'Escape') {
                return;
            }
            events.forEach(function(t) {
                window.removeEventListener(t, resume, true);
            });
            st.resumeUntil = 0;
            if (!isFullscreen()) {
                enterFullscreen();
            }
        };
        events.forEach(function(t) {
            window.addEventListener(t, resume, true);
        });
        setTimeout(evaluate, PAGE_GRACE_MS + 50);
    }

    function logEvent(type, durMs, detail) {
        st.queue.push({type: type, t: Date.now(), d: Math.round((durMs || 0) / 1000), x: detail || ''});
        if (st.queue.length > 500) {
            st.queue = st.queue.slice(-500);
        }
        save('queue', st.queue);
    }

    // ---- UI ------------------------------------------------------------------------------
    function buildUi() {
        el.badge = make('div', 'examlock-badge');
        el.badgeText = make('span', 'examlock-badge-text');
        el.badgeNet = make('span', 'examlock-badge-net');
        el.badge.appendChild(make('span', 'examlock-eye', '👁'));
        el.badge.appendChild(el.badgeText);
        el.badge.appendChild(el.badgeNet);
        document.body.appendChild(el.badge);

        // A banner, never a page block: the student can always type, Check and submit.
        el.banner = make('div', 'examlock-banner');
        el.banner.setAttribute('role', 'alert');
        el.bnText = make('span', 'examlock-banner-text');
        el.bnError = make('span', 'examlock-error');
        el.bnButton = make('button', 'btn btn-light btn-sm examlock-fsbutton', S.js_fsbutton);
        el.bnButton.type = 'button';
        el.bnButton.addEventListener('click', enterFullscreen);
        el.banner.appendChild(el.bnText);
        el.banner.appendChild(el.bnButton);
        el.banner.appendChild(el.bnError);
        document.body.appendChild(el.banner);

        el.toasts = make('div', 'examlock-toasts');
        el.toasts.setAttribute('aria-live', 'assertive');
        document.body.appendChild(el.toasts);
    }

    function updateBadge() {
        if (st.finished) {
            el.badgeText.textContent = ' ' + S.js_submitted;
            el.badge.className = 'examlock-badge';
            return;
        }
        el.badgeText.textContent = ' ' + S.js_monitored + ' · ' + st.departures + ' ' + S.js_departures;
        var level = st.departures === 0 ? 'ok' : (st.departures < 3 ? 'warn' : 'bad');
        el.badge.className = 'examlock-badge examlock-' + level + (st.online ? '' : ' examlock-offline');
        el.badgeNet.textContent = st.online ? '' : ' · ' + S.js_offline;
    }

    function updateOverlay() {
        var show = !st.finished && st.fsSupported && !isFullscreen() && !inPageGrace();
        el.banner.style.display = show ? 'flex' : 'none';
        document.body.classList.toggle('examlock-banner-on', show);
        if (!show) {
            return;
        }
        if (st.away && st.entered) {
            el.bnText.textContent = S.js_lefttitle + ': ' + fmtDur(Date.now() - st.since) + '. ' + S.js_bannerrecorded;
        } else {
            el.bnText.textContent = S.js_bannerstart;
        }
    }

    function toast(title, text, kind) {
        var t = make('div', 'examlock-toast examlock-toast-' + (kind || 'info'));
        t.appendChild(make('strong', '', title));
        t.appendChild(make('div', '', text));
        var b = make('button', 'btn btn-sm btn-light', S.js_dismiss);
        b.type = 'button';
        b.addEventListener('click', function() {
            t.remove();
        });
        t.appendChild(b);
        el.toasts.appendChild(t);
        if (kind !== 'message') {
            setTimeout(function() {
                t.remove();
            }, 6000);
        }
    }

    function notify(body) {
        if (!('Notification' in window) || window.Notification.permission !== 'granted') {
            return;
        }
        try {
            if (st.notification) {
                st.notification.close();
            }
            st.notification = new window.Notification(S.js_returntitle, {
                body: body, tag: 'examlock', requireInteraction: true
            });
            st.notification.onclick = function() {
                window.focus();
            };
        } catch (e) {
            // Some browsers only allow notifications from a service worker; the title flash still works.
        }
    }

    // ---- fullscreen ----------------------------------------------------------------------
    function lockEscape() {
        // Chrome/Edge: in fullscreen, Esc goes to the page (closing the editor's autocomplete) instead of
        // exiting; holding Esc still exits. Other browsers ignore this.
        if (navigator.keyboard && navigator.keyboard.lock) {
            navigator.keyboard.lock(['Escape']).catch(function() {
                // Not available: Esc keeps exiting fullscreen, which is only logged.
            });
        }
    }

    function askNotifications() {
        if (!('Notification' in window) || window.Notification.permission !== 'default') {
            return;
        }
        // The permission prompt takes focus; do not count that as leaving.
        st.permissionPending = true;
        var done = function() {
            st.permissionPending = false;
        };
        var p = window.Notification.requestPermission(done);
        if (p && p.then) {
            p.then(done, done);
        }
    }

    function enterFullscreen() {
        el.bnError.textContent = '';
        var root = document.documentElement;
        var req = root.requestFullscreen || root.webkitRequestFullscreen;
        if (!req) {
            st.fsSupported = false;
            logEvent('nofullscreen', 0, navigator.userAgent.substring(0, 200));
            evaluate();
            return;
        }
        // Old Safari only passes keys to the page in fullscreen with this flag; newer browsers ignore it.
        var p = req === root.webkitRequestFullscreen && window.Element && window.Element.ALLOW_KEYBOARD_INPUT ?
            req.call(root, window.Element.ALLOW_KEYBOARD_INPUT) : req.call(root);
        var entered = function() {
            st.entered = true;
            lockEscape();
            askNotifications();
            evaluate();
        };
        if (p && p.then) {
            p.then(entered).catch(function(err) {
                fullscreenFailed(err && (err.name + ': ' + err.message));
            });
        } else {
            // Prefixed API: no promise. Success fires webkitfullscreenchange; failure webkitfullscreenerror.
            setTimeout(function() {
                if (isFullscreen()) {
                    entered();
                }
            }, 300);
        }
    }

    function fullscreenFailed(reason) {
        el.bnError.textContent = ' ' + S.js_fsfailed;
        // Record why, with the browser, so a failing laptop can be diagnosed afterwards.
        logEvent('fsfailed', 0, ((reason || 'error') + ' | ' + navigator.userAgent).substring(0, 250));
    }

    // ---- departures ----------------------------------------------------------------------
    function currentReason() {
        if (document.hidden) {
            return 'hidden';
        }
        if (!document.hasFocus() && !st.permissionPending) {
            return 'blur';
        }
        if (st.fsSupported && st.entered && !isFullscreen()) {
            return 'fullscreen_exit';
        }
        return '';
    }

    function evaluate() {
        if (st.leaving || st.finished) {
            return;
        }
        var reason = currentReason();
        if (reason && !st.away) {
            st.away = true;
            st.reason = reason;
            st.since = Date.now();
            onLeave();
        } else if (!reason && st.away) {
            var dur = Date.now() - st.since;
            st.away = false;
            onReturn(st.reason, dur);
        }
        updateOverlay();
        updateBadge();
    }

    function onLeave() {
        st.lastNotify = 0;
        flashTitle();
        heartbeat();
    }

    function onReturn(reason, dur) {
        stopFlash();
        if (st.notification) {
            st.notification.close();
            st.notification = null;
        }
        if (dur < DEPART_MIN_MS) {
            return;
        }
        st.departures++;
        st.lastDeparture = {at: Date.now() - dur, dur: dur};
        logEvent(reason, dur, '');
        save('departures', st.departures);
        if (isFullscreen() || !st.fsSupported) {
            toast(S.js_lefttitle, fill(S.js_lefttext, {
                time: fmtTime(st.lastDeparture.at), duration: fmtDur(dur), count: st.departures
            }), 'warn');
            st.lastDeparture = null;
        }
        heartbeat();
    }

    function flashTitle() {
        stopFlash();
        st.flash = setInterval(function() {
            if (!st.away) {
                stopFlash();
                return;
            }
            document.title = document.title === S.js_returntitle ? st.originalTitle : S.js_returntitle;
            if (Date.now() - st.lastNotify >= NOTIFY_EVERY_MS) {
                st.lastNotify = Date.now();
                notify(fill(S.js_notifybody, fmtDur(Date.now() - st.since)));
            }
        }, 1000);
    }
    function stopFlash() {
        if (st.flash) {
            clearInterval(st.flash);
            st.flash = null;
        }
        document.title = st.originalTitle;
    }

    // ---- DevTools, right-click, paste ----------------------------------------------------
    // CodeRunner releases Tab (so it moves focus out of the editor) whenever the editor regains focus
    // without a mouse click or after Esc, which monitoring makes frequent. Keep Tab as indentation.
    function editorFor(target) {
        var n = target && target.closest ? target.closest('.ace_editor') : null;
        return n && n.env && n.env.editor ? n.env.editor : null;
    }

    function onEditorTab(e) {
        if (e.key !== 'Tab' || e.ctrlKey || e.altKey || e.metaKey) {
            return false;
        }
        var editor = editorFor(e.target);
        if (!editor) {
            return false;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
        if (e.shiftKey) {
            editor.blockOutdent();
        } else {
            editor.indent();
        }
        return true;
    }

    function onKeyDown(e) {
        if (onEditorTab(e)) {
            return;
        }
        var k = (e.key || '').toUpperCase();
        var mod = e.ctrlKey || e.metaKey;
        var blocked = k === 'F12' ||
            (mod && e.shiftKey && ['I', 'J', 'C', 'K'].indexOf(k) !== -1) ||
            (mod && e.altKey && ['I', 'J', 'C', 'U'].indexOf(k) !== -1) ||
            (mod && !e.shiftKey && k === 'U');
        if (blocked) {
            e.preventDefault();
            e.stopPropagation();
            logEvent('devtools_key', 0, (mod ? 'Ctrl+' : '') + (e.shiftKey ? 'Shift+' : '') +
                (e.altKey ? 'Alt+' : '') + k);
            toast(S.js_devtools, '', 'warn');
        }
    }

    function onContextMenu(e) {
        e.preventDefault();
        if (Date.now() - st.lastContextLog > 10000) {
            st.lastContextLog = Date.now();
            logEvent('contextmenu', 0, '');
        }
    }

    function normalise(s) {
        return (s || '').replace(/\s+/g, ' ').trim();
    }

    function pageText() {
        var parts = [document.body.innerText];
        document.querySelectorAll('textarea, input[type=text]').forEach(function(n) {
            parts.push(n.value);
        });
        if (window.ace) {
            document.querySelectorAll('.ace_editor').forEach(function(n) {
                try {
                    parts.push(n.env.editor.getValue());
                } catch (err) {
                    // Not an Ace editor we can read.
                }
            });
        }
        return normalise(parts.join('\n'));
    }

    function allowedTransfer(text) {
        var t = normalise(text);
        return t.length <= SHORT_PASTE || pageText().indexOf(t) !== -1;
    }

    function onPaste(e) {
        var text = e.clipboardData ? e.clipboardData.getData('text') : '';
        if (allowedTransfer(text)) {
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
        logEvent('paste_blocked', 0, text.length + ' chars: ' + text.substring(0, 120));
        toast(S.js_pasteblocked, '', 'warn');
    }

    function onDrop(e) {
        var text = e.dataTransfer ? e.dataTransfer.getData('text') : '';
        if (!text || allowedTransfer(text)) {
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
        logEvent('drop_blocked', 0, text.length + ' chars: ' + text.substring(0, 120));
        toast(S.js_pasteblocked, '', 'warn');
    }

    function checkDevtools() {
        if (!isFullscreen() || !window.innerWidth || !window.innerHeight) {
            return;
        }
        // Docked DevTools shrink one dimension; browser zoom shrinks both equally.
        var rw = window.outerWidth / window.innerWidth;
        var rh = window.outerHeight / window.innerHeight;
        var open = Math.abs(rw - rh) > 0.2;
        if (open && !st.devtoolsOpen) {
            logEvent('devtools_suspect', 0, 'viewport ' + window.innerWidth + 'x' + window.innerHeight +
                ' of ' + window.outerWidth + 'x' + window.outerHeight);
        }
        st.devtoolsOpen = open;
    }

    // ---- checkpoints ---------------------------------------------------------------------
    var SKIP_FIELD = /^(sesskey|attempt|thispage|nextpage|timeup|mdlscrollto|slots|scrollpos|next|previous|cmid)$/;

    function gather() {
        var form = document.getElementById('responseform');
        if (!form) {
            return null;
        }
        var data = {};
        Array.prototype.forEach.call(form.elements, function(n) {
            if (!n.name || SKIP_FIELD.test(n.name) || /:(sequencecheck|flagged)$/.test(n.name)) {
                return;
            }
            if (['hidden', 'submit', 'button', 'file', 'image', 'reset'].indexOf(n.type) !== -1) {
                return;
            }
            if ((n.type === 'radio' || n.type === 'checkbox') && !n.checked) {
                return;
            }
            data[n.name] = n.value;
        });
        if (window.ace) {
            document.querySelectorAll('.ace_editor').forEach(function(n, i) {
                try {
                    data['editor:' + (n.id || i)] = n.env.editor.getValue();
                } catch (err) {
                    // Ignore editors we cannot read.
                }
            });
        }
        return data;
    }

    function pageKey() {
        var p = document.querySelector('#responseform input[name=thispage]');
        return 'ckpt:' + (p ? p.value : '0');
    }

    function takeCheckpoint() {
        var data = gather();
        if (!data || !Object.keys(data).length) {
            return '';
        }
        var json = JSON.stringify(data);
        if (json !== st.lastLocalCkpt) {
            st.lastLocalCkpt = json;
            save(pageKey(), {t: Date.now(), data: data});
        }
        if (json !== st.lastSentCkpt && Date.now() - st.lastSentAt >= CHECKPOINT_MIN_MS) {
            return json;
        }
        return '';
    }

    function offerSavedCopy() {
        var saved = load(pageKey(), null);
        var current = gather();
        if (!saved || !saved.data || !current) {
            return;
        }
        var diffs = Object.keys(saved.data).filter(function(k) {
            return k in current && saved.data[k] && normalise(saved.data[k]) !== normalise(current[k]);
        });
        if (!diffs.length) {
            return;
        }
        var b = make('button', 'btn btn-sm btn-light examlock-savedbtn', S.js_savedcopy + ' ' + fmtTime(saved.t));
        b.type = 'button';
        b.addEventListener('click', function() {
            logEvent('restore_view', 0, '');
            showSavedCopy(saved, diffs);
        });
        el.badge.appendChild(b);
    }

    function showSavedCopy(saved, keys) {
        var modal = make('div', 'examlock-modal');
        var box = make('div', 'examlock-modal-box');
        box.appendChild(make('h3', '', fill(S.js_savedcopytitle, fmtTime(saved.t))));
        box.appendChild(make('p', '', S.js_savedcopyhelp));
        keys.forEach(function(k) {
            box.appendChild(make('div', 'small text-muted', k));
            var ta = make('textarea', 'form-control examlock-savedtext');
            ta.readOnly = true;
            ta.value = saved.data[k];
            ta.rows = Math.min(20, String(saved.data[k]).split('\n').length + 1);
            box.appendChild(ta);
        });
        var close = make('button', 'btn btn-secondary mt-2', S.js_close);
        close.type = 'button';
        close.addEventListener('click', function() {
            modal.remove();
        });
        box.appendChild(close);
        modal.appendChild(box);
        document.body.appendChild(modal);
    }

    // ---- heartbeat -----------------------------------------------------------------------
    function setOnline(on) {
        if (st.online !== on) {
            st.online = on;
            updateBadge();
        }
    }

    function heartbeat() {
        if (st.inflight || st.finished) {
            return;
        }
        var batch = st.queue.slice(0, 200);
        var ckpt = takeCheckpoint();
        var now = Date.now();
        st.inflight = true;
        Ajax.call([{
            methodname: 'quizaccess_examlock_heartbeat',
            args: {
                attemptid: attemptid,
                events: JSON.stringify(batch.map(function(e) {
                    return {type: e.type, a: now - e.t, d: e.d, x: e.x};
                })),
                checkpoint: ckpt,
                away: (st.away || notFullscreen()) ? 1 : 0,
                awayreason: st.away ? st.reason : (notFullscreen() ? 'notfullscreen' : ''),
                lastmsgid: st.lastmsgid
            }
        }])[0].then(function(res) {
            st.inflight = false;
            setOnline(true);
            st.queue = st.queue.slice(batch.length);
            save('queue', st.queue);
            if (ckpt) {
                st.lastSentCkpt = ckpt;
                st.lastSentAt = now;
            }
            if (res.departures > st.departures) {
                st.departures = res.departures;
            }
            res.messages.forEach(function(m) {
                st.lastmsgid = Math.max(st.lastmsgid, m.id);
                toast(S.js_message + ' (' + fmtTime(m.timecreated * 1000) + ')', m.message, 'message');
                if (document.hidden) {
                    notify(m.message);
                }
            });
            save('lastmsgid', st.lastmsgid);
            if (!res.active) {
                stop();
            }
            updateBadge();
            return res;
        }).catch(function() {
            st.inflight = false;
            setOnline(false);
        });
    }

    function stop() {
        st.finished = true;
        timers.forEach(clearInterval);
        stopFlash();
        updateOverlay();
        updateBadge();
    }

    // ---- diagnostics ---------------------------------------------------------------------
    // Log page errors and what happens to submit clicks, so a stuck "Finish attempt" can be traced.
    function watchDiagnostics() {
        var errors = 0;
        st.lastSubmitAt = 0;
        // Remember which script cancels a click on a quiz button, to name it in the log.
        var origPreventDefault = Event.prototype.preventDefault;
        Event.prototype.preventDefault = function() {
            if (this.type === 'click' && this.target && this.target.closest &&
                    this.target.closest('#responseform input[type=submit], #responseform button[type=submit]')) {
                st.clickCancelStack = String(new Error().stack || '').split('\n').slice(2, 4)
                    .map(function(l) {
                        return l.trim().replace(/https?:\/\/[^/]+/, '').substring(0, 90);
                    }).join(' < ');
            }
            return origPreventDefault.call(this);
        };
        document.addEventListener('submit', function() {
            st.lastSubmitAt = Date.now();
        }, true);
        window.addEventListener('error', function(e) {
            if (errors++ < 20) {
                logEvent('jserror', 0, String(e.message).substring(0, 150) + ' @ ' +
                    String(e.filename || '').split('/').slice(-2).join('/') + ':' + (e.lineno || 0));
            }
        });
        window.addEventListener('unhandledrejection', function(e) {
            if (errors++ < 20) {
                var r = e.reason || {};
                logEvent('jserror', 0, 'promise: ' + String(r.message || r).substring(0, 160));
            }
        });
        document.addEventListener('click', function(e) {
            var b = e.target && e.target.closest && e.target.closest('input[type=submit], button[type=submit]');
            if (!b || !b.form || b.form.id !== 'responseform') {
                return;
            }
            var label = (b.name || '') + '=' + (b.value || b.textContent || '').trim().substring(0, 40);
            // Moodle blocks every submit after the first one. If an earlier submit never left the page
            // (an interrupted navigation), the form is dead until reload: clear the stale flag.
            if (b.form.dataset.formSubmitted === '1' && Date.now() - st.lastSubmitAt > 8000) {
                delete b.form.dataset.formSubmitted;
                logEvent('submit', 0, 'stale submitted-flag cleared (earlier submit did not leave the page)');
            }
            var submitted = false;
            var onSubmit = function(ev) {
                submitted = true;
                // Bubble phase: by now other handlers have run; defaultPrevented means one cancelled it.
                setTimeout(function() {
                    logEvent('submit', 0, label + (ev.defaultPrevented ? ' CANCELLED by page script' : ' sent'));
                    heartbeat();
                }, 0);
            };
            b.form.addEventListener('submit', onSubmit, {once: true});
            st.clickCancelStack = '';
            setTimeout(function() {
                b.form.removeEventListener('submit', onSubmit);
                if (submitted) {
                    return;
                }
                var cancelled = e.defaultPrevented;
                logEvent('submit', 0, label + ' clicked but NO submit event' +
                    (cancelled ? ' (click cancelled by ' + (st.clickCancelStack || 'unknown') + ')' : '') +
                    (b.disabled ? ' (button disabled)' : '') + (cancelled ? ': submitting anyway' : ''));
                heartbeat();
                if (cancelled && !b.disabled && b.form.requestSubmit) {
                    // The student clearly asked to Check/Finish; do not leave them stuck.
                    delete b.form.dataset.formSubmitted;
                    b.form.requestSubmit(b);
                }
            }, 1000);
        }, true);
    }

    // ---- theme drawer workaround ---------------------------------------------------------
    // Moodle attaches its modal backdrop to whatever element is fullscreen, and theme_boost/drawers
    // creates that backdrop lazily, once, with a click handler that cancels the click and closes all
    // drawers (moving focus to the drawer button). If it is first created while <html> is fullscreen,
    // every click on the page is cancelled and steals focus from the code editor. Create it now,
    // before any fullscreen, by "closing" a drawer that is already closed (no visible change).
    function primeDrawerBackdrop() {
        if (isFullscreen() || typeof window.require !== 'function') {
            return;
        }
        window.require(['theme_boost/drawers'], function(Drawers) {
            try {
                var closed = Array.prototype.filter.call(document.querySelectorAll('.drawer'), function(n) {
                    return !n.classList.contains('show');
                });
                if (closed.length && Drawers.getDrawerInstanceForNode) {
                    Drawers.getDrawerInstanceForNode(closed[0])
                        .closeDrawer({focusOnOpenButton: false, updatePreferences: false});
                }
            } catch (e) {
                logEvent('jserror', 0, 'drawer prime: ' + String(e.message || e).substring(0, 150));
            }
        }, function() {
            // Theme without Boost drawers: nothing to do.
        });
    }

    // ---- start ---------------------------------------------------------------------------
    // CodeRunner falls back to a plain text box for good when ace.js loads after it initialises
    // ("Ace editor not ready"). A reload fixes it; do it once, before the student types.
    function recoverAceFallback() {
        var fallback = Array.prototype.some.call(document.querySelectorAll('.que .ablock, .que .answer'), function(n) {
            return /Ace editor not ready/i.test(n.textContent || '');
        });
        if (!fallback) {
            return;
        }
        var key = 'examlock:acereload:' + location.pathname + location.search;
        var last = 0;
        try {
            last = parseInt(window.sessionStorage.getItem(key) || '0', 10);
            if (Date.now() - last < 60000) {
                return; // Already reloaded once just now: leave the plain text box.
            }
            window.sessionStorage.setItem(key, String(Date.now()));
        } catch (e) {
            return;
        }
        logEvent('jserror', 0, 'Ace editor fallback: page reloaded once');
        takeCheckpoint();
        window.location.reload();
    }

    function start() {
        primeDrawerBackdrop();
        setTimeout(recoverAceFallback, 1200);
        st.queue = load('queue', []);
        st.departures = load('departures', 0);
        st.lastmsgid = load('lastmsgid', 0);
        buildUi();
        watchExamNavigation();
        resumeFullscreenOnInput();

        document.addEventListener('visibilitychange', evaluate);
        var onFullscreenChange = function() {
            // Prefixed Safari has no promise: mark the start here when fullscreen arrives late.
            if (isFullscreen() && !st.entered) {
                st.entered = true;
                lockEscape();
            }
            evaluate();
        };
        document.addEventListener('fullscreenchange', onFullscreenChange);
        document.addEventListener('webkitfullscreenchange', onFullscreenChange);
        document.addEventListener('webkitfullscreenerror', function() {
            fullscreenFailed('webkitfullscreenerror');
        });
        window.addEventListener('focus', evaluate);
        window.addEventListener('blur', function() {
            // Focus moving into an iframe (e.g. a rich-text editor) also fires blur; re-check shortly.
            setTimeout(evaluate, 150);
        });
        window.addEventListener('keydown', onKeyDown, true);
        window.addEventListener('contextmenu', onContextMenu, true);
        window.addEventListener('paste', onPaste, true);
        window.addEventListener('drop', onDrop, true);
        watchDiagnostics();
        var markLeaving = function() {
            if (!st.leaving) {
                rememberLeave();
            }
            st.leaving = true;
            takeCheckpoint();
            // If navigation was cancelled, resume monitoring.
            setTimeout(function() {
                st.leaving = false;
                evaluate();
            }, 3000);
        };
        window.addEventListener('beforeunload', markLeaving);
        window.addEventListener('pagehide', markLeaving);

        timers.push(setInterval(heartbeat, HEARTBEAT_MS));
        timers.push(setInterval(evaluate, 1000));
        timers.push(setInterval(checkDevtools, 2000));
        setTimeout(offerSavedCopy, 1500);

        evaluate();
        heartbeat();
    }

    return {
        init: function(id) {
            attemptid = id;
            prefix = 'examlock:' + id + ':';
            Str.get_strings(STRING_KEYS.map(function(k) {
                return {key: k, component: 'quizaccess_examlock'};
            })).then(function(list) {
                STRING_KEYS.forEach(function(k, i) {
                    S[k] = list[i];
                });
                start();
                return null;
            }).catch(function() {
                STRING_KEYS.forEach(function(k) {
                    S[k] = k.replace('js_', '');
                });
                start();
            });
        }
    };
});
