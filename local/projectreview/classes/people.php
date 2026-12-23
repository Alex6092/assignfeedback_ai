<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Auteurs d'un dépôt, réunis malgré leurs différentes identités Git, puis
 * désignés par une lettre : le modèle ne reçoit ni nom, ni compte, ni adresse.
 */
class people {

    /** Noms de poste ou de compte trop courants pour être masqués dans un message. */
    const COMMON = array('admin', 'administrateur', 'code', 'dev', 'etudiant', 'étudiant', 'git', 'github', 'main', 'master',
        'projet', 'root', 'test', 'tests', 'ubuntu', 'unknown', 'user', 'utilisateur', 'windows', 'inconnu');

    /** Mots de code, jamais dans un nom : masquer « FROM users WHERE » cacherait une ligne du travail. */
    const CODE_WORDS = array('and', 'class', 'const', 'def', 'delete', 'echo', 'else', 'eval', 'exec', 'false', 'for', 'foreach',
        'from', 'function', 'if', 'import', 'include', 'insert', 'into', 'not', 'null', 'password', 'print', 'printf', 'private', 'public',
        'require', 'return', 'select', 'static', 'system', 'true', 'update', 'users', 'values', 'void', 'where', 'while');

    /** @var array[] {names, emails, logins, commits, letter} */
    private $list = array();

    /** @var int[] identité réunie à une autre => celle qui reste */
    private $merged = array();

    /** @var int[] identités, de la plus à la moins active */
    private $order = array();

    /** @var array texte à masquer => remplacement, du plus long au plus court */
    private $masks = array();

    /**
     * Auteur d'un commit. Deux identités sont réunies si elles partagent un
     * compte, une adresse ou un nom complet, ou si un commit les relie : les
     * élèves travaillent souvent sur plusieurs PC mal configurés.
     *
     * @return int
     */
    public function add(string $name, string $email, string $login): int {
        $name  = trim($name);
        $email = \core_text::strtolower(trim($email));
        $login = trim($login);
        // Adresse masquée de GitHub : elle contient le compte.
        if ($login === '' && preg_match('/^(?:\d+\+)?([a-z0-9-]+)@users\.noreply\.github\.com$/', $email, $m)) {
            $login = $m[1];
        }
        $lower = function($values) {
            return array_map('core_text::strtolower', (array)$values);
        };
        $id = null;
        foreach ($this->list as $i => $person) {
            $logins = $lower($person['logins']);
            $names  = $lower($person['names']);
            if (($login !== '' && array_intersect($lower($login), array_merge($logins, $names)))
                    || ($email !== '' && in_array($email, $person['emails'], true))
                    || ($name !== '' && array_intersect($lower($name), strpos($name, ' ') ? $names : $logins))) {
                if ($id === null) {
                    $id = $i;
                    continue;
                }
                // Cet auteur relie deux identités jusque-là séparées.
                foreach (array('names', 'emails', 'logins') as $field) {
                    $this->list[$id][$field] = array_values(array_unique(array_merge($this->list[$id][$field], $person[$field])));
                }
                $this->merged[$i] = $id;
                unset($this->list[$i]);
            }
        }
        if ($id === null) {
            $id = count($this->list) + count($this->merged);
            $this->list[$id] = array('names' => array(), 'emails' => array(), 'logins' => array(), 'commits' => 0, 'letter' => '');
        }
        foreach (array('names' => $name, 'emails' => $email, 'logins' => $login) as $field => $value) {
            if ($value !== '' && !in_array($value, $this->list[$id][$field], true)) {
                $this->list[$id][$field][] = $value;
            }
        }
        return $id;
    }

    /** Auteur d'un ticket ou d'une relecture, connu par son seul compte. */
    public function login(string $login): int {
        return $this->add('', '', ($login !== '') ? $login : 'inconnu');
    }

    /** Attribue les lettres, du plus au moins actif. */
    public function finish(array $commits) {
        foreach ($commits as $commit) {
            $this->list[$this->resolve($commit['author'])]['commits']++;
        }
        $this->order = array_keys($this->list);
        usort($this->order, function($a, $b) {
            return ($this->list[$b]['commits'] <=> $this->list[$a]['commits']) ?: ($a <=> $b);
        });
        foreach ($this->order as $rank => $id) {
            $letter = chr(65 + $rank % 26) . (($rank >= 26) ? (string)intdiv($rank, 26) : '');
            $this->list[$id]['letter'] = $letter;
            foreach (array('emails', 'names', 'logins') as $field) {
                foreach ($this->list[$id][$field] as $value) {
                    $value = ($field === 'names') ? self::plausible($value) : $value;
                    if (\core_text::strlen($value) >= 3
                            && !in_array(\core_text::strtolower($value), self::COMMON, true)) {
                        $this->masks[$value] = 'Auteur ' . $letter;
                    }
                }
            }
        }
        uksort($this->masks, function($a, $b) {
            return strlen($b) <=> strlen($a);
        });
    }

    /**
     * Partie d'un nom d'auteur qu'on peut masquer, '' si ce n'est pas un nom :
     * Git accepte n'importe quel texte. « Léa Roy (PC maison) » donne « Léa Roy ».
     */
    public static function plausible(string $name): string {
        $name = trim(preg_split('/[(<,]/', $name)[0]);
        return (\core_text::strlen($name) <= 60 && preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}_.\'’ -]*$/u', $name)
            && substr_count($name, ' ') < 5
            && !array_intersect(explode(' ', \core_text::strtolower($name)), self::CODE_WORDS)) ? $name : '';
    }

    /** Expression qui trouve un texte en mots entiers, quelle que soit la casse. */
    public static function whole(string $value): string {
        return '(?<![\p{L}\p{N}_])' . preg_quote($value, '/') . '(?![\p{L}\p{N}_])';
    }

    public function letter(int $id): string {
        return $this->list[$this->resolve($id)]['letter'];
    }

    private function resolve(int $id): int {
        while (isset($this->merged[$id])) {
            $id = $this->merged[$id];
        }
        return $id;
    }

    /** Texte sans les noms, comptes et adresses des auteurs, ni aucune autre adresse. */
    public function mask(string $text): string {
        foreach ($this->masks as $value => $replacement) {
            $text = preg_replace('/(?<![\p{L}\p{N}_])@?' . self::whole((string)$value) . '/iu', $replacement, $text) ?? $text;
        }
        return preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '[adresse]', $text) ?? $text;
    }

    /** @return array[] {letter, name, login, commits}, du plus au moins actif */
    public function export(): array {
        $out = array();
        foreach ($this->order as $id) {
            $person = $this->list[$id];
            // Nom affiché : le plus complet, plutôt que celui d'un PC mal configuré.
            usort($person['names'], function($a, $b) {
                return (strpos(self::plausible($b), ' ') !== false) <=> (strpos(self::plausible($a), ' ') !== false);
            });
            $out[] = array(
                'letter'  => $person['letter'],
                'name'    => (string)(reset($person['names']) ?: ''),
                'login'   => (string)(reset($person['logins']) ?: ''),
                'commits' => $person['commits'],
            );
        }
        return $out;
    }
}
