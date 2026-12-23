<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Faits calculés sur un projet, sans IA. Ils orientent l'agent et se lisent
 * seuls dans le dossier de l'enseignant.
 *
 * Un fait est {id, theme, name, a, warn} : le libellé vient de la chaîne
 * « fact_<name> », sa valeur de « factv_<name> » appliquée à « a ».
 */
class facts {

    /** Mots, sans accent, dont un message de commit fait seulement d'eux ne dit rien du travail. */
    const EMPTY_WORDS = 'a all and au aux avant avec bon bonne ca ce ceci cela certain certaine cette de derniere dernier des deuxieme du eme en '
        . 'encore enfin er est et fait faite faites first il in is it je juste la last le les ma mes mon my new nouveau nouvelle of on petit petite '
        . 'petites petits plus pour premier premiere presque quelques second seconde some sont sur the this to tous tout toute toutes tres '
        . 'troisieme un une via vraiment '
        . 'code commit commits fichier fichiers file files program programme project projet rendu stuff travail truc trucs version versions '
        . 'add added ajout ajoute ajouter ajoutes ajouts change changed changement changements changes correction corrections corrige corrigee '
        . 'corriger divers finalisation fix fixed fixes init initial jour maj mise modif modification modifications modifie modifier modifs '
        . 'push rendre reparation reparations repare reparer sauvegarde save suite temp tmp up update updated updates upload wip '
        . 'bug bugs done erreur erreurs fin final finale fini finie finir finis finish finished finition finitions fonctionne fonctionnel '
        . 'fonctionnelle marche ok probleme problemes rien termine terminee terminer work working works';
    /** « test » seul ne dit rien non plus ; « ajout des tests », si. */
    const TRIAL_WORDS = 'essai essais test teste tester tests';

    /** Messages écrits par GitHub ou par Visual Studio à la place de l'élève. */
    const AUTOMATIC = '/^(?:add files via upload|(?:create|update|delete|rename) \S+(?: to \S+)?|initial commit|add project files\.?'
        . '|ajoutez des fichiers projet\.?|(?:add|ajouter) \.gitattributes\b.*|add \.gitignore(?:,| and) \.gitattributes\b.*)$/iu';

    /** Fichiers produits par une compilation, et bibliothèques binaires, souvent livrées avec un matériel. */
    const COMPILED  = '/\.(?:exe|o|obj|class|pyc|pdb|ilk|iso|ova|vdi|apk)$/';
    const LIBRARIES = '/\.(?:dll|so|dylib|a|lib|jar)$/';

    /** Commit géant : lignes ajoutées. */
    const GIANT = 1000;
    /** Fichier de code très long : lignes. */
    const LONG = 500;

    /** Extension => [langage, préfixes d'une ligne de commentaire]. */
    const LANGUAGES = array(
        'c' => array('C', '//|/*|*'), 'h' => array('C/C++', '//|/*|*'), 'cpp' => array('C++', '//|/*|*'),
        'cc' => array('C++', '//|/*|*'), 'cxx' => array('C++', '//|/*|*'), 'hpp' => array('C++', '//|/*|*'),
        'ino' => array('Arduino', '//|/*|*'), 'cs' => array('C#', '//|/*|*'), 'java' => array('Java', '//|/*|*'),
        'kt' => array('Kotlin', '//|/*|*'), 'js' => array('JavaScript', '//|/*|*'), 'mjs' => array('JavaScript', '//|/*|*'),
        'jsx' => array('JavaScript', '//|/*|*'), 'ts' => array('TypeScript', '//|/*|*'), 'tsx' => array('TypeScript', '//|/*|*'),
        'vue' => array('Vue', '//|/*|*|<!--'), 'php' => array('PHP', '//|#|/*|*'), 'py' => array('Python', '#|"""|\'\'\''),
        'rb' => array('Ruby', '#'), 'go' => array('Go', '//|/*|*'), 'rs' => array('Rust', '//|/*|*'),
        'swift' => array('Swift', '//|/*|*'), 'dart' => array('Dart', '//|/*|*'), 'sh' => array('Shell', '#'),
        'bash' => array('Shell', '#'), 'ps1' => array('PowerShell', '#|<#'), 'sql' => array('SQL', '--|/*|*'),
        'html' => array('HTML', '<!--'), 'htm' => array('HTML', '<!--'), 'css' => array('CSS', '/*|*'),
        'scss' => array('CSS', '//|/*|*'), 'lua' => array('Lua', '--'), 'vb' => array('Visual Basic', '\''),
        'vhd' => array('VHDL', '--'), 'ipynb' => array('Notebook', '#'),
    );

    /** @var array[] */
    private $facts = array();

    /**
     * @param archive $archive
     * @param array   $context {submitted, due} horodatages, 0 si inconnus
     * @return array[] faits numérotés F1, F2…
     */
    public static function compute(archive $archive, array $context): array {
        $facts = new self();
        $git   = $archive->git();
        if (!empty($git['commits'])) {
            $facts->history($git, $context);
            $facts->messages($git);
            $facts->collaboration($git);
            $facts->people($git);
        }
        $facts->hygiene($archive, $git);
        $facts->code($archive);
        return $facts->facts;
    }

    private function add(string $theme, string $name, $a = null, bool $warn = false) {
        $this->facts[] = array('id' => 'F' . (count($this->facts) + 1), 'theme' => $theme, 'name' => $name, 'a' => $a, 'warn' => $warn);
    }

    // =====================================================================

    private function history(array $git, array $context) {
        $dates = array_values(array_filter(array_column($git['commits'], 'date')));
        sort($dates);
        $count = count($git['commits']);
        if (!$dates) {
            $this->add('history', 'commits', array('count' => $count, 'days' => 0, 'from' => '?', 'to' => '?'));
            return;
        }
        $last = end($dates);
        $days = count(array_unique(array_map(array(__CLASS__, 'day'), $dates)));
        $this->add('history', 'commits', array('count' => $count, 'days' => $days,
            'from' => self::day($dates[0]), 'to' => self::day($last)), $count < 5);
        if (!empty($git['clock'])) {
            $this->add('history', 'clock', $git['clock'], true);
        }

        $weeks = array();
        foreach ($dates as $date) {
            $weeks[(int)floor(($date - $dates[0]) / WEEKSECS)] = ($weeks[(int)floor(($date - $dates[0]) / WEEKSECS)] ?? 0) + 1;
        }
        $series = array();
        for ($i = 0; $i <= max(array_keys($weeks)) && $i < 40; $i++) {
            $series[] = $weeks[$i] ?? 0;
        }
        $this->add('history', 'weeks', implode(' · ', $series));

        // Fin du travail : l'échéance, sinon la remise, sinon le dernier commit.
        $end = (int)($context['due'] ?: ($context['submitted'] ?: $last));
        $rush = count(array_filter($dates, function($date) use ($end) {
            return $date > $end - 2 * DAYSECS;
        }));
        $share = (int)round(100 * $rush / count($dates));
        $this->add('history', 'rush', array('share' => $share, 'count' => $rush), $share >= 50);

        $gap = 0;
        for ($i = 1; $i < count($dates); $i++) {
            $gap = max($gap, $dates[$i] - $dates[$i - 1]);
        }
        $this->add('history', 'gap', (int)round($gap / DAYSECS));
        if ($context['due']) {
            $late = count(array_filter($dates, function($date) use ($context) {
                return $date > $context['due'];
            }));
            $this->add('history', 'late', $late, $late > 0);
        }
        if ($git['forced']) {
            $this->add('history', 'forced', $git['forced'], true);
        }
    }

    private function messages(array $git) {
        $vague = array();
        $auto  = 0;
        $seen  = array();
        $sizes = array();
        $giant = array();
        $count = 0;
        foreach ($git['commits'] as $commit) {
            if ($commit['merge']) {
                continue; // Message écrit par Git.
            }
            $count++;
            $title = trim((string)strtok($commit['message'], "\n"));
            if (preg_match(self::AUTOMATIC, $title)) {
                $auto++;
            } else if (self::vague($title)) {
                $vague[] = $title;
            }
            $key = \core_text::strtolower($title);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($commit['files'] !== null) {
                $sizes[] = $commit['add'] + $commit['del'];
                if ($commit['add'] >= self::GIANT) {
                    $giant[] = substr($commit['sha'], 0, 7) . ' (+' . $commit['add'] . ')';
                }
            }
        }
        if (!$count) {
            return;
        }
        $examples = array_slice(array_unique($vague), 0, 5);
        $this->add('messages', 'vague', array('count' => count($vague), 'total' => $count,
            'examples' => $examples ? '« ' . implode(' », « ', $examples) . ' »' : '—'), count($vague) * 3 >= $count);
        $this->add('messages', 'automatic', array('count' => $auto, 'total' => $count), $auto * 2 >= $count);
        $repeated = array_sum(array_filter($seen, function($n) {
            return $n > 1;
        }));
        $this->add('messages', 'repeated', array('count' => $repeated, 'total' => $count), $repeated * 3 >= $count && $repeated > 3);
        if ($sizes) {
            sort($sizes);
            $this->add('messages', 'size', array('median' => $sizes[(int)floor((count($sizes) - 1) / 2)], 'read' => count($sizes)));
            $this->add('messages', 'giant', $giant ? implode(', ', array_slice($giant, 0, 8)) : '0', (bool)$giant);
        }
    }

    private function collaboration(array $git) {
        $merges = count(array_filter(array_column($git['commits'], 'merge')));
        $this->add('teamwork', 'branches', array('count' => count($git['branches']),
            'names' => implode(', ', array_slice($git['branches'], 0, 10)), 'merges' => $merges));

        $pulls  = array_filter($git['tickets'], function($t) {
            return $t['pull'];
        });
        $issues = array_filter($git['tickets'], function($t) {
            return !$t['pull'];
        });
        $merged = array_filter($pulls, function($t) {
            return !empty($t['merged']);
        });
        $known  = array_filter($merged, function($t) {
            return $t['reviews'] !== null;
        });
        $reviewed = array_filter($known, function($t) {
            return $t['reviews'];
        });
        $this->add('teamwork', 'pulls', array('count' => count($pulls), 'merged' => count($merged),
            'reviewed' => count($reviewed), 'known' => count($known)));

        $closed = array_filter($issues, function($t) {
            return $t['closed'];
        });
        $labels = array();
        $assigned = 0;
        foreach ($issues as $issue) {
            $labels   = array_merge($labels, $issue['labels']);
            $assigned += $issue['assignees'] ? 1 : 0;
        }
        $this->add('teamwork', 'issues', array('count' => count($issues), 'closed' => count($closed), 'assigned' => $assigned,
            'labels' => count(array_unique($labels)), 'milestones' => count($git['milestones'])));
        $linked = count(array_filter($git['commits'], function($commit) {
            return !$commit['merge'] && preg_match('/(?:^|[\s(\[])#\d+\b/', $commit['message']);
        }));
        $this->add('teamwork', 'linked', array('count' => $linked, 'total' => count($git['commits'])));
    }

    private function people(array $git) {
        $lines = array();
        $files = array();
        foreach ($git['commits'] as $commit) {
            foreach ((array)$commit['files'] as $file) {
                $lines[$commit['author']] = ($lines[$commit['author']] ?? 0) + $file['add'];
                $files[$commit['author']][$file['path']] = true;
            }
        }
        $total = count($git['commits']);
        foreach ($git['people'] as $person) {
            if (!$person['commits']) {
                continue;
            }
            $letter = $person['letter'];
            $this->add('people', 'author', array('letter' => $letter, 'commits' => $person['commits'],
                'share' => (int)round(100 * $person['commits'] / $total), 'lines' => $lines[$letter] ?? 0,
                'files' => count($files[$letter] ?? array())));
        }
    }

    private function hygiene(archive $archive, array $git) {
        $readme = null;
        $ignore = false;
        $tests  = array();
        $ci     = array();
        $binary = array();
        $libraries = array();
        $secrets = array();
        foreach ($archive->files() as $path => $file) {
            $name  = \core_text::strtolower(basename($path));
            $lower = \core_text::strtolower($path);
            if (preg_match('/^(?:readme|lisezmoi)(?:\.|$)/', $name)
                    && ($readme === null || substr_count($path, '/') < substr_count($readme, '/'))) {
                $readme = $path;
            }
            $ignore = $ignore || $name === '.gitignore';
            $code = isset(self::LANGUAGES[(string)pathinfo($name, PATHINFO_EXTENSION)]);
            if ($code && (preg_match('~(?:^|/)(?:tests?|spec|specs|__tests__)/~', $lower)
                    || preg_match('/(?:^test[_-]|[_.-](?:test|tests|spec)\.[a-z]+$|tests?\.(?:java|cs|php|kt)$)/', $name))) {
                $tests[] = $path;
            }
            if (preg_match('~^(?:\.github/workflows/.+\.ya?ml|\.gitlab-ci\.yml|\.travis\.yml|jenkinsfile|azure-pipelines\.yml)$~', $lower)) {
                $ci[] = $path;
            }
            if (preg_match(self::COMPILED, $name)) {
                $binary[] = $path;
            } else if (preg_match(self::LIBRARIES, $name)) {
                $libraries[] = $path;
            }
            if ($file['k'] === 'text' && $file['t'] && $file['s'] < 300000 && count($secrets) < 10) {
                foreach (self::secrets((string)$archive->text($path), $name) as $line) {
                    $secrets[] = $path . ':' . $line;
                }
            }
        }
        $this->add('hygiene', 'readme', ($readme === null) ? null
            : array('path' => $readme, 'lines' => $archive->files()[$readme]['l']), $readme === null);
        if ($git) {
            $this->add('hygiene', 'gitignore', $ignore ? 1 : null, !$ignore);
        }
        $this->add('hygiene', 'tests', $tests ? self::some($tests) : null, !$tests);
        $runs = $git['runs'] ?? array();
        if ($git) {
            $this->add('hygiene', 'ci', $ci ? array('files' => implode(', ', array_slice($ci, 0, 3)),
                'last' => $runs ? $runs[0]['result'] : '—') : null);
        }
        // Un dépôt ne devrait pas contenir ces dossiers ; une archive remise à la main, si.
        $skipped = array_filter($archive->skipped(), function($dir) {
            return !in_array(basename($dir), array('.git', '__MACOSX'), true);
        }, ARRAY_FILTER_USE_KEY);
        if ($skipped) {
            $list = array();
            foreach (array_slice($skipped, 0, 6, true) as $dir => $count) {
                $list[] = $dir . '/ (' . $count . ')';
            }
            $this->add('hygiene', 'generated', implode(', ', $list), (bool)$git);
        }
        // À côté d'un exécutable, une bibliothèque vient de la compilation ; ailleurs, elle est fournie.
        $built     = array_intersect(array_map('dirname', $libraries), array_map('dirname', $binary));
        $binary    = array_merge($binary, array_values(array_intersect_key($libraries, $built)));
        $libraries = array_values(array_diff_key($libraries, $built));
        if ($binary) {
            $this->add('hygiene', 'binary', self::some($binary), (bool)$git);
        }
        if ($libraries) {
            $this->add('hygiene', 'library', self::some($libraries));
        }
        $this->add('hygiene', 'secrets', $secrets ? implode(', ', array_slice($secrets, 0, 10)) : null, (bool)$secrets);
    }

    private function code(archive $archive) {
        $languages = array();
        $long      = array();
        $total     = 0;
        $comments  = 0;
        $count     = 0;
        foreach ($archive->files() as $path => $file) {
            $ext = \core_text::strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
            if (!isset(self::LANGUAGES[$ext]) || !$file['t']
                    || preg_match('/(?:[.-]min\.(?:js|css)|(?:jquery|bootstrap)[^\/]*\.(?:js|css))$/i', $path)) {
                continue;
            }
            list($language, $marks) = self::LANGUAGES[$ext];
            $marks = explode('|', $marks);
            $count++;
            foreach (explode("\n", (string)$archive->text($path)) as $line) {
                $line = ltrim($line);
                if ($line === '') {
                    continue;
                }
                $total++;
                $languages[$language] = ($languages[$language] ?? 0) + 1;
                foreach ($marks as $mark) {
                    if (strpos($line, $mark) === 0) {
                        $comments++;
                        break;
                    }
                }
            }
            if ($file['l'] >= self::LONG) {
                $long[] = $path . ' (' . $file['l'] . ')';
            }
        }
        $this->add('code', 'files', array('files' => count($archive->files()), 'code' => $count, 'lines' => $total));
        if ($total) {
            arsort($languages);
            $list = array();
            foreach (array_slice($languages, 0, 6, true) as $language => $lines) {
                $list[] = $language . ' ' . (int)round(100 * $lines / $total) . ' %';
            }
            $this->add('code', 'languages', implode(', ', $list));
            $this->add('code', 'comments', (int)round(100 * $comments / $total));
            if ($long) {
                $this->add('code', 'long', self::some($long));
            }
        }
        if ($archive->truncated()) {
            $this->add('code', 'truncated', null, true);
        }
    }

    // =====================================================================

    /** Ce titre de commit ne dit-il rien du travail ? */
    public static function vague(string $title): bool {
        $words = preg_split('/[^a-z]+/', strtolower(\core_text::specialtoascii($title)), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_filter($words, function($word) {
            return trim($word, $word[0]) !== ''; // « v2 », « xxx ».
        });
        $rest  = array_diff($words, explode(' ', self::EMPTY_WORDS));
        return \core_text::strlen($title) < 4 || !$rest || (!array_diff($rest, explode(' ', self::TRIAL_WORDS))
            && !preg_grep('/^(?:add|ajout|chang|corr|fix|mis|modif|new|nouve|repar|up)/', $words));
    }

    /**
     * Lignes qui ressemblent à un mot de passe ou à une clé écrits dans le code.
     *
     * @param string $text
     * @param string $name nom du fichier : un .env n'a pas de guillemets
     * @return int[] numéros de ligne
     */
    public static function secrets(string $text, string $name = ''): array {
        $out  = array();
        $word = '(?:password|passwd|pwd|mot_?de_?passe|mdp|secret|api_?key|access_?token|auth_?token)';
        $patterns = '~-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----|\bAKIA[0-9A-Z]{16}\b|\bgh[pousr]_[A-Za-z0-9]{30,}|\bgithub_pat_\w{30,}'
            . '|\bsk-[A-Za-z0-9_-]{20,}'
            . '|' . $word . '["\']?\s*(?:=>|[:=])\s*["\'][^"\'\s]{4,}["\']'
            // Chaîne de connexion, adresse avec mot de passe, appel qui l'attend.
            . '|["\';]\s*(?:pwd|password)=[^;"\'\s{}%$?:@]{3,}\s*[;"\']'
            . '|\b[a-z][a-z0-9+]{2,15}://[^\s:/@"\'{}$%]+:[^\s:/@"\'{}$%]{3,}@'
            . '|\bset_?password\s*\(\s*(?:QString\s*\(\s*|QStringLiteral\s*\(\s*)?["\'][^"\'\s]{3,}["\']\s*\)'
            . '|(?:new\s+(?:PDO|mysqli)|mysqli_connect)\s*\([^,]+,\s*["\'][^"\']*["\']\s*,\s*["\'][^"\'\s]{3,}["\']~i';
        if (preg_match('/^\.env(?!.*(?:example|exemple|sample|dist|template))/', strtolower($name))) {
            $patterns = '~^\s*(?:export\s+)?\w*(?:pass|pwd|mdp|secret|token|key)\w*\s*=\s*["\']?[^\s"\'#]{3,}~i';
        }
        foreach (explode("\n", $text) as $i => $line) {
            if (strlen($line) < 2000 && preg_match($patterns, $line)
                    // Valeur lue ailleurs, ou exemple à remplir.
                    && !preg_match('/getenv|environ|process\.env|\$\{|<[^>]+>|\bchange_?me\b|\bexample\b|\bexemple\b|xxx|\*\*\*|your[_-]/i', $line)) {
                $out[] = $i + 1;
            }
        }
        return array_slice($out, 0, 5);
    }

    /** Texte dont les mots de passe et les clés sont remplacés par « … » : « PWD=… », « mot de passe "…" ». */
    public static function mask(string $text): string {
        $word = '(?:password|passwd|pwd|mot_?de_?passe|mot de passe|mdp|secret|api_?key|token)';
        return preg_replace(array(
            '/(' . $word . '\w*["\']?\s*(?:=>|=)\s*)["\'«“]?\s*[^\s;,"\'»”()]+/iu',
            '/(' . $word . '[^"\'«“.;\n]{0,40}["\'«“]\s*)[^"\'»”\n]+?(\s*["\'»”])/iu',
            '~(\b[a-z][a-z0-9+]{2,15}://[^\s:/@"\']+:)[^\s:/@"\']+@~i',
        ), array('$1…', '$1…$2', '$1…@'), $text) ?? $text;
    }

    private static function some(array $items, int $max = 6): string {
        $more = count($items) - $max;
        return count($items) . ' : ' . implode(', ', array_slice($items, 0, $max)) . (($more > 0) ? ', …' : '');
    }

    private static function day(int $time): string {
        return userdate($time, '%Y-%m-%d', 99, false);
    }

    /**
     * Libellé et valeur d'un fait, en texte brut.
     *
     * @param array  $fact
     * @param string $lang langue, '' = celle de l'utilisateur
     * @return string[] [libellé, valeur]
     */
    public static function render(array $fact, string $lang = ''): array {
        $get = function($name, $a = null) use ($lang) {
            return get_string_manager()->get_string($name, 'local_projectreview', $a, ($lang !== '') ? $lang : null);
        };
        $label = $get('fact_' . $fact['name'], is_array($fact['a']) ? (object)$fact['a'] : $fact['a']);
        if ($fact['a'] === null) {
            return array($label, $get('factno_' . $fact['name']));
        }
        return array($label, $get('factv_' . $fact['name'], is_array($fact['a']) ? (object)$fact['a'] : $fact['a']));
    }

    /** Faits en une liste lisible par le modèle. */
    public static function text(array $facts): string {
        $lines = array();
        foreach ($facts as $fact) {
            list($label, $value) = self::render($fact, 'fr');
            $lines[] = '[' . $fact['id'] . '] ' . $label . ' : ' . $value;
        }
        return implode("\n", $lines);
    }
}
