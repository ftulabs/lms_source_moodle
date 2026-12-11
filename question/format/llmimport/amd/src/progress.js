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
 * Live progress of an llmimport job.
 *
 * Polls the Moodle side proxy (status.php) about once a second and renders the status document of the job: the five
 * stages, one cell per page, the questions found so far and one sentence about what happens now. There is no overall
 * percentage because the stages take very different times. Every value that comes from the service is written with
 * textContent, never as HTML.
 *
 * @module     qformat_llmimport/progress
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const STAGES = ['ingest', 'ocr', 'rules', 'llm', 'export'];
const FINAL_STATES = ['done', 'failed', 'cancelled'];

/**
 * Fill the {name} placeholders of a string.
 *
 * @param {String} template String with placeholders.
 * @param {Object} values Replacement values.
 * @return {String}
 */
const fill = (template, values) => String(template || '').replace(/\{(\w+)\}/g, (match, key) =>
    (values && values[key] !== undefined && values[key] !== null) ? String(values[key]) : '');

/**
 * Format milliseconds as m:ss.
 *
 * @param {Number} ms Milliseconds.
 * @return {String}
 */
const clock = (ms) => {
    const total = Math.max(0, Math.floor(ms / 1000));
    return Math.floor(total / 60) + ':' + String(total % 60).padStart(2, '0');
};

/**
 * Create an element.
 *
 * @param {String} tag Tag name.
 * @param {String} className Class names.
 * @param {String} text Text content.
 * @return {HTMLElement}
 */
const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== undefined) {
        node.textContent = text;
    }
    return node;
};

/**
 * Start polling and rendering.
 *
 * @param {Object} config Settings from job.php: job, statusurl, sesskey, strings, types, interval.
 */
export const init = (config) => {
    const root = document.getElementById('llmimport-progress');
    if (!root) {
        return;
    }
    const S = config.strings;
    const byId = (id) => document.getElementById('llmimport-' + id);
    const nodes = {
        file: byId('file'), now: byId('now'), sub: byId('now-sub'), elapsed: byId('elapsed'), steps: byId('steps'),
        found: byId('found'), count: byId('found-count'), cancel: byId('cancel'), go: byId('go'),
        error: byId('error'), back: byId('back'), live: byId('live'),
    };

    let shown = 0;
    let lastNow = '';
    let failures = 0;
    let finished = false;
    let timer = null;
    let tick = null;
    let elapsedBase = 0;
    let elapsedAt = 0;

    const url = (action) => config.statusurl + '?job=' + encodeURIComponent(config.job) +
        '&sesskey=' + encodeURIComponent(config.sesskey) + '&action=' + action;

    const typeName = (type) => (config.types && config.types[type]) || type || '';

    const stageName = (id) => S['step_' + id];

    /**
     * The sentence about what is happening now, and an optional second line.
     *
     * @param {Object} st Status document.
     * @return {Array} The sentence and the second line.
     */
    const describe = (st) => {
        const stages = st.stages || {};
        if (st.state === 'queued') {
            return [S.now_queued, st.queue_ahead > 0 ? fill(S.now_queued_sub, {count: st.queue_ahead}) : ''];
        }
        if (st.state === 'done') {
            const n = (st.result && st.result.question_count) || (st.questions || []).length;
            return [fill(S.now_done, {count: n}), ''];
        }
        if (st.state === 'failed') {
            return [S.now_failed, ''];
        }
        if (st.state === 'cancelled') {
            return [S.now_cancelled, ''];
        }
        const running = STAGES.find((id) => stages[id] && stages[id].state === 'running');
        if (running === 'ocr') {
            return [fill(S.now_ocr, {count: stages.ocr.total || ''}), S.now_ocr_sub];
        }
        if (running) {
            return [S['now_' + running], ''];
        }
        return [S.now_ingest, ''];
    };

    /**
     * Text in the right hand column of a stage.
     *
     * @param {String} id Stage id.
     * @param {Object} stage Stage document.
     * @return {String}
     */
    const countText = (id, stage) => {
        if (stage.state === 'skipped') {
            return S.skipped;
        }
        if (stage.total) {
            return fill(id === 'llm' ? S.unit_chunks : S.unit_pages, {done: stage.done || 0, total: stage.total});
        }
        if (stage.state === 'done' && typeof stage.ms === 'number') {
            return fill(S.unit_seconds, {secs: (stage.ms / 1000).toFixed(1)});
        }
        return '';
    };

    /**
     * One line saying why a stage ended the way it did.
     *
     * @param {String} id Stage id.
     * @param {Object} stage Stage document.
     * @return {String}
     */
    const whyText = (id, stage) => {
        if (stage.state === 'skipped') {
            return S['why_skipped_' + (stage.reason || '')] || '';
        }
        if (id === 'ingest' && stage.state === 'done' && stage.scan_pages !== undefined) {
            return fill(S.why_ingest, {text: stage.text_pages || 0, scan: stage.scan_pages || 0});
        }
        return '';
    };

    /**
     * The one page grid, shown below the OCR stage.
     *
     * @param {Array} pages Page states.
     * @param {Array} events Events of the job.
     * @return {HTMLElement}
     */
    const pageGrid = (pages, events) => {
        const wrap = el('div', 'llmimport-pages-wrap');
        const grid = el('div', 'llmimport-pages');
        pages.forEach((state, i) => {
            const cell = el('span', 'llmimport-pg', String(i + 1));
            cell.dataset.state = state;
            grid.appendChild(cell);
        });
        wrap.appendChild(grid);
        const legend = el('div', 'llmimport-legend');
        [['text', S.legend_text], ['running', S.legend_running], ['done', S.legend_done],
            ['retry', S.legend_retry], ['failed', S.legend_failed]].forEach(([key, label]) => {
            legend.appendChild(el('span', 'llmimport-l-' + key, label));
        });
        wrap.appendChild(legend);
        const last = (events || []).filter((e) => e.kind === 'retry' || e.kind === 'fallback').pop();
        if (last && (last.kind === 'fallback' || pages[last.page - 1] === 'retry')) {
            wrap.appendChild(el('div', 'llmimport-notice',
                fill(last.kind === 'fallback' ? S.notice_fallback : S.notice_retry, {page: last.page, worker: last.worker || ''})));
        }
        return wrap;
    };

    const render = (st) => {
        root.hidden = false;
        const loading = byId('loading');
        if (loading) {
            loading.hidden = true;
        }

        const file = st.file || {};
        const bits = [file.name || ''];
        if (file.pages) {
            bits.push(fill(S.file_pages, {pages: file.pages}));
        }
        if (file.bytes) {
            bits.push((file.bytes / 1048576).toFixed(1) + ' MB');
        }
        nodes.file.textContent = bits.filter(Boolean).join(' · ');

        const [now, sub] = describe(st);
        nodes.now.textContent = now;
        nodes.sub.textContent = sub;
        if (now !== lastNow) {
            nodes.live.textContent = now;
            lastNow = now;
        }

        nodes.steps.textContent = '';
        STAGES.forEach((id) => {
            const stage = (st.stages || {})[id] || {state: 'pending'};
            const li = el('li', 'llmimport-step');
            li.dataset.state = stage.state;
            li.appendChild(el('span', 'llmimport-mark'));
            li.lastChild.setAttribute('aria-hidden', 'true');
            li.appendChild(el('span', 'llmimport-step-name', stageName(id)));
            li.appendChild(el('span', 'llmimport-step-count', countText(id, stage)));
            const why = whyText(id, stage);
            if (why) {
                li.appendChild(el('span', 'llmimport-step-why', why));
            }
            if (id === 'ocr' && stage.state !== 'skipped' && (st.pages || []).length) {
                li.appendChild(pageGrid(st.pages, st.events));
            }
            nodes.steps.appendChild(li);
        });

        const questions = st.questions || [];
        if (!questions.length && !nodes.found.querySelector('.llmimport-q')) {
            if (!nodes.found.firstChild) {
                nodes.found.appendChild(el('li', 'llmimport-found-empty', S.found_empty));
            }
        } else if (nodes.found.firstChild && nodes.found.firstChild.classList.contains('llmimport-found-empty')) {
            nodes.found.removeChild(nodes.found.firstChild);
        }
        for (; shown < questions.length; shown++) {
            const q = questions[shown];
            const li = el('li', 'llmimport-q');
            li.appendChild(el('span', 'llmimport-q-n', String(q.n || shown + 1)));
            li.appendChild(el('span', 'llmimport-q-text', q.text || ''));
            li.appendChild(el('span', 'llmimport-q-type', typeName(q.type)));
            nodes.found.appendChild(li);
            nodes.found.scrollTop = nodes.found.scrollHeight;
        }
        const total = (st.result && st.result.question_count) || questions.length;
        nodes.count.textContent = String(total);

        const final = FINAL_STATES.indexOf(st.state) >= 0;
        nodes.cancel.hidden = final;
        nodes.cancel.disabled = false;
        const importable = st.state === 'done' && total > 0;
        nodes.go.disabled = !importable;
        nodes.go.textContent = importable ? fill(S.button_import_n, {count: total}) : S.button_import;

        let problem = '';
        if (st.state === 'failed') {
            const err = st.error || {};
            problem = err.message || S.error_generic;
        } else if (st.state === 'done' && total === 0) {
            problem = S.error_noquestions;
        }
        nodes.error.hidden = !problem;
        nodes.error.textContent = problem;
        nodes.back.hidden = !(st.state === 'failed' || st.state === 'cancelled' || (st.state === 'done' && total === 0));

        elapsedBase = st.elapsed_ms || 0;
        elapsedAt = Date.now();
        nodes.elapsed.textContent = clock(elapsedBase);
        if (final) {
            finished = true;
            window.clearInterval(tick);
        }
    };

    const poll = () => {
        window.fetch(url('status'), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then((response) => {
                if (response.status === 404 || response.status === 403) {
                    // The job is gone (service restarted) or the session expired: polling again cannot help.
                    const gone = new Error('gone');
                    gone.gone = true;
                    return Promise.reject(gone);
                }
                return response.ok ? response.json() : Promise.reject(new Error('HTTP ' + response.status));
            })
            .then((st) => {
                failures = 0;
                render(st);
            })
            .catch((error) => {
                if (error && error.gone) {
                    finished = true;
                    window.clearInterval(tick);
                    root.hidden = false;
                    byId('loading').hidden = true;
                    nodes.error.hidden = false;
                    nodes.error.textContent = S.error_unknownjob;
                    nodes.back.hidden = false;
                    return;
                }
                failures++;
                if (failures >= 3) {
                    root.hidden = false;
                    byId('loading').hidden = true;
                    nodes.sub.textContent = S.now_lost;
                }
            })
            .then(() => {
                if (!finished) {
                    timer = window.setTimeout(poll, Math.min(config.interval * (1 + Math.floor(failures / 3)), 5000));
                }
            });
    };

    nodes.cancel.addEventListener('click', () => {
        nodes.cancel.disabled = true;
        window.fetch(url('cancel'), {method: 'POST', credentials: 'same-origin'}).then(() => {
            window.clearTimeout(timer);
            finished = false;
            poll();
        });
    });

    // The elapsed time moves between two polls, so it does not jump by a second at a time.
    tick = window.setInterval(() => {
        if (!finished && elapsedAt) {
            nodes.elapsed.textContent = clock(elapsedBase + Date.now() - elapsedAt);
        }
    }, 1000);

    // The first poll is immediate. Nothing is shown until it returns, so a job that is already done never flashes
    // a progress display.
    poll();
};
