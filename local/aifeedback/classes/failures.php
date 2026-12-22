<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Corrections IA en échec, ou en attente depuis trop longtemps, dans toutes les
 * activités que l'utilisateur courant peut noter.
 */
class failures {

    /** Au-delà de ce délai (secondes), une correction en attente est signalée. */
    const WAITING_DELAY = 3600;

    /** Causes reconnues dans les messages techniques, dans l'ordre d'essai. */
    const CAUSES = array(
        'timeout' => '/queue_timeout/',
        'filter'  => '/content_filter/',
        'context' => '/context_length_exceeded/',
        'model'   => '/unknown_model/',
        'json'    => '/json parse error/',
    );

    /**
     * Corrections à signaler que l'utilisateur courant peut relancer.
     *
     * @param int $courseid limiter à ce cours (0 = tous)
     * @return \stdClass[] clé « composant:id » => ligne de stuck_source, plus
     *                     component, course, activity et student (textes bruts)
     */
    public static function find(int $courseid = 0): array {
        global $DB;

        $rows = array();
        foreach (self::sources() as $component => $source) {
            foreach ($source->stuck_rows(time() - self::WAITING_DELAY, $courseid) as $row) {
                $row->component = $component;
                $rows[$component . ':' . (int)$row->id] = $row;
            }
        }
        if (!$rows) {
            return array();
        }

        $users = $DB->get_records_list('user', 'id', array_unique(array_column($rows, 'userid')), '',
            'id, deleted, ' . implode(', ', \core_user\fields::get_name_fields()));

        $out = array();
        foreach ($rows as $key => $row) {
            $cm = self::gradable_cm($row);
            if (!$cm || empty($users[$row->userid]) || $users[$row->userid]->deleted
                    || !groups_user_groups_visible($cm->get_course(), (int)$row->userid, $cm)) {
                continue;
            }
            $row->course   = $cm->get_course()->fullname;
            $row->activity = $cm->name;
            $row->student  = ($row->alias !== '') ? $row->alias : fullname($users[$row->userid]);
            $out[$key]     = $row;
        }
        uasort($out, function($a, $b) {
            return strcoll($a->course, $b->course) ?: strcoll($a->activity, $b->activity)
                ?: ((int)$a->cmid - (int)$b->cmid) ?: ((int)$a->since - (int)$b->since);
        });
        return $out;
    }

    /**
     * Relance les corrections choisies. Celles que l'utilisateur ne peut pas
     * relancer, ou qui ne sont plus en échec, sont ignorées.
     *
     * @param string[] $keys     clés renvoyées par find()
     * @param int      $courseid
     * @return array [nombre relancé, nombre refusé]
     */
    public static function requeue(array $keys, int $courseid = 0): array {
        $sources = self::sources();
        $queued  = 0;
        $refused = 0;
        foreach (array_intersect_key(self::find($courseid), array_flip($keys)) as $row) {
            try {
                $ok = $sources[$row->component]->requeue_stuck((int)$row->id);
            } catch (\Throwable $e) {
                // Une copie qui ne peut pas être relancée ne bloque pas les autres.
                debugging('local_aifeedback: relance impossible — ' . $e->getMessage(), DEBUG_DEVELOPER);
                $ok = false;
            }
            $ok ? $queued++ : $refused++;
        }
        return array($queued, $refused);
    }

    /**
     * Cause reconnue d'un échec.
     *
     * @param string $error message technique
     * @return string clé de CAUSES, ou '' si la cause n'est pas reconnue
     */
    public static function cause(string $error): string {
        foreach (self::CAUSES as $cause => $pattern) {
            if (preg_match($pattern, $error)) {
                return $cause;
            }
        }
        return '';
    }

    /**
     * Modèles de correction que plus aucun serveur IA ne sert : une relance
     * resterait en file.
     *
     * @return string[]|null null si le load balancer ne répond pas
     */
    public static function unavailable_models(): ?array {
        if (!lb\client::configured()) {
            return array();
        }
        try {
            $status = lb\client::workers_status();
        } catch (\Throwable $e) {
            return null;
        }
        // Seuls comptent les modèles des corrections : réglage général et
        // surcharges de devoirs ou de questions.
        $others = array();
        foreach (array('usage_tutor', 'usage_moderation', 'usage_quizgen', 'usage_missions') as $usage) {
            $others[] = get_string($usage, 'local_aifeedback');
        }
        $used = array();
        foreach (models::configured() as $model => $usages) {
            if (array_diff($usages, $others)) {
                $used[$model] = true;
            }
        }
        $out = array();
        foreach ((isset($status['data']) && is_array($status['data'])) ? $status['data'] : array() as $m) {
            if (isset($used[(string)$m['model']]) && (int)$m['available_workers'] === 0) {
                $out[] = (string)$m['model'];
            }
        }
        return $out;
    }

    /** @return stuck_source[] composant => handler */
    private static function sources(): array {
        return array_filter(jobs::handlers(), function($handler) {
            return $handler instanceof stuck_source;
        });
    }

    /** Activité de la ligne, si l'utilisateur courant peut y relancer des corrections. */
    private static function gradable_cm(\stdClass $row): ?\cm_info {
        static $cms = array();
        global $USER;
        $key = $USER->id . ':' . $row->component . ':' . $row->cmid;
        if (!array_key_exists($key, $cms)) {
            $modinfo = get_fast_modinfo((int)$row->courseid);
            $cm      = isset($modinfo->cms[$row->cmid]) ? $modinfo->cms[$row->cmid] : null;
            $cms[$key] = ($cm && !$cm->deletioninprogress
                && self::sources()[$row->component]->can_requeue($cm->context)) ? $cm : null;
        }
        return $cms[$key];
    }
}
