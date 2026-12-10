<?php
namespace local_aibridge\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Vérification VM de la Correction IA (assignfeedback_ai 2.3.0 et plus) :
 * contrôle des champs vmcheck, vmwindow, vmchecks, vmexpected et vmscript
 * avant toute écriture, par les classes du plugin lui-même (mêmes règles qu'à
 * la correction).
 *
 * Une erreur de lecture REFUSE l'écriture : le formulaire de Moodle se
 * contente de la signaler, mais un bloc ignoré lors d'un déploiement par le
 * pont passerait inaperçu. Les commandes qui semblent modifier la VM (elles
 * s'exécutent en root dans la VM de l'élève) font l'objet d'un avertissement.
 *
 * Le pont reste utilisable sans local_proxmoxvm : les réglages sont alors
 * enregistrés, avec un avertissement (aucune VM ne sera inspectée).
 */
class vm_settings {

    /** Champs, sans le préfixe du formulaire. */
    const FIELDS = array('vmcheck', 'vmwindow', 'vmchecks', 'vmexpected', 'vmscript');

    /** Préfixe des champs dans le formulaire du devoir. */
    const PREFIX = 'assignfeedback_ai_';

    /** Fenêtre de trace maximale (heures), comme le plugin. */
    const MAX_WINDOW = 8760;

    /**
     * Début de commande : début de ligne, après ; & | ( ` " ' ou $(, après sudo
     * ou xargs. Évite « getent passwd », « /etc/passwd », « ss -ln ».
     */
    const CMDPOS = '(?:^|[;&|(`"\']\s*|\$\(\s*|\bsudo\s+(?:-\S+\s+)*|\bxargs\s+(?:-\S+\s+)*)';

    /**
     * Commandes qui modifient probablement la VM : avertissement seulement.
     * Les vérifications doivent être en lecture seule.
     */
    const MUTATING = array(
        '/\bsystemctl\s+(?:-{1,2}[\w-]+\s+)*(start|stop|restart|reload|enable|disable|mask|unmask|kill|daemon-reload)\b/',
        '/\bservice\s+\S+\s+(start|stop|restart|reload|force-reload)\b/',
        '/\b(apt|apt-get|aptitude|yum|dnf|snap)\s+(?:-\S+\s+)*(install|remove|purge|upgrade|dist-upgrade|full-upgrade|autoremove|reinstall)\b/',
        '/\bdpkg\s+(-i|-r|-P|--install|--remove|--purge|--configure)\b/',
        '/\bpip3?\s+(install|uninstall)\b/',
        '/\bufw\s+(--force\s+)?(allow|deny|reject|limit|delete|insert|enable|disable|reset|default|reload|route)\b/',
        '/\b(iptables|ip6tables)\b[^|;&]*\s-[AIDFXPNRZ]\b/',
        '/\b(iptables|ip6tables)-restore\b/',
        '/\bnft\s+(-\S+\s+)*(add|delete|flush|insert|replace|create|destroy|-f)\b/',
        '/\bip\s+(-\S+\s+)*(route|addr|address|link|neigh|rule)\s+(add|del|delete|change|replace|flush|set)\b/',
        '/\bsysctl\s+(-w|--write|-p|--load|--system)\b/',
        '/\bsysctl\s+(-\S+\s+)*[\w.\/]+=/',
        '/\bfail2ban-client\s+(set|reload|restart|start|stop|unban|add)\b/',
        '/\bsed\b[^|;&]*\s-i/',
        '/\bcrontab\s+(-u\s+\S+\s+)?-[re]\b/',
        '/' . self::CMDPOS . '(rm|rmdir|mv|cp|ln|truncate|shred|tee|mkdir|touch|chmod|chown|chgrp|chattr|setfacl)\s+/',
        '/' . self::CMDPOS . '(useradd|userdel|usermod|groupadd|groupdel|chpasswd|adduser|deluser|passwd)\b(?!\s+(-S|--status))/',
        '/' . self::CMDPOS . '(reboot|shutdown|poweroff|halt|kill|pkill|killall|umount|mkfs\S*)\b/',
        '/' . self::CMDPOS . 'dd\s+\S*=/',
    );

    /**
     * Des champs VM figurent-ils dans des réglages de formulaire (préfixés) ?
     */
    public static function present(array $settings): bool {
        foreach (self::FIELDS as $field) {
            if (array_key_exists(self::PREFIX . $field, $settings)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Création d'un devoir : normalise et contrôle les champs VM préfixés de
     * $settings (modifiés sur place). Sans champ VM, ne fait rien.
     *
     * @param array    $settings réglages du formulaire
     * @param int      $courseid
     * @param string[] $warnings
     * @return array|null résumé (voir validate()), null sans champ VM
     */
    public static function prepare_settings(array &$settings, int $courseid, array &$warnings): ?array {
        if (!self::present($settings)) {
            return null;
        }
        $values = array();
        foreach (self::FIELDS as $field) {
            if (array_key_exists(self::PREFIX . $field, $settings)) {
                $values[$field] = $settings[self::PREFIX . $field];
            }
        }
        if (!array_key_exists('vmcheck', $values)) {
            // Le plugin n'enregistre les champs VM qu'accompagnés de vmcheck.
            $values['vmcheck'] = 0;
            $warnings[] = 'Vérification VM : assignfeedback_ai_vmcheck absent, réglages enregistrés désactivés.';
        }
        if (empty($settings[self::PREFIX . 'enabled'])) {
            $warnings[] = 'Vérification VM sans Correction IA (assignfeedback_ai_enabled) : réglages ignorés.';
        }
        $values = self::normalize($values);
        $summary = self::validate($values, $courseid, $warnings);
        foreach ($values as $field => $value) {
            $settings[self::PREFIX . $field] = $value;
        }
        return $summary;
    }

    /**
     * Brouillon existant (moodle_set_module_extras, clé « vm ») : champs sans
     * préfixe ; ceux qui manquent gardent leur valeur enregistrée. Seules les
     * colonnes VM de la ligne assignfeedback_ai sont écrites.
     *
     * @param \cm_info|\stdClass $cm activité brouillon du pont
     * @param array              $vm {vmcheck?, vmwindow?, vmchecks?, vmexpected?, vmscript?}
     * @param bool               $dryrun
     * @param string[]           $warnings
     * @return array résumé (voir validate())
     */
    public static function apply_to_draft($cm, array $vm, bool $dryrun, array &$warnings): array {
        global $DB;
        if ($cm->modname !== 'assign') {
            throw new \moodle_exception('error_vmsettings', 'local_aibridge', '',
                'l\'activité ' . $cm->id . ' n\'est pas un devoir.');
        }
        $unknown = array_diff(array_keys($vm), self::FIELDS);
        if ($unknown) {
            throw new \moodle_exception('error_vmsettings', 'local_aibridge', '',
                'champ(s) inconnu(s) : ' . implode(', ', $unknown) . ' (attendus : ' . implode(', ', self::FIELDS) . ').');
        }
        $row = \local_aibridge\util::table_exists('assignfeedback_ai')
            ? $DB->get_record('assignfeedback_ai', array('assignment' => $cm->instance)) : false;
        if (!$row) {
            throw new \moodle_exception('error_vmsettings', 'local_aibridge', '',
                'pas de Correction IA configurée pour ce devoir.');
        }
        if (!property_exists($row, 'vmcheck')) {
            throw new \moodle_exception('error_vmplugin', 'local_aibridge');
        }
        $enabled = $DB->get_field('assign_plugin_config', 'value', array('assignment' => $cm->instance,
            'subtype' => 'assignfeedback', 'plugin' => 'ai', 'name' => 'enabled'));
        if (empty($enabled)) {
            $warnings[] = 'Vérification VM : la Correction IA n\'est pas activée sur ce devoir.';
        }
        $values = array();
        foreach (self::FIELDS as $field) {
            $values[$field] = array_key_exists($field, $vm) ? $vm[$field] : $row->$field;
        }
        $values = self::normalize($values);
        $summary = self::validate($values, (int)$cm->course, $warnings);
        if (!$dryrun) {
            $update = (object)$values;
            $update->id = $row->id;
            $update->timemodified = time();
            $DB->update_record('assignfeedback_ai', $update);
        }
        return $summary;
    }

    /**
     * Valeurs ramenées au format du plugin : vmcheck 0/1, vmwindow entier
     * (0 à 8760 heures), textes en fins de ligne Unix. Une liste de lignes est
     * acceptée pour les textes.
     *
     * @param array $values champs sans préfixe
     * @return array
     */
    public static function normalize(array $values): array {
        if (array_key_exists('vmcheck', $values)) {
            $values['vmcheck'] = !empty($values['vmcheck']) ? 1 : 0;
        }
        if (array_key_exists('vmwindow', $values)) {
            $window = $values['vmwindow'];
            if ($window === null || $window === '') {
                $window = 0;
            }
            if (!is_numeric($window) || (int)$window != $window || $window < 0 || $window > self::MAX_WINDOW) {
                throw new \moodle_exception('error_vmsettings', 'local_aibridge', '',
                    'vmwindow : nombre entier d\'heures entre 0 et ' . self::MAX_WINDOW
                    . ' attendu (0 : depuis l\'ouverture des remises).');
            }
            $values['vmwindow'] = (int)$window;
        }
        foreach (array('vmchecks', 'vmexpected', 'vmscript') as $field) {
            if (!array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            if ($value === null) {
                $value = '';
            } else if (is_array($value)) {
                foreach ($value as $line) {
                    if (!is_scalar($line)) {
                        throw new \moodle_exception('error_vmsettings', 'local_aibridge', '',
                            $field . ' : texte, ou liste de lignes, attendu.');
                    }
                }
                $value = implode("\n", array_map('strval', $value));
            } else if (!is_scalar($value)) {
                throw new \moodle_exception('error_vmsettings', 'local_aibridge', '', $field . ' : texte attendu.');
            }
            $values[$field] = str_replace(array("\r\n", "\r"), "\n", (string)$value);
        }
        return $values;
    }

    /**
     * Contrôle par les classes du plugin. Refuse sur toute erreur de lecture.
     *
     * @param array    $values   champs normalisés, sans préfixe
     * @param int      $courseid
     * @param string[] $warnings
     * @return array {vmcheck, vmwindow, checks, expected, script_bytes, available, course_enabled}
     */
    public static function validate(array $values, int $courseid, array &$warnings): array {
        $script = (string)($values['vmscript'] ?? '');
        $summary = array(
            'vmcheck'        => (int)($values['vmcheck'] ?? 0),
            'vmwindow'       => (int)($values['vmwindow'] ?? 0),
            'checks'         => 0,
            'expected'       => 0,
            'script_bytes'   => trim($script) === '' ? 0 : strlen($script),
            'available'      => false,
            'course_enabled' => false,
        );
        if (!class_exists('\assignfeedback_ai\vm_checks')
                || ($summary['script_bytes'] && !method_exists('\assignfeedback_ai\vm_checks', 'script_errors'))) {
            if ($summary['vmcheck']) {
                throw new \moodle_exception('error_vmplugin', 'local_aibridge');
            }
            $warnings[] = 'Vérification VM : ce site n\'a pas assignfeedback_ai 2.3.0, réglages non contrôlés.';
            return $summary;
        }

        $checks = \assignfeedback_ai\vm_checks::parse($values['vmchecks'] ?? '');
        $expected = \assignfeedback_ai\vm_checks::parse_expected($values['vmexpected'] ?? '');
        $errors = array();
        foreach ($checks['errors'] as $error) {
            $errors[] = 'vmchecks, ' . $error;
        }
        foreach ($expected['errors'] as $error) {
            $errors[] = 'vmexpected, ' . $error;
        }
        foreach (\assignfeedback_ai\vm_checks::script_errors($script) as $error) {
            $errors[] = 'vmscript, ' . $error;
        }
        if ($errors) {
            throw new \moodle_exception('error_vmsettings', 'local_aibridge', '', implode(' ; ', $errors));
        }
        $summary['checks'] = count($checks['checks']);
        $summary['expected'] = count($expected['items']);

        foreach ($checks['checks'] as $check) {
            $hit = self::mutating($check['cmd']);
            if ($hit !== null) {
                $warnings[] = 'Vérification VM [' . $check['id'] . '] : « ' . $hit . ' » modifie peut-être la VM '
                    . '(commande lancée en root dans la VM de l\'élève) ; préférer une commande en lecture seule.';
            }
            foreach ($check['expect'] as $expect) {
                // « inactive » contient « active » : « attendu: active » réussit sur un service arrêté
                // (systemctl is-active, ufw status) et « attendu: !active » échoue toujours.
                if ($expect['type'] === 'contains' && strtolower(trim((string)$expect['value'])) === 'active') {
                    $warnings[] = 'Vérification VM [' . $check['id'] . '] : « attendu: ' . $expect['raw'] . ' » '
                        . ($expect['neg'] ? 'échoue toujours' : 'réussit aussi sur « inactive »')
                        . ' (« inactive » contient « active ») ; écrire « attendu: '
                        . ($expect['neg'] ? '!' : '') . 're:^active$ » ou « attendu: ' . ($expect['neg'] ? '!' : '')
                        . 'exit:0 » (ufw : « Status: active »).';
                }
            }
        }
        $lines = 0;
        foreach (explode("\n", $script) as $num => $line) {
            $code = trim($line);
            if ($code === '' || strpos($code, '#') === 0) {
                continue;
            }
            $hit = self::mutating($code);
            if ($hit !== null && $lines++ < 3) {
                $warnings[] = 'Script d\'analyse, ligne ' . ($num + 1) . ' : « ' . $hit . ' » modifie peut-être la '
                    . 'VM (script lancé en root dans la VM de l\'élève) ; préférer des commandes en lecture seule.';
            }
        }

        if (class_exists('\assignfeedback_ai\vm_bridge')) {
            $summary['available'] = (bool)\assignfeedback_ai\vm_bridge::available();
            $summary['course_enabled'] = $summary['available']
                && \assignfeedback_ai\vm_bridge::enabled_for_course($courseid);
        }
        if ($summary['vmcheck']) {
            if (!$summary['available']) {
                $warnings[] = 'Vérification VM : local_proxmoxvm (0.7.0 au moins) absent du site ; réglages '
                    . 'enregistrés, mais aucune VM ne sera inspectée.';
            } else if (!$summary['course_enabled']) {
                $warnings[] = 'Vérification VM non activée pour ce cours dans local_proxmoxvm (page des VM du cours) : '
                    . 'aucune inspection tant qu\'un gestionnaire ne l\'active pas.';
            }
            if (!$summary['checks'] && !$summary['expected'] && !$summary['script_bytes']) {
                $warnings[] = 'Vérification VM sans vérification, trace attendue ni script : seules la trace des '
                    . 'commandes et l\'identité de la VM seront confrontées au rapport.';
            }
        }
        return $summary;
    }

    /**
     * Extrait d'une commande qui semble modifier la VM, ou null.
     *
     * @param string $cmd
     * @return string|null
     */
    public static function mutating(string $cmd): ?string {
        foreach (self::MUTATING as $pattern) {
            if (preg_match($pattern, $cmd, $m)) {
                return trim(preg_replace('/^(?:[;&|(`"\'\s]|\$\()+/', '', $m[0]));
            }
        }
        return null;
    }
}
