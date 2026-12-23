<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname']         = 'Correction IA';
$string['privacy:metadata']   = 'Le plugin Correction IA transmet le texte des soumissions à un LLM externe et stocke le feedback JSON résultant. Quand la vérification de la VM de cours est activée pour un devoir, il stocke aussi, avec chaque remise, une copie figée de la preuve lue dans la VM de cours de l\'élève (commandes exécutées, connexions, services, fichiers modifiés, vérifications d\'état) et en transmet un résumé au LLM.';

$string['enabled']      = 'Correction IA';
$string['enabled_help'] = 'Si activé, le devoir est corrigé par une IA qui peut laisser des commentaires de feedback pour chaque soumission.';

$string['default']                  = 'Activé par défaut';
$string['default_help']             = 'Si activé, la Correction IA sera active pour tous les nouveaux devoirs.';
$string['sharedconfignote']         = 'Les réglages communs (load balancer IA, modèle des corrections, vision, binaires) sont gérés dans le plugin <em>Correction IA (bibliothèque partagée)</em> — voir <strong>Administration → Plugins → Plugins locaux → Correction IA (bibliothèque partagée)</strong>.';
$string['apiurl']                   = 'URL de l\'API externe';
$string['apiurl_help']              = 'Par défaut, les copies sont corrigées par le load balancer IA du lycée. Si la case est cochée et l\'URL renseignée, les copies de ce devoir sont corrigées directement par cette API compatible OpenAI Chat Completions (ex. https://api.openai.com/v1/chat/completions), sans passer par le load balancer. Renseignez alors aussi le modèle et la clé de cette API.';
$string['model']                    = 'Modèle';
$string['model_help']               = 'Sans API externe : identifiant d\'un autre modèle du catalogue du load balancer (il doit y être déclaré, voir la page « État du serveur IA »). Avec une API externe : modèle de cette API (ex. gpt-4o-mini). Sans surcharge : le modèle des corrections IA du site.';
$string['apikey']                   = 'Clé de l\'API externe';
$string['apikey_help']              = 'Clé secrète de l\'API externe, envoyée dans l\'en-tête « Authorization: Bearer … ». Ignorée sans API externe : le load balancer utilise la clé du site. La valeur est chiffrée en base.';
$string['apiurl_override']          = 'Corriger avec une API externe (hors load balancer)';
$string['model_override']           = 'Imposer un modèle';
$string['apikey_override']          = 'Renseigner la clé de l\'API externe';
$string['defaultsystemprompt']      = 'Prompt système par défaut';
$string['defaultsystemprompt_help'] = 'Utilisé quand aucun prompt n\'est défini au niveau du devoir.';
$string['pdftotextpath']            = 'Chemin du binaire pdftotext';
$string['pdftotextpath_help']       = 'Chemin absolu vers l\'exécutable pdftotext (paquet poppler-utils). Laisser vide pour une détection automatique dans /usr/bin, /usr/local/bin, etc.';

// === Report automatique de la note (1.9.0) ===
$string['autograde']            = 'Appliquer automatiquement la note proposée par l\'IA';
$string['autograde_help']       = 'Coché : l\'IA évalue la remise et sa note est reportée directement dans le carnet de notes.

Décoché : l\'IA évalue toujours la remise et rédige son feedback, mais c\'est vous qui saisissez la note. La note proposée par l\'IA vous est affichée dans l\'interface de notation, sans être reportée. L\'élève voit le feedback (points forts, points à améliorer, commentaire), mais ni le niveau ni le score proposés par l\'IA : c\'est votre note qui fait foi.

Si le devoir est noté avec une grille d\'évaluation (Notation avancée), l\'IA remplit la grille : un niveau et une remarque par critère. Coché, cette grille fait la note. Décoché, elle est pré-remplie et c\'est à vous de l\'enregistrer.

Une note ou une grille que vous avez enregistrée n\'est jamais remplacée : la correction suivante vous est seulement proposée. La note est aussi seulement proposée quand la copie contient un texte qui cherche à influencer la correction ; l\'élève ne voit alors rien avant votre validation.

Le report EFE ne dépend pas de ce réglage : il se fait dès qu\'une note est attribuée, par l\'IA ou par vous.';
$string['autograde_proposed']   = 'Note proposée par l\'IA : {$a}. Elle n\'est pas reportée automatiquement : saisissez la note vous-même.';
$string['autograde_kept']       = 'Note proposée par l\'IA : {$a}, à titre indicatif. Pour que l\'IA note elle-même cette copie, effacez d\'abord votre note, puis relancez la correction.';
$string['autograde_off']        = 'La note n\'est pas reportée automatiquement pour ce devoir : saisissez-la vous-même.';
$string['autograde_off_badge']  = 'note à saisir';
$string['commentafterdue']      = 'Commentaire de l\'IA visible seulement après la date de remise';
$string['commentafterdue_help'] = 'Décoché : l\'élève lit le commentaire de l\'IA dès que sa copie est corrigée.

Coché : la note est attribuée et affichée comme d\'habitude, mais l\'élève ne lit le commentaire (points forts, points à améliorer, niveau, compétences) qu\'une fois la date de remise passée. D\'ici là, un message lui donne cette date. C\'est utile s\'il peut encore modifier sa remise, ou si d\'autres élèves n\'ont pas encore rendu.

La date retenue est la plus tardive entre la date de remise du devoir et celle de l\'élève (dérogation ou prolongation). Sans date de remise, cette option n\'a aucun effet.

Deux textes partent avec la note et ne sont donc pas retenus :

* les niveaux et les remarques de la grille d\'évaluation, que Moodle affiche lui-même. Pour cacher les remarques, décochez leur affichage aux élèves dans les options de la grille ;
* le commentaire reporté vers EFE. Pour le retarder, cochez aussi « Reporter vers EFE seulement après la date de rendu ».';
$string['commentlater']         = 'Le commentaire de votre travail sera visible après la date de remise, à partir du : {$a}.';
$string['commentlater_teacher'] = 'L\'élève voit sa note, mais ne lira ce commentaire qu\'après la date de remise, à partir du : {$a}.';
$string['verdict_by_teacher']   = 'Note attribuée par ton enseignant';

// === Grille d'évaluation Moodle remplie par l'IA (2.4.0) ===
$string['gridcriterion']        = 'Critère';
$string['gridlevel']            = 'Niveau proposé';
$string['grid_badge']           = 'grille à valider';
$string['grid_prefilled']       = 'L\'IA a pré-rempli la grille d\'évaluation : {$a}. Relisez-la, corrigez-la si besoin, puis enregistrez pour attribuer la note. D\'ici là, l\'élève ne voit ni la grille ni la note. Moodle peut afficher que la définition de la grille a changé : n\'en tenez pas compte.';
$string['grid_held']            = 'Un PDF remis provient d\'un générateur reconnu : la note n\'est pas appliquée. L\'IA a pré-rempli la grille d\'évaluation : {$a}. Relisez-la, corrigez-la si besoin, puis enregistrez pour attribuer la note. Moodle peut afficher que la définition de la grille a changé : n\'en tenez pas compte.';
$string['grid_held_flag']       = 'Le travail contient un texte qui cherche à influencer la correction (voir le signalement) : la note n\'est pas appliquée. L\'IA a pré-rempli la grille d\'évaluation : {$a}. Relisez-la, corrigez-la si besoin, puis enregistrez pour attribuer la note. D\'ici là, l\'élève ne voit rien. Moodle peut afficher que la définition de la grille a changé : n\'en tenez pas compte.';
$string['grid_held_source']     = 'Le dépôt lu n\'est peut-être pas celui de l\'élève (voir le dossier de l\'agent) : la note n\'est pas appliquée. L\'IA a pré-rempli la grille d\'évaluation : {$a}. Relisez-la, corrigez-la si besoin, puis enregistrez pour attribuer la note.';
$string['grid_held_teacher']    = 'Vous avez déjà noté cette copie sans remplir la grille : votre note est conservée. L\'IA a pré-rempli la grille d\'évaluation : {$a}. Enregistrez-la seulement si elle doit remplacer votre note.';
$string['grid_kept']            = 'Vous avez déjà rempli la grille de cette copie : elle est conservée. Voici ce que l\'IA propose, à titre indicatif.';
$string['grid_validated']       = 'La grille a été enregistrée par un enseignant. Voici ce que l\'IA avait proposé : {$a}.';

// Agent de correction des projets (local_projectreview, 2.5.0)
$string['agentmode']            = 'Correction approfondie par l\'agent';
$string['agentmode_help']       = 'Pour les projets et les gros rendus. L\'agent lit le dépôt GitHub dont le lien se trouve dans la remise (texte en ligne ou commentaire de remise), ou l\'archive et les fichiers remis. Il enquête séparément sur chaque critère de la grille d\'évaluation du devoir, puis cite les fichiers, les lignes et les commits sur lesquels il s\'appuie.

Chaque critère est jugé deux fois, séparément. Si les deux avis diffèrent, l\'agent les confronte et tranche.

Si « Appliquer automatiquement la note proposée par l\'IA » est coché, la note est reportée sans intervention de votre part, sauf dans trois cas : un critère n\'a pas pu être jugé, le travail contient un texte qui cherche à influencer la correction, ou un PDF vient d\'un générateur reconnu. La note est alors seulement proposée, et l\'élève ne voit rien avant votre validation. Une note que vous avez saisie n\'est jamais remplacée.

Comptez plusieurs minutes par copie. Sans grille d\'évaluation, l\'agent enquête sur chaque compétence choisie dans la section « Compétences EFE » du devoir.';
$string['agentharmony']         = 'Harmoniser la classe avant d\'appliquer les notes';
$string['agentharmony_help']    = 'Coché : les notes de l\'agent attendent que toutes les copies soient rendues et corrigées. L\'agent compare alors les copies critère par critère. S\'il repère deux travaux semblables jugés différemment, il relit la copie concernée avant de décider, puis les notes sont appliquées.

Un élève qui peut encore rendre est attendu. Pour ne pas l\'attendre, utilisez le bouton « Harmoniser sans attendre » de la page de gestion des feedbacks IA. Une copie rendue plus tard sera comparée aux autres, sans changer les notes déjà appliquées.

Décoché : chaque note est appliquée dès que la copie est corrigée.';
$string['agent_harmony']        = 'Cette copie attend les autres copies de la classe, ou vos réponses aux questions de l\'agent sur le barème : ses niveaux et sa note peuvent encore changer. L\'élève ne voit rien pour l\'instant.';
$string['agent_harmony_link']   = 'Voir où en est la classe';
$string['agent_harmony_badge']  = 'attend la classe';
$string['agentnotes']           = 'Conseils à l\'agent';
$string['agentnotes_help']      = 'Facultatif. Dites où chercher et à quoi faire attention, critère par critère si besoin. Exemple : « Tests : dossier tests/, au moins un test par classe. Le dossier lib/ est fourni par l\'enseignant, ne pas l\'évaluer. »';
$string['agentreread']          = 'Relire tous les travaux et recommencer';
$string['agentreread_desc']     = 'L\'agent corrige le dépôt tel qu\'il était à la remise. Si les élèves ont continué à y travailler, faites-le relire. Les relances ci-dessus gardent la version déjà lue.';
$string['agent_awaiting']       = 'Votre travail est en cours de correction par votre enseignant.';
$string['agent_unsure']         = 'L\'agent n\'a pas pu juger {$a} point(s) faute de preuve : voyez son dossier avant de noter.';
$string['agent_flag']           = 'Le travail contient un texte qui cherche à influencer la correction : la note n\'est pas appliquée. Voyez le signalement.';
$string['agent_pdf']            = 'Un PDF remis provient d\'un générateur reconnu : la note n\'est pas appliquée.';
$string['agent_source']         = 'Le dépôt lu n\'est peut-être pas celui de l\'élève : la note n\'est pas appliquée. Voyez le dossier de l\'agent.';
$string['agent_teacher']        = 'Vous avez déjà noté cette copie : votre note est conservée.';
$string['agent_arbitrated']     = 'Les deux avis de l\'agent différaient sur {$a} critère(s). Il a tranché : relisez-les en priorité dans son dossier.';
$string['grid_incomplete']      = 'L\'agent a pré-rempli la grille d\'évaluation, sauf les critères qu\'il n\'a pas pu juger faute de preuve. Complétez-les, relisez le reste, puis enregistrez pour attribuer la note. D\'ici là, l\'élève ne voit ni la grille, ni le commentaire, ni la note.';
$string['grid_unsure']          = 'À vérifier par vous';
$string['gridmismatch']         = 'La réponse de l\'IA ne correspond pas à la grille d\'évaluation du devoir (critère manquant, ou grille modifiée pendant la correction).';
$string['gradenotsaved']        = 'Moodle a refusé la note calculée à partir de la grille d\'évaluation.';

// === Vision ===
$string['vision_heading']               = 'Vision (lecture d\'images)';
$string['vision_enabled']               = 'Activer l\'envoi d\'images au modèle';
$string['vision_enabled_help']          = 'Si activé, les images contenues dans les soumissions (PDF avec illustrations, images embarquées dans l\'éditeur en ligne, fichiers PNG/JPEG joints, etc.) sont envoyées au LLM avec le texte. Nécessite un modèle multimodal côté LM Studio.';
$string['vision_enabled_override']      = 'Remplacer le réglage Vision du site';
$string['maximagespersubmission']       = 'Nombre maximum d\'images par soumission';
$string['maximagespersubmission_help']  = 'Plafond global d\'images envoyées au LLM pour une seule soumission étudiante. Permet de contrôler la consommation de contexte et le temps de génération. Défaut : 5.';
$string['imagemindimension']            = 'Taille minimale d\'image (pixels)';
$string['imagemindimension_help']       = 'Les images extraites d\'un PDF dont la largeur OU la hauteur est inférieure à cette valeur sont ignorées (filtre les vignettes décoratives). Défaut : 200.';
$string['pdftoppmpath']                 = 'Chemin du binaire pdftoppm';
$string['pdftoppmpath_help']            = 'Chemin absolu vers l\'exécutable pdftoppm (paquet poppler-utils), utilisé pour rasteriser les pages de PDF contenant des images. Laisser vide pour détection auto.';
$string['pdfimagespath']                = 'Chemin du binaire pdfimages';
$string['pdfimagespath_help']           = 'Chemin absolu vers l\'exécutable pdfimages (paquet poppler-utils), utilisé pour détecter les pages contenant des images. Laisser vide pour détection auto.';

$string['systemprompt']           = 'Prompt système';
$string['systemprompt_help']      = 'Instructions envoyées à l\'IA en rôle « system ».';
$string['exercise']               = 'Énoncé de l\'exercice';
$string['exercise_help']          = 'Le texte de l\'exercice auquel l\'étudiant devait répondre.';
$string['expectedanswer']         = 'Corrigé attendu / barème';
$string['expectedanswer_help']    = 'Réponse de référence que l\'IA utilisera pour évaluer les copies.';

$string['nofeedback']            = 'Aucun feedback IA généré pour l\'instant.';
$string['feedbackerror']         = 'Erreur de lecture du feedback IA. Veuillez régénérer.';
$string['generate']              = 'Générer le feedback IA';
$string['regenerate']            = 'Régénérer le feedback IA';
$string['strengths']             = 'Points forts';
$string['improvements']          = 'Points à améliorer';
$string['detailedfeedback']      = 'Feedback détaillé';
$string['competency_scores']     = 'Scores par compétence';
$string['competency']            = 'Compétence';
$string['mastery_level']         = 'Niveau de maîtrise';
$string['commentary']            = 'Commentaire';
$string['score']                 = 'Score';
$string['showscore']             = 'Afficher le score /100 aux étudiants';
$string['showscore_help']        = 'Si désactivé (défaut), les étudiants ne voient que le niveau de maîtrise et le feedback, sans le score chiffré ni la barre de progression. Les enseignants voient toujours le score. Évite que les étudiants cherchent à « faire 100/100 » alors que la maîtrise est déjà acquise. La note Moodle (carnet) n\'est pas concernée.';
$string['submitdelay']           = 'Attente avant de corriger une remise encore modifiable (minutes)';
$string['submitdelay_help']      = 'Quand l\'élève peut encore modifier sa remise, la correction attend ce délai, et chaque nouvel enregistrement le fait repartir : seule la dernière version est corrigée. Une remise envoyée définitivement (bouton « Envoyer le devoir », date limite passée) est corrigée tout de suite, comme une relance par un enseignant. 0 : ne jamais attendre. Maximum : 60.';
$string['flag']                  = 'Signalement';

$string['imagesubmission'] = '(Réponse fournie dans les images jointes)';
$string['pdfgeneratorbadge'] = 'Outil de génération détecté';
$string['pdfgeneratornotice'] = 'Outil de génération indiqué dans les métadonnées du PDF : {$a}. La note proposée par la correction IA est plafonnée à « Maîtrise fragile ».';
$string['pdfgradecapped'] = 'La note proposée par la correction IA a été plafonnée à « Maîtrise fragile » en raison de l’outil de génération indiqué dans les métadonnées du PDF.';
$string['unreadablepdf'] = 'Lecture PDF incomplète. La correction automatique est suspendue. Fichier(s) : {$a}.';
$string['nothingread']           = 'Rien n\'a pu être lu dans cette remise : fichier vide, trop gros ou d\'un format non pris en charge ({$a}). La copie n\'est pas notée. Ouvrez-la et notez-la vous-même, ou demandez un PDF à l\'élève.';
$string['nothingsubmitted']      = 'Cette remise ne contient ni texte ni fichier lisible. La copie n\'est pas notée : ouvrez-la et notez-la vous-même.';
$string['unreadbadge']           = 'Fichiers non lus';
$string['unreadnotice']          = 'L\'IA n\'a pas lu une partie de la remise : {$a}. Elle en a été prévenue, mais ouvrez ces fichiers avant de vous fier à sa note.';
$string['unreadpictures']        = '{$a->file} : {$a->count} image(s) du document';
$string['unreadmore']            = '{$a->file} : {$a->count} autre(s) fichier(s)';
$string['teamnotice']            = 'Remise de groupe : l\'IA a corrigé ce travail une seule fois, et chaque membre reçoit le même commentaire et la même note. Vous pouvez modifier la note d\'un seul élève : elle sera conservée.';
$string['noconfiguration']       = 'La Correction IA n\'est pas configurée pour ce devoir.';
$string['generationerror']       = 'Erreur lors de l\'appel à l\'IA. Vérifiez la connexion au service (URL, clé, modèle).';
$string['apicalldetail']         = 'Échec de l\'appel à l\'IA : {$a}';
$string['generationsuccess']     = 'Feedback IA généré avec succès.';
$string['generationpending']     = 'Génération du feedback IA en cours…';
$string['waiting_student']       = 'Votre remise est enregistrée. Elle sera corrigée dans quelques minutes. Si vous la modifiez d\'ici là, c\'est la dernière version qui sera corrigée.';
$string['waiting_teacher']       = 'La correction commencera vers {$a} : l\'élève peut encore modifier sa remise, et seule la dernière version sera corrigée. Pour ne pas attendre, utilisez « Relancer » dans la page de gestion.';
$string['generationfailed']      = 'Échec de la génération';
$string['queued']                = 'Feedback ajouté à la file de génération.';
$string['queuedcount']           = '{$a} génération(s) ajoutée(s) à la file.';
$string['lockcontention']        = 'Un autre appel IA est en cours, retenter plus tard.';

$string['taskname']              = 'Génération différée du feedback IA';

// Page de gestion (manage.php)
$string['manage']                = 'Gérer';
$string['managepagetitle']       = 'Gestion des feedbacks IA';
$string['student']               = 'Étudiant';
$string['status']                = 'Statut';
$string['attempts']              = 'Tentatives';
$string['lasterror']             = 'Dernière erreur';
$string['lastupdate']            = 'Dernière mise à jour';
$string['actions']               = 'Actions';
$string['retry']                 = 'Relancer';
$string['statuspending']         = 'En cours';
$string['statuswaiting']         = 'Attend la version définitive';
$string['statusgenerated']       = 'Généré';
$string['statusfailed']          = 'Échec';
$string['nofbrow']               = 'Aucune ligne';
$string['nosubmissions']         = 'Aucune soumission validée pour ce devoir.';
$string['requeuefailed']         = 'Relancer les échecs';
$string['requeueall']            = 'Tout regénérer';
$string['requeue_desc']          = 'Une note ou une grille que vous avez enregistrée n\'est jamais remplacée : la nouvelle correction vous est alors seulement proposée.';
$string['failuresall']           = 'Voir les corrections IA en échec de tous mes cours';
$string['requeuemissing']        = 'Générer pour les soumissions sans feedback';
$string['countgenerated']        = '{$a} généré(s)';
$string['countpending']          = '{$a} en cours';
$string['countfailed']           = '{$a} échec(s)';

// === Vérification de la VM de cours (2.3.0, local_proxmoxvm) ===
$string['task_collectvm']        = 'Inspecter la VM de cours d\'une remise (Correction IA)';
$string['vmcheck']               = 'Vérifier la VM de cours de l\'élève';
$string['vmcheck_help']          = 'Nécessite le plugin VM Proxmox (local_proxmoxvm) et la vérification des TP activée dans le cours. À chaque remise, la VM de cours de l\'élève est inspectée par son agent invité : commandes réellement tapées (avec leur heure), sudo, paquets, connexions, services, fichiers modifiés, et les vérifications d\'état ci-dessous, exécutées en root dans la VM. Une VM éteinte est démarrée pour cela, sans être ouverte à l\'élève. L\'IA confronte le rapport à cette preuve : une étape du rapport que la VM ne confirme pas n\'est pas prouvée et pèse sur la note. La preuve est figée à la remise et réutilisée quand la correction est relancée ; « Revérifier la VM » sur la page de gestion en prend une nouvelle. Remise de groupe : la VM inspectée est celle de l\'élève qui a remis le travail. Les élèves en sont avertis sur la page du devoir.';
$string['vmcheck_courseoff']     = 'La vérification des TP n\'est pas activée dans ce cours (plugin VM Proxmox, page des VM de cours) : la VM ne sera pas inspectée et l\'IA corrige sur le rapport seul.';
$string['vmwindow']              = 'Activité lue (heures avant la remise)';
$string['vmwindow_help']         = 'Commandes et événements de la VM lus avant la remise. 0 : depuis l\'ouverture du devoir (« Autoriser la remise dès le »), ou 7 jours sans cette date. La VM de cours sert à plusieurs TP successifs : limitez la période au TP.';
$string['vmchecks']              = 'Vérifications d\'état exécutées dans la VM';
$string['vmchecks_help']         = 'Une vérification par bloc : un [libellé], la commande (cmd:), et facultativement un ou plusieurs résultats attendus (attendu:, tous doivent être vrais). Chaque commande s\'exécute en root avec bash, 15 s au plus ; préférez des commandes en lecture seule.

Résultat attendu : texte simple = la sortie le contient (casse et espaces ignorés ; « active » est aussi dans « inactive » : utilisez alors re:^active$ ou exit:0) ; re:regex = la sortie correspond ; exit:N = le code de sortie vaut N ; ! devant inverse la condition. Sans résultat attendu, la sortie est transmise à l\'IA pour information. Les lignes qui commencent par # sont des commentaires.

<pre>
[fail2ban actif]
cmd: systemctl is-active fail2ban
attendu: re:^active$

[Connexion root SSH interdite]
cmd: sshd -T | grep -i ^permitrootlogin
attendu: permitrootlogin no

[Port 443 en écoute]
cmd: ss -tlnp
attendu: re::443\b

[Pare-feu]
cmd: ufw status verbose
attendu: Status: active
attendu: !23/tcp

[Routage]
cmd: sysctl -n net.ipv4.ip_forward; ip route

[Paquet installé]
cmd: dpkg -s apache2
attendu: exit:0
</pre>
Autres idées : nft list ruleset, iptables -S, fail2ban-client status sshd, stat -c %a /etc/shadow, id etudiant, apache2ctl -S, curl -s http://localhost.';
$string['vmexpected']            = 'Commandes attendues dans l\'historique de la VM';
$string['vmexpected_help']       = 'Une par ligne : un fragment de commande (ex. « ufw enable »), ou re:regex. L\'IA et le panneau enseignant indiquent celles qui sont retrouvées dans l\'historique de la VM.';
$string['vmscript']              = 'Script d\'analyse exécuté dans la VM';
$string['vmscript_help']         = 'Script bash exécuté en root dans la VM à chaque inspection, avant les vérifications ci-dessus : 60 s et 12 000 octets au plus, 32 Ko de sortie lus. Il sert aux analyses plus fines qu\'une commande seule (boucles, conditions, plusieurs fichiers). L\'élève, root dans sa VM, peut lire ce script : gardez les valeurs attendues dans les vérifications ci-dessus (« attendu: »), qui restent dans Moodle. Fonctions disponibles :
<ul>
<li><code>ok "libellé" ["détail"]</code> : point réussi ;</li>
<li><code>ko "libellé" ["détail"]</code> : point échoué ;</li>
<li><code>info "libellé" "texte"</code> : information pour l\'IA ;</li>
<li><code>check "libellé" commande</code> : réussi si la commande renvoie 0, sa sortie devient le détail. Entre guillemets, la commande peut contenir des tubes et des &amp;&amp;.</li>
</ul>
Chaque point s\'affiche dans le panneau enseignant et compte comme une vérification pour l\'IA ; le reste de la sortie lui est transmis tel quel. Préférez des commandes en lecture seule.
<pre>
check "fail2ban actif" systemctl is-active --quiet fail2ban
check "Prison sshd" fail2ban-client status sshd

v=$(sshd -T 2&gt;/dev/null | awk \'/^permitrootlogin/ {print $2}\')
[ "$v" = "no" ] &amp;&amp; ok "Root SSH interdit" || ko "Root SSH interdit" "permitrootlogin $v"

for port in 22 80 443; do
  ss -tln | grep -q ":$port " &amp;&amp; ok "Port $port en écoute" || ko "Port $port en écoute"
done

check "UFW actif" "ufw status | grep -q \'Status: active\'"
info "Règles UFW" "$(ufw status numbered)"
echo "--- Routes ---"; ip route
</pre>';
$string['vmchecks_errors']       = 'Certains réglages de la vérification VM ne sont pas utilisables et sont ignorés :';
$string['vmbadge']               = 'VM';
$string['vmbadge_collecting']    = 'VM…';
$string['vmbadge_title']         = 'Commandes du rapport confirmées : {$a->claimed} ; vérifications réussies : {$a->checks} ; verdict IA : {$a->verdict}';
$string['vmstatus_collecting']   = 'Inspection de la VM en cours';
$string['vmstatus_ok']           = 'VM inspectée';
$string['vmstatus_busy']         = 'VM non inspectée : aucun créneau de démarrage libre';
$string['vmstatus_novm']         = 'Pas de VM de cours prête pour cet élève';
$string['vmstatus_disabled']     = 'Vérification des TP désactivée dans le cours';
$string['vmstatus_stopped']      = 'VM éteinte';
$string['vmstatus_noagent']      = 'L\'agent invité de la VM ne répond pas';
$string['vmstatus_error']        = 'Erreur pendant l\'inspection de la VM';
$string['vmstatus_timeout']      = 'Inspection de la VM non terminée à temps';
$string['vmstatus_reset']        = 'VM réinitialisée : le travail de l\'élève n\'y est plus';
$string['vmstatus_unavailable']  = 'Plugin VM Proxmox absent';
$string['vmstatus_notcollected'] = 'VM non inspectée pour cette remise';
$string['vmverdict_concordant']  = 'Conforme à la VM';
$string['vmverdict_partiel']     = 'Partiellement confirmé';
$string['vmverdict_discordant']  = 'Non conforme à la VM';
$string['vmverdict_indetermine'] = 'Indéterminé';
$string['vmverdict_pass']        = 'Réussie';
$string['vmverdict_fail']        = 'Échouée';
$string['vmverdict_info']        = 'Information';
$string['vmverdict_notrun']      = 'Non exécutée';
$string['vmpanel']               = 'Vérification de la VM de cours';
$string['vmpanel_collected']     = 'inspectée le {$a}';
$string['vmpanel_window']        = 'activité du {$a->from} au {$a->to}';
$string['vmpanel_woke']          = 'VM démarrée pour l\'inspection';
$string['vmpanel_fulltrace']     = 'Inspection complète';
$string['vmpanel_notproven']     = 'Non prouvé ou contredit :';
$string['vmpanel_notanalysed']   = 'La confrontation avec le rapport se fait à la prochaine correction.';
$string['vmpanel_foreignhosts']  = 'Invites d\'une autre machine dans le rapport : {$a}';
$string['vmpanel_foreignusers']  = 'Comptes des invites absents de la VM : {$a}';
$string['vmpanel_ipmissing']     = 'L\'adresse de la VM ({$a}) n\'apparaît pas dans le rapport.';
$string['vmpanel_activity']      = 'Activité : {$a->commands} commande(s) horodatée(s) du {$a->first} au {$a->last} ({$a->days} jour(s)), {$a->untimed} ligne(s) d\'historique non horodatée(s).';
$string['vmpanel_noactivity']    = 'Activité : aucune commande horodatée dans la période ({$a} ligne(s) d\'historique non horodatée(s)).';
$string['vmpanel_checks']        = 'Vérifications d\'état : {$a->pass}/{$a->graded} réussie(s)';
$string['vmpanel_script']        = 'Script d\'analyse : {$a->pass}/{$a->graded} point(s) réussi(s)';
$string['vmpanel_scriptoutput']  = 'Sortie du script';
$string['vmpanel_check']         = 'Vérification';
$string['vmpanel_expected']      = 'Attendu';
$string['vmpanel_result']        = 'Résultat';
$string['vmpanel_output']        = 'Sortie';
$string['vmpanel_claimed']       = 'Commandes citées dans le rapport : {$a->found}/{$a->total} retrouvées dans la VM';
$string['vmpanel_claimed_none']  = 'Aucune commande reconnue dans le rapport.';
$string['vmpanel_expectedhist']  = 'Attendues dans l\'historique : {$a->found}/{$a->total} retrouvées';
$string['vmpanel_timeline']      = 'Chronologie de la VM ({$a} événements)';
$string['vmflag_tptrace_missing']   = 'Kit de traçabilité absent de la VM';
$string['vmflag_journal_volatile']  = 'Journal système non persistant';
$string['vmflag_no_journalctl']     = 'Pas de journal systemd';
$string['vmflag_history_devnull']   = 'Historique du shell envoyé vers /dev/null pour';
$string['vmflag_history_disabled']  = 'Historique du shell désactivé dans';
$string['vmflag_files_truncated']   = 'Liste des fichiers modifiés tronquée';
$string['vmflag_output_truncated']  = 'Sortie de l\'inspection tronquée';
$string['vmflag_vm_restored']       = 'VM réinitialisée ou recréée : rien n\'est connu avant le';
$string['vmmatch_exact']         = 'retrouvée';
$string['vmmatch_similar']       = 'commande proche retrouvée';
$string['vmmatch_untimed']       = 'seulement dans l\'historique non horodaté';
$string['vmmatch_none']          = 'absente de la VM';
$string['vmmatch_unknown']       = 'non comparée';
$string['vmcolumn']              = 'VM de cours';
$string['vmrecheck']             = 'Revérifier la VM';
$string['vmrecheckall']          = 'Revérifier toutes les VM';
$string['vmrecheck_desc']        = 'Les autres actions réutilisent la preuve VM figée à la remise. « Revérifier la VM » inspecte la VM maintenant (son état actuel), puis relance la correction.';
$string['vmstudentnotice']       = 'Pour ce devoir, les commandes que tu exécutes sur ta VM de cours sont enregistrées, et l\'état de la VM est vérifié lors de la correction (elle peut être démarrée automatiquement pour cela).';
