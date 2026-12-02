<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname']         = 'Correction IA';
$string['privacy:metadata']   = 'Le plugin Correction IA transmet le texte des soumissions à un LLM externe et stocke le feedback JSON résultant.';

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

Le report EFE ne dépend pas de ce réglage : il se fait dès qu\'une note est attribuée, par l\'IA ou par vous.';
$string['autograde_proposed']   = 'Note proposée par l\'IA : {$a}. Elle n\'est pas reportée automatiquement : saisissez la note vous-même.';
$string['autograde_off']        = 'La note n\'est pas reportée automatiquement pour ce devoir : saisissez-la vous-même.';
$string['autograde_off_badge']  = 'note à saisir';
$string['verdict_by_teacher']   = 'Note attribuée par ton enseignant';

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
$string['competencies']           = 'Compétences évaluées';
$string['competencies_help']      = 'Compétences ou critères que l\'IA doit évaluer, une par ligne.';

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
$string['flag']                  = 'Signalement';

$string['nosubmissiontext']      = '(Aucun texte de soumission trouvé)';
$string['imagesubmission'] = '(Réponse fournie dans les images jointes)';
$string['pdfgeneratorbadge'] = 'Outil de génération détecté';
$string['pdfgeneratornotice'] = 'Outil de génération indiqué dans les métadonnées du PDF : {$a}. La note proposée par la correction IA est plafonnée à « Maîtrise fragile ».';
$string['pdfgradecapped'] = 'La note proposée par la correction IA a été plafonnée à « Maîtrise fragile » en raison de l’outil de génération indiqué dans les métadonnées du PDF.';
$string['unreadablepdf'] = 'Lecture PDF incomplète. La correction automatique est suspendue. Fichier(s) : {$a}.';
$string['noconfiguration']       = 'La Correction IA n\'est pas configurée pour ce devoir.';
$string['generationerror']       = 'Erreur lors de l\'appel à l\'IA. Vérifiez la connexion au service (URL, clé, modèle).';
$string['apicalldetail']         = 'Échec de l\'appel à l\'IA : {$a}';
$string['generationsuccess']     = 'Feedback IA généré avec succès.';
$string['generationpending']     = 'Génération du feedback IA en cours…';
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
$string['statusgenerated']       = 'Généré';
$string['statusfailed']          = 'Échec';
$string['nofbrow']               = 'Aucune ligne';
$string['nosubmissions']         = 'Aucune soumission validée pour ce devoir.';
$string['requeuefailed']         = 'Relancer les échecs';
$string['requeueall']            = 'Tout regénérer';
$string['requeuemissing']        = 'Générer pour les soumissions sans feedback';
$string['countgenerated']        = '{$a} généré(s)';
$string['countpending']          = '{$a} en cours';
$string['countfailed']           = '{$a} échec(s)';
