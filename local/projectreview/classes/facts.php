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

    /** Messages de commit qui ne disent rien du travail. */
    const VAGUE = '/^(?:\W|\d|_)*(?:(?:add|added|ajout|ajouts|change|changes|changement|changements|commit|correction|corrections|'
        . 'divers|done|file|files|fini|fichier|fichiers|first|fix|fixed|fixes|final|finish|initial|init|maj|m[àa]j|mise [àa] jour|'
        . 'modif|modifs|modification|modifications|new|ok|premier|push|rien|save|sauvegarde|stuff|suite|temp|test|tests|tmp|truc|'
        . 'up|update|updated|updates|upload|version|via|v|wip|xx+|aa+|zz+|add files via upload)(?:\W|\d|_)*)+$/iu';

    /** Messages écrits par GitHub à la place de l'élève. */
    const AUTOMATIC = '/^(?:add files via upload|(?:create|update|delete|rename) \S+(?: to \S+)?|initial commit)$/i';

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
            } else if (\core_text::strlen($title) < 4 || preg_match(self::VAGUE, $title)) {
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
            if (preg_match('/\.(?:exe|dll|so|o|obj|class|pyc|jar|a|lib|pdb|iso|ova|vdi|apk)$/', $name)) {
                $binary[] = $path;
            }
            if ($file['k'] === 'text' && $file['t'] && $file['s'] < 300000 && count($secrets) < 10) {
                foreach (self::secrets((string)$archive->text($path)) as $line) {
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
        if ($binary) {
            $this->add('hygiene', 'binary', self::some($binary), (bool)$git);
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

    /**
     * Lignes qui ressemblent à un mot de passe ou à une clé écrits dans le code.
     *
     * @return int[] numéros de ligne
     */
    public static function secrets(string $text): array {
        $out = array();
        $patterns = '~-----BEGIN (?:[A-Z]+ )*PRIVATE KEY-----|\bAKIA[0-9A-Z]{16}\b|\bgh[pousr]_[A-Za-z0-9]{30,}|\bgithub_pat_\w{30,}'
            . '|\bsk-[A-Za-z0-9_-]{20,}'
            . '|(?:password|passwd|pwd|mot_?de_?passe|mdp|secret|api_?key|access_?token|auth_?token)["\']?\s*(?:=>|[:=])\s*["\'][^"\'\s]{4,}["\']~i';
        foreach (explode("\n", $text) as $i => $line) {
            if (strlen($line) < 2000 && preg_match($patterns, $line)
                    // Valeur lue ailleurs, ou exemple à remplir.
                    && !preg_match('/getenv|environ|process\.env|\$\{|<[^>]+>|\bchange_?me\b|\bexample\b|\bexemple\b|xxx|\*\*\*|your[_-]/i', $line)) {
                $out[] = $i + 1;
            }
        }
        return array_slice($out, 0, 5);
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
