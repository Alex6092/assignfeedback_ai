<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Heures des commits, corrigées quand l'horloge du poste était en avance.
 *
 * La date d'un commit vient de l'ordinateur de l'élève. GitHub note de son côté
 * l'heure de chaque envoi : un commit daté après son envoi prouve que l'horloge
 * (le plus souvent son fuseau horaire) était fausse. Une horloge en retard ne se
 * prouve pas : elle ressemble à un commit envoyé plus tard, ce qui est permis.
 */
class clock {

    /** Écart normal entre deux horloges à l'heure (secondes). */
    const TOLERANCE = 120;
    /** Pas des fuseaux horaires. */
    const STEP = 1800;
    /** Délai courant entre un commit et son envoi : l'écart mesuré est plus court d'autant. */
    const DELAY = 300;

    /**
     * @param array $commits  commits mis en forme (github::normalize), auteurs définitifs
     * @param array $raw      les mêmes, réponses de l'API
     * @param array $activity envois vus par GitHub (/activity)
     * @return array [commits (« shift » : secondes retirées), {count, minutes} ou null]
     */
    public static function fix(array $commits, array $raw, array $activity): array {
        $pushes = self::pushes($raw, $activity);
        $ahead  = array(); // Avance de l'horloge, par auteur et par jour.
        $proven = array(); // Envois d'un auteur où elle est prouvée.
        foreach ($commits as $c) {
            list($time, $push) = $pushes[$c['sha']] ?? array(0, 0);
            $excess = $c['date'] - $time;
            if ($time && $c['date'] && $excess > self::TOLERANCE) {
                $day = $c['author'] . '|' . gmdate('Y-m-d', $time);
                $ahead[$day] = max($ahead[$day] ?? 0, $excess);
                $proven[$push . '|' . $c['author']] = $day;
            }
        }
        $count = 0;
        $most  = 0;
        foreach ($commits as &$c) {
            $day = $proven[($pushes[$c['sha']][1] ?? '') . '|' . $c['author']] ?? null;
            if ($day !== null && $c['date']) {
                $c['shift'] = self::shift($ahead[$day]);
                $c['date'] -= $c['shift'];
                $most       = max($most, $c['shift']);
                $count++;
            }
        }
        unset($c);
        return array($commits, $count ? array('count' => $count, 'minutes' => (int)round($most / 60)) : null);
    }

    /**
     * Premier envoi de chaque commit : celui qui le cite, ou qui cite un de ses descendants.
     *
     * @return array[] sha => [heure de GitHub, numéro de l'envoi]
     */
    private static function pushes(array $raw, array $activity): array {
        $parents = array();
        foreach ($raw as $c) {
            $parents[(string)$c['sha']] = array_column((array)($c['parents'] ?? array()), 'sha');
        }
        $events = array();
        foreach ($activity as $event) {
            $time = (int)strtotime((string)($event['timestamp'] ?? ''));
            if ($time && isset($parents[(string)($event['after'] ?? '')])) {
                $events[] = array($time, (string)$event['after']);
            }
        }
        sort($events);
        $out = array();
        foreach ($events as $push => list($time, $sha)) {
            $todo = array($sha);
            while ($todo) {
                $sha = array_pop($todo);
                if (isset($parents[$sha]) && !isset($out[$sha])) {
                    $out[$sha] = array($time, $push);
                    $todo      = array_merge($todo, $parents[$sha]);
                }
            }
        }
        return $out;
    }

    /** Avance réelle : le fuseau juste au-dessus de l'écart mesuré, sinon l'écart lui-même. */
    private static function shift(int $excess): int {
        $zone = (int)ceil($excess / self::STEP) * self::STEP;
        return ($zone - $excess <= self::DELAY) ? $zone : $excess;
    }
}
