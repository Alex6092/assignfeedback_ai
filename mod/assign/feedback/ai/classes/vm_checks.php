<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Lecture des réglages de vérification VM d'un devoir (PHP pur, testable sans
 * Moodle) :
 *
 *  - vérifications d'état (champ vmchecks), une par bloc :
 *
 *        [fail2ban actif]
 *        cmd: systemctl is-active fail2ban
 *        attendu: re:^active$
 *
 *    « attendu » (ou « expect ») est facultatif et peut être répété (toutes
 *    les conditions doivent être remplies) :
 *        texte      la sortie contient le texte (casse et espaces ignorés)
 *        re:regex   la sortie correspond à l'expression régulière (PCRE)
 *        exit:N     le code de sortie vaut N
 *        !…         négation de l'une des formes ci-dessus
 *    Sans « attendu », la sortie est transmise à l'IA à titre d'information.
 *    Les lignes qui commencent par # sont des commentaires.
 *
 *  - traces attendues dans l'historique (champ vmexpected), une par ligne :
 *    un fragment de commande, ou re:regex.
 *
 *  - script d'analyse (champ vmscript) : bash multi-lignes exécuté en root
 *    dans la VM, avant les vérifications, avec les fonctions ok, ko, info et
 *    check (voir script_prelude()). Chaque appel devient un résultat ; le
 *    reste de la sortie est transmis tel quel à l'IA.
 *
 * Compatibilité PHP : 7.2+.
 *
 * @package assignfeedback_ai
 */
class vm_checks {

    /** Limites (identiques à celles de local_proxmoxvm). */
    const MAX_CHECKS = 30;
    const MAX_CMD_LENGTH = 1000;
    const MAX_LABEL_LENGTH = 64;
    const MAX_EXPECTED = 50;

    /** Script d'analyse : identifiant réservé, taille (octets), résultats et sortie gardés. */
    const SCRIPT_ID = '@script';
    const MAX_SCRIPT_LENGTH = 12000;
    const MAX_SCRIPT_ITEMS = 100;
    const SCRIPT_OUTPUT_KEPT = 6000;

    /** Préfixe des lignes de résultat écrites par ok, ko, info et check. */
    const SCRIPT_MARKER = '@@VMCHECK@@';

    /** Verdicts d'une vérification. */
    const PASS = 'pass';
    const FAIL = 'fail';
    const INFO = 'info';
    const NOTRUN = 'notrun';

    /**
     * Lit les blocs de vérifications d'état.
     *
     * @param string|null $text
     * @return array ['checks' => [['id', 'cmd', 'expect' => [['neg', 'type', 'value', 'raw']]]],
     *                'errors' => [string]] — erreurs en français, avec le numéro de ligne.
     */
    public static function parse($text) {
        $checks = array();
        $errors = array();
        $current = null;
        $ids = array(self::SCRIPT_ID => true); // réservé au script d'analyse
        $lines = preg_split('/\R/u', (string)$text);

        $close = function() use (&$current, &$checks, &$errors) {
            if ($current === null) {
                return;
            }
            if ($current['cmd'] === '') {
                $errors[] = 'Ligne ' . $current['line'] . ' : le bloc [' . $current['id'] . '] n\'a pas de « cmd: ».';
            } else if (count($checks) >= self::MAX_CHECKS) {
                $errors[] = 'Ligne ' . $current['line'] . ' : plus de ' . self::MAX_CHECKS
                    . ' vérifications, [' . $current['id'] . '] est ignorée.';
            } else {
                unset($current['line']);
                $checks[] = $current;
            }
            $current = null;
        };

        foreach ($lines as $i => $line) {
            $num = $i + 1;
            $trim = trim($line);
            if ($trim === '' || strpos($trim, '#') === 0) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/u', $trim, $m)) {
                $close();
                // Libellé = identifiant de la vérification dans la VM : coupé en
                // OCTETS, comme local_proxmoxvm (64 au plus), suffixe compris.
                $id = self::cut_bytes(trim($m[1]), self::MAX_LABEL_LENGTH - 4);
                $base = $id;
                $n = 2;
                while (isset($ids[$id])) {
                    $id = $base . ' #' . $n++;
                }
                $ids[$id] = true;
                $current = array('id' => $id, 'cmd' => '', 'expect' => array(), 'line' => $num);
                continue;
            }
            if (!preg_match('/^(cmd|commande|attendu|expect)\s*:\s?(.*)$/iu', $trim, $m)) {
                $errors[] = 'Ligne ' . $num . ' : « ' . self::clip($trim, 60) . ' » n\'est ni un [libellé], '
                    . 'ni « cmd: », ni « attendu: ».';
                continue;
            }
            if ($current === null) {
                $errors[] = 'Ligne ' . $num . ' : « ' . $m[1] . ': » doit suivre un [libellé].';
                continue;
            }
            $key = strtolower($m[1]);
            $value = trim($m[2]);
            if ($key === 'cmd' || $key === 'commande') {
                if ($value === '') {
                    $errors[] = 'Ligne ' . $num . ' : commande vide.';
                } else if (strlen($value) > self::MAX_CMD_LENGTH) {
                    $errors[] = 'Ligne ' . $num . ' : commande de plus de ' . self::MAX_CMD_LENGTH . ' caractères.';
                } else if ($current['cmd'] !== '') {
                    $errors[] = 'Ligne ' . $num . ' : une seule commande par bloc (enchaîner avec ; ou &&).';
                } else {
                    $current['cmd'] = $value;
                }
                continue;
            }
            $expect = self::parse_expectation($value);
            if (isset($expect['error'])) {
                $errors[] = 'Ligne ' . $num . ' : ' . $expect['error'];
            } else {
                $current['expect'][] = $expect;
            }
        }
        $close();

        return array('checks' => $checks, 'errors' => $errors);
    }

    /**
     * Une condition « attendu: ».
     *
     * @param string $value
     * @return array ['neg' => bool, 'type' => contains|regex|exit, 'value' => string|int, 'raw' => string]
     *               ou ['error' => string]
     */
    public static function parse_expectation($value) {
        $raw = trim((string)$value);
        $neg = false;
        $body = $raw;
        if (strpos($body, '!') === 0) {
            $neg = true;
            $body = ltrim(substr($body, 1));
        }
        if ($body === '') {
            return array('error' => 'condition « attendu: » vide.');
        }
        if (preg_match('/^exit\s*:\s*(-?\d+)$/i', $body, $m)) {
            return array('neg' => $neg, 'type' => 'exit', 'value' => (int)$m[1], 'raw' => $raw);
        }
        if (stripos($body, 're:') === 0) {
            $re = trim(substr($body, 3));
            if ($re === '' || self::regex($re) === null) {
                return array('error' => 'expression régulière invalide : ' . self::clip($re, 60));
            }
            return array('neg' => $neg, 'type' => 'regex', 'value' => $re, 'raw' => $raw);
        }
        return array('neg' => $neg, 'type' => 'contains', 'value' => $body, 'raw' => $raw);
    }

    /**
     * Traces attendues dans l'historique (une par ligne).
     *
     * @param string|null $text
     * @return array ['items' => [['type' => fragment|regex, 'value' => string]], 'errors' => [string]]
     */
    public static function parse_expected($text) {
        $items = array();
        $errors = array();
        foreach (preg_split('/\R/u', (string)$text) as $i => $line) {
            $trim = trim($line);
            if ($trim === '' || strpos($trim, '#') === 0) {
                continue;
            }
            if (count($items) >= self::MAX_EXPECTED) {
                $errors[] = 'Ligne ' . ($i + 1) . ' : plus de ' . self::MAX_EXPECTED . ' traces attendues, la suite est ignorée.';
                break;
            }
            if (stripos($trim, 're:') === 0) {
                $re = trim(substr($trim, 3));
                if ($re === '' || self::regex($re) === null) {
                    $errors[] = 'Ligne ' . ($i + 1) . ' : expression régulière invalide.';
                    continue;
                }
                $items[] = array('type' => 'regex', 'value' => $re);
            } else {
                $items[] = array('type' => 'fragment', 'value' => $trim);
            }
        }
        return array('items' => $items, 'errors' => $errors);
    }

    /**
     * Verdict d'une vérification à partir de son résultat dans la VM.
     *
     * @param array      $check  ['id', 'cmd', 'expect']
     * @param array|null $result ['exitcode', 'stdout', 'stderr', 'timeout', 'skipped'] (local_proxmoxvm)
     * @return array ['verdict' => pass|fail|info|notrun, 'details' => [['raw', 'ok']], 'reason' => string]
     */
    public static function evaluate(array $check, $result) {
        $result = is_array($result) ? $result : array();
        if (!$result || !empty($result['skipped'])) {
            return array('verdict' => self::NOTRUN, 'details' => array(), 'reason' => 'non exécutée');
        }
        if (!empty($result['timeout'])) {
            return array('verdict' => self::NOTRUN, 'details' => array(), 'reason' => 'délai dépassé');
        }
        $exit = isset($result['exitcode']) ? (int)$result['exitcode'] : -1;
        if ($exit === -1) {
            return array('verdict' => self::NOTRUN, 'details' => array(), 'reason' => 'lancement impossible');
        }
        if (empty($check['expect'])) {
            return array('verdict' => self::INFO, 'details' => array(), 'reason' => '');
        }
        $output = (string)($result['stdout'] ?? '') . "\n" . (string)($result['stderr'] ?? '');
        $details = array();
        $allok = true;
        foreach ($check['expect'] as $expect) {
            if ($expect['type'] === 'exit') {
                $ok = ($exit === (int)$expect['value']);
            } else if ($expect['type'] === 'regex') {
                $pattern = self::regex($expect['value']);
                $ok = $pattern !== null && preg_match($pattern, $output) === 1;
            } else {
                $ok = strpos(self::squash($output), self::squash($expect['value'])) !== false;
            }
            if (!empty($expect['neg'])) {
                $ok = !$ok;
            }
            $details[] = array('raw' => $expect['raw'], 'ok' => $ok);
            $allok = $allok && $ok;
        }
        return array('verdict' => $allok ? self::PASS : self::FAIL, 'details' => $details, 'reason' => '');
    }

    /**
     * Motif PCRE (multiligne, insensible à la casse) d'une regex saisie sans
     * délimiteurs, ou null si elle est invalide.
     *
     * @param string $re
     * @return string|null
     */
    public static function regex($re) {
        $pattern = '~' . str_replace('~', '\\~', (string)$re) . '~imu';
        return (@preg_match($pattern, '') === false) ? null : $pattern;
    }

    /**
     * Texte comparé « contient » : minuscules, espaces regroupés.
     *
     * @param string $text
     * @return string
     */
    public static function squash($text) {
        $text = function_exists('mb_strtolower') ? mb_strtolower((string)$text, 'UTF-8') : strtolower((string)$text);
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Coupe une chaîne UTF-8 à $max octets sans couper de caractère.
     *
     * @param string $text
     * @param int    $max
     * @return string
     */
    public static function cut_bytes($text, $max) {
        $text = (string)$text;
        if (strlen($text) <= $max) {
            return $text;
        }
        // mbstring est une extension requise par Moodle.
        return mb_strcut($text, 0, $max, 'UTF-8');
    }

    /**
     * Coupe une chaîne UTF-8.
     *
     * @param string $text
     * @param int    $max
     * @return string
     */
    public static function clip($text, $max) {
        $text = (string)$text;
        if (function_exists('mb_substr')) {
            return (mb_strlen($text, 'UTF-8') > $max) ? mb_substr($text, 0, $max, 'UTF-8') : $text;
        }
        return (strlen($text) > $max) ? substr($text, 0, $max) : $text;
    }

    // -- Script d'analyse. -----------------------------------------------------------

    /**
     * Fonctions mises à la disposition du script d'analyse :
     *
     *   ok "libellé" ["détail"]      résultat réussi
     *   ko "libellé" ["détail"]      résultat échoué
     *   info "libellé" ["texte"]     information pour l'IA
     *   check "libellé" commande …   réussi si la commande renvoie 0 ; sa sortie
     *                                devient le détail. Une chaîne unique est
     *                                évaluée par le shell (tubes, &&, fonctions).
     *
     * Chaque appel écrit une ligne SCRIPT_MARKER, tabulations comme séparateurs.
     *
     * @return string
     */
    public static function script_prelude() {
        return <<<'BASH'
# --- Fonctions de la Correction IA : ok, ko, info, check ---
__vmcheck_clean() { printf '%s' "$1" | tr '\t\r\n' '   ' | cut -c1-"$2"; }
__vmcheck() { printf '\n@@VMCHECK@@\t%s\t%s\t%s\n' "$1" "$(__vmcheck_clean "$2" 120)" "$(__vmcheck_clean "$3" 500)"; }
ok() { __vmcheck OK "$1" "${2:-}"; }
ko() { __vmcheck KO "$1" "${2:-}"; }
info() { __vmcheck INFO "$1" "${2:-}"; }
check() {
    local __vml="$1" __vmo __vms
    shift
    if [ "$#" -eq 1 ]; then __vmo=$(eval "$1" 2>&1); else __vmo=$("$@" 2>&1); fi
    __vms=$?
    if [ "$__vms" -eq 0 ]; then ok "$__vml" "$__vmo"; else ko "$__vml" "$__vmo"; fi
}
# --- Script de l'enseignant ---
BASH;
    }

    /**
     * Commande envoyée à la VM : les fonctions, puis le script de l'enseignant,
     * en fins de ligne Unix (un \r ferait échouer bash).
     *
     * @param string|null $script
     * @return string '' sans script
     */
    public static function script_command($script) {
        $script = str_replace(array("\r\n", "\r"), "\n", (string)$script);
        if (trim($script) === '') {
            return '';
        }
        return self::script_prelude() . "\n" . $script . "\n";
    }

    /**
     * Erreurs du script d'analyse enregistré (trop long : il n'est pas exécuté).
     *
     * @param string|null $script
     * @return string[]
     */
    public static function script_errors($script) {
        $size = strlen(str_replace(array("\r\n", "\r"), "\n", (string)$script));
        if ($size > self::MAX_SCRIPT_LENGTH) {
            return array('Script d\'analyse : ' . $size . ' octets pour ' . self::MAX_SCRIPT_LENGTH
                . ' au plus. Il ne sera pas exécuté.');
        }
        return array();
    }

    /**
     * Résultats écrits par ok, ko, info et check, et sortie libre du script.
     *
     * @param string $stdout
     * @return array ['items' => [['verdict' => pass|fail|info, 'label', 'detail']], 'output' => string]
     */
    public static function parse_script_output($stdout) {
        $verdicts = array('OK' => self::PASS, 'KO' => self::FAIL, 'INFO' => self::INFO);
        $prefix = self::SCRIPT_MARKER . "\t";
        $items = array();
        $free = array();
        foreach (preg_split('/\r?\n/', (string)$stdout) as $line) {
            if (strpos($line, $prefix) === 0) {
                // Ligne vide écrite par la fonction avant son résultat.
                if ($free && end($free) === '') {
                    array_pop($free);
                }
                $parts = explode("\t", substr($line, strlen($prefix)), 3);
                $kind = strtoupper(trim($parts[0]));
                if (isset($verdicts[$kind]) && count($items) < self::MAX_SCRIPT_ITEMS) {
                    $items[] = array(
                        'verdict' => $verdicts[$kind],
                        'label' => trim(isset($parts[1]) ? $parts[1] : ''),
                        'detail' => trim(isset($parts[2]) ? $parts[2] : ''),
                    );
                }
                continue;
            }
            $free[] = rtrim($line);
        }
        return array(
            'items' => $items,
            'output' => trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $free))),
        );
    }

    /**
     * Bilan du script d'analyse dans la VM.
     *
     * @param array|null $result résultat de local_proxmoxvm pour SCRIPT_ID
     * @return array ['ran', 'reason', 'exitcode', 'items', 'pass', 'fail', 'info', 'output', 'stderr']
     */
    public static function script_result($result) {
        $out = array('ran' => false, 'reason' => '', 'exitcode' => null, 'items' => array(),
            'pass' => 0, 'fail' => 0, 'info' => 0, 'output' => '', 'stderr' => '');
        $result = is_array($result) ? $result : array();
        if (!$result || !empty($result['skipped'])) {
            $out['reason'] = 'non exécuté';
            return $out;
        }
        $exit = isset($result['exitcode']) ? (int)$result['exitcode'] : -1;
        if ($exit === -1) {
            $out['reason'] = 'lancement impossible';
            $out['stderr'] = self::clip(trim((string)($result['stderr'] ?? '')), 1500);
            return $out;
        }
        $parsed = self::parse_script_output((string)($result['stdout'] ?? ''));
        $out['ran'] = true;
        $out['exitcode'] = $exit;
        if (!empty($result['timeout'])) {
            $out['reason'] = 'délai dépassé, sortie partielle';
            $out['exitcode'] = null;
        }
        $out['items'] = $parsed['items'];
        foreach ($parsed['items'] as $item) {
            $out[$item['verdict']]++;
        }
        $out['output'] = self::clip($parsed['output'], self::SCRIPT_OUTPUT_KEPT);
        $out['stderr'] = self::clip(trim((string)($result['stderr'] ?? '')), 1500);
        return $out;
    }
}
