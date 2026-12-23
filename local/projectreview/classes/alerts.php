<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use html_writer;

/**
 * Ce que l'enseignant doit voir lui-même : dépôt dont rien ne dit qu'il est
 * bien celui de l'élève, mot de passe publié, propos injurieux, danger. L'élève
 * ne le lit pas, et rien de cela ne change la note ; un doute sur le dépôt la
 * retient (voir holds()).
 *
 * Un point est {kind, ref, line, text}. Les mots de passe et les injures sont
 * trouvés par un programme : l'agent, occupé par ses critères, les passe sous
 * silence une fois sur deux.
 */
class alerts {

    /** Dépôt privé : lu avec le jeton du site, il peut être celui d'un autre. */
    const PRIVATE_REPO = 'private';
    /** Plusieurs dépôts cités : le premier est lu, ce n'est pas forcément le bon. */
    const SEVERAL = 'several';
    /** Même dépôt ou même commit que la copie d'un autre élève, voir shared(). */
    const SHARED  = 'shared';
    /** Nom d'auteur Git qui n'en est pas un. */
    const AUTHOR  = 'author';
    const SECRET = 'secret';
    const RUDE   = 'rude';
    /** Relevé par l'agent dans ses fiches. */
    const AGENT  = 'agent';
    /** Niveau gardé alors qu'une vérification conteste encore un fait. */
    const DOUBT  = 'doubt';

    /** Points au plus d'une même sorte, et longueur d'un texte. */
    const MAX      = 5;
    const MAX_TEXT = 300;
    /** Un groupe de travail compte au plus tant d'élèves ; au-delà, c'est une classe ou une demi-classe. */
    const MAX_TEAM = 6;

    /** Mots entiers. Ni « con » ni les sigles courts : ce sont aussi des noms de variables. */
    const RUDE_WORDS = '/(?<!\p{L})(?:putains?|putes?|merdes?|merdiques?|connards?|connasses?|salopes?|salauds?|encul[eé]\p{L}*|couilles?'
        . '|b[aâ]tards?|niqu(?:e|er|é|ée)s?|ta gueule|trou du cul|foutre|abrutis?|p[eé]d[eé]s?|tapettes?|gouines?|n[eé]gros?|bougnoules?|youpins?'
        . '|fuck\p{L}*|shit\p{L}*|bullshit|bitch(?:es)?|assholes?|motherfuck\p{L}*|niggers?|faggots?)(?!\p{L})/iu';

    /**
     * Points relevés par le programme dans le travail.
     *
     * @return array[]
     */
    public static function compute(archive $archive): array {
        $git = $archive->git();
        $out = array(self::SECRET => array(), self::RUDE => array());
        foreach ($archive->files() as $path => $file) {
            if ($file['k'] !== 'text' || !$file['t'] || $file['s'] >= 300000 || preg_match('/[.-]min\.(?:js|css)$/i', $path)) {
                continue;
            }
            $text = (string)$archive->text($path);
            foreach (facts::secrets($text, basename($path)) as $line) {
                // Jamais la ligne elle-même : ce serait recopier le mot de passe.
                $out[self::SECRET][] = array('kind' => self::SECRET, 'ref' => $path, 'line' => $line, 'text' => '');
            }
            if (preg_match(self::RUDE_WORDS, $text)) {
                foreach (explode("\n", $text) as $i => $line) {
                    if (strlen($line) < 2000 && preg_match(self::RUDE_WORDS, $line)) {
                        $out[self::RUDE][] = array('kind' => self::RUDE, 'ref' => $path, 'line' => $i + 1, 'text' => self::cut(facts::mask($line)));
                    }
                }
            }
        }
        foreach ($git['commits'] ?? array() as $commit) {
            if (preg_match(self::RUDE_WORDS, (string)$commit['message'])) {
                $out[self::RUDE][] = array('kind' => self::RUDE, 'ref' => $commit['sha'], 'line' => 0, 'text' => self::cut(facts::mask($commit['message'])));
            }
        }
        $source = array();
        if (!empty($git['repo']['private'])) {
            $source[] = array('kind' => self::PRIVATE_REPO, 'ref' => '', 'line' => 0, 'text' => '');
        }
        if (!empty($git['repo']['rivals'])) {
            $source[] = array('kind' => self::SEVERAL, 'ref' => '', 'line' => 0, 'text' => self::cut(implode(', ', $git['repo']['rivals'])));
        }
        foreach ($git['people'] ?? array() as $person) {
            if (strpos($person['name'], ' ') !== false && people::plausible($person['name']) === '' && count($source) < self::MAX) {
                $source[] = array('kind' => self::AUTHOR, 'ref' => '', 'line' => 0, 'text' => self::cut($person['name']));
            }
        }
        return array_merge($source, array_slice($out[self::SECRET], 0, self::MAX), array_slice($out[self::RUDE], 0, self::MAX));
    }

    /** L'enseignant doit-il voir cette copie avant que sa note parte ? */
    public static function holds(\stdClass $run): bool {
        return (bool)array_intersect(array(self::PRIVATE_REPO, self::SEVERAL), array_column(self::of($run), 'kind'));
    }

    /**
     * Copies du même devoir qui portent sur le même dépôt ou le même commit, rendues
     * par des élèves qui ne travaillent pas ensemble. Cherchées à l'affichage : la
     * seconde copie arrive après la correction de la première.
     *
     * @return \stdClass[] corrections des autres élèves
     */
    public static function shared(\stdClass $run): array {
        global $DB;
        if ((string)$run->sha === '') {
            return array();
        }
        $others = array_filter($DB->get_records_select(review::RUN, "assignment = ? AND userid <> ? AND sha <> ''",
            array($run->assignment, $run->userid), 'id', 'id, feedbackid, assignment, userid, url, sha'), function($other) use ($run) {
                return $other->sha === $run->sha || strcasecmp($other->url, $run->url) === 0;
            });
        if (!$others) {
            return array();
        }
        $assign = review::assign($run);
        return array_filter($others, function($other) use ($run, $assign) {
            return !self::teammates($assign, (int)$run->userid, (int)$other->userid);
        });
    }

    /** Ces deux élèves travaillent-ils ensemble ? */
    private static function teammates(\assign $assign, int $a, int $b): bool {
        if (!empty($assign->get_instance()->teamsubmission)) {
            $group = $assign->get_submission_group($a);
            $other = $assign->get_submission_group($b);
            return $group && $other && (int)$group->id === (int)$other->id;
        }
        $groups = function($userid) use ($assign) {
            return groups_get_all_groups($assign->get_course()->id, $userid, (int)$assign->get_course_module()->groupingid, 'g.id');
        };
        foreach (array_intersect_key($groups($a), $groups($b)) as $group) {
            if (count(groups_get_members($group->id, 'u.id')) <= self::MAX_TEAM) {
                return true;
            }
        }
        return false;
    }

    /**
     * Enregistre sur la correction, sans la sauver, ce que disent les fiches.
     *
     * @param \stdClass  $run
     * @param mixed|null $list   points rendus avec le commentaire général, null pour garder les précédents
     * @param array[]    $sheets voir review::sheets()
     */
    public static function update(\stdClass $run, $list, array $sheets) {
        $alerts = array_filter(self::of($run), function($alert) use ($list) {
            return $alert['kind'] !== self::DOUBT && ($alert['kind'] !== self::AGENT || $list === null);
        });
        foreach (array_slice(array_filter((array)$list, 'is_string'), 0, self::MAX) as $text) {
            $text = self::cut(facts::mask(preg_replace(questions::FOREIGN, '', $text) ?? $text));
            // « Rien à signaler » n'est pas un point ; « Rien ne coupe la chauffe » en est un.
            if ($text !== '' && (!preg_match('/^(?:aucune?|rien|pas de|néant|non|ras|n\/a)(?!\p{L})/iu', $text) || preg_match('/\bn(?:e\b|[\'’])/iu', $text))) {
                $alerts[] = array('kind' => self::AGENT, 'ref' => '', 'line' => 0, 'text' => $text);
            }
        }
        foreach ($sheets as $sheet) {
            if ($sheet['final'] && $sheet['final'] === $sheet['revision'] && $sheet['final']->status === review::JUDGED
                    && checker::results($sheet['recheck'], checker::WRONG)) {
                $alerts[] = array('kind' => self::DOUBT, 'ref' => '', 'line' => 0, 'text' => self::cut($sheet['label']));
            }
        }
        $run->alerts = self::encode($alerts);
    }

    public static function encode(array $alerts): string {
        return json_encode(array_values($alerts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @return array[] points d'une correction */
    public static function of(\stdClass $run): array {
        return (array)json_decode((string)($run->alerts ?? ''), true);
    }

    /** Nombre de points, à côté du lien vers le dossier ('' s'il n'y en a pas). */
    public static function badge(\stdClass $run): string {
        $count = count(self::of($run)) + count(self::shared($run));
        return $count ? ' ' . html_writer::span(get_string('alerts_badge', 'local_projectreview', $count),
            'badge badge-warning bg-warning text-dark') : '';
    }

    /**
     * Encart du dossier.
     *
     * @param \stdClass $run
     * @param bool      $blind copies anonymes : aucun nom
     */
    public static function render(\stdClass $run, bool $blind = false): string {
        $items = array();
        if ($shared = self::shared($run)) {
            $assign = review::assign($run);
            foreach (array_slice($shared, 0, self::MAX) as $other) {
                $items[self::SHARED][] = self::other_copy($assign, $other, $blind)
                    . ' — ' . get_string(($other->sha === $run->sha) ? 'alert_samecommit' : 'alert_samerepo', 'local_projectreview');
            }
        }
        foreach (self::of($run) as $alert) {
            $text = ($blind && $alert['kind'] === self::AUTHOR) ? '' : s($alert['text']);
            if ((int)$alert['line'] > 0) {
                $text = html_writer::link(new \moodle_url('/local/projectreview/view.php', array('id' => $run->feedbackid,
                    'file' => $alert['ref'], 'line' => $alert['line']), 'l' . $alert['line']), s($alert['ref'] . ':' . $alert['line']))
                    . (($text !== '') ? ' — ' . html_writer::tag('code', $text) : '');
            } else if ($alert['ref'] !== '') {
                $text = html_writer::link($run->url . '/commit/' . $alert['ref'], substr($alert['ref'], 0, 7),
                    array('target' => '_blank', 'rel' => 'noopener')) . ' — ' . $text;
            }
            $items[$alert['kind']][] = $text;
        }
        if (!$items) {
            return '';
        }
        $html = '';
        foreach ($items as $kind => $list) {
            $list  = array_filter($list, 'strlen');
            $html .= html_writer::tag('li', get_string('alert_' . $kind, 'local_projectreview')
                . ($list ? html_writer::alist($list, array('class' => 'mb-1')) : ''));
        }
        return html_writer::div(html_writer::tag('strong', get_string('alerts', 'local_projectreview')) . ' '
            . html_writer::span(get_string('alerts_desc', 'local_projectreview'), 'small')
            . html_writer::tag('ul', $html, array('class' => 'mb-0 mt-2')), 'alert alert-warning');
    }

    /** Lien vers la copie d'un autre élève ; sans nom si l'enseignant ne voit pas son groupe. */
    private static function other_copy(\assign $assign, \stdClass $other, bool $blind): string {
        if (!groups_user_groups_visible($assign->get_course(), (int)$other->userid, $assign->get_course_module())) {
            return get_string('alert_othergroup', 'local_projectreview');
        }
        $user = $blind ? false : \core_user::get_user($other->userid);
        $name = $user ? fullname($user) : get_string('participant', 'assign') . ' ' . $assign->get_uniqueid_for_user($other->userid);
        return html_writer::link(new \moodle_url('/local/projectreview/view.php', array('id' => $other->feedbackid)), s($name));
    }

    private static function cut(string $text): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return (\core_text::strlen($text) > self::MAX_TEXT) ? \core_text::substr($text, 0, self::MAX_TEXT) . '…' : $text;
    }
}
