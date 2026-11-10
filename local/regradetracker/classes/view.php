<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Rendering / export helpers for the regrade tracker page.
 *
 * @package    local_regradetracker
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_regradetracker;

use html_table;
use html_table_cell;
use html_table_row;
use html_writer;
use moodle_url;
use stdClass;

/**
 * Static helpers that turn grid rows into HTML / CSV.
 */
class view {

    /** @var string[] status => Bootstrap 4 table cell class (Moodle 4.4 ships BS 4.6). */
    protected const CELLCLASS = [
        grid::STATUS_MANUAL => 'table-info',
        grid::STATUS_REVIEWED => 'table-success',
        grid::STATUS_PENDING => 'table-warning',
    ];

    /** @var string[] status => badge class. */
    protected const BADGECLASS = [
        grid::STATUS_MANUAL => 'badge badge-info',
        grid::STATUS_REVIEWED => 'badge badge-success',
        grid::STATUS_PENDING => 'badge badge-warning',
    ];

    /**
     * Rows that have at least one pending cell among the visible slots.
     *
     * @param stdClass[] $rows
     * @param stdClass[] $visibleslots
     * @return stdClass[]
     */
    public static function filter_pending(array $rows, array $visibleslots): array {
        return array_filter($rows, function (stdClass $row) use ($visibleslots): bool {
            foreach (array_keys($visibleslots) as $slot) {
                if (isset($row->cells[$slot]) && $row->cells[$slot]->status === grid::STATUS_PENDING) {
                    return true;
                }
            }
            return false;
        });
    }

    /**
     * Counts over all finished attempts: totals for the visible slots + pending per slot (all slots).
     *
     * @param stdClass[] $rows
     * @param stdClass[] $slots
     * @param stdClass[] $visibleslots
     * @return stdClass
     */
    public static function summarise(array $rows, array $slots, array $visibleslots): stdClass {
        $sum = (object)['total' => 0, 'manual' => 0, 'tracked' => 0, 'pending' => 0,
            'perslot' => array_fill_keys(array_keys($slots), 0)];
        foreach ($rows as $row) {
            foreach ($row->cells as $slot => $cell) {
                if ($cell->status === grid::STATUS_PENDING) {
                    $sum->perslot[$slot]++;
                }
                if (!isset($visibleslots[$slot])) {
                    continue;
                }
                $sum->total++;
                if ($cell->status === grid::STATUS_MANUAL) {
                    $sum->manual++;
                } else if ($cell->status === grid::STATUS_REVIEWED) {
                    $sum->tracked++;
                } else {
                    $sum->pending++;
                }
            }
        }
        return $sum;
    }

    /**
     * GET filter form (show all / pending; one slot) + CSV link.
     *
     * @param moodle_url $url current page url
     * @param string $show
     * @param int $slotfilter
     * @param stdClass[] $slots
     * @return string
     */
    public static function filters_form(moodle_url $url, string $show, int $slotfilter, array $slots): string {
        $c = 'local_regradetracker';
        $showopts = ['all' => get_string('filter_all', $c), 'pending' => get_string('filter_pending', $c)];
        $slotopts = [0 => get_string('filter_allslots', $c)];
        foreach ($slots as $slot) {
            $slotopts[$slot->slot] = 'Q' . $slot->number;
        }
        $out = html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(),
            'class' => 'form-inline mb-2']);
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cmid', 'value' => $url->param('cmid')]);
        $out .= html_writer::label(get_string('filter_show', $c), 'rgt-show', true, ['class' => 'mr-1']);
        $out .= html_writer::select($showopts, 'show', $show, false, ['id' => 'rgt-show', 'class' => 'custom-select mr-3']);
        $out .= html_writer::label(get_string('filter_slot', $c), 'rgt-slot', true, ['class' => 'mr-1']);
        $out .= html_writer::select($slotopts, 'slot', $slotfilter, false, ['id' => 'rgt-slot', 'class' => 'custom-select mr-3']);
        $out .= html_writer::tag('button', get_string('filter_apply', $c), ['type' => 'submit', 'class' => 'btn btn-primary mr-3']);
        $out .= html_writer::link(new moodle_url($url, ['download' => 'csv']), get_string('downloadcsv', $c),
            ['class' => 'btn btn-secondary']);
        $out .= html_writer::end_tag('form');
        return $out;
    }

    /**
     * Summary bar.
     *
     * @param stdClass $sum from summarise()
     * @param stdClass[] $slots
     * @param int $shown rows displayed
     * @param int $total finished attempts
     * @return string
     */
    public static function summary_bar(stdClass $sum, array $slots, int $shown, int $total): string {
        $c = 'local_regradetracker';
        $parts = [
            html_writer::span(get_string('summary_total', $c, $sum->total), 'mr-3'),
            html_writer::span(get_string('summary_reviewed', $c, (object)['total' => $sum->manual + $sum->tracked,
                'manual' => $sum->manual, 'tracked' => $sum->tracked]), 'mr-3 text-success font-weight-bold'),
            html_writer::span(get_string('summary_pending', $c, $sum->pending), 'mr-3 text-danger font-weight-bold'),
            html_writer::span(get_string('summary_rows', $c, (object)['shown' => $shown, 'total' => $total])),
        ];
        $perslot = [];
        foreach ($slots as $slot) {
            $cls = $sum->perslot[$slot->slot] ? 'badge badge-warning' : 'badge badge-success';
            $perslot[] = html_writer::span('Q' . $slot->number . ': ' .
                html_writer::span($sum->perslot[$slot->slot], $cls), 'rgt-slotpending');
        }
        return html_writer::div(
            html_writer::div(implode('', $parts)) .
            html_writer::div(get_string('summary_perslot', $c) . ' ' . implode('', $perslot), 'mt-1'),
            'local-regradetracker-summary alert alert-light border mb-2');
    }

    /**
     * Who/when text for a cell.
     *
     * @param grid $grid
     * @param stdClass $cell
     * @return string
     */
    protected static function by_text(grid $grid, stdClass $cell): string {
        if (!$cell->byuserid) {
            return '';
        }
        return get_string('statusby', 'local_regradetracker', (object)[
            'name' => $grid->grader_name($cell->byuserid),
            'date' => userdate($cell->time, get_string('strftimedatetimeshort', 'core_langconfig')),
        ]);
    }

    /**
     * Mark formatted to 2 dp ("–" when ungraded).
     *
     * @param float|null $mark
     * @return string
     */
    protected static function fmt_mark(?float $mark): string {
        return $mark === null ? '–' : format_float($mark, 2);
    }

    /**
     * A small POST form with one button.
     *
     * @param moodle_url $url
     * @param array $fields hidden fields
     * @param string $label
     * @param string $btnclass
     * @param string $title
     * @return string
     */
    protected static function post_button(moodle_url $url, array $fields, string $label, string $btnclass,
            string $title = ''): string {
        $out = html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'rgt-toggle']);
        $fields['sesskey'] = sesskey();
        foreach ($fields as $name => $value) {
            $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        $out .= html_writer::tag('button', $label, ['type' => 'submit', 'class' => 'btn btn-sm ' . $btnclass,
            'title' => $title ?: $label]);
        return $out . html_writer::end_tag('form');
    }

    /**
     * The grid.
     *
     * @param grid $grid
     * @param stdClass $quiz
     * @param stdClass[] $rows
     * @param stdClass[] $visibleslots
     * @param moodle_url $url
     * @return string
     */
    public static function grid_table(grid $grid, stdClass $quiz, array $rows, array $visibleslots, moodle_url $url): string {
        $c = 'local_regradetracker';
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-bordered table-sm local-regradetracker-grid';
        $table->head = [get_string('student', $c), get_string('mssv', $c), get_string('attemptgrade', $c)];
        foreach ($visibleslots as $slot) {
            $table->head[] = html_writer::tag('abbr', 'Q' . $slot->number, ['title' => grid::slot_tooltip($slot)]) .
                html_writer::span(' /' . format_float($slot->maxmark, 2), 'small text-muted');
        }
        $table->head[] = get_string('progress', $c);
        $quizmax = quiz_format_grade($quiz, $quiz->grade);

        foreach ($rows as $row) {
            $fullname = s(fullname($row));
            $tr = new html_table_row();
            $tr->id = 'rgt-a' . $row->attemptid;
            $student = new html_table_cell(html_writer::link(
                new moodle_url('/mod/quiz/review.php', ['attempt' => $row->attemptid]), $fullname,
                ['target' => '_blank', 'rel' => 'noopener']) .
                ($row->attempt > 1 ? html_writer::span(' #' . $row->attempt, 'small text-muted') : ''));
            $student->attributes['class'] = 'rgt-student';
            // MSSV: idnumber when set, otherwise the login (on ftds.online e.g. k63.24xxxxxxxx@ftu.edu.vn).
            $mssv = s((string)$row->idnumber !== '' ? $row->idnumber : $row->username);
            $tr->cells = [$student, $mssv, quiz_rescale_grade($row->sumgrades, $quiz, true) . ' / ' . $quizmax];

            $done = 0;
            $n = 0;
            foreach ($visibleslots as $slotnum => $slot) {
                $cell = $row->cells[$slotnum] ?? null;
                if (!$cell) {
                    $tr->cells[] = '';
                    continue;
                }
                $n++;
                if ($cell->status !== grid::STATUS_PENDING) {
                    $done++;
                }
                $tr->cells[] = self::grid_cell($grid, $cell, $slot, $fullname, $url);
            }
            $progress = get_string('progressvalue', $c, (object)['done' => $done, 'total' => $n]);
            if ($done < $n) {
                $progress .= html_writer::div(self::post_button($url, ['action' => 'markrow',
                    'attemptid' => $row->attemptid], get_string('markrow', $c), 'btn-outline-success',
                    get_string('markrow_help', $c)));
            } else {
                $tr->attributes['class'] = 'rgt-rowdone';
            }
            $pc = new html_table_cell($progress);
            $pc->attributes['class'] = 'rgt-progress';
            $tr->cells[] = $pc;
            $table->data[] = $tr;
        }
        return html_writer::div(html_writer::table($table), 'local-regradetracker-wrap table-responsive');
    }

    /**
     * One grid cell.
     *
     * @param grid $grid
     * @param stdClass $cell
     * @param stdClass $slot
     * @param string $fullname student name (for the link title)
     * @param moodle_url $url
     * @return html_table_cell
     */
    protected static function grid_cell(grid $grid, stdClass $cell, stdClass $slot, string $fullname,
            moodle_url $url): html_table_cell {
        $c = 'local_regradetracker';
        $link = html_writer::link(
            new moodle_url('/mod/quiz/comment.php', ['attempt' => $cell->attemptid, 'slot' => $cell->slot]),
            self::fmt_mark($cell->mark),
            ['target' => '_blank', 'rel' => 'noopener', 'class' => 'rgt-mark',
                'title' => get_string('opengrading', $c, (object)['q' => 'Q' . $slot->number, 'name' => $fullname])]);
        $html = $link . ' ' . html_writer::span(get_string('status_' . $cell->status, $c),
            self::BADGECLASS[$cell->status]);
        $by = self::by_text($grid, $cell);
        if ($by !== '') {
            $html .= html_writer::span(s($by), 'rgt-by');
        }
        $fields = ['attemptid' => $cell->attemptid, 'cellslot' => $cell->slot];
        if ($cell->status === grid::STATUS_PENDING) {
            $html .= self::post_button($url, $fields + ['action' => 'mark'], get_string('markreviewed', $c),
                'btn-outline-secondary');
        } else if ($cell->status === grid::STATUS_REVIEWED) {
            $html .= self::post_button($url, $fields + ['action' => 'unmark'], get_string('unmarkreviewed', $c),
                'btn-outline-danger');
        }
        $td = new html_table_cell($html);
        $td->attributes['class'] = 'rgt-cell ' . self::CELLCLASS[$cell->status];
        if ($cell->note !== '') {
            $td->attributes['title'] = $cell->note;
        }
        return $td;
    }

    /**
     * Send the (filtered) grid as UTF-8 CSV with BOM (Excel-friendly Vietnamese) and exit.
     *
     * @param grid $grid
     * @param stdClass $quiz
     * @param stdClass[] $rows
     * @param stdClass[] $visibleslots
     * @return void
     */
    public static function download_csv(grid $grid, stdClass $quiz, array $rows, array $visibleslots): void {
        $c = 'local_regradetracker';
        $writer = new \csv_export_writer('comma', '"', 'application/download', true);
        $writer->set_filename('regrade_tracker_' . $quiz->id . '_' . format_string($quiz->name));
        $head = [get_string('student', $c), get_string('mssv', $c), 'ID number', get_string('csv_attempt', $c),
            get_string('attemptgrade', $c)];
        foreach ($visibleslots as $slot) {
            $q = 'Q' . $slot->number;
            $head[] = get_string('csv_mark', $c, $q);
            $head[] = get_string('csv_status', $c, $q);
            $head[] = get_string('csv_by', $c, $q);
        }
        $head[] = get_string('progress', $c);
        $writer->add_data($head);
        foreach ($rows as $row) {
            $line = [fullname($row), $row->username, $row->idnumber, $row->attempt,
                quiz_rescale_grade($row->sumgrades, $quiz, true)];
            $done = 0;
            $n = 0;
            foreach (array_keys($visibleslots) as $slotnum) {
                $cell = $row->cells[$slotnum] ?? null;
                if (!$cell) {
                    array_push($line, '', '', '');
                    continue;
                }
                $n++;
                $done += $cell->status === grid::STATUS_PENDING ? 0 : 1;
                $by = self::by_text($grid, $cell);
                if ($cell->note !== '') {
                    $by .= ' — ' . $cell->note;
                }
                array_push($line, self::fmt_mark($cell->mark), get_string('status_' . $cell->status, $c), $by);
            }
            $line[] = $done . '/' . $n;
            $writer->add_data($line);
        }
        $writer->download_file();
    }
}
