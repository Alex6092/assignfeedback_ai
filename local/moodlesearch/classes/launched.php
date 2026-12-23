<?php
namespace local_moodlesearch;

defined('MOODLE_INTERNAL') || die();

/**
 * Recherches lancées par la personne pendant sa session.
 *
 * L'adresse d'une recherche se partage et se retrouve : l'ouvrir ne dit pas que
 * la personne voulait chercher. Or une recherche s'inscrit à son nom et use sa
 * clé. Elle ne part donc que d'une action faite dans MoodleSearch (sesskey) ; la
 * session s'en souvient, pour que « Retour » et « Actualiser » fonctionnent sans
 * que l'adresse, partageable, porte la sesskey.
 */
class launched {

    /** Recherches retenues par session. */
    const KEEP = 50;

    /** La personne vient de lancer cette recherche. */
    public static function remember(string $query, string $tab, string $period, bool $more): void {
        global $SESSION;
        $list = (array)($SESSION->local_moodlesearch_launched ?? array());
        $key  = self::key($query, $tab, $period, $more);
        unset($list[$key]);
        $list[$key] = 1;
        $SESSION->local_moodlesearch_launched = array_slice($list, -self::KEEP, null, true);
    }

    /** A-t-elle déjà lancé cette recherche ? */
    public static function known(string $query, string $tab, string $period, bool $more): bool {
        global $SESSION;
        return isset($SESSION->local_moodlesearch_launched[self::key($query, $tab, $period, $more)]);
    }

    private static function key(string $query, string $tab, string $period, bool $more): string {
        // Préfixe : une clé tout en chiffres deviendrait un entier.
        return 'q' . sha1(json_encode(array(searcher::clean_query($query), $tab, $period, $more)));
    }
}
