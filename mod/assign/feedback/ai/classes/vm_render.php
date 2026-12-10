<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

use html_writer;

/**
 * Affichage ENSEIGNANT de la vérification VM : badge dans la grille de
 * notation et panneau détaillé dans la vue du feedback. Jamais montré à
 * l'élève (mêmes appels que le signal « outil de génération » du PDF).
 *
 * Compatibilité PHP : 7.2+.
 *
 * @package assignfeedback_ai
 */
class vm_render {

    /** Couleurs des verdicts de l'IA. */
    const VERDICT_CLASSES = array(
        'concordant' => 'success',
        'partiel' => 'warning',
        'discordant' => 'danger',
        'indetermine' => 'secondary',
    );

    /**
     * Preuve figée d'une ligne de feedback, ou null.
     *
     * @param \stdClass $fb
     * @return array|null
     */
    public static function evidence($fb) {
        if (empty($fb->vmtrace)) {
            return null;
        }
        $data = json_decode((string)$fb->vmtrace, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Libellé d'un statut d'inspection.
     *
     * @param string $status
     * @return string
     */
    public static function status_label($status) {
        $key = 'vmstatus_' . $status;
        return get_string_manager()->string_exists($key, 'assignfeedback_ai')
            ? get_string($key, 'assignfeedback_ai') : s($status);
    }

    /**
     * Classes d'un badge (Bootstrap 4 et 5).
     *
     * @param string $color
     * @return string
     */
    protected static function badge_class($color) {
        return 'badge badge-' . $color . ' bg-' . $color . ' ml-1 ms-1';
    }

    /**
     * Badge de la grille de notation.
     *
     * @param \stdClass  $fb
     * @param array|null $result feedback normalisé (verdict de l'IA)
     * @return string HTML ('' sans vérification VM)
     */
    public static function badge($fb, $result = null) {
        $status = isset($fb->vmstatus) ? (string)$fb->vmstatus : '';
        if ($status === '') {
            return '';
        }
        if ($status === \assign_feedback_ai::VM_COLLECTING) {
            return ' ' . html_writer::span(get_string('vmbadge_collecting', 'assignfeedback_ai'),
                self::badge_class('secondary'), array('title' => self::status_label($status)));
        }
        if ($status !== 'ok') {
            return ' ' . html_writer::span(get_string('vmbadge', 'assignfeedback_ai') . ' ?',
                self::badge_class('secondary'), array('title' => self::status_label($status)));
        }
        $evidence = self::evidence($fb);
        $analysis = ($evidence && isset($evidence['analysis'])) ? (array)$evidence['analysis'] : array();
        $verdict = (is_array($result) && isset($result['verification_vm']['verdict']))
            ? (string)$result['verification_vm']['verdict'] : '';
        $color = isset(self::VERDICT_CLASSES[$verdict]) ? self::VERDICT_CLASSES[$verdict] : 'info';

        $text = get_string('vmbadge', 'assignfeedback_ai');
        if (!empty($analysis['checks_graded'])) {
            $text .= ' ' . (int)$analysis['checks_pass'] . '/' . (int)$analysis['checks_graded'];
        }
        $title = get_string('vmbadge_title', 'assignfeedback_ai', (object)array(
            'claimed' => $analysis ? (int)$analysis['claimed_found'] . '/' . (int)$analysis['claimed_total'] : '—',
            'checks' => !empty($analysis['checks_graded'])
                ? (int)$analysis['checks_pass'] . '/' . (int)$analysis['checks_graded'] : '—',
            'verdict' => $verdict !== '' ? get_string('vmverdict_' . $verdict, 'assignfeedback_ai') : '—',
        ));
        return ' ' . html_writer::span(s($text), self::badge_class($color), array('title' => $title));
    }

    /**
     * Panneau détaillé pour l'enseignant.
     *
     * @param \stdClass  $fb
     * @param array|null $result   feedback normalisé (verdict de l'IA), null si pas encore généré
     * @param int        $courseid
     * @return string HTML ('' sans vérification VM)
     */
    public static function notice($fb, $result, $courseid) {
        $status = isset($fb->vmstatus) ? (string)$fb->vmstatus : '';
        if ($status === '') {
            return '';
        }
        $evidence = self::evidence($fb) ?: array();
        $analysis = isset($evidence['analysis']) ? (array)$evidence['analysis'] : array();
        $html = '';

        // En-tête : statut, date, réveil, lien vers l'inspection complète.
        $head = html_writer::tag('strong', get_string('vmpanel', 'assignfeedback_ai'));
        $verdict = (is_array($result) && isset($result['verification_vm']['verdict']))
            ? (string)$result['verification_vm']['verdict'] : '';
        if ($verdict !== '') {
            $head .= html_writer::span(get_string('vmverdict_' . $verdict, 'assignfeedback_ai'),
                self::badge_class(self::VERDICT_CLASSES[$verdict] ?? 'secondary'));
        }
        $meta = array();
        if ($status !== 'ok') {
            $meta[] = self::status_label($status)
                . (!empty($evidence['message']) ? ' — ' . s($evidence['message']) : '');
        }
        if (!empty($evidence['collectedat'])) {
            $meta[] = get_string('vmpanel_collected', 'assignfeedback_ai', userdate((int)$evidence['collectedat']));
        }
        if (!empty($evidence['from']) && $status === 'ok') {
            $fmt = get_string('strftimedatetimeshort', 'langconfig');
            $meta[] = get_string('vmpanel_window', 'assignfeedback_ai', (object)array(
                'from' => userdate((int)$evidence['from'], $fmt), 'to' => userdate((int)$evidence['to'], $fmt)));
        }
        if (!empty($evidence['woke'])) {
            $meta[] = get_string('vmpanel_woke', 'assignfeedback_ai');
        }
        $url = vm_bridge::trace_url((int)$courseid, (int)$fb->userid, (int)($evidence['traceid'] ?? 0));
        if ($url && $status !== \assign_feedback_ai::VM_COLLECTING) {
            $meta[] = html_writer::link($url, get_string('vmpanel_fulltrace', 'assignfeedback_ai'));
        }
        $html .= html_writer::div($head, 'mb-1');
        if ($meta) {
            $html .= html_writer::div(implode(' · ', $meta), 'small text-muted mb-2');
        }

        if ($status !== 'ok') {
            return self::wrap($html);
        }

        // Verdict de l'IA.
        if (is_array($result) && isset($result['verification_vm'])) {
            $vmres = (array)$result['verification_vm'];
            if (!empty($vmres['commentaire'])) {
                $html .= html_writer::div(s($vmres['commentaire']), 'mb-2');
            }
            if (!empty($vmres['elements_non_prouves'])) {
                $html .= html_writer::div(get_string('vmpanel_notproven', 'assignfeedback_ai'), 'font-weight-bold fw-bold')
                    . html_writer::alist(array_map('s', (array)$vmres['elements_non_prouves']), array('class' => 'mb-2'));
            }
        }

        if (!$analysis) {
            $html .= html_writer::div(get_string('vmpanel_notanalysed', 'assignfeedback_ai'), 'text-muted mb-2');
            return self::wrap($html);
        }

        // Écarts d'identité et points d'attention.
        $warnings = array();
        $id = (array)($analysis['identity'] ?? array());
        if (!empty($id['foreign_hosts'])) {
            $warnings[] = get_string('vmpanel_foreignhosts', 'assignfeedback_ai', s(implode(', ', $id['foreign_hosts'])));
        }
        if (!empty($id['foreign_users'])) {
            $warnings[] = get_string('vmpanel_foreignusers', 'assignfeedback_ai', s(implode(', ', $id['foreign_users'])));
        }
        if (isset($id['vm_ip_in_report']) && !$id['vm_ip_in_report'] && !empty($id['ips'])) {
            $warnings[] = get_string('vmpanel_ipmissing', 'assignfeedback_ai', s(implode(', ', $id['ips'])));
        }
        foreach ((array)($analysis['flags'] ?? array()) as $flag) {
            $parts = explode(':', (string)$flag, 2);
            $key = 'vmflag_' . $parts[0];
            $label = get_string_manager()->string_exists($key, 'assignfeedback_ai')
                ? get_string($key, 'assignfeedback_ai') : s($parts[0]);
            $warnings[] = $label . (isset($parts[1]) ? ' ' . html_writer::tag('code', s($parts[1])) : '');
        }
        if ($warnings) {
            $html .= html_writer::div(html_writer::alist($warnings, array('class' => 'mb-0')), 'alert alert-warning py-2 mb-2');
        }

        // Activité.
        $act = (array)($analysis['activity'] ?? array());
        $fmt = get_string('strftimedatetimeshort', 'langconfig');
        $html .= html_writer::div(!empty($act['commands'])
            ? get_string('vmpanel_activity', 'assignfeedback_ai', (object)array(
                'commands' => (int)$act['commands'],
                'first' => userdate((int)$act['first'], $fmt),
                'last' => userdate((int)$act['last'], $fmt),
                'days' => (int)$act['days'],
                'untimed' => (int)($act['untimed'] ?? 0)))
            : get_string('vmpanel_noactivity', 'assignfeedback_ai', (int)($act['untimed'] ?? 0)), 'mb-2');

        // Script d'analyse de l'enseignant.
        if (isset($analysis['script']) && is_array($analysis['script'])) {
            $html .= self::script_section($analysis['script']);
        }

        // Vérifications d'état.
        $checks = (array)($analysis['checks'] ?? array());
        if ($checks) {
            $rows = '';
            $colors = array('pass' => 'success', 'fail' => 'danger', 'info' => 'info', 'notrun' => 'secondary');
            foreach ($checks as $c) {
                $output = trim((string)$c['stdout'] . ($c['stderr'] !== '' ? "\n" . $c['stderr'] : ''));
                $expect = array();
                foreach ($c['details'] as $d) {
                    $expect[] = ($d['ok'] ? '✓ ' : '✗ ') . s($d['raw']);
                }
                if (!$c['details'] && $c['expect']) {
                    $expect = array_map('s', $c['expect']);
                }
                $rows .= html_writer::tag('tr',
                    html_writer::tag('td', html_writer::tag('strong', s($c['id']))
                        . html_writer::div(html_writer::tag('code', s($c['cmd'])), 'small'))
                    . html_writer::tag('td', implode('<br>', $expect) ?: '—', array('class' => 'small'))
                    . html_writer::tag('td', html_writer::span(get_string('vmverdict_' . $c['verdict'], 'assignfeedback_ai'),
                        self::badge_class($colors[$c['verdict']] ?? 'secondary'))
                        . ($c['reason'] !== '' ? html_writer::div(s($c['reason']), 'small text-muted') : '')
                        . ($c['exitcode'] !== null ? html_writer::div('exit ' . (int)$c['exitcode'], 'small text-muted') : ''))
                    . html_writer::tag('td', $output === '' ? '—' : html_writer::tag('details',
                        html_writer::tag('summary', s(\core_text::substr(strtok($output, "\n"), 0, 60)), array('class' => 'small'))
                        . html_writer::tag('pre', s($output), array('class' => 'small mb-0',
                            'style' => 'max-height:12rem;overflow:auto;white-space:pre-wrap;'))))
                );
            }
            $head = html_writer::tag('thead', html_writer::tag('tr',
                html_writer::tag('th', get_string('vmpanel_check', 'assignfeedback_ai'))
                . html_writer::tag('th', get_string('vmpanel_expected', 'assignfeedback_ai'))
                . html_writer::tag('th', get_string('vmpanel_result', 'assignfeedback_ai'))
                . html_writer::tag('th', get_string('vmpanel_output', 'assignfeedback_ai'))));
            // Décompte de ce tableau seul (checks_pass compte aussi le script).
            $verdicts = array_column($checks, 'verdict');
            $cpass = count(array_keys($verdicts, 'pass', true));
            $cgraded = $cpass + count(array_keys($verdicts, 'fail', true));
            $html .= html_writer::div(get_string('vmpanel_checks', 'assignfeedback_ai', (object)array(
                'pass' => $cpass, 'graded' => $cgraded)), 'font-weight-bold fw-bold');
            $html .= html_writer::tag('table', $head . html_writer::tag('tbody', $rows),
                array('class' => 'table table-sm table-bordered mb-2'));
        }

        // Commandes citées dans le rapport.
        $claimed = (array)($analysis['claimed'] ?? array());
        $marks = array('exact' => '✓', 'similar' => '≈', 'untimed' => '~', 'none' => '✗', 'unknown' => '?');
        if ($claimed) {
            $items = array();
            foreach ($claimed as $c) {
                $mark = $marks[$c['match']] ?? '?';
                $items[] = html_writer::span($mark, $c['match'] === 'none' ? 'text-danger' : 'text-success')
                    . ' ' . html_writer::tag('code', s($c['cmd']))
                    . ($c['host'] !== '' ? ' ' . html_writer::span(s($c['user'] . '@' . $c['host']), 'small text-muted') : '')
                    . ' ' . html_writer::span(get_string('vmmatch_' . $c['match'], 'assignfeedback_ai')
                        . (!empty($c['t']) ? ', ' . userdate((int)$c['t'], $fmt) : ''), 'small text-muted');
            }
            $html .= html_writer::tag('details',
                html_writer::tag('summary', get_string('vmpanel_claimed', 'assignfeedback_ai', (object)array(
                    'found' => (int)$analysis['claimed_found'], 'total' => (int)$analysis['claimed_total'])))
                . html_writer::alist($items, array('class' => 'mt-2 mb-0')), array('class' => 'mb-2'));
        } else {
            $html .= html_writer::div(get_string('vmpanel_claimed_none', 'assignfeedback_ai'), 'mb-2 text-muted');
        }

        // Traces attendues par l'enseignant.
        $expected = (array)($analysis['expected'] ?? array());
        if ($expected) {
            $items = array();
            foreach ($expected as $e) {
                $items[] = html_writer::span($e['found'] ? '✓' : '✗', $e['found'] ? 'text-success' : 'text-danger')
                    . ' ' . html_writer::tag('code', s(($e['type'] === 'regex' ? 're:' : '') . $e['value']))
                    . (!empty($e['t']) ? ' ' . html_writer::span(userdate((int)$e['t'], $fmt), 'small text-muted') : '');
            }
            $html .= html_writer::tag('details',
                html_writer::tag('summary', get_string('vmpanel_expectedhist', 'assignfeedback_ai', (object)array(
                    'found' => (int)$analysis['expected_found'], 'total' => count($expected))))
                . html_writer::alist($items, array('class' => 'mt-2 mb-0')), array('class' => 'mb-2'));
        }

        // Chronologie.
        $events = (array)($evidence['trace']['events'] ?? array());
        if ($events) {
            $html .= html_writer::tag('details',
                html_writer::tag('summary', get_string('vmpanel_timeline', 'assignfeedback_ai', count($events)))
                . html_writer::tag('pre', s(vm_prompt::timeline($events)), array('class' => 'small mt-2 mb-0',
                    'style' => 'max-height:24rem;overflow:auto;white-space:pre-wrap;')), array('class' => 'mb-0'));
        }
        return self::wrap($html);
    }

    /**
     * Résultats du script d'analyse : ok / ko / info, puis sortie libre repliée.
     *
     * @param array $script vm_checks::script_result()
     * @return string HTML
     */
    protected static function script_section(array $script) {
        $title = html_writer::tag('strong', get_string('vmpanel_script', 'assignfeedback_ai', (object)array(
            'pass' => (int)($script['pass'] ?? 0),
            'graded' => (int)($script['pass'] ?? 0) + (int)($script['fail'] ?? 0))));
        $meta = array();
        if ($script['exitcode'] !== null) {
            $meta[] = 'exit ' . (int)$script['exitcode'];
        }
        if (!empty($script['reason'])) {
            $meta[] = s($script['reason']);
        }
        $html = html_writer::div($title . ($meta ? ' ' . html_writer::span(implode(' · ', $meta), 'small text-muted') : ''),
            'mb-1');
        if (empty($script['ran'])) {
            return html_writer::div($html . ($script['stderr'] !== '' ? html_writer::tag('pre', s($script['stderr']),
                array('class' => 'small text-danger mb-0')) : ''), 'mb-2');
        }

        $colors = array('pass' => 'success', 'fail' => 'danger', 'info' => 'info');
        $rows = '';
        foreach ((array)$script['items'] as $item) {
            $rows .= html_writer::tag('tr',
                html_writer::tag('td', html_writer::span(get_string('vmverdict_' . $item['verdict'], 'assignfeedback_ai'),
                    self::badge_class($colors[$item['verdict']] ?? 'secondary')), array('class' => 'text-nowrap'))
                . html_writer::tag('td', $item['label'] !== '' ? s($item['label']) : '—')
                . html_writer::tag('td', $item['detail'] !== '' ? html_writer::tag('code', s($item['detail'])) : '—',
                    array('class' => 'small')));
        }
        if ($rows !== '') {
            $html .= html_writer::tag('table', html_writer::tag('tbody', $rows),
                array('class' => 'table table-sm table-bordered mb-1'));
        }
        $output = trim($script['output'] . ($script['stderr'] !== '' ? "\n[stderr] " . $script['stderr'] : ''));
        if ($output !== '') {
            $html .= html_writer::tag('details',
                html_writer::tag('summary', get_string('vmpanel_scriptoutput', 'assignfeedback_ai'), array('class' => 'small'))
                . html_writer::tag('pre', s($output), array('class' => 'small mb-0',
                    'style' => 'max-height:16rem;overflow:auto;white-space:pre-wrap;')));
        }
        return html_writer::div($html, 'mb-2');
    }

    /**
     * Cadre du panneau.
     *
     * @param string $html
     * @return string
     */
    protected static function wrap($html) {
        return html_writer::div($html, 'assignfeedback-ai-vm border rounded p-3 mb-3');
    }
}
