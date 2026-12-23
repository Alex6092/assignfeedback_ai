<?php
namespace local_aichat;

defined('MOODLE_INTERNAL') || die();

/**
 * Fil de discussion d'un élève sur une activité : création, historique et
 * cycle de vie des messages.
 */
class conversation {

    const TABLE      = 'local_aichat_conversation';
    const TABLE_MSG  = 'local_aichat_message';

    /** Statuts d'un message assistant en cours de traitement. */
    const BUSY_STATUSES = array('pending', 'streaming');

    /** Sans flux ouvert depuis ce délai (secondes), une question est abandonnée. */
    const PENDING_SECONDS = 120;

    /** Attente de la fin d'une réponse arrêtée avant de traiter la question suivante (secondes). */
    const TAKEOVER_SECONDS = 180;

    /** Durée de vie des verrous, là où Moodle ne les libère pas à la mort du processus (secondes). */
    const LOCK_LIFETIME = 1500;

    /** Conversation en cours de l'élève sur cette activité, ou null. */
    public static function find($cmid, $userid) {
        global $DB;
        $rows = $DB->get_records(self::TABLE, array(
            'cmid'   => (int)$cmid,
            'userid' => (int)$userid,
            'status' => 'active',
        ), 'id DESC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * Conversation en cours de l'élève sur cette activité, créée au besoin :
     * à l'envoi d'une question, sous lock_sending().
     */
    public static function active($cmid, $userid) {
        global $DB;
        $row = self::find($cmid, $userid);
        if ($row !== null) {
            return $row;
        }
        $now = time();
        $row = (object)array(
            'cmid'         => (int)$cmid,
            'userid'       => (int)$userid,
            'status'       => 'active',
            'msgcount'     => 0,
            'timecreated'  => $now,
            'timemodified' => $now,
        );
        $row->id = $DB->insert_record(self::TABLE, $row);
        return $row;
    }

    /**
     * Clôt la conversation en cours (bouton « Nouvelle discussion ») : la
     * prochaine question en ouvrira une neuve. L'ancienne reste consultable
     * par l'enseignant.
     */
    public static function restart($cmid, $userid) {
        global $DB;
        while (($current = self::find($cmid, $userid)) !== null) {
            // Ne pas abandonner une génération en cours sans la libérer.
            $busy = self::busy_message((int)$current->id);
            if ($busy !== null) {
                self::cancel_lbjob($busy);
                self::fail_message((int)$busy->id, 'cancelled', null);
            }
            $DB->update_record(self::TABLE, (object)array(
                'id'           => (int)$current->id,
                'status'       => 'closed',
                'timemodified' => time(),
            ));
        }
    }

    /**
     * Verrou des envois d'un élève, tous onglets et navigateurs confondus.
     *
     * @return \core\lock\lock|false
     */
    public static function lock_sending($userid) {
        return self::lock('send_' . (int)$userid, 5);
    }

    /**
     * Place de génération d'un élève : il n'en a qu'une, toutes activités
     * confondues. Le flux la garde jusqu'à la fin de la génération, y compris
     * quand la réponse est arrêtée mais se termine encore au serveur IA. La
     * trouver libre prouve qu'aucun flux ne tourne.
     *
     * @return \core\lock\lock|false
     */
    public static function lock_generation($userid, $timeout = 0) {
        return self::lock('generation_' . (int)$userid, $timeout);
    }

    private static function lock($name, $timeout) {
        $lock = \core\lock\lock_config::get_lock_factory('local_aichat')
            ->get_lock($name, $timeout, self::LOCK_LIFETIME);
        if ($lock) {
            // Rendu au plus tard à la fin de la requête, même par exit.
            \core_shutdown_manager::register_function(function() use ($lock) {
                $lock->release();
            });
        }
        return $lock;
    }

    /**
     * Réponse en cours pour cet élève, toutes activités confondues, ou null.
     * Les demandes abandonnées sont closes au passage : un onglet fermé ou un
     * processus arrêté ne doit pas priver l'élève du tuteur.
     *
     * @param int $userid
     * @return \stdClass|null message, avec le cmid de sa conversation
     */
    public static function running($userid) {
        global $DB;
        list($insql, $params) = $DB->get_in_or_equal(self::BUSY_STATUSES);
        $params[] = (int)$userid;
        $rows = $DB->get_records_sql(
            "SELECT m.*, c.cmid
               FROM {" . self::TABLE_MSG . "} m
               JOIN {" . self::TABLE . "} c ON c.id = m.conversationid
              WHERE m.status $insql AND m.userid = ?
           ORDER BY m.id DESC", $params);
        $running = null;
        foreach ($rows as $row) {
            if (in_array(self::settle($row), self::BUSY_STATUSES, true) && $running === null) {
                $running = $row;
            }
        }
        return $running;
    }

    /**
     * Statut réel d'un message en cours : il est clos s'il est abandonné, soit
     * que son flux n'ait jamais été ouvert, soit que le processus ait disparu.
     *
     * @param \stdClass $message
     * @return string statut à jour
     */
    public static function settle(\stdClass $message) {
        global $DB;
        if ($message->status === 'pending') {
            if ((int)$message->timemodified >= time() - self::PENDING_SECONDS) {
                return 'pending';
            }
        } else {
            $lock = self::lock_generation((int)$message->userid);
            if (!$lock) {
                return (string)$message->status;
            }
            $lock->release();
        }
        // Relu : la réponse a pu avancer pendant ce contrôle.
        $status = (string)$DB->get_field(self::TABLE_MSG, 'status', array('id' => (int)$message->id));
        if ($status !== (string)$message->status) {
            return $status;
        }
        self::fail_message((int)$message->id, 'failed', get_string('error_expired', 'local_aichat'));
        return 'failed';
    }

    /**
     * La question attend-elle toujours sa réponse ? Appelé pendant que son flux
     * patiente : la date rafraîchie dit qu'elle n'est pas abandonnée.
     */
    public static function still_waiting($messageid) {
        global $DB;
        $where = array('id' => (int)$messageid, 'status' => 'pending');
        $DB->set_field(self::TABLE_MSG, 'timemodified', time(), $where);
        return $DB->record_exists(self::TABLE_MSG, $where);
    }

    /** Messages d'une conversation, du plus ancien au plus récent. */
    public static function messages($conversationid) {
        global $DB;
        return $DB->get_records(self::TABLE_MSG,
            array('conversationid' => (int)$conversationid), 'id ASC');
    }

    /**
     * Message assistant encore en attente ou en cours de génération, s'il y en
     * a un : sert à reprendre l'affichage après un rechargement de page.
     */
    public static function busy_message($conversationid) {
        global $DB;
        list($insql, $params) = $DB->get_in_or_equal(self::BUSY_STATUSES);
        array_unshift($params, (int)$conversationid);
        $rows = $DB->get_records_select(self::TABLE_MSG,
            "conversationid = ? AND status $insql", $params, 'id ASC', '*', 0, 1);
        return empty($rows) ? null : reset($rows);
    }

    /**
     * Enregistre la question de l'élève puis le message assistant qui la suivra.
     *
     * @return \stdClass {usermsgid: int, assistantid: int} identifiants des
     *                   deux lignes créées dans {local_aichat_message}
     */
    public static function add_exchange(\stdClass $conv, $content) {
        global $DB;
        $now = time();

        $user = (object)array(
            'conversationid' => (int)$conv->id,
            'userid'         => (int)$conv->userid,
            'role'           => 'user',
            'content'        => (string)$content,
            'contenthtml'    => null,
            'status'         => 'done',
            'lbjobid'        => '',
            'tokens'         => 0,
            'websearches'    => 0,
            'pagereads'      => 0,
            'error'          => null,
            'timecreated'    => $now,
            'timemodified'   => $now,
        );
        $usermsgid = $DB->insert_record(self::TABLE_MSG, $user);

        $assistant = clone $user;
        unset($assistant->id);
        $assistant->role    = 'assistant';
        $assistant->content = null;
        $assistant->status  = 'pending';
        $assistantid = $DB->insert_record(self::TABLE_MSG, $assistant);

        $DB->update_record(self::TABLE, (object)array(
            'id'           => (int)$conv->id,
            'msgcount'     => (int)$conv->msgcount + 2,
            'timemodified' => $now,
        ));

        return (object)array('usermsgid' => (int)$usermsgid, 'assistantid' => (int)$assistantid);
    }

    /**
     * Annule un échange qui vient d'être créé (fichiers joints impossibles à
     * enregistrer) : rien ne doit en rester.
     *
     * @param \stdClass $conv
     * @param \stdClass $pair sortie de add_exchange()
     */
    public static function delete_exchange(\stdClass $conv, \stdClass $pair) {
        global $DB;
        attachment::delete_for_messages(array($pair->usermsgid));
        $DB->delete_records_list(self::TABLE_MSG, 'id', array($pair->usermsgid, $pair->assistantid));
        $DB->set_field(self::TABLE, 'msgcount', (int)$conv->msgcount, array('id' => (int)$conv->id));
    }

    /**
     * Associe au message assistant le job du load balancer qui le génère
     * (un par tour de génération) : sert au rang dans la file et à l'annulation.
     */
    public static function attach_lbjob($messageid, $jobid) {
        global $DB;
        $DB->update_record(self::TABLE_MSG, (object)array(
            'id'           => (int)$messageid,
            'lbjobid'      => substr((string)$jobid, 0, 64),
            'timemodified' => time(),
        ));
    }

    /**
     * Passe un message en attente en cours de génération (flux ouvert).
     * Un seul flux par message : si deux onglets ouvrent le flux en même
     * temps, seul le premier l'obtient.
     *
     * @return bool false si le message n'est plus en attente
     */
    public static function start_message($messageid) {
        global $DB;
        $factory = \core\lock\lock_config::get_lock_factory('local_aichat');
        $lock    = $factory->get_lock('message_' . (int)$messageid, 5);
        if (!$lock) {
            return false;
        }
        try {
            $status = $DB->get_field(self::TABLE_MSG, 'status', array('id' => (int)$messageid));
            if ($status !== 'pending') {
                return false;
            }
            $DB->update_record(self::TABLE_MSG, (object)array(
                'id'           => (int)$messageid,
                'status'       => 'streaming',
                'timemodified' => time(),
            ));
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Libère la place d'un message qui attend encore son tour au load
     * balancer (bouton « Arrêter », nouvelle discussion). Une réponse déjà en
     * cours de génération n'est pas interrompue au serveur IA : le flux la
     * lit jusqu'au bout sans plus l'afficher (voir client::cancel_if_queued).
     */
    public static function cancel_lbjob(\stdClass $message) {
        if (empty($message->lbjobid) || !\local_aifeedback\lb\client::configured()) {
            return;
        }
        \local_aifeedback\lb\client::cancel_if_queued((string)$message->lbjobid);
    }

    /** Enregistre la réponse complète et son rendu HTML. */
    public static function finish_message($messageid, $content, $context, $status = 'done') {
        global $DB;
        $content = (string)$content;
        $DB->update_record(self::TABLE_MSG, (object)array(
            'id'           => (int)$messageid,
            'content'      => $content,
            'contenthtml'  => ($content === '') ? null : content::markdown_to_html($content, $context),
            'status'       => (string)$status,
            'error'        => null,
            'timemodified' => time(),
        ));
    }

    /**
     * Marque un message en échec ou annulé, en conservant l'éventuel partiel.
     * Un échec, ou une question annulée avant d'être traitée, ne coûte rien.
     */
    public static function fail_message($messageid, $status, $error, $context = null) {
        global $DB;
        $row = $DB->get_record(self::TABLE_MSG, array('id' => (int)$messageid));
        if (!$row) {
            return;
        }
        $update = (object)array(
            'id'           => (int)$messageid,
            'status'       => (string)$status,
            'error'        => ($error === null) ? null : \core_text::substr((string)$error, 0, 900),
            'timemodified' => time(),
        );
        if ($status === 'failed' || $row->status === 'pending') {
            $update->tokens = 0;
        }
        $partial = trim((string)$row->content);
        if ($partial !== '' && $context !== null) {
            $update->contenthtml = content::markdown_to_html($partial, $context);
        }
        $DB->update_record(self::TABLE_MSG, $update);
    }

    /**
     * Enregistre les recherches Web d'une réponse : leur nombre (quota de
     * l'élève, toutes issues confondues) et leur journal (transcription
     * enseignant).
     *
     * Le journal dit aussi à l'enseignant si la recherche était proposée au
     * modèle : « [] » = proposée mais non utilisée ; une entrée « notoffered »
     * = activée sur l'activité mais indisponible pour cette réponse (raison).
     * Rien n'est écrit quand la recherche n'est pas activée.
     *
     * @param int                        $messageid
     * @param \local_aichat\toolset|null $tool      outil(s) proposés pour cette réponse
     * @param string                     $websearch disponibilité (manager::availability())
     */
    public static function record_searches($messageid, $tool, $websearch = 'disabled') {
        global $DB;
        if ($tool !== null) {
            $log      = $tool->log();
            $counters = $tool->counters();
        } else if ($websearch !== '' && $websearch !== 'disabled') {
            $log      = array(array('q' => '', 'status' => 'notoffered', 'reason' => (string)$websearch,
                'results' => 0, 'time' => time()));
            $counters = array('websearches' => 0, 'pagereads' => 0);
        } else {
            return;
        }
        $DB->update_record(self::TABLE_MSG, (object)array(
            'id'          => (int)$messageid,
            'websearches' => (int)$counters['websearches'],
            'pagereads'   => (int)$counters['pagereads'],
            'toolcalls'   => json_encode($log, JSON_UNESCAPED_UNICODE),
        ));
    }

    /**
     * Question de l'élève à laquelle répond le message assistant donné.
     *
     * @param int $conversationid
     * @param int $assistantid
     * @return string
     */
    public static function student_question($conversationid, $assistantid) {
        $row = self::student_message($conversationid, $assistantid);
        return ($row === null) ? '' : (string)$row->content;
    }

    /**
     * Message de l'élève auquel répond le message assistant donné.
     *
     * @param int $conversationid
     * @param int $assistantid
     * @return \stdClass|null {id, content}
     */
    public static function student_message($conversationid, $assistantid) {
        global $DB;
        $rows = $DB->get_records_select(self::TABLE_MSG, 'conversationid = ? AND id < ? AND role = ?',
            array((int)$conversationid, (int)$assistantid, 'user'), 'id DESC', 'id, content', 0, 1);
        return empty($rows) ? null : reset($rows);
    }

    /**
     * Nombre de messages déjà envoyés par l'élève dans cette conversation,
     * réponse en cours comprise.
     *
     * @param int $conversationid
     * @param int $assistantid id du message assistant en cours (exclu)
     * @return int
     */
    public static function student_turns($conversationid, $assistantid) {
        global $DB;
        return (int)$DB->count_records_select(self::TABLE_MSG,
            'conversationid = ? AND id < ? AND role = ?',
            array((int)$conversationid, (int)$assistantid, 'user'));
    }

    /**
     * Journal des recherches Web d'un message.
     *
     * @param \stdClass $row
     * @return array[] {q, status, reason, results, time}
     */
    public static function searches(\stdClass $row) {
        if (empty($row->toolcalls)) {
            return array();
        }
        $log = json_decode((string)$row->toolcalls, true);
        return is_array($log) ? $log : array();
    }

    /** Enregistre le texte partiel reçu jusqu'ici (reprise après coupure). */
    public static function store_partial($messageid, $content) {
        global $DB;
        $DB->set_field(self::TABLE_MSG, 'content', (string)$content, array('id' => (int)$messageid));
    }

    /**
     * Représentation JSON d'un message pour le widget.
     *
     * Le HTML n'est envoyé que pour les messages de l'assistant (markdown
     * assaini côté serveur) ; la question de l'élève est renvoyée en texte brut
     * et sera insérée avec textContent.
     *
     * @param \stdClass   $row
     * @param \stdClass[] $attachments pièces jointes du message (attachment::for_messages)
     */
    public static function export(\stdClass $row, array $attachments = array()) {
        return array(
            'id'          => (int)$row->id,
            'role'        => (string)$row->role,
            'status'      => (string)$row->status,
            'content'     => ($row->role === 'user') ? (string)$row->content : null,
            'html'        => ($row->role === 'assistant') ? (string)$row->contenthtml : null,
            'error'       => ($row->status === 'failed') ? (string)$row->error : null,
            'time'        => (int)$row->timecreated,
            'attachments' => attachment::export($attachments),
        );
    }
}
