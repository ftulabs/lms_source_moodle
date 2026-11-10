<?php
defined('MOODLE_INTERNAL') || die();

$observers = [
    ['eventname' => '\core\event\course_created', 'callback' => '\local_moopsext\observer::course_created'],
    ['eventname' => '\core\event\course_restored', 'callback' => '\local_moopsext\observer::course_restored'],
];
