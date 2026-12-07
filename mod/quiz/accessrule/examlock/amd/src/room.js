// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Supervisor room view: polls live state every 5 seconds.
 *
 * @module     quizaccess_examlock/room
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var POLL_MS = 5000;
    var STATUS = {
        ok: ['🟢', 'In exam'],
        away: ['🔴', 'Away now'],
        nosignal: ['⚫', 'No signal'],
        submitted: ['✅', 'Submitted']
    };
    var REASON = {hidden: 'other tab / minimised', blur: 'other window', 'fullscreen_exit': 'left fullscreen',
        notfullscreen: 'not in fullscreen'};

    function dur(s) {
        if (s < 0) {
            return '—';
        }
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }
    function cell(tr, text, cls) {
        var td = document.createElement('td');
        td.textContent = text;
        if (cls) {
            td.className = cls;
        }
        tr.appendChild(td);
        return td;
    }

    function render(data) {
        var c = data.counts;
        document.getElementById('examlock-counts').textContent =
            STATUS.ok[0] + ' ' + c.ok + ' in exam   ' + STATUS.away[0] + ' ' + c.away + ' away   ' +
            STATUS.nosignal[0] + ' ' + c.nosignal + ' no signal   ' + STATUS.submitted[0] + ' ' + c.submitted +
            ' submitted';
        var tbody = document.getElementById('examlock-rows');
        tbody.textContent = '';
        var order = {away: 0, nosignal: 1, ok: 2, submitted: 3};
        data.rows.slice().sort(function(a, b) {
            return order[a.status] - order[b.status];
        }).forEach(function(r) {
            var tr = document.createElement('tr');
            tr.className = 'examlock-row-' + r.status;
            cell(tr, r.name + (r.idnumber ? ' (' + r.idnumber + ')' : '') + (r.preview ? ' [preview]' : ''));
            var status = STATUS[r.status][0] + ' ' + STATUS[r.status][1];
            if (r.status === 'away') {
                status += ': ' + (REASON[r.awayreason] || r.awayreason) + ', ' + dur(r.awayfor);
            } else if (r.status === 'nosignal') {
                status += r.lastseenago < 0 ? ' (never connected)' : ' (' + dur(r.lastseenago) + ' ago)';
            }
            cell(tr, status);
            cell(tr, String(r.departures), r.departures >= 3 ? 'text-danger font-weight-bold' : '');
            cell(tr, dur(r.awaytotal));
            cell(tr, String(r.flags), r.flags ? 'text-danger font-weight-bold' : '');
            cell(tr, r.lastckptago < 0 ? '—' : dur(r.lastckptago) + ' ago');
            var td = cell(tr, '');
            var a = document.createElement('a');
            a.href = r.detailurl;
            a.textContent = 'Log';
            td.appendChild(a);
            if (r.status !== 'submitted') {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-link btn-sm';
                b.textContent = 'Message';
                b.addEventListener('click', function() {
                    document.getElementById('examlock-touser').value = String(r.userid);
                    document.getElementById('examlock-message').focus();
                });
                td.appendChild(b);
            }
            tbody.appendChild(tr);
        });
    }

    return {
        init: function(url) {
            var table = document.querySelector('.examlock-room');
            render(JSON.parse(table.getAttribute('data-initial')));
            var jsonurl = url + (url.indexOf('?') === -1 ? '?' : '&') + 'format=json';
            setInterval(function() {
                fetch(jsonurl, {credentials: 'same-origin', cache: 'no-store'})
                    .then(function(r) {
                        return r.json();
                    })
                    .then(render)
                    .catch(function() {
                        document.getElementById('examlock-counts').textContent += '  (connection problem)';
                    });
            }, POLL_MS);
        }
    };
});
