<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\record_gateway;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Script gateway: allow-listed, course-scoped record access for the teacher assistant.
 *  tables  : what can be read / changed
 *  read    : rows of one table matching a JSON filter (data = JSON list)
 *  preview : validate JSON ops and return the before -> after diff (nothing written)
 *  apply   : validate again and write in one transaction
 */
class records extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'action' => new external_value(PARAM_ALPHA, 'tables | read | preview | apply'),
            'table' => new external_value(PARAM_ALPHANUMEXT, 'Table for read', VALUE_DEFAULT, ''),
            'filter' => new external_value(PARAM_RAW, 'JSON {field: value | [values]} for read', VALUE_DEFAULT, '{}'),
            'fields' => new external_value(PARAM_RAW_TRIMMED, 'Comma list of fields to return (read); "" = all readable', VALUE_DEFAULT, ''),
            'limit' => new external_value(PARAM_INT, 'Max rows (read)', VALUE_DEFAULT, 100),
            'ops' => new external_value(PARAM_RAW, 'JSON list of {op, table, id, set} (preview/apply)', VALUE_DEFAULT, '[]'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'tables | rows | preview | done | unchanged'),
            'summary' => new external_value(PARAM_RAW, 'Human readable'),
            'data' => new external_value(PARAM_RAW, 'JSON payload'),
        ]);
    }

    public static function execute($requesteremail, $action, $table = '', $filter = '{}', $fields = '', $limit = 100,
                                   $ops = '[]'): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'action', 'table', 'filter', 'fields', 'limit', 'ops'));
        $teacher = ws::teacher($p['requesteremail']);
        switch ($p['action']) {
            case 'tables':
                $data = [];
                foreach (record_gateway::TABLES as $t => [$kind, $read, $write, $allowed]) {
                    $data[$t] = ['readable' => $read, 'writable' => $write, 'ops' => $allowed];
                }
                return ['status' => 'tables', 'summary' => count($data) . ' tables', 'data' => json_encode($data)];
            case 'read':
                $f = json_decode($p['filter'], true);
                if (!is_array($f)) {
                    throw requester::error('filter must be a JSON object.');
                }
                [$rows, $more, $skipped] = record_gateway::read($teacher, $p['table'], $f, $p['fields'], $p['limit']);
                return ['status' => 'rows', 'summary' => count($rows) . " row(s) from {$p['table']}"
                    . ($more ? ' (more exist: narrow the filter or raise limit)' : '')
                    . ($skipped ? '; skipped ' . count($skipped) . ' row(s) outside your courses (ids '
                        . implode(', ', array_slice($skipped, 0, 20)) . (count($skipped) > 20 ? ', ...' : '')
                        . ') - do not ask for them again' : ''),
                    'data' => json_encode($rows, JSON_UNESCAPED_UNICODE)];
            case 'preview':
            case 'apply':
                $o = json_decode($p['ops'], true);
                if (!is_array($o) || array_keys($o) !== range(0, count($o) - 1)) {
                    throw requester::error('ops must be a JSON list of {"op": ..., "table": ..., "id": ..., "set": {...}}.');
                }
                [$lines, $plan] = record_gateway::plan($teacher, $o);
                if (!$plan) {
                    return ['status' => 'unchanged', 'summary' => implode("\n", $lines), 'data' => '[]'];
                }
                if ($p['action'] === 'preview') {
                    return ['status' => 'preview', 'summary' => implode("\n", $lines), 'data' => '[]'];
                }
                $out = record_gateway::apply($teacher, $plan);
                return ['status' => 'done', 'summary' => implode("\n", $lines) . "\n--\n" . implode("\n", $out),
                    'data' => json_encode($out)];
        }
        throw requester::error('action must be tables, read, preview or apply.');
    }
}
