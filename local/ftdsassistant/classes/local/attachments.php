<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Files the admin attaches to a sidebar message.
 *
 * They are uploaded to the admin's own OWUI account (so OWUI's ownership checks apply), then sent with the
 * completion the way the OWUI web UI does it: on the user message (images reach the vision model from there)
 * and, for documents, also as top-level "files" for retrieval.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attachments {

    /** Largest file accepted. */
    public const MAXBYTES = 25 * 1024 * 1024;
    /** Attachments per message. */
    public const MAXFILES = 5;
    /** OWUI file ids. */
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    /** Raster images the model can see. */
    private const IMAGETYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * Whether a content type is an image the vision model takes inline.
     *
     * @param string $mimetype
     * @return bool
     */
    public static function is_image(string $mimetype): bool {
        return in_array(strtolower($mimetype), self::IMAGETYPES, true);
    }

    /**
     * Upload one file to OWUI as the admin. Documents are extracted synchronously so they are ready for retrieval.
     *
     * @param string $token admin's OWUI credential
     * @param string $path local temp file
     * @param string $name original file name
     * @param string $mimetype
     * @return array{id:string, name:string, type:string, size:int}
     */
    public static function upload(string $token, string $path, string $name, string $mimetype): array {
        $image = self::is_image($mimetype);
        $query = $image ? '?process=false' : '?process=true&process_in_background=false';
        $ch = curl_init(owui_http::base_url() . '/api/v1/files/' . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['file' => new \CURLFile($path, $mimetype, $name)],
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($err !== '' || $code !== 200 || !is_array($json) || !preg_match(self::UUID, (string)($json['id'] ?? ''))) {
            $detail = is_array($json) && is_string($json['detail'] ?? null) ? $json['detail'] : ($err ?: 'HTTP ' . $code);
            throw new \moodle_exception($code === 0 ? 'err_owuidown' : 'err_upload', 'local_ftdsassistant', '', $detail);
        }
        return ['id' => $json['id'], 'name' => $name, 'type' => $image ? 'image' : 'file', 'size' => (int)filesize($path)];
    }

    /**
     * Check ids sent by the browser against OWUI (as the admin, so only their own files resolve).
     *
     * @param string $token
     * @param string[] $ids
     * @return array[] [{id, name, type, size}]
     */
    public static function resolve(string $token, array $ids): array {
        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        if (count($ids) > self::MAXFILES) {
            throw new \moodle_exception('err_toomanyfiles', 'local_ftdsassistant', '', self::MAXFILES);
        }
        $out = [];
        foreach ($ids as $id) {
            if (!preg_match(self::UUID, $id)) {
                throw new \moodle_exception('invalidparameter', 'debug');
            }
            $r = owui_http::request('GET', '/api/v1/files/' . $id, $token, null, 15);
            if ($r['code'] !== 200 || !is_array($r['json'])) {
                throw new \moodle_exception('err_filenotfound', 'local_ftdsassistant');
            }
            $meta = (array)($r['json']['meta'] ?? []);
            $mimetype = (string)($meta['content_type'] ?? '');
            $out[] = [
                'id' => $id,
                'name' => clean_param((string)($meta['name'] ?? $r['json']['filename'] ?? $id), PARAM_FILE) ?: $id,
                'type' => self::is_image($mimetype) ? 'image' : 'file',
                'size' => (int)($meta['size'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Decode a turn's stored attachment list.
     *
     * @param \stdClass $turn
     * @return array[]
     */
    public static function of_turn(\stdClass $turn): array {
        $files = json_decode((string)($turn->files ?? ''), true);
        return is_array($files) ? $files : [];
    }

    /**
     * The OWUI "files" item for a document, as the OWUI web UI sends it.
     *
     * @param array $f
     * @return array
     */
    public static function owui_item(array $f): array {
        return [
            'type' => 'file',
            'id' => $f['id'],
            'url' => '/api/v1/files/' . $f['id'],
            'name' => $f['name'],
            'size' => $f['size'],
            'status' => 'uploaded',
            'collection_name' => 'file-' . $f['id'],
        ];
    }

    /**
     * The OWUI "files" item for an image; OWUI turns it into an image_url part for the vision model.
     *
     * @param array $f
     * @return array
     */
    public static function owui_image_item(array $f): array {
        return ['type' => 'image', 'id' => $f['id'], 'url' => $f['id'], 'name' => $f['name'], 'size' => $f['size']];
    }
}
