<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Missions client IA';

// Capacités.
$string['aimissions:generate']  = 'Générer des missions client IA';
$string['aimissions:review']    = 'Relire et publier les missions générées';
$string['aimissions:askclient'] = 'Poser une question au client IA';

// Privacy.
$string['privacy:metadata'] = 'Le plugin local_aimissions transmet au LLM (via local_aifeedback) le dossier projet (une entreprise fictive et l\'historique des missions générées) ainsi que les questions des étudiants. Les questions au client IA sont stockées pour afficher le fil de discussion.';
$string['privacy:metadata:ticket'] = 'Questions posées par un étudiant au client IA, et les réponses.';
$string['privacy:metadata:ticket:userid'] = 'L\'étudiant ayant posé la question.';
$string['privacy:metadata:ticket:question'] = 'La question posée au client IA.';
$string['privacy:metadata:ticket:answer'] = 'La réponse du client IA.';
$string['privacy:metadata:llm'] = 'Données envoyées au LLM pour générer les missions et répondre aux questions.';
$string['privacy:metadata:llm:dossier'] = 'Le dossier projet (entreprise fictive, historique des sprints, technologies).';
$string['privacy:metadata:llm:question'] = 'La question de l\'étudiant transmise au LLM.';

// Réglages.
$string['settings_heading']       = 'Missions client IA';
$string['settings_intro']         = 'Ce plugin réutilise la connexion LLM globale configurée dans le plugin Correction IA (local_aifeedback). Les réglages ci-dessous n\'ajustent que la génération des missions.';
$string['setting_model']          = 'Modèle de génération (optionnel)';
$string['setting_model_desc']     = 'Modèle du catalogue du load balancer utilisé pour générer les missions, les messages et les réponses du client, et les évaluations de communication. Vide : le modèle des corrections IA. Un modèle économique suffit en général.';
$string['setting_maxsprints']     = 'Nombre maximum de sprints par projet';
$string['setting_maxsprints_desc'] = 'Plafond du nombre de sprints qu\'un même projet peut accumuler (sécurité).';

// Profils de client.
$string['persona_neutre']       = 'Neutre / coopératif';
$string['persona_exigeant']     = 'Exigeant';
$string['persona_imprecis']     = 'Imprécis / flou';
$string['persona_versatile']    = 'Change souvent d\'avis';
$string['persona_lent']         = 'Lent à répondre';
$string['persona_nontechnique'] = 'Non technique';

// Types d'événements.
$string['event_besoin'] = 'Changement de besoin';
$string['event_bug']    = 'Bug critique signalé';
$string['event_rgpd']   = 'Nouvelle réglementation (RGPD)';
$string['event_budget'] = 'Réduction de budget';

// Statuts mission / job.
$string['status_pending'] = 'En attente';
$string['status_running'] = 'En cours';
$string['status_done']    = 'Terminé';
$string['status_failed']  = 'Échec';
$string['mission_draft']     = 'Brouillon (caché)';
$string['mission_published'] = 'Publié';
$string['mission_archived']  = 'Archivé';

// Pont EFE.
$string['efe_unavailable'] = 'Le plugin EFE Notes (local_efenotes) n\'est pas installé ou pas configuré : indiquez la compétence en texte libre ; elle ne sera pas reportée vers EFE.';

// Erreurs de génération.
$string['error_maxsprints']      = 'Le nombre maximum de sprints pour ce projet est atteint.';
$string['error_llm_invalid']     = 'Le LLM n\'a pas renvoyé de mission exploitable (titre, demande ou critères manquants).';
$string['error_assign_creation'] = 'La création du devoir a échoué.';

// Formulaire de génération.
$string['form_intro'] = 'Décrivez le contexte pédagogique, choisissez les compétences à faire travailler, le niveau et les groupes. Une demande client (cahier des charges) sera générée par l\'IA pour chaque groupe, déposée en devoir caché, et corrigée automatiquement au dépôt. Relisez puis publiez depuis l\'écran « Sprints générés ».';
$string['form_target']           = 'Cible pédagogique';
$string['form_competency'] = 'Compétences évaluées (EFE)';
$string['form_competency_help'] = 'Une ou plusieurs compétences du référentiel EFE à faire travailler. Leurs libellés guident la génération (sans être nommés dans la demande client) ; leurs codes sont posés sur le devoir pour le report automatique vers EFE à la correction, et affichés en tête de sa description, comme sur les autres devoirs.';
$string['form_competency_choose'] = 'Rechercher une compétence…';
$string['form_competencylabel']  = 'Compétence à faire travailler';
$string['form_competencylabel_help'] = 'Décrivez la compétence visée (ex. « Concevoir une base de données relationnelle »). Le LLM construira un besoin métier qui l\'exerce sans la nommer. (EFE non disponible : pas de report de compétence.)';
$string['form_level']            = 'Niveau';
$string['form_complexity']       = 'Complexité';
$string['complexity_easy']       = 'Découverte';
$string['complexity_medium']     = 'Intermédiaire';
$string['complexity_hard']       = 'Avancé';
$string['form_constraints']      = 'Nombre de contraintes';
$string['form_persona']          = 'Profil du client';
$string['form_persona_help']     = 'Le caractère du client fictif. Il colore le ton des demandes (et plus tard ses réponses aux questions). Le profil est fixé à la création du projet d\'un groupe.';
$string['form_groups_heading']   = 'Groupes cibles';
$string['form_groups_help']      = 'Un projet (entreprise fictive) distinct est généré pour chaque groupe : les missions diffèrent d\'un groupe à l\'autre (individualisation anti-triche).';
$string['form_nogroups']         = 'Aucun groupe dans ce cours. Créez d\'abord des groupes (Participants → Groupes) : chaque groupe aura sa propre entreprise cliente.';
$string['form_submit']           = 'Générer les missions';
$string['error_nogroup'] = 'Sélectionnez au moins un groupe, ou saisissez-en un à créer.';
$string['error_nocompetency']    = 'Indiquez une compétence (référentiel EFE ou libellé libre).';
$string['jobs_queued']           = '{$a} génération(s) mise(s) en file. Elles seront traitées au prochain passage du cron.';

// Page de statut.
$string['status_title']          = 'Génération de missions — suivi';
$string['status_newgeneration'] = '+ Nouveau sprint';
$string['status_managemissions'] = 'Afficher les Sprints générés';
$string['status_nojobs']         = 'Aucune génération pour l\'instant.';
$string['status_col_created']    = 'Lancée le';
$string['status_col_status']     = 'Statut';
$string['status_col_result']     = 'Mission';
$string['status_col_log']        = 'Journal';

// Page de gestion / publication.
$string['manage_title'] = 'Sprints générés';
$string['manage_noprojects']     = 'Aucune mission générée pour ce cours.';
$string['manage_nogroup']        = 'Sans groupe';
$string['manage_col_sprint']     = 'Sprint';
$string['manage_col_title']      = 'Mission';
$string['manage_col_status']     = 'Statut';
$string['manage_col_actions']    = 'Actions';
$string['manage_publish']        = 'Publier';
$string['manage_hide']           = 'Masquer';
$string['manage_delete']         = 'Supprimer';
$string['manage_delete_confirm'] = 'Supprimer la mission « {$a} » ? Le devoir associé sera supprimé du cours, ainsi que les éventuelles remises et notes des étudiants. Le projet du groupe reviendra au sprint précédent (vous pourrez le régénérer). Cette action est irréversible.';
$string['manage_deleted']        = 'Mission supprimée.';
$string['manage_orphan']         = 'Devoir supprimé (orpheline)';

// Suppression d'un job sur la page de statut.
$string['status_col_actions']    = 'Actions';
$string['status_deletejob']      = 'Retirer';

// Tickets — questions au client IA.
$string['ticket_title']          = 'Questions au client';
$string['ticket_navlabel']       = 'Contacter le client';
$string['ticket_noproject']      = 'Aucun projet n\'est encore associé à votre groupe. Le client se manifestera dès qu\'une première mission aura été publiée.';
$string['ticket_chooseproject']  = 'Vous appartenez à plusieurs projets. Choisissez celui à consulter :';
$string['ticket_empty']          = 'Aucune question pour l\'instant. Posez la première au client !';
$string['ticket_pending']        = 'Le client réfléchit…';
$string['ticket_failed']         = 'Le client n\'a pas pu répondre pour le moment. Réessayez un peu plus tard.';
$string['ticket_yourquestion']   = 'Votre question au client';
$string['ticket_send']           = 'Envoyer au client';
$string['ticket_readonly']       = 'Consultation en lecture seule (enseignant).';
$string['manage_viewtickets']    = 'Questions au client ({$a})';

// Confidentialité (champs additionnels).
$string['privacy:metadata:ticket:timecreated'] = 'La date de la question.';
$string['privacy:metadata:job']         = 'Jobs de génération de missions lancés par un enseignant.';
$string['privacy:metadata:job:userid']  = 'L\'enseignant ayant lancé la génération.';
$string['privacy:metadata:job:timecreated'] = 'La date de lancement de la génération.';
$string['privacy:path:tickets']  = 'Questions au client IA';
$string['privacy:path:jobs']     = 'Générations de missions';

// Événements (le client se manifeste).
$string['error_event_noproject'] = 'Le projet ciblé par l\'événement est introuvable.';
$string['event_title']           = 'Injecter un événement client';
$string['event_intro']           = 'Le client se manifeste spontanément avec un imprévu. Une communication cohérente avec le projet sera générée pour chaque cible, en attente de votre publication.';
$string['event_noprojects']      = 'Aucun projet dans ce cours. Générez d\'abord au moins une mission.';
$string['event_type']            = 'Type d\'événement';
$string['event_target']          = 'Cible';
$string['event_target_all']      = 'Tous les groupes / projets';
$string['event_hint']            = 'Précision (optionnel)';
$string['event_hint_ph']         = 'Ex. : « la nouvelle contrainte concerne les données des mineurs »';
$string['event_submit']          = 'Générer l\'événement';
$string['status_eventjob']       = 'Événement';
$string['manage_injectevent']    = '+ Injecter un événement';
$string['manage_events']         = 'Événements client';
$string['event_published']       = 'Publié';
$string['event_pending']         = 'En attente';

// Réglage : compétence « Communiquer ».
$string['setting_commcomp']      = 'Code compétence « Communiquer » (EFE)';
$string['setting_commcomp_desc'] = 'Code EFE de la compétence de communication (ex. C01) reportée lors de l\'évaluation de la communication client. Laisser vide pour désactiver cette évaluation.';

// Évaluation de la communication client.
$string['manage_evalcomm']       = 'Évaluer la communication';
$string['comm_title']            = 'Évaluation de la communication client';
$string['comm_intro']            = 'Évalue la communication de chaque étudiant à partir des messages qu\'il a adressés au client. Relisez les niveaux proposés, corrigez-les ou écartez-les au besoin, puis envoyez-les vers EFE (compétence « Communiquer »). Un message que le client met en cause ne compte que pour son auteur.';
$string['comm_nocode']           = 'Le code de la compétence « Communiquer » n\'est pas configuré. Renseignez-le dans les réglages du plugin (Administration → Plugins locaux → Missions client IA) pour activer cette évaluation.';
$string['comm_nostudents']       = 'Aucun étudiant dans le groupe de ce projet.';
$string['comm_col_student']      = 'Étudiant';
$string['comm_col_tickets']      = 'Messages';
$string['comm_col_level']        = 'Niveau';
$string['comm_col_comment']      = 'Commentaire';
$string['comm_col_status']       = 'Statut';
$string['comm_evaluate']         = 'Évaluer la communication';
$string['comm_send']             = 'Envoyer vers EFE';
$string['comm_evaluated']        = '{$a} étudiant(s) évalué(s).';
$string['comm_sent']             = '{$a} positionnement(s) envoyé(s) vers EFE.';
$string['comm_sendfailed']       = '{$a} envoi(s) en échec (voir les logs).';
$string['comm_status_draft']     = 'À envoyer';
$string['comm_status_sent']      = 'Envoyé';
$string['comm_notickets']        = 'Aucun message exploitable pour cet étudiant.';
$string['comm_efelabel']         = 'Communication client — {$a}';
$string['colour_vert']           = 'Vert';
$string['colour_bleu']           = 'Bleu';
$string['colour_jaune']          = 'Jaune';
$string['colour_rouge']          = 'Rouge';

// Confidentialité (évaluation communication).
$string['privacy:metadata:commeval']             = 'Évaluations de la communication client d\'un étudiant (compétence transversale).';
$string['privacy:metadata:commeval:userid']      = 'L\'étudiant évalué.';
$string['privacy:metadata:commeval:colour']      = 'Le niveau (couleur) attribué.';
$string['privacy:metadata:commeval:score']       = 'Le score estimé (0-100).';
$string['privacy:metadata:commeval:comment']     = 'Le commentaire d\'évaluation.';
$string['privacy:metadata:commeval:timecreated'] = 'La date de l\'évaluation.';
$string['privacy:path:commeval'] = 'Évaluations de communication client';
$string['privacy:metadata:ticket:reaction'] = 'La réaction du client au message (recadrage / rupture).';

// Réglages : délais de réponse du client.
$string['setting_replydelays']      = 'Délais de réponse du client (par persona)';
$string['setting_replydelays_desc'] = 'Une ligne par persona, au format « code: min-max » en HEURES (ex. « lent: 12-36 »). Le client tire un délai aléatoire dans la fourchette avant de répondre. Codes : neutre, exigeant, imprecis, versatile, lent, nontechnique. Les lignes absentes/invalides retombent sur des valeurs par défaut.';
$string['setting_replyfactor']      = 'Multiplicateur global des délais';
$string['setting_replyfactor_desc'] = 'Multiplie tous les délais de réponse. 1 = réaliste (heures/jours). Mettre une petite valeur (ex. 0,01) pour TESTER rapidement, ou une grande pour étaler davantage.';

// Communication asynchrone (fil étudiant).
$string['ticket_waiting']    = 'En attente de la réponse du client (depuis {$a}).';
$string['ticket_delayhint']  = 'Le client ne répond pas immédiatement : il prend le temps de vous lire, comme un vrai client. Inutile de le relancer sans cesse.';
$string['ticket_warned']     = 'Attention : le client vous a déjà recadrés. Restez professionnels.';
$string['ticket_ended']      = 'Le client a mis fin à la collaboration et ne répond plus. Contactez votre enseignant.';
$string['reaction_warning']  = 'recadrage';
$string['reaction_ended']    = 'rupture';
$string['event_resume']      = 'Reprise';

// Manage : état de la relation client + actions.
$string['clientstatus_label']   = 'Relation client :';
$string['clientstatus_active']  = 'active';
$string['clientstatus_warned']  = 'averti ({$a})';
$string['clientstatus_ended']   = 'rompue';
$string['reply_pending']        = 'réponse en attente ({$a})';
$string['forcereply']           = 'Déclencher la réponse maintenant';
$string['forcereply_done']      = 'Réponse du client déclenchée (traitement immédiat).';
$string['resume_action']        = 'Forcer la reprise';
$string['resume_done']          = 'Le projet a été relancé.';
$string['resume_message']       = 'Bonjour, suite à l\'intervention de votre encadrant, j\'accepte de reprendre nos échanges. Restons constructifs et professionnels à l\'avenir.';

// 0.8.0 : contexte pédagogique, compétences multiples, groupes, tuteur, duplication, barème.
$string['efe_loaderror'] = 'Le référentiel EFE n\'a pas pu être chargé (serveur EFE injoignable) : indiquez la compétence en texte libre ; elle ne sera pas reportée vers EFE.';
$string['form_pedagogicalcontext'] = 'Contexte pédagogique';
$string['form_pedagogicalcontext_help'] = 'Vos attentes sur le sujet à générer : module ou matière, notions à mobiliser, contraintes pédagogiques (travail attendu, durée, livrables), choix technologiques imposés (langage, base de données, matériel…). Les choix imposés apparaissent dans la demande comme une contrainte du client, jamais comme la solution. Prérempli avec le contexte du dernier sprint du cours.';
$string['error_contexttoolong'] = 'Le contexte pédagogique ne doit pas dépasser {$a} caractères.';
$string['form_aichat_heading'] = 'Tuteur IA';
$string['form_aichat'] = 'Activer le Tuteur IA sur ce sprint';
$string['form_aichat_help'] = 'Les élèves disposent d\'un tuteur sur la page du devoir : il les guide (notions, méthode, questions) sans jamais donner la solution. Il connaît la demande client et un brief pédagogique fabriqué à partir de la grille de correction, qu\'il ne voit jamais ; ce brief ne sert qu\'une fois validé par vous. Réglages modifiables ensuite dans le devoir.';
$string['form_aichatsearch'] = 'Recherches du tuteur';
$string['form_aichatsearch_help'] = '<strong>Aucune</strong> : le tuteur répond avec ses seules connaissances.<br><strong>Recherche Web ponctuelle</strong> : il peut chercher une information récente (documentation, version d\'un logiciel…).<br><strong>Recherche de matériel</strong> : il cherche des références et lit les datasheets, pour une mission de choix de matériel.<br>Les recherches exigent la clé personnelle de chaque élève.';
$string['aichatsearch_none'] = 'Aucune';
$string['aichatsearch_web'] = 'Recherche Web ponctuelle';
$string['aichatsearch_material'] = 'Recherche de matériel';
$string['form_nogroups_create'] = 'Aucun groupe dans ce cours : créez-les ci-dessous. Chaque groupe aura sa propre entreprise cliente.';
$string['form_newgroups'] = 'Nouveaux groupes';
$string['form_newgroups_help'] = 'Un nom de groupe par ligne. « Créer ces groupes » les ajoute au cours et les coche ; vous y inscrirez les élèves ensuite (Participants → Groupes). Les noms restés ici au moment de générer sont créés eux aussi.';
$string['form_creategroups'] = 'Créer ces groupes';
$string['groups_created'] = '{$a} groupe(s) créé(s) et coché(s).';
$string['manage_duplicate'] = 'Dupliquer';
$string['manage_tutor_badge'] = 'Tuteur IA';
$string['dup_title'] = 'Dupliquer le sprint {$a->sprint} « {$a->title} »';
$string['dup_intro'] = 'Réutilisez ce sprint, rédigé pour « {$a->company} », pour d\'autres groupes. Les devoirs sont créés cachés, à relire puis publier.';
$string['dup_mode'] = 'Mode de duplication';
$string['dup_mode_help'] = '<strong>Copie à l\'identique</strong> : même demande, même corrigé, mêmes compétences, mêmes réglages du tuteur, sans appel à l\'IA. Possible seulement vers un groupe au même point : sans projet (il reprend alors l\'entreprise de ce groupe), ou qui suit la même entreprise et en est au sprint précédent.<br><strong>Adapter par l\'IA</strong> : la mission est réécrite pour l\'entreprise de chaque groupe (créée si besoin) : mêmes besoins, mêmes contraintes, même grille, mais des textes différents d\'un groupe à l\'autre. Une génération par groupe, suivie dans la page d\'état.';
$string['dup_mode_copy'] = 'Copie à l\'identique';
$string['dup_mode_adapt'] = 'Adapter par l\'IA à l\'entreprise de chaque groupe';
$string['dup_targets'] = 'Groupes cibles';
$string['dup_nogroups'] = 'Aucun autre groupe dans ce cours.';
$string['dup_reason_samegroup'] = 'groupe d\'origine';
$string['dup_reason_othercompany'] = 'autre entreprise : copie impossible, adaptation possible';
$string['dup_reason_othersprint'] = 'n\'en est pas au sprint {$a} : copie impossible, adaptation possible';
$string['dup_submit'] = 'Dupliquer';
$string['dup_error_notarget'] = 'Cochez au moins un groupe.';
$string['dup_error_ineligible'] = 'Copie à l\'identique impossible vers : {$a}. Choisissez « Adapter par l\'IA » pour ces groupes.';
$string['dup_done_copy'] = '{$a} sprint(s) copié(s) : devoirs cachés, à relire puis publier.';
$string['error_adapt_nosource'] = 'Le sprint à adapter n\'existe plus.';
$string['setting_scalename'] = 'Barème des devoirs';
$string['setting_scalename_desc'] = 'Nom du barème utilisé pour noter les devoirs générés (barème du cours, sinon du site). Il doit reprendre les 4 niveaux de la Correction IA (Maîtrise insuffisante, Maîtrise fragile, Maîtrise satisfaisante, Très bonne maîtrise) pour que la note soit posée automatiquement. Vide : note sur 100.';

// Load balancer (générations asynchrones)
$string['comm_evaluating']       = 'Évaluation lancée pour {$a} étudiant(s) : les résultats s\'affichent au fur et à mesure.';
$string['comm_status_pending']   = 'Évaluation en cours';
$string['comm_status_failed']    = 'Évaluation impossible';
$string['status_commevaljob']    = 'Évaluation de la communication';

// 0.9.2 : réaction au compte des seuls messages en cause, évaluations corrigeables,
// limites de messages, reprise après un échec, suppression d'un projet.
$string['reaction_message']      = 'message mis en cause';
$string['ticket_closed']         = 'Message clos par l\'enseignant, sans réponse du client.';
$string['ticket_pages']          = 'Les messages les plus récents sont sur la première page.';
$string['ticket_limit_pending']  = 'Vous avez déjà {$a} message(s) en attente : laissez au client le temps de répondre avant de lui écrire à nouveau.';
$string['ticket_limit_day']      = 'Vous avez envoyé {$a} messages au client en 24 heures : attendez demain pour lui écrire à nouveau, et regroupez vos questions.';
$string['setting_maxpending']    = 'Messages en attente par étudiant';
$string['setting_maxpending_desc'] = 'Nombre de messages qu\'un étudiant peut laisser sans réponse avant d\'attendre celle du client. 0 : sans limite.';
$string['setting_maxperday']     = 'Messages par étudiant et par jour';
$string['setting_maxperday_desc'] = 'Nombre de messages qu\'un étudiant peut envoyer au client d\'un même projet en 24 heures. 0 : sans limite.';
$string['manage_groupdeleted']   = 'groupe supprimé';
$string['error_groupdeleted']    = 'Le groupe de cette mission a été supprimé.';
$string['dup_reason_busy']       = 'une génération est en cours pour ce groupe : copie impossible pour l\'instant';
$string['reply_failed']          = 'La dernière réponse du client a échoué ({$a}). Les messages restent en attente : utilisez « Déclencher la réponse maintenant » pour la relancer.';
$string['forcereply_running']    = 'Une réponse du client est déjà en cours de rédaction.';
$string['forcereply_none']       = 'Aucun message n\'attend de réponse.';
$string['closepending']          = 'Clore les messages en attente';
$string['closepending_confirm']  = 'Clore les messages en attente de {$a} ? Le client n\'y répondra pas ; ils restent visibles dans le fil.';
$string['closepending_done']     = '{$a} message(s) clos.';
$string['deleteproject']         = 'Supprimer le projet';
$string['deleteproject_confirm'] = 'Supprimer le projet {$a} ? L\'entreprise, le fil de messages, les événements et les évaluations de communication seront effacés définitivement. Les devoirs restent dans le cours, avec leurs remises et leurs notes. Si le groupe existe encore, sa prochaine mission repartira d\'une nouvelle entreprise.';
$string['deleteproject_done']    = 'Projet supprimé. Ses devoirs sont toujours dans le cours.';
$string['comm_uptodate']         = 'Aucun nouveau message depuis les dernières évaluations : rien à refaire.';
$string['comm_edit']             = 'Corriger';
$string['comm_edit_title']       = 'Communication de {$a}';
$string['comm_edited']           = 'Évaluation corrigée : elle est à envoyer vers EFE.';
$string['comm_redo']             = 'Refaire';
$string['comm_discard']          = 'Écarter';
$string['comm_restore']          = 'Reprendre';
$string['comm_score']            = 'Score (0 à 100)';
$string['comm_score_range']      = 'Le score va de 0 à 100.';
$string['comm_status_discarded'] = 'Écartée (non envoyée)';
$string['comm_status_edited']    = 'corrigée';
$string['comm_outdated']         = 'Le fil a changé depuis cette évaluation.';
$string['comm_blamed']           = '{$a} message(s) mis en cause par le client : niveau plafonné';
$string['comm_blameunknown']     = 'Le client a fait un reproche à l\'équipe sans dire à qui : à vérifier dans le fil. Le niveau n\'en tient pas compte.';
$string['privacy:metadata:commeval:edited'] = 'Si l\'enseignant a corrigé l\'évaluation proposée.';
