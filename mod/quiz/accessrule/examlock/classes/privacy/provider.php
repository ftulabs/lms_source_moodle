<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace quizaccess_examlock\privacy;

use core_privacy\local\metadata\collection;

/**
 * Privacy metadata.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\provider {

    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('quizaccess_examlock_event', [
            'userid' => 'privacy:metadata:userid',
            'type' => 'privacy:metadata:type',
            'timestart' => 'privacy:metadata:timestart',
            'duration' => 'privacy:metadata:duration',
            'detail' => 'privacy:metadata:detail',
        ], 'privacy:metadata:event');
        $collection->add_database_table('quizaccess_examlock_ckpt', [
            'userid' => 'privacy:metadata:userid',
            'data' => 'privacy:metadata:data',
            'timecreated' => 'privacy:metadata:timestart',
        ], 'privacy:metadata:ckpt');
        $collection->add_database_table('quizaccess_examlock_state', [
            'userid' => 'privacy:metadata:userid',
            'lastseen' => 'privacy:metadata:timestart',
            'departures' => 'privacy:metadata:type',
        ], 'privacy:metadata:state');
        return $collection;
    }
}
