<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Réglages d'administration de local_aimissions.
 *
 * La connexion LLM (URL, clé, modèle global) est gérée par local_aifeedback :
 * on ne duplique rien ici. Seuls quelques réglages propres à la génération
 * de missions sont exposés.
 */
if ($hassiteconfig) {

    $settings = new admin_settingpage(
        'local_aimissions',
        get_string('settings_heading', 'local_aimissions')
    );

    $settings->add(new admin_setting_heading(
        'local_aimissions/intro',
        '',
        get_string('settings_intro', 'local_aimissions')
    ));

    // Modèle de génération (catalogue du load balancer ; vide = modèle des
    // corrections IA de local_aifeedback).
    $settings->add(new \local_aifeedback\admin\lb_model_setting(
        'local_aimissions/model',
        get_string('setting_model', 'local_aimissions'),
        get_string('setting_model_desc', 'local_aimissions'),
        get_string('lbmodel_default', 'local_aifeedback')
    ));

    // Plafond de sprints par projet.
    $settings->add(new admin_setting_configtext(
        'local_aimissions/maxsprints',
        get_string('setting_maxsprints', 'local_aimissions'),
        get_string('setting_maxsprints_desc', 'local_aimissions'),
        '20',
        PARAM_INT
    ));

    // Barème des devoirs générés.
    $settings->add(new admin_setting_configtext(
        'local_aimissions/scalename',
        get_string('setting_scalename', 'local_aimissions'),
        get_string('setting_scalename_desc', 'local_aimissions'),
        \local_aimissions\assign_factory::DEFAULT_SCALE,
        PARAM_TEXT
    ));

    // Code de la compétence EFE « Communiquer » (ex. C01) pour l'évaluation de
    // la communication client. Laisser vide pour désactiver cette évaluation.
    $settings->add(new admin_setting_configtext(
        'local_aimissions/communication_competency',
        get_string('setting_commcomp', 'local_aimissions'),
        get_string('setting_commcomp_desc', 'local_aimissions'),
        '',
        PARAM_RAW_TRIMMED
    ));

    // Délais de réponse du client par persona (une ligne « code: min-max » en
    // heures). Les valeurs absentes/invalides retombent sur les défauts codés.
    $settings->add(new admin_setting_configtextarea(
        'local_aimissions/replydelays',
        get_string('setting_replydelays', 'local_aimissions'),
        get_string('setting_replydelays_desc', 'local_aimissions'),
        "neutre: 2-6\nexigeant: 1-4\nimprecis: 4-12\nversatile: 3-10\nlent: 12-36\nnontechnique: 6-18",
        PARAM_RAW
    ));

    // Limites de messages au client, par étudiant (0 = aucune).
    $settings->add(new admin_setting_configtext(
        'local_aimissions/maxpending',
        get_string('setting_maxpending', 'local_aimissions'),
        get_string('setting_maxpending_desc', 'local_aimissions'),
        \local_aimissions\thread::DEFAULT_PENDING,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'local_aimissions/maxperday',
        get_string('setting_maxperday', 'local_aimissions'),
        get_string('setting_maxperday_desc', 'local_aimissions'),
        \local_aimissions\thread::DEFAULT_DAY,
        PARAM_INT
    ));

    // Multiplicateur global des délais (1 = réaliste ; <1 compresse pour test).
    // Motif plutôt que PARAM_FLOAT, qui refuse « 1.0 » ou « 0,10 » (comparés à
    // leur forme nettoyée).
    $settings->add(new admin_setting_configtext(
        'local_aimissions/replydelayfactor',
        get_string('setting_replyfactor', 'local_aimissions'),
        get_string('setting_replyfactor_desc', 'local_aimissions'),
        '1',
        '/^[0-9]+([.,][0-9]+)?$/'
    ));

    $ADMIN->add('localplugins', $settings);
}
