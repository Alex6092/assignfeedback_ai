<?php
namespace local_attemptcheck;

defined('MOODLE_INTERNAL') || die();

/**
 * Notification des enseignants quand une tentative remise déclenche un
 * indicateur.
 *
 * Chaque remise est notée à analyser (table NOTICE) ; la tâche ad hoc
 * analyse_activity analyse ensemble celles d'une activité, quelques minutes plus
 * tard : en fin de séance, toute la classe remet en même temps. Les indicateurs
 * déjà signalés sont gardés : un élève qui enregistre vingt fois son devoir ne
 * déclenche qu'une notification, sauf si un nouvel indicateur apparaît.
 */
class notifier {

    /** Remises à analyser (pending > 0) et indicateurs déjà signalés (codes). */
    const NOTICE = 'local_attemptcheck_notice';

    /** Notifications activées sur le site ? (par défaut : oui) */
    public static function enabled(): bool {
        $value = get_config('local_attemptcheck', 'notify');
        return $value === false || !empty($value);
    }

    /**
     * Un travail vient d'être remis : il sera analysé avec les autres de son
     * activité. (Ni les aperçus de test, ni les remises de groupe.)
     *
     * @param string $type quiz|assign
     * @param int    $id   quiz_attempts.id ou assign_submission.id
     */
    public static function submitted(string $type, int $id): void {
        global $DB;
        if ($type === 'quiz') {
            $row = $DB->get_record_sql("SELECT qa.userid, q.id AS instance, q.course
                                          FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
                                         WHERE qa.id = ? AND qa.preview = 0", array($id));
        } else {
            $row = $DB->get_record_sql("SELECT s.userid, a.id AS instance, a.course
                                          FROM {assign_submission} s JOIN {assign} a ON a.id = s.assignment
                                         WHERE s.id = ? AND s.userid > 0", array($id));
        }
        $cm = $row ? get_coursemodule_from_instance($type, (int)$row->instance, (int)$row->course, false, IGNORE_MISSING)
            : false;
        if (!$cm) {
            return;
        }
        $key = array('itemtype' => $type, 'itemid' => $id);
        if (!$DB->record_exists(self::NOTICE, $key)) {
            try {
                $DB->insert_record(self::NOTICE, (object)($key + array('courseid' => (int)$row->course,
                    'cmid' => (int)$cm->id, 'userid' => (int)$row->userid, 'pending' => 0, 'codes' => '',
                    'timemodified' => time())));
            } catch (\dml_write_exception $e) {
                // Deux enregistrements en même temps : la ligne existe déjà.
                unset($e);
            }
        }
        $DB->execute('UPDATE {' . self::NOTICE . '} SET pending = pending + 1, timemodified = :now
                       WHERE itemtype = :itemtype AND itemid = :itemid', $key + array('now' => time()));
        task\analyse_activity::queue((int)$cm->id);
    }

    /** Analyse les travaux remis d'une activité et avertit les enseignants si besoin. */
    public static function check_activity(int $cmid): void {
        global $DB;
        $rows = $DB->get_records_select(self::NOTICE, 'cmid = :cmid AND pending > 0', array('cmid' => $cmid), 'id');
        $record = $rows ? get_coursemodule_from_id('', $cmid, 0, false, IGNORE_MISSING) : false;
        if (!$record) {
            return;
        }
        $items = array();
        if (self::enabled()) {
            offslot::reset_cache();
            $course = get_course((int)$record->course);
            $cm = get_fast_modinfo($course)->get_cm($cmid);
            foreach (checker::run($course, $cmid, true) as $item) {
                $items[$item->key] = $item;
            }
        }
        foreach ($rows as $row) {
            $item = $items[$row->itemtype . ':' . $row->itemid] ?? null;
            $known = array_filter(explode(',', (string)$row->codes));
            $codes = $item ? array_column($item->signals, 'code') : array();
            if (array_diff($codes, $known) && !review::is_legit($item)) {
                self::send($course, $cm, $item);
                $known = array_unique(array_merge($known, $codes));
            }
            // Une remise arrivée pendant l'analyse reste à analyser.
            $DB->execute('UPDATE {' . self::NOTICE . '} SET pending = pending - :seen, codes = :codes WHERE id = :id',
                array('seen' => (int)$row->pending, 'codes' => implode(',', $known), 'id' => (int)$row->id));
        }
        // Rien à signaler : rien à garder sur l'élève.
        $DB->delete_records(self::NOTICE, array('cmid' => $cmid, 'pending' => 0, 'codes' => ''));
    }

    /** Oublie ce qui a été signalé d'une tentative (supprimée, ou jugée légitime). */
    public static function forget(string $type, int $itemid): void {
        global $DB;
        $DB->delete_records(self::NOTICE, array('itemtype' => $type, 'itemid' => $itemid));
    }

    private static function send(\stdClass $course, \cm_info $cm, \stdClass $item): void {
        $context = \context_module::instance($cm->id);
        $student = \core_user::get_user((int)$item->userid);
        if (!$student) {
            return;
        }
        $teachers = get_enrolled_users($context, 'local/attemptcheck:notify', 0, 'u.*', null, 0, 0, true);
        if (!$teachers) {
            return;
        }
        $lines = array();
        foreach ($item->signals as $signal) {
            $lines[] = '- ' . presenter::label($signal['code']) . ' : ' . presenter::text($signal, (int)$course->id);
        }
        $url = new \moodle_url('/local/attemptcheck/report.php', array('courseid' => $course->id, 'cmid' => $cm->id));
        $a = (object)array(
            'student'  => fullname($student),
            'activity' => $cm->get_formatted_name(),
            'course'   => format_string($course->shortname, true, array('context' => $context)),
            'signals'  => implode("\n", $lines),
            'url'      => $url->out(false),
        );
        foreach ($teachers as $teacher) {
            if ((int)$teacher->id === (int)$student->id) {
                continue;
            }
            $msg = new \core\message\message();
            $msg->component         = 'local_attemptcheck';
            $msg->name              = 'suspicious';
            $msg->userfrom          = \core_user::get_noreply_user();
            $msg->userto            = $teacher;
            $msg->subject           = get_string('notify_subject', 'local_attemptcheck', $a);
            $msg->fullmessage       = get_string('notify_body', 'local_attemptcheck', $a);
            $msg->fullmessageformat = FORMAT_PLAIN;
            $msg->fullmessagehtml   = nl2br(s($msg->fullmessage));
            $msg->smallmessage      = get_string('notify_small', 'local_attemptcheck', $a);
            $msg->notification      = 1;
            $msg->contexturl        = $url->out(false);
            $msg->contexturlname    = get_string('notify_linkname', 'local_attemptcheck');
            $msg->courseid          = (int)$course->id;
            try {
                message_send($msg);
            } catch (\Throwable $e) {
                debugging('local_attemptcheck : notification impossible — ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }
}
