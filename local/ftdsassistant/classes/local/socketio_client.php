<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Minimal Socket.IO (Engine.IO v4, WebSocket transport) client.
 *
 * Open WebUI routes a tool's __event_call__ (e.g. the "confirmation" dialog)
 * to one live socket session owned by the same user (SESSION_POOL check in
 * socket/main.py). The worker opens such a session with the admin's own OWUI
 * credential, passes its sid as session_id with the chat request, and relays
 * the dialog to the Moodle sidebar.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class socketio_client {

    /** @var resource|null */
    private $fp = null;
    /** @var string raw bytes not yet parsed into frames */
    private string $buf = '';
    /** @var string payload of a fragmented message */
    private string $frag = '';
    /** @var string[] decoded text messages read while waiting for something else */
    private array $pending = [];
    /** @var string Socket.IO session id (what OWUI calls session_id) */
    public string $sid = '';

    /**
     * Constructor.
     *
     * @param string $baseurl OWUI base URL (http/https)
     * @param string $token OWUI JWT
     */
    public function __construct(private string $baseurl, private string $token) {
    }

    /**
     * Open the WebSocket and authenticate the Socket.IO namespace.
     *
     * @param int $timeout seconds
     */
    public function connect(int $timeout = 10): void {
        $u = parse_url($this->baseurl);
        $secure = ($u['scheme'] ?? 'http') === 'https';
        $host = $u['host'] ?? '';
        $port = (int)($u['port'] ?? ($secure ? 443 : 80));
        $path = rtrim($u['path'] ?? '', '/') . '/ws/socket.io/?EIO=4&transport=websocket';
        $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(($secure ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, $timeout,
            STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', "socket: $errstr");
        }
        $this->fp = $fp;
        $key = base64_encode(random_bytes(16));
        $hostheader = $host . (isset($u['port']) ? ':' . $port : '');
        $this->write_all("GET $path HTTP/1.1\r\nHost: $hostheader\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nUser-Agent: moodle-local_ftdsassistant\r\n\r\n");

        stream_set_timeout($fp, $timeout);
        $resp = '';
        $deadline = microtime(true) + $timeout;
        while (strpos($resp, "\r\n\r\n") === false) {
            $chunk = fread($fp, 2048);
            if ($chunk === false || ($chunk === '' && (feof($fp) || microtime(true) > $deadline))) {
                throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket handshake');
            }
            $resp .= $chunk;
        }
        [$head, $rest] = explode("\r\n\r\n", $resp, 2);
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('#^HTTP/1\.1 101#', $head) || stripos($head, $accept) === false) {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '',
                'websocket upgrade refused: ' . strtok($head, "\r\n"));
        }
        $this->buf = $rest;
        stream_set_blocking($fp, false);

        $open = $this->wait_for(fn(string $m) => ($m[0] ?? '') === '0', $timeout);
        if ($open === null) {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'engine.io open timeout');
        }
        $this->send_text('40' . json_encode(['token' => $this->token]));
        $ack = $this->wait_for(fn(string $m) => str_starts_with($m, '40') || str_starts_with($m, '44'), $timeout);
        if ($ack === null || str_starts_with($ack, '44')) {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'socket.io connect refused');
        }
        $data = json_decode(substr($ack, 2), true);
        $this->sid = is_array($data) ? (string)($data['sid'] ?? '') : '';
        if ($this->sid === '') {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'socket.io sid missing');
        }
    }

    /**
     * Wait for incoming Socket.IO events for up to $timeout seconds.
     * Engine.IO pings are answered transparently.
     *
     * @param float $timeout
     * @return array[] list of ['ackid' => ?int, 'event' => string, 'args' => array]
     */
    public function poll(float $timeout): array {
        $out = [];
        $msgs = $this->pending;
        $this->pending = [];
        if (!$msgs) {
            $msgs = $this->read_messages($timeout);
        }
        foreach ($msgs as $msg) {
            $p = $this->decode($msg);
            if ($p !== null) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * Acknowledge a server->client call (sio.call) with the given arguments.
     *
     * @param int $ackid
     * @param array $args
     */
    public function ack(int $ackid, array $args): void {
        $this->send_text('43' . $ackid . json_encode($args));
    }

    /**
     * Disconnect politely.
     */
    public function close(): void {
        if (!$this->fp) {
            return;
        }
        try {
            $this->send_text('41');
            $this->send_frame(0x8, pack('n', 1000));
        } catch (\Throwable $e) {
            // Already gone.
            unset($e);
        }
        @fclose($this->fp);
        $this->fp = null;
    }

    /**
     * Decode one Engine.IO message into a Socket.IO event (or null).
     *
     * @param string $msg
     * @return array|null
     */
    private function decode(string $msg): ?array {
        $type = $msg[0] ?? '';
        if ($type === '2') {
            $this->send_text('3');
            return null;
        }
        if ($type === '1') {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'engine.io closed');
        }
        if ($type !== '4') {
            return null;
        }
        $sio = substr($msg, 1);
        $stype = $sio[0] ?? '';
        if ($stype === '1') {
            throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'socket.io disconnected');
        }
        if ($stype !== '2') {
            return null;
        }
        $rest = substr($sio, 1);
        if (str_starts_with($rest, '/')) {
            $comma = strpos($rest, ',');
            $rest = $comma === false ? '' : substr($rest, $comma + 1);
        }
        if (!preg_match('/^(\d*)(.*)$/s', $rest, $m)) {
            return null;
        }
        $arr = json_decode($m[2], true);
        if (!is_array($arr) || !isset($arr[0]) || !is_string($arr[0])) {
            return null;
        }
        return ['ackid' => $m[1] === '' ? null : (int)$m[1], 'event' => $arr[0], 'args' => array_slice($arr, 1)];
    }

    /**
     * Read messages until one matches; others are kept for poll().
     *
     * @param callable $match
     * @param int $timeout
     * @return string|null
     */
    private function wait_for(callable $match, int $timeout): ?string {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            foreach ($this->read_messages(max(0.05, $deadline - microtime(true))) as $msg) {
                if ($match($msg)) {
                    return $msg;
                }
                if ($msg === '2') {
                    $this->send_text('3');
                    continue;
                }
                $this->pending[] = $msg;
            }
        }
        return null;
    }

    /**
     * Read complete WebSocket text messages, waiting at most $timeout seconds for the first.
     *
     * @param float $timeout
     * @return string[]
     */
    private function read_messages(float $timeout): array {
        $msgs = [];
        $deadline = microtime(true) + $timeout;
        while (true) {
            while (($frame = $this->parse_frame()) !== null) {
                [$fin, $op, $payload] = $frame;
                if ($op === 0x8) {
                    throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket closed by server');
                } else if ($op === 0x9) {
                    $this->send_frame(0xA, $payload);
                    continue;
                } else if ($op === 0xA) {
                    continue;
                } else if ($op === 0x0) {
                    $this->frag .= $payload;
                } else {
                    $this->frag = $payload;
                }
                if ($fin) {
                    $msgs[] = $this->frag;
                    $this->frag = '';
                }
            }
            $remaining = $deadline - microtime(true);
            if ($msgs || $remaining <= 0) {
                return $msgs;
            }
            $r = [$this->fp];
            $w = null;
            $e = null;
            $sec = (int)floor($remaining);
            $n = @stream_select($r, $w, $e, $sec, (int)(($remaining - $sec) * 1000000));
            if ($n === false) {
                throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket select failed');
            }
            if ($n === 0) {
                return $msgs;
            }
            $got = false;
            while (($chunk = fread($this->fp, 65536)) !== false && $chunk !== '') {
                $this->buf .= $chunk;
                $got = true;
            }
            if (!$got && feof($this->fp)) {
                throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket connection lost');
            }
        }
    }

    /**
     * Pop one complete frame from the buffer.
     *
     * @return array|null [fin, opcode, payload]
     */
    private function parse_frame(): ?array {
        $len = strlen($this->buf);
        if ($len < 2) {
            return null;
        }
        $b0 = ord($this->buf[0]);
        $b1 = ord($this->buf[1]);
        $plen = $b1 & 0x7F;
        $off = 2;
        if ($plen === 126) {
            if ($len < 4) {
                return null;
            }
            $plen = unpack('n', substr($this->buf, 2, 2))[1];
            $off = 4;
        } else if ($plen === 127) {
            if ($len < 10) {
                return null;
            }
            $plen = unpack('J', substr($this->buf, 2, 8))[1];
            $off = 10;
        }
        $mask = '';
        if ($b1 & 0x80) {
            if ($len < $off + 4) {
                return null;
            }
            $mask = substr($this->buf, $off, 4);
            $off += 4;
        }
        if ($len < $off + $plen) {
            return null;
        }
        $payload = substr($this->buf, $off, $plen);
        $this->buf = (string)substr($this->buf, $off + $plen);
        if ($mask !== '') {
            $payload = $payload ^ substr(str_repeat($mask, intdiv($plen, 4) + 1), 0, $plen);
        }
        return [($b0 & 0x80) !== 0, $b0 & 0x0F, $payload];
    }

    /**
     * Send a text message.
     *
     * @param string $text
     */
    private function send_text(string $text): void {
        $this->send_frame(0x1, $text);
    }

    /**
     * Send one masked frame (clients must mask).
     *
     * @param int $op
     * @param string $payload
     */
    private function send_frame(int $op, string $payload): void {
        $n = strlen($payload);
        $hdr = chr(0x80 | $op);
        if ($n < 126) {
            $hdr .= chr(0x80 | $n);
        } else if ($n < 65536) {
            $hdr .= chr(0x80 | 126) . pack('n', $n);
        } else {
            $hdr .= chr(0x80 | 127) . pack('J', $n);
        }
        $mask = random_bytes(4);
        $masked = $n ? $payload ^ substr(str_repeat($mask, intdiv($n, 4) + 1), 0, $n) : '';
        $this->write_all($hdr . $mask . $masked);
    }

    /**
     * Write all bytes, coping with non-blocking mode.
     *
     * @param string $data
     */
    private function write_all(string $data): void {
        $deadline = microtime(true) + 10;
        while ($data !== '') {
            $w = @fwrite($this->fp, $data);
            if ($w === false) {
                throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket write failed');
            }
            $data = (string)substr($data, $w);
            if ($data !== '') {
                if (microtime(true) > $deadline) {
                    throw new \moodle_exception('err_owuidown', 'local_ftdsassistant', '', 'websocket write timeout');
                }
                $r = null;
                $wr = [$this->fp];
                $e = null;
                @stream_select($r, $wr, $e, 0, 200000);
            }
        }
    }
}
