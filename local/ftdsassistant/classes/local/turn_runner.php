<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Runs one turn against OWUI (executed by cli/run_turn.php, detached from the web request).
 *
 * Flow: open a Socket.IO session as the admin's own OWUI user -> POST
 * /api/chat/completions with chat_id/message ids + session_id (so OWUI runs
 * the tool loop server-side and can reach __event_call__) -> stream events
 * into the turn row for the browser to poll -> relay "confirmation" calls to
 * the sidebar and ack with the admin's answer -> take the final answer from
 * the persisted OWUI chat.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class turn_runner {

    /** Hard cap on one turn, seconds (not counting time spent waiting for a confirmation). */
    private const MAXTURN = 1800;

    /** @var \stdClass */
    private \stdClass $turn;
    /** @var \stdClass */
    private \stdClass $conv;
    /** @var string */
    private string $token = '';
    /** @var string */
    private string $chatid = '';
    /** @var string streamed answer so far */
    private string $text = '';
    /** @var string */
    private string $statustext = '';
    /** @var bool */
    private bool $dirty = false;
    /** @var float */
    private float $lastsave = 0.0;
    /** @var bool */
    private bool $done = false;
    /** @var string */
    private string $owuierror = '';
    /** @var array tool calls seen so far, call id => name (for the progress line) */
    private array $calls = [];

    /**
     * Run a queued turn to completion. Never throws: failures are written to the turn.
     *
     * @param int $turnid
     * @param bool $requireadmin false only for CLI diagnostics (cli/run_turn.php always passes true)
     */
    public static function run(int $turnid, bool $requireadmin = true): void {
        global $DB;
        $turn = $DB->get_record(conversation::T_TURN, ['id' => $turnid]);
        if (!$turn || $turn->status !== 'queued') {
            logger::log("turn=$turnid not queued, skipping");
            return;
        }
        $runner = new self();
        $runner->turn = $turn;
        $runner->conv = $DB->get_record(conversation::T_CONV, ['id' => $turn->convid], '*', MUST_EXIST);
        $sio = null;
        try {
            $runner->set_status('running', get_string('connecting', 'local_ftdsassistant'));
            $user = \core_user::get_user($turn->userid, '*', MUST_EXIST);
            // The web request already checked this; re-check in case the admin set changed meanwhile.
            if ($requireadmin && !is_siteadmin($user)) {
                throw new \moodle_exception('err_notadmin', 'local_ftdsassistant');
            }
            $cred = credentials::check($user);
            if (!$cred['ok']) {
                throw new \moodle_exception('err_owuierror', 'local_ftdsassistant', '', $cred['message']);
            }
            $runner->token = $cred['token'];
            logger::log("turn=$turnid user={$user->id} owui identity verified");

            $sio = new socketio_client(owui_http::base_url(), $runner->token);
            $sio->connect(10);
            logger::log("turn=$turnid socket connected");
            $runner->start_completion($sio->sid);
            $runner->event_loop($sio);
            $runner->finish();
        } catch (\Throwable $e) {
            $msg = $e instanceof \moodle_exception ? $e->getMessage() : get_string('err_owuierror', 'local_ftdsassistant',
                get_class($e) . ': ' . $e->getMessage());
            logger::log("turn=$turnid failed: " . $msg);
            $runner->fail($msg);
        } finally {
            if ($sio) {
                $sio->close();
            }
        }
    }

    /**
     * POST the chat completion (returns immediately; OWUI runs it as a background task).
     *
     * @param string $sid Socket.IO session id
     */
    private function start_completion(string $sid): void {
        global $DB;
        $model = trim((string)get_config('local_ftdsassistant', 'model')) ?: 'moodle-course-assistant';
        $toolids = $this->tool_ids($model);
        $usermsgid = \core\uuid::generate();
        $asstmsgid = \core\uuid::generate();

        // Documents attached anywhere in the conversation stay available for retrieval, as in OWUI.
        $docs = [];
        $messages = [];
        foreach (conversation::turns((int)$this->conv->id) as $t) {
            if ((int)$t->id === (int)$this->turn->id || $t->status !== 'done') {
                continue;
            }
            foreach (attachments::of_turn($t) as $f) {
                if ($f['type'] === 'file') {
                    $docs[$f['id']] = attachments::owui_item($f);
                }
            }
            $messages[] = ['role' => 'user', 'content' => (string)$t->prompt];
            $messages[] = ['role' => 'assistant', 'content' => (string)$t->response];
        }
        // OWUI rebuilds the prompt from the saved chat: the files on user_message are what the model gets
        // (images become image_url parts, documents are attached for retrieval).
        $current = [];
        foreach (attachments::of_turn($this->turn) as $f) {
            if ($f['type'] === 'image') {
                $current[] = attachments::owui_image_item($f);
            } else {
                $docs[$f['id']] = $current[] = attachments::owui_item($f);
            }
        }
        $prompt = (string)$this->turn->prompt;
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $parent = $this->conv->owuichatid ? ($this->conv->parentmsgid ?: null) : null;
        $body = [
            'model' => $model,
            'stream' => true,
            'tool_ids' => $toolids,
            'messages' => $messages,
            'session_id' => $sid,
            'id' => $asstmsgid,
            'parent_id' => $parent,
            'user_message' => [
                'id' => $usermsgid,
                'parentId' => $parent,
                'childrenIds' => [],
                'role' => 'user',
                'content' => $prompt,
                'files' => $current,
                'timestamp' => time(),
                'models' => [$model],
            ],
            'params' => new \stdClass(),
            'features' => new \stdClass(),
        ];
        if ($docs) {
            $body['files'] = array_values($docs);
        }
        if ($this->conv->owuichatid) {
            $body['chat_id'] = $this->conv->owuichatid;
        } else {
            $body['background_tasks'] = ['title_generation' => true];
        }

        $this->turn->usermsgid = $usermsgid;
        $this->turn->asstmsgid = $asstmsgid;
        $this->save(true, get_string('thinking', 'local_ftdsassistant'));

        $r = owui_http::request('POST', '/api/chat/completions', $this->token, $body, 60);
        if ($r['error'] !== '' || !is_array($r['json'])) {
            $err = $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['code'];
            $key = $r['code'] === 0 ? 'err_owuidown' : 'err_owuierror';
            throw new \moodle_exception($key, 'local_ftdsassistant', '', $err);
        }
        $chatid = (string)($r['json']['chat_id'] ?? $this->conv->owuichatid ?? '');
        if ($chatid === '' || empty($r['json']['status'])) {
            throw new \moodle_exception('err_owuierror', 'local_ftdsassistant', '',
                'unexpected response: ' . substr(json_encode($r['json']), 0, 300));
        }
        $this->chatid = $chatid;
        if ($this->conv->owuichatid !== $chatid) {
            $this->conv->owuichatid = $chatid;
            $this->conv->timemodified = time();
            $DB->update_record(conversation::T_CONV, $this->conv);
        }
        logger::log("turn={$this->turn->id} completion started chat=$chatid");
    }

    /**
     * Tools for the turn: the OWUI model's own tool list (so the sidebar has exactly the tools of the same
     * assistant in OWUI) plus any extra ids from the plugin settings. OWUI still drops tools the user may not use.
     *
     * @param string $model
     * @return string[]
     */
    private function tool_ids(string $model): array {
        $ids = [];
        $r = owui_http::request('GET', '/api/v1/models/model?id=' . rawurlencode($model), $this->token, null, 15);
        if ($r['code'] === 200 && is_array($r['json']['meta']['toolIds'] ?? null)) {
            $ids = $r['json']['meta']['toolIds'];
        } else {
            logger::log("turn={$this->turn->id} could not read tools of model $model: " . ($r['error'] ?: $r['code']));
        }
        $extra = explode(',', (string)get_config('local_ftdsassistant', 'toolids'));
        return array_values(array_unique(array_filter(array_map('trim', array_merge($ids, $extra)),
            fn($id) => is_string($id) && $id !== '')));
    }

    /**
     * Consume socket events until the answer is complete.
     *
     * @param socketio_client $sio
     */
    private function event_loop(socketio_client $sio): void {
        // Idle limit: long agentic turns (many tool calls) are fine as long as OWUI keeps sending events.
        $limit = max(30, (int)get_config('local_ftdsassistant', 'turntimeout') ?: 300);
        $deadline = time() + $limit;
        $hardstop = time() + self::MAXTURN;
        $lastcheck = microtime(true);
        while (!$this->done) {
            if (time() > $deadline || time() > $hardstop) {
                throw new \moodle_exception('err_timeout', 'local_ftdsassistant', '', $limit);
            }
            foreach ($sio->poll(0.5) as $packet) {
                $deadline = max($deadline, time() + $limit);
                if ($packet['event'] !== 'events' || !is_array($packet['args'][0] ?? null)) {
                    if ($packet['ackid'] !== null) {
                        $sio->ack($packet['ackid'], [null]);
                    }
                    continue;
                }
                $payload = $packet['args'][0];
                $ours = ($payload['chat_id'] ?? '') === $this->chatid
                    && ($payload['message_id'] ?? '') === $this->turn->asstmsgid;
                if ($packet['ackid'] !== null) {
                    $waited = $this->handle_call($sio, $packet['ackid'], $ours, $payload['data'] ?? []);
                    $deadline = time() + $limit;
                    $hardstop += $waited;
                    continue;
                }
                if ($ours) {
                    $this->handle_event($payload['data'] ?? []);
                }
            }
            if ($this->owuierror !== '') {
                throw new \moodle_exception('err_owuierror', 'local_ftdsassistant', '', $this->owuierror);
            }
            // Fallback in case an event was missed: the persisted chat says when the message is done.
            if (!$this->done && microtime(true) - $lastcheck > 5) {
                $lastcheck = microtime(true);
                $msg = $this->fetch_message();
                if ($msg && !empty($msg['done'])) {
                    $this->done = true;
                }
            }
            $this->save(false);
        }
    }

    /**
     * Handle a server->client call (an __event_call__). Returns seconds spent waiting for a human.
     *
     * @param socketio_client $sio
     * @param int $ackid
     * @param bool $ours
     * @param array $data
     * @return int
     */
    private function handle_call(socketio_client $sio, int $ackid, bool $ours, array $data): int {
        global $DB;
        $type = (string)($data['type'] ?? '');
        if (!$ours || $type !== 'confirmation') {
            // Input prompts / client-side code execution are not supported in the sidebar.
            logger::log("turn={$this->turn->id} unsupported call type=$type ours=" . (int)$ours);
            $sio->ack($ackid, [false]);
            return 0;
        }
        $c = 'local_ftdsassistant';
        $info = $data['data'] ?? [];
        $this->turn->confirmdata = json_encode([
            'title' => clean_param((string)($info['title'] ?? get_string('confirmheading', $c)), PARAM_TEXT),
            'message' => clean_param((string)($info['message'] ?? ''), PARAM_TEXT),
        ], JSON_UNESCAPED_UNICODE);
        $this->turn->confirmanswer = null;
        $this->turn->status = 'confirm';
        $this->save(true, get_string('confirmheading', $c));
        logger::log("turn={$this->turn->id} waiting for confirmation");

        $limit = max(20, (int)get_config($c, 'confirmtimeout') ?: 180);
        $start = time();
        $answer = null;
        while (time() - $start < $limit) {
            // Keep the socket alive (pings) while waiting; nothing else should arrive meanwhile.
            foreach ($sio->poll(0.5) as $packet) {
                if ($packet['ackid'] !== null) {
                    $sio->ack($packet['ackid'], [false]);
                }
            }
            $a = $DB->get_field(conversation::T_TURN, 'confirmanswer', ['id' => $this->turn->id]);
            if ($a !== null && $a !== false) {
                $answer = (int)$a === 1;
                break;
            }
            // Heartbeat only: a full update_record() here would overwrite the answer written by the browser.
            $DB->set_field(conversation::T_TURN, 'timemodified', time(), ['id' => $this->turn->id]);
        }
        $sio->ack($ackid, [$answer === true]);
        logger::log("turn={$this->turn->id} confirmation answer=" . var_export($answer, true));
        $this->turn->confirmanswer = $answer === null ? 0 : (int)$answer;
        $this->turn->status = 'running';
        $status = $answer === null ? get_string('err_confirmtimeout', $c, $limit)
            : get_string($answer ? 'confirmsent_yes' : 'confirmsent_no', $c);
        $this->save(true, $status);
        return time() - $start;
    }

    /**
     * Apply one emitted OWUI event for our message.
     *
     * @param array $event {type, data}
     */
    private function handle_event(array $event): void {
        $type = (string)($event['type'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        switch ($type) {
            case 'status':
                if (empty($data['hidden'])) {
                    $desc = (string)($data['description'] ?? '');
                    $this->set_statustext(!empty($data['done']) ? '' : $desc);
                }
                break;
            case 'response:completion':
                $dtype = (string)($data['type'] ?? '');
                if (str_ends_with($dtype, 'output_text.delta') && is_string($data['delta'] ?? null)) {
                    $this->text .= $data['delta'];
                    $this->dirty = true;
                } else if ($dtype === 'response.output_item.added' && ($data['item']['type'] ?? '') === 'function_call') {
                    $item = $data['item'];
                    $this->calls[(string)($item['call_id'] ?? $item['id'] ?? count($this->calls))] = (string)($item['name'] ?? '');
                    $this->set_statustext($this->step_text([(string)($item['name'] ?? '')]));
                }
                if (isset($data['output']) && is_array($data['output'])) {
                    $this->apply_output($data['output']);
                }
                if (!empty($data['done'])) {
                    $this->done = true;
                }
                break;
            case 'chat:completion':
                if (isset($data['output']) && is_array($data['output'])) {
                    $this->apply_output($data['output']);
                }
                if (isset($data['content']) && is_string($data['content']) && $data['content'] !== '') {
                    $this->text = $data['content'];
                    $this->dirty = true;
                }
                if (!empty($data['error'])) {
                    $err = $data['error'];
                    $this->owuierror = is_array($err) ? (string)($err['content'] ?? $err['message'] ?? json_encode($err))
                        : (string)$err;
                }
                if (!empty($data['done'])) {
                    $this->done = true;
                }
                break;
            case 'chat:message:error':
                $this->owuierror = (string)($data['error']['content'] ?? $data['content'] ?? 'chat:message:error');
                break;
            case 'chat:tasks:cancel':
                $this->owuierror = get_string('err_cancelled', 'local_ftdsassistant');
                break;
            default:
                break;
        }
    }

    /**
     * Rebuild the visible text and tool status from OWUI "output" items.
     *
     * @param array $output
     */
    private function apply_output(array $output): void {
        $texts = [];
        $called = [];
        $answered = [];
        foreach ($output as $item) {
            $t = $item['type'] ?? '';
            if ($t === 'message') {
                foreach ((array)($item['content'] ?? []) as $part) {
                    if (($part['type'] ?? '') === 'output_text' && is_string($part['text'] ?? null)) {
                        $texts[] = $part['text'];
                    }
                }
            } else if ($t === 'function_call') {
                $called[(string)($item['call_id'] ?? $item['id'] ?? '')] = (string)($item['name'] ?? '');
                $this->calls[(string)($item['call_id'] ?? $item['id'] ?? count($this->calls))] = (string)($item['name'] ?? '');
            } else if ($t === 'function_call_output') {
                $answered[(string)($item['call_id'] ?? '')] = true;
            }
        }
        // The model often repeats the same lead-in before each tool round: show each paragraph once.
        $seen = [];
        $paras = [];
        foreach ($texts as $t) {
            foreach (preg_split('/\n{2,}/', trim($t)) as $para) {
                $key = preg_replace('/\s+/u', ' ', trim($para));
                if ($key !== '' && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $paras[] = trim($para);
                }
            }
        }
        $joined = implode("\n\n", $paras);
        if ($joined !== '') {
            $this->text = $joined;
            $this->dirty = true;
        }
        $running = array_diff_key($called, $answered);
        if ($running) {
            $this->set_statustext($this->step_text(array_values(array_unique($running))));
        }
    }

    /**
     * Progress line: "Bước 5 · ⚙ tool_a, tool_b".
     *
     * @param string[] $running tools running now
     * @return string
     */
    private function step_text(array $running): string {
        $names = implode(', ', array_filter($running));
        return get_string('step', 'local_ftdsassistant', count($this->calls)) . ($names !== '' ? ' · ⚙ ' . $names : '');
    }

    /**
     * The assistant message as persisted in the OWUI chat.
     *
     * @return array|null
     */
    private function fetch_message(): ?array {
        $r = owui_http::request('GET', '/api/v1/chats/' . rawurlencode($this->chatid), $this->token, null, 15);
        if ($r['code'] !== 200 || !is_array($r['json'])) {
            return null;
        }
        $msg = $r['json']['chat']['history']['messages'][$this->turn->asstmsgid] ?? null;
        return is_array($msg) ? $msg : null;
    }

    /**
     * Take the authoritative final answer from OWUI and close the turn.
     */
    private function finish(): void {
        global $DB;
        $msg = $this->fetch_message();
        if ($msg) {
            $content = is_string($msg['content'] ?? null) ? trim($msg['content']) : '';
            if ($content === '' && is_array($msg['output'] ?? null)) {
                $this->apply_output($msg['output']);
                $content = $this->text;
            }
            if ($content !== '') {
                $this->text = $content;
            }
            if (!empty($msg['error'])) {
                $err = $msg['error'];
                $errtext = is_array($err) ? (string)($err['content'] ?? json_encode($err)) : (string)$err;
                throw new \moodle_exception('err_owuierror', 'local_ftdsassistant', '', $errtext);
            }
        }
        $this->turn->status = 'done';
        $this->dirty = true;
        $this->save(true, '');
        $this->conv->parentmsgid = $this->turn->asstmsgid;
        $this->conv->timemodified = time();
        $DB->update_record(conversation::T_CONV, $this->conv);
        logger::log("turn={$this->turn->id} done (" . strlen($this->text) . ' bytes)');
    }

    /**
     * Mark the turn failed.
     *
     * @param string $message
     */
    private function fail(string $message): void {
        $this->turn->status = 'error';
        $this->turn->errormsg = $message;
        $this->save(true, '');
    }

    /**
     * Set status + status text and save.
     *
     * @param string $status
     * @param string $text
     */
    private function set_status(string $status, string $text): void {
        $this->turn->status = $status;
        $this->save(true, $text);
    }

    /**
     * Update the progress line.
     *
     * @param string $text
     */
    private function set_statustext(string $text): void {
        if ($text !== $this->statustext) {
            $this->statustext = $text;
            $this->dirty = true;
        }
    }

    /**
     * Persist progress. Throttled unless $force; doubles as the worker heartbeat.
     *
     * @param bool $force
     * @param string|null $statustext
     */
    private function save(bool $force, ?string $statustext = null): void {
        global $DB;
        if ($statustext !== null) {
            $this->statustext = $statustext;
            $this->dirty = true;
        }
        $now = microtime(true);
        $heartbeat = $now - $this->lastsave > 2.0;
        if (!$force && !$heartbeat && (!$this->dirty || $now - $this->lastsave < 0.7)) {
            return;
        }
        $this->turn->response = $this->text;
        $this->turn->statustext = \core_text::substr($this->statustext, 0, 250);
        $this->turn->timemodified = time();
        $DB->update_record(conversation::T_TURN, $this->turn);
        $this->lastsave = $now;
        $this->dirty = false;
    }
}
