<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use html_writer;

/**
 * Ce que l'enseignant doit voir lui-même : mot de passe publié, propos
 * injurieux, danger. Rien de cela ne change la note, et l'élève ne le lit pas.
 *
 * Un point est {kind, ref, line, text}. Les mots de passe et les injures sont
 * trouvés par un programme : l'agent, occupé par ses critères, les passe sous
 * silence une fois sur deux.
 */
class alerts {

    const SECRET = 'secret';
    const RUDE   = 'rude';
    /** Relevé par l'agent dans ses fiches. */
    const AGENT  = 'agent';
    /** Niveau gardé alors qu'une vérification conteste encore un fait. */
    const DOUBT  = 'doubt';

    /** Points au plus d'une même sorte, et longueur d'un texte. */
    const MAX      = 5;
    const MAX_TEXT = 300;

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
        foreach ($archive->git()['commits'] ?? array() as $commit) {
            if (preg_match(self::RUDE_WORDS, (string)$commit['message'])) {
                $out[self::RUDE][] = array('kind' => self::RUDE, 'ref' => $commit['sha'], 'line' => 0, 'text' => self::cut(facts::mask($commit['message'])));
            }
        }
        return array_merge(array_slice($out[self::SECRET], 0, self::MAX), array_slice($out[self::RUDE], 0, self::MAX));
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
        $count = count(self::of($run));
        return $count ? ' ' . html_writer::span(get_string('alerts_badge', 'local_projectreview', $count),
            'badge badge-warning bg-warning text-dark') : '';
    }

    /** Encart du dossier. */
    public static function render(\stdClass $run): string {
        $items = array();
        foreach (self::of($run) as $alert) {
            $text = s($alert['text']);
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
            $html .= html_writer::tag('li', get_string('alert_' . $kind, 'local_projectreview')
                . html_writer::alist($list, array('class' => 'mb-1')));
        }
        return html_writer::div(html_writer::tag('strong', get_string('alerts', 'local_projectreview')) . ' '
            . html_writer::span(get_string('alerts_desc', 'local_projectreview'), 'small')
            . html_writer::tag('ul', $html, array('class' => 'mb-0 mt-2')), 'alert alert-warning');
    }

    private static function cut(string $text): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return (\core_text::strlen($text) > self::MAX_TEXT) ? \core_text::substr($text, 0, self::MAX_TEXT) . '…' : $text;
    }
}
