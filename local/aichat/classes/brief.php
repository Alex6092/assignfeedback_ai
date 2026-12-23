<?php
namespace local_aichat;

defined('MOODLE_INTERNAL') || die();

/**
 * Brief pédagogique : ce que le tuteur a le droit de savoir des attendus.
 *
 * Le corrigé et le barème saisis dans la correction IA (assignfeedback_ai) sont
 * exactement ce qu'un élève cherchera à extraire du tuteur. Plutôt que de les
 * lui confier en lui interdisant d'en parler — une consigne qu'un petit modèle
 * finit toujours par lâcher sous la pression — on en dérive HORS LIGNE un brief
 * : critères, notions à mobiliser, erreurs fréquentes, questions à poser. Le
 * tuteur ne peut pas divulguer ce qu'il n'a jamais reçu.
 *
 * Le brief est relu par l'enseignant avant d'être utilisé : la colonne « brief »
 * est le texte que le tuteur reçoit, « briefdraft » la version générée qui
 * attend sa relecture. Une nouvelle génération ne remplace donc jamais un texte
 * en service.
 */
class brief {

    /** Échecs tolérés (sur 24 h) avant d'abandonner la génération. */
    const MAX_ATTEMPTS = 3;

    /** Délai avant un nouvel essai (secondes). */
    const RETRY_DELAY = 600;

    /** Annonce des briefs à relire : une fois ce délai écoulé sans nouveau brief dans le cours (secondes)… */
    const NOTIFY_DELAY = 600;

    /** … et au plus tard ce délai après le premier. */
    const NOTIFY_MAX = 3600;

    /** Schéma de sortie imposé au modèle. */
    private static function schema() {
        return array(
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => array(
                'brief' => array(
                    'type'        => 'string',
                    'description' => 'Brief pédagogique en markdown, sans aucune solution.',
                ),
            ),
            'required' => array('brief'),
        );
    }

    /**
     * Empreinte de la configuration source : permet de repérer un brief devenu
     * obsolète quand l'enseignant modifie l'énoncé ou le corrigé.
     */
    public static function hash($fbcfg) {
        if ($fbcfg === null) {
            return '';
        }
        // Sans les compétences : en changer ne périme pas un brief, que
        // l'enseignant a pu relire et corriger.
        return sha1((string)$fbcfg->exercise . '|' . (string)$fbcfg->expectedanswer);
    }

    /**
     * La génération d'un brief est-elle possible ici ? (correction IA présente
     * et corrigé renseigné)
     *
     * @param \cm_info|\stdClass $cm
     * @return \stdClass|null la configuration de correction, ou null
     */
    public static function source_config($cm) {
        $fbcfg = activity::feedback_config($cm);
        if ($fbcfg === null) {
            return null;
        }
        if (trim((string)$fbcfg->expectedanswer) === '' && trim((string)$fbcfg->exercise) === '') {
            return null;
        }
        return $fbcfg;
    }

    /**
     * Met le brief en file de génération s'il est absent ou périmé.
     *
     * @param int  $cmid
     * @param bool $force régénérer même si l'empreinte n'a pas changé
     * @return bool true si un job a été enfilé
     */
    public static function schedule_if_stale($cmid, $force = false) {
        global $DB;

        $config = activity::get($cmid);
        if ($config === null || empty($config->enabled) || empty($config->includebrief)) {
            return false;
        }

        // Lecture directe en base plutôt que par le cache des activités du
        // cours : à la fin d'une restauration (duplication, import), ce cache
        // ne connaît pas encore forcément le nouveau module.
        $cm = get_coursemodule_from_id('', (int)$cmid);
        if (!$cm) {
            return false;
        }
        $fbcfg = self::source_config($cm);
        if ($fbcfg === null) {
            return false;
        }

        // À jour : brief ou proposition tirés de ce corrigé, ou texte que
        // l'enseignant a écrit, modifié ou vidé depuis (voir validate()).
        if (!$force && $config->briefhash === self::hash($fbcfg)
                && in_array($config->briefstatus, array('ready', 'review', 'none'), true)) {
            return false;
        }
        if (!$force && $config->briefstatus === 'pending') {
            return false; // déjà en file
        }

        $DB->update_record(activity::TABLE, (object)array(
            'id'           => (int)$config->id,
            'briefstatus'  => 'pending',
            'brieferror'   => null,
            'timemodified' => time(),
        ));

        \local_aifeedback\jobs::enqueue('local_aichat', (object)array('cmid' => (int)$cmid));
        return true;
    }

    /**
     * Demande de génération du brief (file de jobs → load balancer). C'est
     * une action ponctuelle de l'enseignant : elle passe par la file des
     * traitements de fond sans gêner les élèves.
     *
     * @param int $cmid
     * @return \local_aifeedback\request|null null = plus rien à générer
     */
    public static function build_request($cmid) {
        global $DB;

        $config = activity::get($cmid);
        if ($config === null || $config->briefstatus !== 'pending') {
            return null; // déjà traité, ou activité reconfigurée entre-temps
        }

        list($course, $cm) = get_course_and_cm_from_cmid((int)$cmid);
        unset($course);
        $fbcfg = self::source_config($cm);
        if ($fbcfg === null) {
            $DB->update_record(activity::TABLE, (object)array(
                'id'           => (int)$config->id,
                'briefstatus'  => 'none',
                'briefhash'    => '',
                'timemodified' => time(),
            ));
            return null;
        }

        $context  = \context_module::instance((int)$cm->id);
        $messages = array(
            array('role' => 'system', 'content' => self::system_prompt()),
            array('role' => 'user',   'content' => self::user_prompt($cm, $fbcfg, $context)),
        );
        $options = array(
            'response_format' => array(
                'type'        => 'json_schema',
                'json_schema' => array(
                    'name'   => 'local_aichat_brief',
                    'strict' => true,
                    'schema' => self::schema(),
                ),
            ),
            'extra_body'  => array('enable_thinking' => false),
            'temperature' => 0.3,
            'max_tokens'  => 1200,
        );
        return new \local_aifeedback\request($messages, $options,
            \local_aifeedback\models::for_component('local_aichat', 'model_moderation'));
    }

    /**
     * Enregistre le brief généré, à relire par l'enseignant. Le tuteur garde
     * d'ici là le brief qu'il avait.
     *
     * @param int   $cmid
     * @param array $result JSON renvoyé par le modèle
     * @throws \moodle_exception brief vide
     */
    public static function complete($cmid, array $result) {
        global $DB;

        $config = activity::get($cmid);
        if ($config === null || $config->briefstatus !== 'pending') {
            return;
        }
        $text = isset($result['brief']) ? trim((string)$result['brief']) : '';
        if ($text === '') {
            throw new \moodle_exception('brieferror_empty', 'local_aichat');
        }
        list($course, $cm) = get_course_and_cm_from_cmid((int)$cmid);
        unset($course);
        $fbcfg = self::source_config($cm);

        $DB->update_record(activity::TABLE, (object)array(
            'id'           => (int)$config->id,
            'briefdraft'   => $text,
            'briefstatus'  => 'review',
            'briefhash'    => ($fbcfg !== null) ? self::hash($fbcfg) : (string)$config->briefhash,
            'briefnotify'  => time(),
            'brieferror'   => null,
            'timemodified' => time(),
        ));
    }

    /**
     * Texte validé par l'enseignant : le tuteur l'utilise dès maintenant. Il
     * vaut pour le corrigé actuel, donc rien n'est régénéré tant que celui-ci ne
     * change pas ; vidé, le tuteur s'en passe.
     *
     * @param \stdClass          $config réglages du tuteur sur l'activité
     * @param \cm_info|\stdClass $cm
     * @param string             $text
     */
    public static function validate(\stdClass $config, $cm, $text) {
        $text = trim((string)$text);
        activity::save((int)$config->cmid, (int)$config->courseid, array(
            'brief'       => ($text === '') ? null : $text,
            'briefstatus' => ($text === '') ? 'none' : 'ready',
            'briefhash'   => self::hash(self::source_config($cm)),
            'briefdraft'  => null,
            'briefnotify' => 0,
            'brieferror'  => null,
        ));
    }

    /** Version générée écartée : le tuteur garde le brief déjà validé, s'il y en a un. */
    public static function discard_draft(\stdClass $config) {
        activity::save((int)$config->cmid, (int)$config->courseid, array(
            'briefstatus' => (trim((string)$config->brief) === '') ? 'none' : 'ready',
            'briefdraft'  => null,
            'briefnotify' => 0,
        ));
    }

    /**
     * Annonce aux enseignants les briefs à relire : un seul message par cours
     * pour les devoirs créés ensemble, et un seul par brief généré.
     *
     * @param int|null $now
     * @return int nombre de cours annoncés
     */
    public static function notify_waiting($now = null) {
        global $DB;
        $now  = ($now === null) ? time() : (int)$now;
        $rows = $DB->get_records_select(activity::TABLE,
            "briefstatus = 'review' AND briefnotify > 0 AND enabled = 1 AND includebrief = 1", array(),
            'courseid, id', 'id, cmid, courseid, briefnotify');
        $bycourse = array();
        foreach ($rows as $row) {
            $bycourse[(int)$row->courseid][(int)$row->id] = $row;
        }
        $sent = 0;
        foreach ($bycourse as $courseid => $waiting) {
            $times = array_map(function($row) {
                return (int)$row->briefnotify;
            }, $waiting);
            if ($now - min($times) < self::NOTIFY_MAX && ($now - max($times) < self::NOTIFY_DELAY
                    || $DB->record_exists(activity::TABLE, array('courseid' => $courseid, 'briefstatus' => 'pending')))) {
                continue; // d'autres briefs de ce cours arrivent
            }
            // Soldé avant l'envoi : un incident de messagerie ne doit pas
            // relancer la même annonce toutes les dix minutes.
            list($insql, $params) = $DB->get_in_or_equal(array_keys($waiting));
            $DB->set_field_select(activity::TABLE, 'briefnotify', 0, "id $insql", $params);
            try {
                self::notify($courseid, array_map(function($row) {
                    return (int)$row->cmid;
                }, $waiting));
                $sent++;
            } catch (\Throwable $e) {
                debugging('local_aichat: briefs à relire non annoncés — ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $sent;
    }

    /**
     * @param int   $courseid
     * @param int[] $cmids activités dont le brief attend
     */
    private static function notify($courseid, array $cmids) {
        $modinfo = get_fast_modinfo($courseid);
        $course  = $modinfo->get_course();
        $context = \context_course::instance($courseid);
        $links   = array();
        foreach ($cmids as $cmid) {
            if (isset($modinfo->cms[$cmid]) && empty($modinfo->cms[$cmid]->deletioninprogress)) {
                $links[] = array(
                    'name' => format_string($modinfo->cms[$cmid]->name, true, array('context' => $context)),
                    'url'  => new \moodle_url('/local/aichat/manage.php', array('id' => $cmid)),
                );
            }
        }
        if (!$links) {
            return;
        }
        $a = (object)array(
            'count'  => count($links),
            'course' => format_string($course->shortname, true, array('context' => $context)),
        );
        $text = get_string('notifybrief_body', 'local_aichat', $a);
        $html = \html_writer::tag('p', s($text));
        $list = '';
        foreach ($links as $link) {
            $text .= "\n- " . html_entity_decode($link['name'], ENT_QUOTES, 'UTF-8') . ' : ' . $link['url']->out(false);
            $list .= \html_writer::tag('li', \html_writer::link($link['url'], $link['name']));
        }
        foreach (get_enrolled_users($context, 'local/aichat:configure', 0, 'u.*', null, 0, 0, true) as $teacher) {
            $msg = new \core\message\message();
            $msg->component         = 'local_aichat';
            $msg->name              = 'briefreview';
            $msg->userfrom          = \core_user::get_noreply_user();
            $msg->userto            = $teacher;
            $msg->subject           = get_string('notifybrief_subject', 'local_aichat', $a);
            $msg->fullmessage       = $text;
            $msg->fullmessageformat = FORMAT_PLAIN;
            $msg->fullmessagehtml   = $html . \html_writer::tag('ul', $list);
            $msg->smallmessage      = $msg->subject;
            $msg->notification      = 1;
            $msg->contexturl        = $links[0]['url']->out(false);
            $msg->contexturlname    = get_string('form_briefreview', 'local_aichat');
            $msg->courseid          = (int)$courseid;
            message_send($msg);
        }
    }

    /**
     * Échec de la génération : nouvel essai différé tant que les échecs
     * restent rares, sinon « failed » (l'enseignant peut relancer).
     *
     * @param int    $cmid
     * @param string $error
     * @param bool   $permanent
     * @return int|null délai avant le nouvel essai, ou null
     */
    public static function fail($cmid, $error, $permanent = false) {
        global $DB;

        $config = activity::get($cmid);
        if ($config === null || $config->briefstatus !== 'pending') {
            return null;
        }
        $failures = \local_aifeedback\jobs::recent_failures('local_aichat',
            (object)array('cmid' => (int)$cmid), time() - DAYSECS);
        $retry = !$permanent && $failures < self::MAX_ATTEMPTS;
        $DB->update_record(activity::TABLE, (object)array(
            'id'           => (int)$config->id,
            'briefstatus'  => $retry ? 'pending' : 'failed',
            'brieferror'   => \core_text::substr((string)$error, 0, 900),
            'timemodified' => time(),
        ));
        return $retry ? self::RETRY_DELAY : null;
    }

    /** Prompt système de fabrication du brief. */
    public static function system_prompt() {
        $p  = "Tu prépares un BRIEF destiné à un tuteur IA qui accompagnera des étudiants de BTS ";
        $p .= "PENDANT la réalisation d'un travail noté. Ce tuteur ne doit jamais pouvoir donner la ";
        $p .= "solution : il n'aura accès qu'à ton brief, pas au corrigé.\n\n";

        $p .= "INTERDIT dans le brief (c'est la règle la plus importante) :\n";
        $p .= "- la solution, même partielle, même reformulée ;\n";
        $p .= "- du code, des valeurs, des résultats attendus, des noms de fonctions à écrire ;\n";
        $p .= "- le barème, les points, la pondération, le nombre d'éléments attendus ;\n";
        $p .= "- toute phrase qui permettrait de reconstituer la réponse.\n\n";

        $p .= "ATTENDU dans le brief, en markdown, environ 200 à 350 mots :\n";
        $p .= "- **Objectif** : ce que l'étudiant doit être capable de faire, en une ou deux phrases.\n";
        $p .= "- **Notions à mobiliser** : les concepts et savoir-faire utiles (sans les appliquer).\n";
        $p .= "- **Points d'attention** : ce qui est souvent négligé ou mal compris.\n";
        $p .= "- **Erreurs fréquentes** : les pièges typiques, formulés comme des symptômes ";
        $p .= "observables par l'étudiant.\n";
        $p .= "- **Questions à poser** : 3 à 5 questions que le tuteur peut poser pour débloquer ";
        $p .= "un étudiant sans rien lui donner.\n\n";

        $p .= "Écris pour le tuteur (pas pour l'étudiant). Reste factuel et concret. ";
        $p .= "La structure de ta réponse JSON est imposée par le schéma fourni dans la requête.";
        return $p;
    }

    /** Message utilisateur : l'énoncé, les compétences et le corrigé source. */
    public static function user_prompt($cm, \stdClass $fbcfg, $context) {
        $parts = array();
        $parts[] = "TITRE DE L'ACTIVITÉ :\n" . format_string($cm->name, true,
            array('context' => $context));

        $instructions = activity::student_instructions($cm, $context, 4000);
        if ($instructions !== '') {
            $parts[] = "CONSIGNE DONNÉE AUX ÉTUDIANTS :\n" . $instructions;
        }
        if (trim((string)$fbcfg->exercise) !== '') {
            $parts[] = "ÉNONCÉ (configuration de la correction IA) :\n"
                . content::truncate(trim((string)$fbcfg->exercise), 4000);
        }
        $competencies = activity::competencies($fbcfg);
        if ($competencies !== '') {
            $parts[] = "COMPÉTENCES ÉVALUÉES :\n"
                . content::truncate($competencies, 1000);
        }
        if (trim((string)$fbcfg->expectedanswer) !== '') {
            $parts[] = "CORRIGÉ ET BARÈME — CONFIDENTIEL, à NE JAMAIS reproduire ni paraphraser "
                . "dans le brief ; sers-t'en uniquement pour identifier les critères, les points "
                . "d'attention et les erreurs fréquentes :\n"
                . content::truncate(trim((string)$fbcfg->expectedanswer), 6000);
        }
        return implode("\n\n", $parts);
    }
}
