<?php
defined('MOODLE_INTERNAL') || die();

$definitions = array(
    // Catalogue des modèles du load balancer (GET /v1/models).
    'lbmodels' => array(
        'mode'       => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'ttl'        => 600,
    ),
    // Nombre de corrections en échec d'un cours, pour le menu : il dépend des groupes que chacun voit.
    'failurecount' => array(
        'mode'       => cache_store::MODE_SESSION,
        'simplekeys' => true,
        'ttl'        => 120,
    ),
);
