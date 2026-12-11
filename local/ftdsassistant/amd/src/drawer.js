// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Right-hand "Trợ lý Moodle" drawer for site admins.
 *
 * Written directly as an AMD module (no grunt toolchain on the server); amd/build/drawer.min.js is a copy.
 * All assistant HTML comes from the server already rendered from markdown and sanitised by HTML Purifier;
 * everything else (user text, statuses, errors, confirmation dialogs) is inserted with textContent.
 *
 * @module     local_ftdsassistant/drawer
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'core/ajax', 'core/drawer', 'core/pubsub', 'core/drawer_events'],
function($, Ajax, DrawerModule, PubSubModule, DrawerEventsModule) {
    'use strict';

    var Drawer = DrawerModule.default || DrawerModule;
    var PubSub = PubSubModule.default || PubSubModule;
    var DrawerEvents = DrawerEventsModule.default || DrawerEventsModule;

    var ACTIVE = ['queued', 'running', 'confirm'];
    var STORAGE_KEY = 'local_ftdsassistant_open';

    var S = {};
    var root = null;
    var els = {};
    var loaded = false;
    var loading = null;
    var activeTurn = 0;
    var pollTimer = null;
    var pollFailures = 0;
    var turns = {};
    var CFG = {};
    var pending = [];

    /**
     * Call one external function.
     *
     * @param {String} name
     * @param {Object} args
     * @returns {Promise}
     */
    var call = function(name, args) {
        return Ajax.call([{methodname: 'local_ftdsassistant_' + name, args: args || {}}])[0];
    };

    /**
     * Create an element.
     *
     * @param {String} tag
     * @param {String} cls
     * @param {String} text optional textContent
     * @returns {HTMLElement}
     */
    var el = function(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) {
            node.className = cls;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    };

    var errorText = function(ex) {
        if (ex && (ex.message || ex.error)) {
            return ex.message || ex.error;
        }
        return String(ex);
    };

    var nearBottom = function() {
        var m = els.messages;
        return m.scrollHeight - m.scrollTop - m.clientHeight < 120;
    };

    var scrollBottom = function() {
        els.messages.scrollTop = els.messages.scrollHeight;
    };

    var setNotice = function(text) {
        els.notice.textContent = text || '';
        els.notice.classList.toggle('hidden', !text);
    };

    var setBusy = function(busy) {
        document.querySelectorAll('[data-region="local-ftdsassistant-busy"]').forEach(function(dot) {
            dot.classList.toggle('hidden', !busy);
        });
        els.send.disabled = !!busy;
    };

    var storage = function(value) {
        try {
            if (value === undefined) {
                return window.sessionStorage.getItem(STORAGE_KEY);
            }
            if (value) {
                window.sessionStorage.setItem(STORAGE_KEY, '1');
            } else {
                window.sessionStorage.removeItem(STORAGE_KEY);
            }
        } catch (e) {
            // Storage unavailable (private mode): the drawer simply does not reopen across pages.
        }
        return null;
    };

    /**
     * A file name chip (text only).
     *
     * @param {String} name
     * @param {String} type file or image
     * @returns {HTMLElement}
     */
    var fileChip = function(name, type) {
        var chip = el('span', 'lfa-file');
        var icon = el('i', 'icon fa fa-fw ' + (type === 'image' ? 'fa-image' : 'fa-file-lines'));
        icon.setAttribute('aria-hidden', 'true');
        chip.appendChild(icon);
        chip.appendChild(el('span', 'lfa-file-name', name));
        return chip;
    };

    var uploading = function() {
        return pending.some(function(p) {
            return !p.id && !p.error;
        });
    };

    var renderPending = function() {
        els.attachments.textContent = '';
        pending.forEach(function(p) {
            var chip = fileChip(p.name, p.type);
            if (!p.id && !p.error) {
                chip.classList.add('lfa-file-busy');
                chip.appendChild(el('span', 'lfa-file-note', S.uploading));
            }
            if (p.error) {
                chip.classList.add('lfa-file-error');
                chip.title = p.error;
            }
            var x = el('button', 'btn btn-link lfa-file-remove', '×');
            x.type = 'button';
            x.title = S.removefile;
            x.setAttribute('aria-label', S.removefile + ': ' + p.name);
            x.addEventListener('click', function() {
                pending = pending.filter(function(q) {
                    return q !== p;
                });
                renderPending();
            });
            chip.appendChild(x);
            els.attachments.appendChild(chip);
        });
        els.attachments.classList.toggle('hidden', !pending.length);
    };

    /**
     * Upload files to the admin's OWUI account through upload.php.
     *
     * @param {FileList|Array} files
     */
    var addFiles = function(files) {
        Array.prototype.slice.call(files || []).forEach(function(file) {
            if (pending.length >= (CFG.maxfiles || 5)) {
                return;
            }
            var p = {name: file.name || 'file', type: /^image\//.test(file.type) ? 'image' : 'file', id: '', error: ''};
            pending.push(p);
            var form = new FormData();
            form.append('file', file, p.name);
            form.append('sesskey', M.cfg.sesskey);
            fetch(CFG.uploadurl, {method: 'POST', body: form, credentials: 'same-origin'}).then(function(r) {
                return r.json();
            }).then(function(res) {
                if (res && res.id) {
                    p.id = res.id;
                    p.type = res.type || p.type;
                } else {
                    p.error = (res && (res.error || res.message)) || 'upload failed';
                    setNotice(p.name + ': ' + p.error);
                }
                renderPending();
                return null;
            }).catch(function(ex) {
                p.error = errorText(ex);
                setNotice(p.name + ': ' + p.error);
                renderPending();
            });
        });
        renderPending();
    };

    var renderWelcome = function() {
        var box = el('div', 'lfa-welcome');
        box.setAttribute('data-region', 'lfa-welcome');
        box.appendChild(el('p', 'mb-0', S.welcome));
        var chip = el('button', 'btn lfa-chip', S.example1);
        chip.type = 'button';
        chip.addEventListener('click', function() {
            els.input.value = S.example1;
            send();
        });
        box.appendChild(chip);
        els.messages.appendChild(box);
    };

    var removeWelcome = function() {
        var w = els.messages.querySelector('[data-region="lfa-welcome"]');
        if (w) {
            w.remove();
        }
    };

    /**
     * Render a turn (user bubble + assistant bubble) and remember its nodes.
     *
     * @param {Object} t turn as returned by the server
     */
    var renderTurn = function(t) {
        var user = el('div', 'lfa-msg lfa-msg-user');
        user.appendChild(el('div', 'lfa-who', S.you));
        user.appendChild(el('div', 'lfa-bubble', t.prompt));
        if (t.files && t.files.length) {
            var list = el('div', 'lfa-msg-files');
            t.files.forEach(function(f) {
                list.appendChild(fileChip(f.name, f.type));
            });
            user.appendChild(list);
        }
        els.messages.appendChild(user);

        var asst = el('div', 'lfa-msg lfa-msg-assistant');
        asst.appendChild(el('div', 'lfa-who', S.assistant));
        var bubble = el('div', 'lfa-bubble hidden');
        var status = el('div', 'lfa-status hidden');
        var dots = el('span', 'lfa-dots');
        dots.setAttribute('aria-hidden', 'true');
        dots.appendChild(el('span'));
        dots.appendChild(el('span'));
        dots.appendChild(el('span'));
        var statusText = el('span', 'lfa-status-text');
        var clock = el('span', 'lfa-clock');
        var bar = el('div', 'lfa-progress');
        bar.setAttribute('role', 'progressbar');
        bar.setAttribute('aria-label', S.thinking);
        bar.appendChild(el('span'));
        var line = el('div', 'lfa-status-line');
        line.appendChild(dots);
        line.appendChild(statusText);
        line.appendChild(clock);
        status.appendChild(line);
        status.appendChild(bar);
        var error = el('div', 'lfa-error hidden');
        error.setAttribute('role', 'alert');
        asst.appendChild(bubble);
        asst.appendChild(status);
        asst.appendChild(error);
        els.messages.appendChild(asst);

        turns[t.id] = {bubble: bubble, status: status, statusText: statusText, clock: clock, error: error, wrap: asst,
            confirm: null, html: null, since: Date.now() - (t.elapsed || 0) * 1000};
        updateTurn(t);
    };

    /**
     * Show the confirmation card raised by an OWUI tool (__event_call__ "confirmation").
     *
     * @param {Object} t
     * @param {Object} nodes
     */
    var showConfirm = function(t, nodes) {
        if (nodes.confirm) {
            return;
        }
        var card = el('div', 'lfa-confirm');
        card.setAttribute('role', 'alertdialog');
        card.appendChild(el('div', 'lfa-confirm-title', t.confirmtitle || S.confirmheading));
        card.appendChild(el('div', 'lfa-confirm-message', t.confirmmessage));
        var actions = el('div', 'lfa-confirm-actions');
        var yes = el('button', 'btn btn-primary btn-sm', S.confirmyes);
        var no = el('button', 'btn btn-secondary btn-sm', S.confirmno);
        yes.type = no.type = 'button';
        var answer = function(accept) {
            yes.disabled = no.disabled = true;
            call('answer_confirmation', {turnid: t.id, accept: accept}).then(function() {
                actions.replaceWith(el('div', 'lfa-confirm-done', accept ? S.confirmsent_yes : S.confirmsent_no));
                return null;
            }).catch(function(ex) {
                yes.disabled = no.disabled = false;
                setNotice(errorText(ex));
            });
        };
        yes.addEventListener('click', function() {
            answer(true);
        });
        no.addEventListener('click', function() {
            answer(false);
        });
        actions.appendChild(yes);
        actions.appendChild(no);
        card.appendChild(actions);
        nodes.wrap.appendChild(card);
        nodes.confirm = card;
        yes.focus();
    };

    /**
     * Apply a polled turn state to its nodes.
     *
     * @param {Object} t
     */
    var updateTurn = function(t) {
        var nodes = turns[t.id];
        if (!nodes) {
            return;
        }
        if (t.html !== nodes.html) {
            // Server-rendered, HTML Purifier-sanitised markdown.
            nodes.bubble.innerHTML = t.html;
            nodes.html = t.html;
        }
        nodes.bubble.classList.toggle('hidden', !t.html);
        var active = ACTIVE.indexOf(t.status) !== -1;
        nodes.status.classList.toggle('hidden', !active || t.hasconfirm);
        nodes.statusText.textContent = t.statustext || S.thinking;
        if (typeof t.elapsed === 'number') {
            nodes.since = Date.now() - t.elapsed * 1000;
        }
        tickClock(nodes);
        nodes.error.textContent = t.status === 'error' ? t.error : '';
        nodes.error.classList.toggle('hidden', t.status !== 'error');
        if (t.hasconfirm) {
            showConfirm(t, nodes);
        } else if (nodes.confirm && nodes.confirm.querySelector('.lfa-confirm-actions')) {
            // Dialog resolved elsewhere (timeout): drop the stale buttons.
            nodes.confirm.remove();
            nodes.confirm = null;
        }
    };

    /**
     * Elapsed time next to the progress line, m:ss.
     *
     * @param {Object} nodes
     */
    var tickClock = function(nodes) {
        var s = Math.max(0, Math.floor((Date.now() - nodes.since) / 1000));
        nodes.clock.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    };

    setInterval(function() {
        if (activeTurn && turns[activeTurn]) {
            tickClock(turns[activeTurn]);
        }
    }, 1000);

    var stopPolling = function() {
        if (pollTimer) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
        activeTurn = 0;
        setBusy(false);
    };

    var poll = function() {
        pollTimer = null;
        if (!activeTurn) {
            return;
        }
        var id = activeTurn;
        call('poll_turn', {turnid: id}).then(function(t) {
            pollFailures = 0;
            var stick = nearBottom();
            updateTurn(t);
            if (stick) {
                scrollBottom();
            }
            if (ACTIVE.indexOf(t.status) !== -1) {
                pollTimer = setTimeout(poll, t.status === 'confirm' ? 1500 : 900);
            } else {
                stopPolling();
            }
            return null;
        }).catch(function(ex) {
            pollFailures++;
            if (pollFailures > 5) {
                stopPolling();
                setNotice(errorText(ex));
            } else {
                pollTimer = setTimeout(poll, 2000 * pollFailures);
            }
        });
    };

    var startPolling = function(id) {
        activeTurn = id;
        pollFailures = 0;
        setBusy(true);
        if (pollTimer) {
            clearTimeout(pollTimer);
        }
        pollTimer = setTimeout(poll, 600);
    };

    var loadState = function() {
        if (loading) {
            return loading;
        }
        loading = call('get_state', {}).then(function(state) {
            loaded = true;
            els.messages.textContent = '';
            turns = {};
            setNotice(state.notice);
            if (!state.turns.length) {
                renderWelcome();
            }
            state.turns.forEach(renderTurn);
            scrollBottom();
            if (state.activeturnid) {
                startPolling(state.activeturnid);
            }
            return null;
        }).catch(function(ex) {
            setNotice(errorText(ex));
        }).then(function() {
            loading = null;
            return null;
        });
        return loading;
    };

    var autosize = function() {
        els.input.style.height = 'auto';
        els.input.style.height = Math.min(els.input.scrollHeight + 2, 160) + 'px';
    };

    var send = function() {
        var text = els.input.value.trim();
        var ready = pending.filter(function(p) {
            return p.id;
        });
        if (!text && !ready.length) {
            return;
        }
        if (uploading()) {
            setNotice(S.err_uploading);
            return;
        }
        if (activeTurn) {
            setNotice(S.busy);
            return;
        }
        els.send.disabled = true;
        var fileids = ready.map(function(p) {
            return p.id;
        }).join(',');
        call('send_message', {message: text, fileids: fileids}).then(function(res) {
            if (!res.turnid) {
                els.send.disabled = false;
                setNotice(res.error);
                return null;
            }
            setNotice('');
            removeWelcome();
            els.input.value = '';
            autosize();
            var sent = ready.map(function(p) {
                return {name: p.name, type: p.type};
            });
            pending = [];
            renderPending();
            renderTurn({id: res.turnid, prompt: text || S.attachedonly || '', files: sent, html: '', status: res.error ? 'error' : 'queued',
                statustext: S.connecting, error: res.error, hasconfirm: false});
            scrollBottom();
            if (!res.error) {
                startPolling(res.turnid);
            } else {
                els.send.disabled = false;
            }
            return null;
        }).catch(function(ex) {
            els.send.disabled = false;
            setNotice(errorText(ex));
        });
    };

    var historyOpen = function() {
        return !els.history.classList.contains('hidden');
    };

    var showHistory = function(show) {
        els.history.classList.toggle('hidden', !show);
        els.messages.classList.toggle('hidden', show);
        els.historyBtn.setAttribute('aria-expanded', show ? 'true' : 'false');
        els.historyBtn.classList.toggle('lfa-active', show);
    };

    /**
     * Render the conversation list.
     *
     * @param {Array} list
     */
    var renderHistory = function(list) {
        els.history.textContent = '';
        var head = el('div', 'lfa-history-head');
        var back = el('button', 'btn btn-link btn-sm lfa-history-back', '← ' + S.historyback);
        back.type = 'button';
        back.addEventListener('click', function() {
            showHistory(false);
        });
        head.appendChild(back);
        els.history.appendChild(head);
        if (!list.length) {
            els.history.appendChild(el('p', 'lfa-history-empty', S.historyempty));
            return;
        }
        var ul = el('ul', 'lfa-history-list');
        list.forEach(function(c) {
            var li = el('li', 'lfa-history-item' + (c.current ? ' lfa-current' : ''));
            var open = el('button', 'lfa-history-open');
            open.type = 'button';
            open.appendChild(el('span', 'lfa-history-title', c.title || '…'));
            var meta = el('span', 'lfa-history-meta', c.when + ' · ' + String(S.turnscount).replace('{$a}', c.turns)
                + (c.current ? ' · ' + S.currentconv : ''));
            open.appendChild(meta);
            open.addEventListener('click', function() {
                if (c.current) {
                    showHistory(false);
                    return;
                }
                manage('open', c.id).then(function(res) {
                    if (res && res.ok) {
                        showHistory(false);
                        stopPolling();
                        loaded = false;
                        loadState();
                    }
                    return null;
                }).catch(function(ex) {
                    setNotice(errorText(ex));
                });
            });
            li.appendChild(open);
            var tools = el('div', 'lfa-history-tools');
            if (c.owuiurl) {
                var a = el('a', 'btn btn-icon btn-link btn-sm');
                a.href = c.owuiurl;
                a.target = '_blank';
                a.rel = 'noopener';
                a.title = S.openinowui;
                a.setAttribute('aria-label', S.openinowui + ': ' + c.title);
                var ic = el('i', 'icon fa fa-arrow-up-right-from-square fa-fw');
                ic.setAttribute('aria-hidden', 'true');
                a.appendChild(ic);
                tools.appendChild(a);
            }
            var del = el('button', 'btn btn-icon btn-link btn-sm');
            del.type = 'button';
            del.title = S.deleteconv;
            del.setAttribute('aria-label', S.deleteconv + ': ' + c.title);
            var di = el('i', 'icon fa fa-trash-can fa-fw');
            di.setAttribute('aria-hidden', 'true');
            del.appendChild(di);
            del.addEventListener('click', function() {
                manage('delete', c.id).then(function(res) {
                    if (res && res.ok && c.current) {
                        stopPolling();
                        turns = {};
                        els.messages.textContent = '';
                        renderWelcome();
                    }
                    return null;
                }).catch(function(ex) {
                    setNotice(errorText(ex));
                });
            });
            tools.appendChild(del);
            li.appendChild(tools);
            ul.appendChild(li);
        });
        els.history.appendChild(ul);
    };

    /**
     * List / open / delete conversations; re-renders the list.
     *
     * @param {String} action
     * @param {Number} convid
     * @returns {Promise}
     */
    var manage = function(action, convid) {
        return call('manage_conversations', {action: action, convid: convid || 0}).then(function(res) {
            setNotice(res.ok ? '' : res.error);
            renderHistory(res.conversations || []);
            return res;
        });
    };

    var newConversation = function() {
        call('new_conversation', {}).then(function(res) {
            if (!res.ok) {
                setNotice(res.error);
                return null;
            }
            stopPolling();
            showHistory(false);
            turns = {};
            els.messages.textContent = '';
            setNotice('');
            renderWelcome();
            els.input.focus();
            return null;
        }).catch(function(ex) {
            setNotice(errorText(ex));
        });
    };

    var toggles = function() {
        return document.querySelectorAll('[data-action="local-ftdsassistant-toggle"]');
    };

    var isOpen = function() {
        return !root.classList.contains('hidden');
    };

    var open = function() {
        Drawer.show(root);
        toggles().forEach(function(t) {
            t.setAttribute('aria-expanded', 'true');
        });
        // Close the messaging drawer if it is open, like Moodle's own right-hand drawers do.
        PubSub.publish('message-drawer-hide');
        storage(true);
        if (!loaded) {
            loadState();
        }
        setTimeout(function() {
            els.input.focus();
        }, 50);
    };

    var close = function() {
        Drawer.hide(root);
        toggles().forEach(function(t) {
            t.setAttribute('aria-expanded', 'false');
        });
        storage(false);
    };

    return {
        /**
         * Initialise.
         *
         * @param {Object} config {strings: {...}}
         */
        init: function(config) {
            root = document.getElementById('local-ftdsassistant-drawer');
            if (!root || root.dataset.lfaInit) {
                return;
            }
            root.dataset.lfaInit = '1';
            S = config.strings || {};
            CFG = config;
            els = {
                messages: root.querySelector('[data-region="lfa-messages"]'),
                notice: root.querySelector('[data-region="lfa-notice"]'),
                form: root.querySelector('[data-region="lfa-form"]'),
                input: root.querySelector('[data-region="lfa-input"]'),
                send: root.querySelector('[data-action="lfa-send"]'),
                file: root.querySelector('[data-region="lfa-file"]'),
                attachments: root.querySelector('[data-region="lfa-attachments"]'),
                history: root.querySelector('[data-region="lfa-history"]'),
                historyBtn: root.querySelector('[data-action="lfa-history"]')
            };
            els.historyBtn.addEventListener('click', function() {
                if (historyOpen()) {
                    showHistory(false);
                    return;
                }
                showHistory(true);
                els.history.textContent = '';
                els.history.appendChild(el('p', 'lfa-history-empty', S.thinking));
                manage('list', 0).catch(function(ex) {
                    setNotice(errorText(ex));
                });
            });
            root.querySelector('[data-action="lfa-attach"]').addEventListener('click', function() {
                els.file.click();
            });
            els.file.addEventListener('change', function() {
                addFiles(els.file.files);
                els.file.value = '';
            });
            els.input.addEventListener('paste', function(e) {
                var files = e.clipboardData && e.clipboardData.files;
                if (files && files.length) {
                    e.preventDefault();
                    addFiles(files);
                }
            });
            root.addEventListener('dragover', function(e) {
                if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1) {
                    e.preventDefault();
                }
            });
            root.addEventListener('drop', function(e) {
                if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                    e.preventDefault();
                    addFiles(e.dataTransfer.files);
                }
            });

            document.addEventListener('click', function(e) {
                var toggle = e.target.closest('[data-action="local-ftdsassistant-toggle"]');
                if (toggle) {
                    e.preventDefault();
                    if (isOpen()) {
                        close();
                    } else {
                        open();
                    }
                }
            });
            root.querySelector('[data-action="lfa-close"]').addEventListener('click', function() {
                close();
                var t = toggles()[0];
                if (t) {
                    t.focus();
                }
            });
            root.querySelector('[data-action="lfa-new"]').addEventListener('click', newConversation);
            root.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    close();
                }
            });
            els.form.addEventListener('submit', function(e) {
                e.preventDefault();
                send();
            });
            els.input.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                    e.preventDefault();
                    send();
                }
            });
            els.input.addEventListener('input', autosize);

            // Another right-hand drawer (e.g. messaging) opened: get out of its way.
            PubSub.subscribe(DrawerEvents.DRAWER_SHOWN, function(shown) {
                var node = shown && shown.get ? shown.get(0) : shown;
                if (node && node !== root && isOpen()) {
                    close();
                }
            });

            if (storage() === '1') {
                open();
            }
        }
    };
});
