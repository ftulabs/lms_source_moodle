<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/** New question version = what the Moodle editor does when a question already has attempts. */
class question_versioner {

    /**
     * Copy a CodeRunner question into a new version of the same bank entry (what the Moodle editor does
     * when a question already has attempts). Returns [new question id, version number].
     */
    public static function new_version(int $qid): array {
        global $DB, $USER;
        $old = $DB->get_record('question', ['id' => $qid], '*', MUST_EXIST);
        $ver = $DB->get_record('question_versions', ['questionid' => $qid], '*', MUST_EXIST);
        $cat = $DB->get_record_sql('SELECT qc.* FROM {question_categories} qc
            JOIN {question_bank_entries} qbe ON qbe.questioncategoryid = qc.id WHERE qbe.id = ?',
            [$ver->questionbankentryid], MUST_EXIST);
        $q = clone $old;
        unset($q->id);
        $q->stamp = make_unique_id_code();
        $q->timecreated = $q->timemodified = time();
        $q->modifiedby = $USER->id;
        $new = $DB->insert_record('question', $q);
        foreach (['question_coderunner_options' => 'questionid', 'question_coderunner_tests' => 'questionid',
                  'question_hints' => 'questionid', 'question_answers' => 'question'] as $table => $col) {
            foreach ($DB->get_records($table, [$col => $qid], 'id') as $r) {
                unset($r->id);
                $r->$col = $new;
                $DB->insert_record($table, $r);
            }
        }
        $fs = get_file_storage();
        foreach ([['question', 'questiontext'], ['question', 'generalfeedback'], ['qtype_coderunner', 'datafile'],
                  ['qtype_coderunner', 'samplefile'], ['qtype_coderunner', 'templateparams']] as [$comp, $area]) {
            foreach ($fs->get_area_files($cat->contextid, $comp, $area, $qid, 'id', false) as $f) {
                $fs->create_file_from_storedfile(['itemid' => $new], $f);
            }
        }
        foreach ($DB->get_records('tag_instance', ['itemtype' => 'question', 'itemid' => $qid]) as $t) {
            unset($t->id);
            $t->itemid = $new;
            $t->timecreated = $t->timemodified = time();
            $DB->insert_record('tag_instance', $t);
        }
        $vno = (int)$DB->get_field('question_versions', 'MAX(version)', ['questionbankentryid' => $ver->questionbankentryid]) + 1;
        $DB->insert_record('question_versions', (object)['questionbankentryid' => $ver->questionbankentryid,
            'version' => $vno, 'questionid' => $new, 'status' => 'ready']);
        return [(int)$new, $vno];
    }

}
