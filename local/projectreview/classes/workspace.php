<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Ce que l'agent peut faire : lire l'archive figée, et rien d'autre. Aucun
 * outil n'écrit, n'exécute de code ni n'accède au réseau.
 *
 * C'est aussi ici que les preuves citées dans une fiche sont vérifiées.
 */
class workspace {

    /** Outil par lequel l'agent rend ses conclusions. */
    const CONCLUDE = 'rendre_fiche';

    /** Plafonds d'une réponse d'outil. */
    const MAX_CHARS   = 14000;
    const MAX_LINES   = 300;
    const MAX_HITS    = 40;
    const MAX_ENTRIES = 200;
    const MAX_COMMITS = 60;
    /** Fichiers qui aident à vérifier un fait, en plus du code : interface, réglages, notes. */
    const READABLE = array('ui', 'md', 'txt', 'ini', 'json', 'yml', 'yaml', 'xml', 'pro', 'gitignore');

    /** @var archive */
    private $archive;
    /** @var array identifiants des faits */
    private $facts;
    /** @var string[] expressions qui trouvent les noms complets des auteurs => remplacement */
    private $names = array();

    /**
     * @param archive $archive
     * @param array   $facts  voir facts::compute
     * @param array   $people voir people::export
     */
    public function __construct(archive $archive, array $facts, array $people) {
        $this->archive = $archive;
        $this->facts   = array_column($facts, 'id');
        foreach ($people as $person) {
            // Dans le code, un prénom ou un compte seul peut être un mot quelconque.
            $name = people::plausible($person['name']);
            if (strpos($name, ' ') !== false) {
                $this->names['/' . people::whole($name) . '/iu'] = 'Auteur ' . $person['letter'];
            }
        }
    }

    // =====================================================================
    //  DÉFINITIONS
    // =====================================================================

    /**
     * Outils au format OpenAI. Les mêmes pour tous les critères : ils font
     * partie du début de la demande, que le serveur garde en cache.
     *
     * @param bool $git le travail est un dépôt
     * @return array
     */
    public static function definitions(bool $git): array {
        $text = array('type' => 'string');
        $int  = array('type' => 'integer');
        $types = array_merge(array('fichier'), $git ? array('commit', 'ticket') : array(), array('fait', 'absence', 'fichier_absent'));
        $tools = array(
            self::tool('lister_fichiers', 'Liste les fichiers du travail, avec leur nombre de lignes.', array(
                'dossier' => $text + array('description' => 'Dossier à lister ; vide pour tout'),
                'motif'   => $text + array('description' => 'Filtre facultatif, par exemple *.py'),
            )),
            self::tool('lire_fichier', 'Lit un fichier, lignes numérotées, ' . self::MAX_LINES . ' lignes au plus par appel.', array(
                'chemin' => $text,
                'debut'  => $int + array('description' => 'Première ligne (1 par défaut)'),
                'fin'    => $int + array('description' => 'Dernière ligne'),
            ), array('chemin')),
            self::tool('chercher', 'Cherche un texte exact dans tous les fichiers, sans tenir compte des majuscules.', array(
                'texte' => $text,
                'motif' => $text + array('description' => 'Filtre facultatif sur les fichiers, par exemple *.php'),
            ), array('texte')),
        );
        if ($git) {
            $tools[] = self::tool('lister_commits', 'Liste les commits, du plus récent au plus ancien.', array(
                'auteur' => $text + array('description' => 'Lettre de l\'auteur, vide pour tous'),
                'page'   => $int,
            ));
            $tools[] = self::tool('voir_commit', 'Montre le message complet et les modifications d\'un commit.',
                array('sha' => $text), array('sha'));
            $tools[] = self::tool('lister_tickets', 'Liste les tickets et les pull requests.', array());
            $tools[] = self::tool('lire_ticket', 'Lit un ticket ou une pull request avec ses commentaires et ses relectures.',
                array('numero' => $int), array('numero'));
        }
        $tools[] = self::tool(self::CONCLUDE, 'Rend tes conclusions sur le critère. Termine l\'enquête.', array(
            'constat' => $text + array('description' => 'Pour l\'enseignant : ce que tu as vérifié et ce que tu as trouvé'),
            'preuves' => array(
                'type'  => 'array',
                'items' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'type'      => $text + array('enum' => $types),
                        'reference' => $text + array('description' => 'fichier : son chemin ; '
                            . ($git ? 'commit : son SHA ; ticket : son numéro ; ' : '')
                            . 'fait : son identifiant (F3) ; absence : un mot-clé introuvable dans tout le travail ; '
                            . 'fichier_absent : un nom de fichier ou un motif (*.yml) qui n\'existe pas'),
                        'ligne'     => $int + array('description' => 'fichier : première ligne de l\'extrait'),
                        'extrait'   => $text + array('description' => 'fichier : une à trois lignes recopiées exactement'),
                    ),
                    'required' => array('type', 'reference'),
                ),
            ),
            // Écrite avant le niveau : sans elle, le modèle choisit parfois « absent » pour un travail incomplet.
            'comparaison' => $text + array('description' => 'Pour chaque niveau, du plus bas au plus haut : sa description '
                . 'est-elle vraie du travail ? Exemple : « 1 : faux, un README existe. 2 : vrai. 3 : faux, pas d\'installation. »'),
            'niveau'    => $int + array('description' => 'Rang du niveau atteint, 0 si rien ne permet de juger'),
            'certitude' => $text + array('enum' => array('forte', 'moyenne', 'faible')),
            'remarque'  => $text + array('description' => 'Pour l\'étudiant : une à trois phrases, sans nom ni niveau'),
            'affirmations' => array(
                'type'        => 'array',
                'description' => 'Deux à huit phrases courtes sur ce que le travail fait ou ne fait pas : toutes celles dont dépend le '
                    . 'niveau ou que reprend la remarque, un seul fait par phrase. Chacune sera vérifiée à part dans le code : '
                    . 'rien sur l\'origine d\'un fichier, l\'énoncé, le barème ou la qualité du travail.',
                'items'       => array(
                    'type'       => 'object',
                    'properties' => array(
                        'texte'    => $text,
                        'fichiers' => array('type' => 'array', 'items' => $text,
                            'description' => 'Chemins des fichiers à lire pour la vérifier ; vide si elle porte sur les commits'),
                    ),
                    'required' => array('texte', 'fichiers'),
                ),
            ),
        ), array('constat', 'preuves', 'comparaison', 'niveau', 'certitude', 'remarque', 'affirmations'));
        return $tools;
    }

    private static function tool(string $name, string $description, array $properties, array $required = array()): array {
        return array('type' => 'function', 'function' => array(
            'name'        => $name,
            'description' => $description,
            'parameters'  => array('type' => 'object', 'properties' => (object)$properties, 'required' => $required),
        ));
    }

    // =====================================================================
    //  OUTILS
    // =====================================================================

    /**
     * Exécute un outil de lecture.
     *
     * @param string $name
     * @param array  $args arguments écrits par le modèle, donc de types incertains
     * @return string réponse, y compris en cas d'erreur
     */
    public function call(string $name, array $args): string {
        $text = function($key) use ($args) {
            return isset($args[$key]) && is_scalar($args[$key]) ? trim((string)$args[$key]) : '';
        };
        switch ($name) {
            case 'lister_fichiers':
                return $this->list_files($text('dossier'), $text('motif'));
            case 'lire_fichier':
                return $this->read_file($text('chemin'), (int)$text('debut'), (int)$text('fin'));
            case 'chercher':
                return $this->search_text($text('texte'), $text('motif'));
            case 'lister_commits':
                return $this->list_commits($text('auteur'), max(1, (int)$text('page')));
            case 'voir_commit':
                return $this->show_commit($text('sha'));
            case 'lister_tickets':
                return $this->list_tickets();
            case 'lire_ticket':
                return $this->show_ticket((int)ltrim($text('numero'), '# '));
        }
        return 'Outil inconnu : ' . $name . '.';
    }

    /** Arborescence donnée d'emblée à l'agent. */
    public function tree(): string {
        $text = $this->list_files('', '');
        foreach ($this->archive->skipped() as $dir => $count) {
            $text .= "\n" . $dir . '/ : ' . $count . ' fichiers générés ou téléchargés, non conservés';
        }
        return $text;
    }

    private function list_files(string $dir, string $pattern): string {
        $dir  = trim(archive_builder::clean_path($dir), '/');
        $list = array();
        foreach ($this->archive->files() as $path => $file) {
            if (($dir === '' || stripos($path, $dir . '/') === 0) && self::matches($path, $pattern)) {
                $list[$path] = $file;
            }
        }
        if (!$list) {
            return 'Aucun fichier.';
        }
        if (count($list) <= self::MAX_ENTRIES) {
            $lines = array();
            foreach ($list as $path => $file) {
                $lines[] = $path . ' (' . self::describe($file) . ')';
            }
            return self::cut(implode("\n", $lines));
        }
        // Trop de fichiers : les sous-dossiers sont résumés.
        $lines = array();
        $dirs  = array();
        $base  = ($dir === '') ? 0 : strlen($dir) + 1;
        foreach ($list as $path => $file) {
            $rest = substr($path, $base);
            if (strpos($rest, '/') === false) {
                $lines[] = $path . ' (' . self::describe($file) . ')';
            } else {
                $parts = explode('/', $rest);
                $sub   = substr($path, 0, $base) . $parts[0] . '/' . (isset($parts[2]) ? $parts[1] . '/' : '');
                $dirs[$sub] = ($dirs[$sub] ?? 0) + 1;
            }
        }
        foreach ($dirs as $sub => $count) {
            $lines[] = $sub . ' : ' . $count . ' fichiers';
        }
        return self::cut(count($list) . " fichiers. Dossiers résumés : liste un dossier pour le détail.\n" . implode("\n", $lines));
    }

    private function read_file(string $path, int $from, int $to): string {
        $name = $this->archive->resolve($path);
        if ($name === null) {
            $similar = array();
            foreach (array_keys($this->archive->files()) as $candidate) {
                if (strcasecmp(basename($candidate), basename($path)) === 0) {
                    $similar[] = $candidate;
                }
            }
            return 'Fichier introuvable : ' . $path . '.'
                . ($similar ? ' Même nom ailleurs : ' . implode(', ', array_slice($similar, 0, 5)) : '');
        }
        $text = $this->text($name);
        if ($text === null) {
            return $name . ' : ' . self::describe($this->archive->files()[$name]) . ', contenu non lisible.';
        }
        $lines = explode("\n", rtrim($text, "\n"));
        $total = count($lines);
        $from  = max(1, $from);
        if ($from > $total) {
            return $name . ' n\'a que ' . $total . ' lignes.';
        }
        $to   = min($total, ($to >= $from) ? $to : $total, $from + self::MAX_LINES - 1);
        $out  = '';
        $last = $from;
        for ($i = $from; $i <= $to; $i++) {
            $line = $i . '| ' . \core_text::substr($lines[$i - 1], 0, 400) . "\n";
            if ($i > $from && strlen($out) + strlen($line) > self::MAX_CHARS) {
                break;
            }
            $out .= $line;
            $last = $i;
        }
        return $name . ', lignes ' . $from . ' à ' . $last . ' sur ' . $total . "\n" . $out
            . (($last < $total) ? '[suite : debut=' . ($last + 1) . ']' : '[fin du fichier]');
    }

    /**
     * Fichier numéroté pour une vérification, ou ses passages utiles s'il est trop long.
     *
     * @param string $path
     * @param int[]  $around lignes à montrer d'un fichier trop long
     * @param int    $budget octets
     * @return string[] [chemin complet, texte] ; texte vide si le fichier n'est pas lisible
     */
    public function source(string $path, array $around, int $budget): array {
        $name = $this->archive->resolve($path);
        $text = ($name === null) ? null : $this->text($name);
        if ($text === null || $budget < 200) {
            return array((string)$name, '');
        }
        $lines = explode("\n", rtrim($text, "\n"));
        $total = count($lines);
        $keep  = range(1, $total);
        if (strlen($text) + 6 * $total > $budget) {
            $keep = array();
            foreach ($around ?: array(1) as $line) {
                $keep += array_fill_keys(range(max(1, min($line, $total) - 60), min($total, max(1, $line) + 60)), true);
            }
            ksort($keep);
            $keep = array_keys($keep);
        }
        $out  = '';
        $last = 0;
        foreach ($keep as $i) {
            $line = (($i > $last + 1) ? "[…]\n" : '') . $i . '| ' . \core_text::substr($lines[$i - 1], 0, 400) . "\n";
            if (strlen($out) + strlen($line) > $budget) {
                break;
            }
            $out .= $line;
            $last = $i;
        }
        return array($name, '=== ' . $name . ' (' . $total . " lignes) ===\n" . $out . (($last < $total) ? "[…]\n" : ''));
    }

    /**
     * Tout le code du travail, toujours dans le même ordre, s'il tient dans une demande.
     *
     * @param int $budget octets
     * @return string|null null si le travail est trop gros
     */
    public function everything(int $budget): ?string {
        $names = array();
        foreach ($this->archive->files() as $name => $file) {
            $type = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($file['t'] && (isset(facts::LANGUAGES[$type]) || in_array($type, self::READABLE, true))) {
                $names[] = $name;
            }
        }
        sort($names);
        $out = '';
        foreach ($names as $name) {
            $text = $this->text($name);
            if ($text === null) {
                continue;
            }
            if (strlen($out) + strlen($text) + 6 * substr_count($text, "\n") > $budget) {
                return null;
            }
            $out .= $this->source($name, array(), $budget)[1] . "\n";
        }
        return ($out === '' || strlen($out) > $budget) ? null : $out;
    }

    private function search_text(string $needle, string $pattern): string {
        if (\core_text::strlen($needle) < 2) {
            return 'Texte trop court.';
        }
        list($total, $hits) = $this->search($needle, $pattern);
        if (!$total) {
            return 'Aucun résultat pour « ' . $needle . ' »' . (($pattern !== '') ? ' dans ' . $pattern : '') . '.';
        }
        return self::cut($total . ' résultat(s)' . (($total > count($hits)) ? ', les ' . count($hits) . ' premiers' : '')
            . " :\n" . implode("\n", $hits));
    }

    /**
     * @param string $needle
     * @param string $pattern
     * @param bool   $real    chercher dans le texte de l'élève, avant le remplacement des noms d'auteurs
     * @return array [nombre de lignes trouvées, premières lignes « chemin:ligne| texte »]
     */
    private function search(string $needle, string $pattern = '', bool $real = false): array {
        $total = 0;
        $hits  = array();
        foreach (array_keys($this->archive->files()) as $path) {
            if (!self::matches($path, $pattern)) {
                continue;
            }
            $text = $real ? $this->archive->text($path) : $this->text($path);
            if ($text === null || mb_stripos($text, $needle) === false) {
                continue;
            }
            foreach (explode("\n", $text) as $i => $line) {
                if (mb_stripos($line, $needle) !== false) {
                    $total++;
                    if (count($hits) < self::MAX_HITS) {
                        $hits[] = $path . ':' . ($i + 1) . '| ' . \core_text::substr(trim($real ? $this->mask($line) : $line), 0, 200);
                    }
                }
            }
        }
        return array($total, $hits);
    }

    private function list_commits(string $author, int $page): string {
        $author  = strtoupper(trim(preg_replace('/^auteur\s+/i', '', $author)));
        $commits = array_values(array_filter($this->archive->git()['commits'] ?? array(), function($c) use ($author) {
            return $author === '' || $c['author'] === $author;
        }));
        $slice = array_slice($commits, ($page - 1) * self::MAX_COMMITS, self::MAX_COMMITS);
        if (!$slice) {
            return 'Aucun commit.';
        }
        $lines = array();
        foreach ($slice as $c) {
            $lines[] = substr($c['sha'], 0, 7) . ' ' . self::time($c) . ' ' . $c['author']
                . (($c['files'] !== null) ? ' +' . $c['add'] . '/-' . $c['del'] : '') . ($c['merge'] ? ' [fusion]' : '')
                . ' ' . \core_text::substr((string)strtok($c['message'], "\n"), 0, 150);
        }
        $pages = (int)ceil(count($commits) / self::MAX_COMMITS);
        return self::cut(count($commits) . ' commits' . (($pages > 1) ? ', page ' . $page . ' sur ' . $pages : '')
            . " (SHA, date, auteur, lignes, message)\n" . implode("\n", $lines));
    }

    private static function time(array $commit): string {
        return userdate($commit['date'], '%Y-%m-%d %H:%M', 99, false) . (empty($commit['shift']) ? '' : ' (heure corrigée)');
    }

    private function show_commit(string $sha): string {
        $commit = $this->archive->commit($sha);
        if ($commit === null) {
            return 'Commit introuvable : ' . $sha . '.';
        }
        $text = substr($commit['sha'], 0, 7) . ', ' . self::time($commit) . ', auteur '
            . $commit['author'] . "\n" . $commit['message'] . "\n";
        if ($commit['files'] === null) {
            return $text . '[modifications non collectées pour ce commit]';
        }
        foreach ($commit['files'] as $file) {
            $text .= "\n--- " . $file['path'] . ' (' . $file['status'] . ', +' . $file['add'] . '/-' . $file['del'] . ")\n";
            if (strlen($text) < self::MAX_CHARS) {
                $text .= $this->mask($file['patch']) . "\n";
            }
        }
        return self::cut($text);
    }

    private function list_tickets(): string {
        $lines = array();
        foreach ($this->archive->git()['tickets'] ?? array() as $t) {
            $lines[] = '#' . $t['number'] . ' ' . ($t['pull'] ? 'pull request' : 'ticket') . ' '
                . (!empty($t['merged']) ? 'fusionnée' : (($t['state'] === 'closed') ? 'fermé' : 'ouvert')) . ', auteur ' . $t['author']
                . ($t['assignees'] ? ', assigné à ' . implode(' ', $t['assignees']) : '')
                . ($t['labels'] ? ', étiquettes : ' . implode(' ', $t['labels']) : '')
                . ' : ' . \core_text::substr($t['title'], 0, 150);
        }
        return $lines ? self::cut(implode("\n", $lines)) : 'Aucun ticket ni pull request.';
    }

    private function show_ticket(int $number): string {
        $t = $this->archive->ticket($number);
        if ($t === null) {
            return 'Ticket introuvable : #' . $number . '.';
        }
        $day  = function($time) {
            return userdate($time, '%Y-%m-%d', 99, false);
        };
        $text = '#' . $t['number'] . ' ' . $t['title'] . "\n" . ($t['pull'] ? 'Pull request' : 'Ticket') . ' ouvert par ' . $t['author']
            . ' le ' . $day($t['created']) . ($t['closed'] ? ', fermé le ' . $day($t['closed']) : ', toujours ouvert')
            . (!empty($t['merged']) ? ', fusionnée' : '') . (($t['milestone'] !== '') ? ', jalon ' . $t['milestone'] : '')
            . "\n\n" . (($t['body'] !== '') ? $t['body'] : '[sans description]');
        foreach ($t['reviews'] ?? array() as $r) {
            $text .= "\n\n[relecture de " . $r['author'] . ' : ' . $r['state'] . '] ' . $r['body'];
        }
        foreach ($t['comments'] as $c) {
            $text .= "\n\n[commentaire de " . $c['author'] . (($c['path'] !== '') ? ' sur ' . $c['path'] : '') . '] ' . $c['body'];
        }
        return self::cut($text);
    }

    // =====================================================================
    //  VÉRIFICATION DES PREUVES
    // =====================================================================

    /**
     * Contrôle les preuves citées par le modèle.
     *
     * @param mixed $proofs
     * @return array[] {type, ref, line, extract, ok, why}
     */
    public function verify($proofs): array {
        $out = array();
        foreach (array_slice(is_array($proofs) ? $proofs : array(), 0, 12) as $proof) {
            if (!is_array($proof)) {
                continue;
            }
            $entry = array(
                'type'    => isset($proof['type']) && is_string($proof['type']) ? $proof['type'] : '',
                'ref'     => isset($proof['reference']) && is_scalar($proof['reference']) ? trim((string)$proof['reference']) : '',
                'line'    => isset($proof['ligne']) && is_numeric($proof['ligne']) ? (int)$proof['ligne'] : 0,
                'extract' => isset($proof['extrait']) && is_string($proof['extrait'])
                    ? \core_text::substr($proof['extrait'], 0, 600) : '',
                'ok'      => false,
                'why'     => '',
            );
            $this->check($entry);
            $out[] = $entry;
        }
        return $out;
    }

    private function check(array &$entry) {
        if ($entry['type'] === 'absence' && preg_match('/^\[?F\d+\b/', $entry['ref'])) {
            $entry['type'] = 'fait'; // « F2 : aucun test » : c'est le fait qui est cité.
        } else if ($entry['type'] === 'absence' && strpos($entry['ref'], '*') !== false) {
            $entry['type'] = 'fichier_absent'; // « *.rst » est un motif de fichier.
        }
        switch ($entry['type']) {
            case 'fichier':
                // « src/app.py:12 » ou « src/app.py, ligne 12 ».
                if ($this->archive->resolve($entry['ref']) === null
                        && preg_match('/^(.+?)(?:\s*:\s*|,?\s*lignes?\s*)(\d+)(?:\s*-\s*\d+)?$/iu', $entry['ref'], $m)) {
                    $entry['ref']  = $m[1];
                    $entry['line'] = $entry['line'] ?: (int)$m[2];
                }
                $path = $this->archive->resolve($entry['ref']);
                if ($path === null) {
                    $entry['why'] = 'fichier introuvable';
                    return;
                }
                $entry['ref'] = $path;
                $line = $this->locate((string)$this->text($path), $entry['extract'], $entry['line']);
                if ($line === null) {
                    $entry['why'] = (trim($entry['extract']) === '') ? 'extrait manquant' : 'extrait introuvable dans ce fichier';
                    return;
                }
                $entry['line'] = $line;
                break;
            case 'commit':
                $commit = $this->archive->commit($entry['ref']);
                if ($commit === null) {
                    $entry['why'] = 'commit introuvable';
                    return;
                }
                $entry['ref']     = $commit['sha'];
                $entry['extract'] = (string)strtok($commit['message'], "\n");
                break;
            case 'ticket':
                $ticket = $this->archive->ticket((int)preg_replace('/\D/', '', $entry['ref']));
                if ($ticket === null) {
                    $entry['why'] = 'ticket introuvable';
                    return;
                }
                $entry['ref']     = '#' . $ticket['number'];
                $entry['extract'] = $ticket['title'];
                break;
            case 'fait':
                if (!preg_match('/F\d+/i', $entry['ref'], $m) || !in_array(strtoupper($m[0]), $this->facts, true)) {
                    $entry['why'] = 'fait inconnu';
                    return;
                }
                $entry['ref'] = strtoupper($m[0]);
                break;
            case 'absence':
                $entry['extract'] = '';
                // Une phrase entière est toujours introuvable : elle ne prouve rien.
                if (\core_text::strlen($entry['ref']) < 3 || \core_text::strlen($entry['ref']) > 40) {
                    $entry['why'] = 'cite un mot-clé de 3 à 40 caractères';
                    return;
                }
                foreach (array_keys($this->archive->files()) as $path) {
                    if (mb_stripos($path, $entry['ref']) !== false) {
                        $entry['why'] = 'ce texte existe : ' . $path;
                        return;
                    }
                }
                list($total, $hits) = $this->search($entry['ref'], '', true);
                if ($total) {
                    $entry['why'] = 'ce texte existe : ' . $hits[0];
                    return;
                }
                break;
            case 'fichier_absent':
                $entry['extract'] = '';
                if (\core_text::strlen($entry['ref']) < 3) {
                    $entry['why'] = 'nom de fichier trop court';
                    return;
                }
                foreach (array_keys($this->archive->files()) as $path) {
                    if (self::matches($path, $entry['ref'])) {
                        $entry['why'] = 'ce fichier existe : ' . $path;
                        return;
                    }
                }
                break;
            default:
                $entry['why'] = 'type de preuve inconnu';
                return;
        }
        $entry['ok'] = true;
    }

    /**
     * Ligne où se trouve un extrait, aux espaces près ; la plus proche de celle
     * annoncée s'il y en a plusieurs.
     *
     * @return int|null
     */
    private function locate(string $text, string $extract, int $near): ?int {
        // Numéros de ligne recopiés avec l'extrait, coupures signalées par « … ».
        $extract = preg_replace('/^\s*\d+\|/m', '', $extract);
        $pieces  = preg_split('/\[?(?:\.{3,}|…)\]?/u', $extract);
        usort($pieces, function($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $needle = self::squash((string)$pieces[0]);
        if (\core_text::strlen(preg_replace('/\s/', '', $needle)) < 3) {
            return null;
        }
        $flat    = '';
        $offsets = array();
        foreach (explode("\n", $text) as $i => $line) {
            $line = self::squash($line);
            if ($line !== '') {
                $offsets[strlen($flat)] = $i + 1;
                $flat .= $line . ' ';
            }
        }
        $starts = array_keys($offsets);
        $best   = null;
        $pos    = 0;
        while (($pos = strpos($flat, $needle, $pos)) !== false) {
            // Dernière ligne commençant avant cette position.
            $low  = 0;
            $high = count($starts) - 1;
            while ($low < $high) {
                $middle = intdiv($low + $high + 1, 2);
                if ($starts[$middle] <= $pos) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }
            $line = $offsets[$starts[$low]];
            if ($best === null || abs($line - $near) < abs($best - $near)) {
                $best = $line;
            }
            $pos++;
        }
        return $best;
    }

    // =====================================================================

    private function text(string $path): ?string {
        $text = $this->archive->text($path);
        return ($text === null) ? null : $this->mask($text);
    }

    private function mask(string $text): string {
        return $this->names ? (preg_replace(array_keys($this->names), array_values($this->names), $text) ?? $text) : $text;
    }

    private static function squash(string $text): string {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function matches(string $path, string $pattern): bool {
        return $pattern === '' || fnmatch(strtolower($pattern), strtolower($path))
            || fnmatch(strtolower($pattern), strtolower(basename($path)));
    }

    private static function describe(array $file): string {
        if ($file['t']) {
            return $file['l'] . ' l';
        }
        $kinds = array('binary' => 'binaire', 'large' => 'trop gros', 'document' => 'document illisible');
        return ($kinds[$file['k']] ?? $file['k']) . ', ' . max(1, (int)round($file['s'] / 1024)) . ' Ko';
    }

    private static function cut(string $text): string {
        return (strlen($text) <= self::MAX_CHARS) ? $text
            : mb_strcut($text, 0, self::MAX_CHARS, 'UTF-8') . "\n[réponse coupée : précise ta demande]";
    }
}
