<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use html_writer;
use moodle_url;

/**
 * Affichage du dossier d'une copie, réservé aux enseignants. Tout ce qui vient
 * de l'élève ou du modèle est échappé.
 */
class dossier {

    /** Auteurs nommés, les plus actifs d'abord. */
    const MAX_PEOPLE = 12;

    /** @var \stdClass */
    private $run;
    /** @var bool copies anonymes : pas de nom d'auteur */
    private $blind;

    public function __construct(\stdClass $run, bool $blind) {
        $this->run   = $run;
        $this->blind = $blind;
    }

    public function render(): string {
        $html = $this->status() . alerts::render($this->run, $this->blind) . $this->source();
        $sheets = review::sheets($this->run, true);
        if ($sheets) {
            $html .= html_writer::tag('h3', get_string('sheets', 'local_projectreview'), array('class' => 'mt-4'));
            foreach ($sheets as $sheet) {
                $html .= $this->sheet($sheet);
            }
        }
        return $html . $this->facts();
    }

    private function status(): string {
        $run = $this->run;
        if ($run->status === review::FAILED) {
            return html_writer::div(s($run->error), 'alert alert-danger');
        }
        if ($run->status !== review::DONE) {
            $wait = ((string)$run->error !== '') ? html_writer::div(s($run->error), 'small') : '';
            return html_writer::div(s(review::progress($run)) . $wait, 'alert alert-info');
        }
        return ((string)$run->flag === '') ? '' : html_writer::div(
            html_writer::tag('strong', get_string('flagged', 'local_projectreview')) . ' ' . s($run->flag), 'alert alert-warning');
    }

    private function source(): string {
        $run  = $this->run;
        $rows = array();
        if ($run->sha !== '') {
            $rows['source'] = html_writer::link($run->url, s(substr($run->url, strlen('https://github.com/'))),
                    array('target' => '_blank', 'rel' => 'noopener'))
                . ' — ' . get_string('frozenat', 'local_projectreview',
                    html_writer::link($run->url . '/tree/' . $run->sha, substr($run->sha, 0, 7), array('target' => '_blank', 'rel' => 'noopener')));
            if ((string)$run->ignored !== '') {
                $rows['ignored'] = s($run->ignored);
            }
        } else if ($run->stamp !== '') {
            $rows['source'] = get_string('sourcefiles', 'local_projectreview');
        }
        $people = json_decode((string)$run->people, true);
        if ($people && !$this->blind) {
            $list = array();
            foreach (array_slice($people, 0, self::MAX_PEOPLE) as $person) {
                $login  = ($person['login'] !== '') ? ' (' . $person['login'] . ')' : '';
                $list[] = html_writer::tag('strong', s($person['letter'])) . ' : ' . s((($person['name'] !== '') ? $person['name'] : '?') . $login);
            }
            $more = count($people) - self::MAX_PEOPLE;
            if ($more > 0) {
                $list[] = get_string('moreauthors', 'local_projectreview', $more);
            }
            $rows['authors'] = implode('<br>', $list);
        }
        if ($run->prompttokens) {
            $rows['usage'] = get_string('usagevalue', 'local_projectreview', (object)array(
                'prompt'     => number_format($run->prompttokens, 0, '', ' '),
                'cached'     => (int)round(100 * $run->cachedtokens / $run->prompttokens),
                'completion' => number_format($run->completiontokens, 0, '', ' '),
                'time'       => format_time(max(1, ($run->timefinished ?: time()) - $run->timestarted)),
            ));
        }
        $html = '';
        foreach ($rows as $name => $value) {
            $html .= html_writer::tag('dt', get_string('row_' . $name, 'local_projectreview'), array('class' => 'col-sm-3'))
                . html_writer::tag('dd', $value, array('class' => 'col-sm-9'));
        }
        return html_writer::tag('dl', $html, array('class' => 'row'));
    }

    /** Un critère : la fiche retenue, puis les avis dont elle est issue. */
    private function sheet(array $sheet): string {
        $final = $sheet['final'];
        $badge = $final ? $this->badge($final) : '';
        if ($sheet['arbitrated']) {
            $badge = html_writer::span(get_string('arbitrated', 'local_projectreview'), 'badge badge-warning bg-warning text-dark')
                . ' ' . $badge;
        } else if ($final && count($sheet['opinions']) > 1) {
            $badge = html_writer::span(get_string('agreed', 'local_projectreview'), 'badge badge-success bg-success') . ' ' . $badge;
        }
        $harmony = $sheet['harmony'];
        if ($harmony && $harmony->status !== review::PENDING) {
            $badge = html_writer::span(get_string($sheet['previous'] ? 'harmony_changed' : 'harmony_checked', 'local_projectreview'),
                'badge badge-primary bg-primary') . ' ' . $badge;
        }
        // Une fiche changée par l'harmonisation n'est pas celle dont les faits ont été vérifiés.
        $check = $sheet['previous'] ? null : ($sheet['revision'] ? $sheet['recheck'] : $sheet['check']);
        if ($sheet['revision'] && $final) {
            $badge = html_writer::span(get_string('revised', 'local_projectreview'), 'badge badge-warning bg-warning text-dark') . ' ' . $badge;
        } else if (checker::results($check)) {
            $badge = html_writer::span(get_string('checked', 'local_projectreview'), 'badge badge-success bg-success') . ' ' . $badge;
        }
        $body = $final ? $this->finding($final) . $this->check($check)
            : html_writer::div(get_string($sheet['arbitrated'] ? 'sheetarbitration'
                : (array_sum(array_column($sheet['opinions'], 'turns')) ? 'sheetrunning' : 'sheetwaiting'), 'local_projectreview'), 'text-muted');
        if ($harmony) {
            $reason = html_writer::div(get_string('harmony_reason', 'local_projectreview') . ' : ' . s(harmony::reason($harmony)));
            $body = html_writer::div(html_writer::tag('strong', get_string('harmony_sheet', 'local_projectreview')) . ' : '
                . s(harmony::outcome($sheet)) . $reason, 'alert alert-info') . $body;
            // La décision finale est déjà affichée au-dessus ; reste l'autre fiche.
            $other = $sheet['previous'] ?: $harmony;
            if ($other->status !== review::PENDING) {
                $title = $sheet['previous'] ? 'harmony_before' : 'harmony_sheet';
                $body .= html_writer::tag('details', html_writer::tag('summary', get_string($title, 'local_projectreview') . ' ' . $this->badge($other))
                    . html_writer::div($this->finding($other), 'border-start border-left ps-3 pl-3 mt-2'), array('class' => 'mt-2'));
            }
        }
        if ($sheet['revision'] && $sheet['checked']) {
            $body .= html_writer::tag('details', html_writer::tag('summary', get_string('beforerevision', 'local_projectreview') . ' '
                    . $this->badge($sheet['checked'])) . html_writer::div($this->finding($sheet['checked']) . $this->check($sheet['check']),
                    'border-start border-left ps-3 pl-3 mt-2'), array('class' => 'mt-2'));
        }
        foreach ($sheet['opinions'] as $opinion) {
            // Un avis concordant retenu tel quel est déjà affiché au-dessus.
            if ($opinion->status !== review::PENDING && (!$final || $final->id !== $opinion->id)
                    && (!$sheet['previous'] || $sheet['previous']->id !== $opinion->id)
                    && (!$sheet['checked'] || $sheet['checked']->id !== $opinion->id)) {
                $body .= html_writer::tag('details', html_writer::tag('summary', get_string('opinion', 'local_projectreview',
                        (int)$opinion->pass) . ' ' . $this->badge($opinion))
                    . html_writer::div($this->finding($opinion), 'border-start border-left ps-3 pl-3 mt-2'), array('class' => 'mt-2'));
            }
        }
        return html_writer::div(html_writer::div(html_writer::tag('strong', s($sheet['label'])) . html_writer::div($badge, 'text-nowrap ms-2 ml-2'),
            'card-header d-flex justify-content-between align-items-start') . html_writer::div($body, 'card-body'), 'card mb-3');
    }

    /** Faits vérifiés d'une fiche, les faux d'abord. */
    private function check(?\stdClass $check): string {
        $items = array();
        $marks = array(checker::WRONG => array('✘', 'text-danger'), checker::UNKNOWN => array('?', 'text-muted'),
            checker::RIGHT => array('✔', 'text-success'));
        foreach ($marks as $verdict => $mark) {
            foreach (checker::results($check, $verdict) as $result) {
                $items[] = html_writer::span($mark[0] . ' ' . get_string('verdict_' . strtolower($verdict), 'local_projectreview'), $mark[1])
                    . ' : ' . s($result['texte']) . (($verdict !== checker::RIGHT && $result['raison'] !== '')
                        ? html_writer::div(nl2br(s($result['raison'])), 'small text-muted') : '');
            }
        }
        if ($check && $check->status === review::UNSURE) {
            $items[] = get_string('checkfailed', 'local_projectreview');
        }
        return $items ? $this->block('factcheck_sheet', html_writer::alist($items, array('class' => 'mb-0 list-unstyled'))) : '';
    }

    private function badge(\stdClass $finding): string {
        if ($finding->status === review::JUDGED) {
            return html_writer::span(s($finding->level), 'badge badge-info bg-info');
        }
        return html_writer::span(get_string('unsure', 'local_projectreview'), 'badge badge-warning bg-warning text-dark');
    }

    /** Contenu d'une fiche rendue. */
    private function finding(\stdClass $finding): string {
        $body = '';
        if ($finding->status === review::UNSURE) {
            $body .= html_writer::div(get_string('reason_' . $finding->reason, 'local_projectreview'), 'alert alert-warning');
        }
        foreach (json_decode($finding->levels, true) as $level) {
            if ($finding->level !== '' && $level['label'] === $finding->level && $level['definition'] !== '') {
                $body .= html_writer::div(s($level['definition']), 'font-italic fst-italic mb-2');
            }
        }
        if ((string)$finding->observation !== '') {
            $body .= $this->block('observation', nl2br(s($finding->observation)));
        }
        $proofs = json_decode((string)$finding->proofs, true);
        if ($proofs) {
            $body .= $this->block('proofs', html_writer::alist(array_map(array($this, 'proof'), $proofs), array('class' => 'mb-0')));
        }
        if ((string)$finding->remark !== '' && $finding->status === review::JUDGED) {
            $body .= $this->block('remark', nl2br(s($finding->remark)));
        }
        if ($finding->certainty !== '') {
            $body .= $this->block('certainty', get_string('certainty_' . $finding->certainty, 'local_projectreview'));
        }
        return $body . $this->trace($finding);
    }

    private function block(string $title, string $content): string {
        return html_writer::div(html_writer::div(get_string($title, 'local_projectreview'), 'small text-muted') . $content, 'mb-2');
    }

    private function proof(array $proof): string {
        $run  = $this->run;
        $text = s($proof['ref']);
        $out  = array('target' => '_blank', 'rel' => 'noopener');
        if ($proof['ok'] && $proof['type'] === 'fichier') {
            $text = html_writer::link(new moodle_url('/local/projectreview/view.php', array('id' => $run->feedbackid,
                'file' => $proof['ref'], 'line' => $proof['line']), 'l' . $proof['line']), s($proof['ref'] . ':' . $proof['line']));
            // Un document converti en texte n'a pas les mêmes lignes que l'original.
            if ($run->sha !== '' && strpos($proof['ref'], collector::SUBMITTED . '/') !== 0
                    && !preg_match('/\.(?:pdf|docx|ipynb)$/i', $proof['ref'])) {
                $path  = implode('/', array_map('rawurlencode', explode('/', $proof['ref'])));
                $text .= ' (' . html_writer::link($run->url . '/blob/' . $run->sha . '/' . $path . '#L' . $proof['line'], 'GitHub', $out) . ')';
            }
        } else if ($proof['ok'] && $proof['type'] === 'commit') {
            $text = html_writer::link($run->url . '/commit/' . $proof['ref'], substr($proof['ref'], 0, 7), $out);
        } else if ($proof['ok'] && $proof['type'] === 'ticket') {
            $text = html_writer::link($run->url . '/issues/' . ltrim($proof['ref'], '#'), s($proof['ref']), $out);
        } else if ($proof['ok'] && $proof['type'] === 'fait') {
            foreach ((array)json_decode((string)$run->facts, true) as $fact) {
                if ($fact['id'] === $proof['ref']) {
                    list($label, $value) = facts::render($fact);
                    $text = s($label . ' : ' . $value);
                }
            }
        } else if ($proof['ok'] && in_array($proof['type'], array('absence', 'fichier_absent'), true)) {
            $text = get_string('proof_' . $proof['type'], 'local_projectreview', s($proof['ref']));
        }
        if ((string)$proof['extract'] !== '') {
            $text .= ($proof['type'] === 'fichier')
                ? html_writer::tag('pre', s($proof['extract']), array('class' => 'mb-1 p-2 bg-light small'))
                : ' — ' . s($proof['extract']);
        }
        return $proof['ok'] ? $text : html_writer::span(get_string('proof_rejected', 'local_projectreview', s($proof['why'])),
            'text-danger') . ' ' . $text;
    }

    /** Ce que l'agent a demandé et lu, tour par tour. */
    private function trace(\stdClass $finding): string {
        $messages = json_decode((string)$finding->messages, true);
        if (!$messages) {
            return '';
        }
        $html = '';
        foreach ($messages as $message) {
            $content = (string)($message['content'] ?? '');
            if ($message['role'] === 'tool') {
                $html .= html_writer::tag('pre', s(\core_text::substr($content, 0, 1500)
                    . ((\core_text::strlen($content) > 1500) ? "\n[…]" : '')), array('class' => 'small bg-light p-2 ms-3 ml-3'));
                continue;
            }
            if ($content !== '') {
                $html .= html_writer::div(nl2br(s($content)), 'small mb-1');
            }
            foreach ($message['tool_calls'] ?? array() as $call) {
                $html .= html_writer::div(html_writer::tag('code', s($call['function']['name'] . ' ' . $call['function']['arguments'])),
                    'small mb-1');
            }
        }
        return html_writer::tag('details', html_writer::tag('summary', get_string('trace', 'local_projectreview', $finding->turns))
            . $html, array('class' => 'mt-2'));
    }

    private function facts(): string {
        $facts = json_decode((string)$this->run->facts, true);
        if (!$facts) {
            return '';
        }
        $themes = array();
        foreach ($facts as $fact) {
            list($label, $value) = facts::render($fact);
            $themes[$fact['theme']][] = html_writer::tag('tr',
                html_writer::tag('td', s($label), array('class' => 'w-25'))
                . html_writer::tag('td', ($fact['warn'] ? html_writer::span(get_string('towatch', 'local_projectreview'),
                    'badge badge-warning bg-warning text-dark') . ' ' : '') . s($value)));
        }
        $html = html_writer::tag('h3', get_string('facts', 'local_projectreview'), array('class' => 'mt-4'))
            . html_writer::tag('p', get_string('facts_desc', 'local_projectreview'), array('class' => 'text-muted'));
        foreach ($themes as $theme => $rows) {
            $html .= html_writer::tag('h4', get_string('theme_' . $theme, 'local_projectreview'), array('class' => 'h5'))
                . html_writer::tag('table', html_writer::tag('tbody', implode('', $rows)), array('class' => 'table table-sm'));
        }
        return $html;
    }

    /** Fichier de l'archive figée, lignes numérotées. */
    public function file(string $path, int $line): string {
        $text = review::archive_file($this->run) ? review::archive($this->run)->text($path) : null; // Archive purgée.
        if ($text === null) {
            return html_writer::div(get_string('filenotreadable', 'local_projectreview'), 'alert alert-warning');
        }
        $rows = '';
        foreach (explode("\n", rtrim($text, "\n")) as $i => $content) {
            $rows .= html_writer::tag('span', str_pad((string)($i + 1), 5, ' ', STR_PAD_LEFT) . '  ' . s($content) . "\n",
                array('id' => 'l' . ($i + 1), 'class' => ($i + 1 === $line) ? 'bg-warning' : ''));
        }
        return html_writer::tag('pre', $rows, array('class' => 'p-2 bg-light'));
    }
}
