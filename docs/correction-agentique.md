# Correction agentique des gros rendus et des dépôts GitHub

Étude de faisabilité et conception, 22 décembre 2026. En service : la grille remplie par l'IA et le report de plusieurs compétences vers EFE (partie 6). Écrits et testés : la collecte GitHub et l'agent, dans [`local_projectreview`](../local/projectreview/). Ce qui diffère de la conception est en [partie 11](#ce-qui-diffère-de-la-conception).

## Sommaire

1. [Verdict](#1-verdict)
2. [Ce qui existe déjà, ce qui bloque](#2-ce-qui-existe-déjà-ce-qui-bloque)
3. [Vue d'ensemble](#3-vue-densemble)
4. [La remise et la collecte GitHub](#4-la-remise-et-la-collecte-github)
5. [Les faits calculés sans IA](#5-les-faits-calculés-sans-ia)
6. [La grille, la note Moodle et EFE](#6-la-grille-la-note-moodle-et-efe)
7. [L'agent](#7-lagent)
8. [Qwen 4, Strata et le load balancer](#8-qwen-4-strata-et-le-load-balancer)
9. [Travaux de groupe](#9-travaux-de-groupe)
10. [Sécurité, données personnelles, cadre légal](#10-sécurité-données-personnelles-cadre-légal)
11. [Phases](#11-phases)
12. [Décisions à prendre](#12-décisions-à-prendre)

---

## 1. Verdict

**C'est faisable avec l'infrastructure actuelle**, sans nouveau serveur pour la première version. Trois idées portent la conception :

- **Les faits d'abord, l'IA ensuite.** Le nombre de commits, leur régularité, la part de chaque auteur ou la présence de tests se calculent. L'IA ne sert qu'à juger ce qui demande de lire.
- **Une enquête courte par critère**, plutôt qu'un seul agent qui lit tout le dépôt. Le contexte reste petit, la note est traçable, et le temps de calcul reste acceptable même si le cache du moteur ne fonctionne pas.
- **L'IA propose, l'enseignant valide.** Chaque jugement cite un fichier et une ligne, ou un commit, et le code vérifie que la citation existe.

Le principal risque technique est la réutilisation du cache par Strata avec Qwen 4. Mesuré le 22 décembre 2026 : elle fonctionne, mais pour un seul élève à la fois par serveur (partie 8).

## 2. Ce qui existe déjà, ce qui bloque

### Réutilisable tel quel

| Besoin | Existant |
|---|---|
| Enchaîner plusieurs appels au modèle sans bloquer Moodle | [`async_handler::complete()`](../local/aifeedback/classes/async_handler.php) peut déjà renvoyer une étape suivante, que [`jobs::continue_with()`](../local/aifeedback/classes/jobs.php) soumet aussitôt |
| Envoyer des outils au modèle | `api::build_request()` accepte déjà `tools` et `tool_choice` |
| Collecter une preuve, la figer, puis la soumettre à l'IA | La vérification de VM : [`collect_vm_evidence.php`](../mod/assign/feedback/ai/classes/task/collect_vm_evidence.php) |
| Laisser un autre plugin produire le résultat d'une correction | `local_notebook\grading::owns_feedback()`, puis `complete_feedback_row()` dans [`locallib.php`](../mod/assign/feedback/ai/locallib.php) |
| Affichage, note, mode « note proposée » | `assignfeedback_ai` |
| Une couleur EFE par critère de grille, chacune vers sa compétence | `local_efenotes` (`criteria_notes()`) |
| Exécuter du code d'élève dans un conteneur isolé (plus tard) | `services/notebook` |

### À modifier

| Blocage | Où | Correction |
|---|---|---|
| Une réponse qui ne contient que des appels d'outils est rejetée (« bad response ») | [`api.php:141`](../local/aifeedback/classes/api.php) | Remonter `tool_calls` hors streaming |
| Un ZIP est lu à hauteur de 300 Ko au total, dans l'ordre de l'archive ; le reste est perdu | [`content_extractor.php:375`](../local/aifeedback/classes/content_extractor.php) | L'agent lit l'archive à la demande, sans passer par ce plafond |
| Les remises de groupe n'étaient pas prises en charge | [`locallib.php`](../mod/assign/feedback/ai/locallib.php) (`get_user_submission`) | Fait : une correction et une note par groupe (`assignfeedback_ai` 2.8.0). Restent les fiches individuelles, phase 3 |
| Le load balancer n'a aucune notion de session | `claim()` dans `src/scheduler.js` (dépôt du load balancer) | Partie 8 |
| Le load balancer compte par défaut 1 token par caractère : un contexte de 250 000 tokens n'accepte qu'environ 250 000 caractères, soit 70 000 tokens réels | Réglage `input_tokens_per_char` du modèle | Le régler vers 0,35 |

## 3. Vue d'ensemble

```
 Élève : lien GitHub, ZIP ou gros rapport
        │
        ▼
 1. REMISE      vérifie le lien, fige le commit (SHA)
        ▼
 2. COLLECTE    API GitHub → archive du code + historique, figés dans Moodle
        ▼
 3. FAITS       calculés en PHP, sans IA ──────────────► visibles par l'enseignant
        ▼
 4. ENQUÊTES    deux par critère de la grille ◄──► outils de lecture (sur l'archive figée)
        ▼
 5. ARBITRAGE   seulement si les deux avis diffèrent
        ▼
 6. SYNTHÈSE    citations vérifiées, grille remplie, commentaire rédigé
        ▼
 7. HARMONISATION  toute la classe corrigée : écarts entre copies relevés, puis revérifiés
        ▼
 8. NOTE        appliquée, ou retenue pour l'enseignant ──► carnet de notes, EFE
```

| Composant | Rôle |
|---|---|
| `assignsubmission_gitrepo` (nouveau) | Champ « dépôt GitHub » dans la remise |
| `local_projectreview` (nouveau) | Collecte, faits, grille, agent, écran de l'enseignant |
| `assignfeedback_ai` | Reçoit le résultat final, comme pour les notebooks |
| `local_aifeedback` | Appels d'outils hors streaming, identifiant de session |
| Load balancer | Affinité et réservation de place |

Les gros rapports et les ZIP utilisent le même moteur : seule la collecte change, et les faits tirés de Git sont absents.

## 4. La remise et la collecte GitHub

**À la remise**, le plugin vérifie que l'adresse est bien un dépôt `github.com`, qu'il est lisible, et enregistre le SHA du dernier commit. L'élève voit tout de suite une erreur de lien ou un dépôt privé inaccessible. La correction porte sur ce SHA : les commits ajoutés ensuite ne changent rien.

**La collecte** passe par l'API GitHub, dans une tâche en arrière-plan. Pas de `git clone` sur le serveur Moodle. Essai fait sur un dépôt public : environ 11 requêtes et quelques secondes pour l'archive du code, 100 commits, l'arborescence, les branches, les pull requests, les issues, les contributeurs et les exécutions de CI.

| Point | Conséquence |
|---|---|
| 60 requêtes par heure sans jeton, 5 000 avec ([limites](https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api)) | Un jeton est nécessaire, même pour des dépôts publics |
| Les lignes ajoutées et supprimées ne sont pas dans la liste des commits | GraphQL les donne par pages de 100 commits |
| Les dates de commit sont déclarées par le poste de l'élève, donc falsifiables | [`/activity`](https://docs.github.com/en/rest/repos/repos?apiVersion=2022-11-28#list-repository-activities) donne l'heure des push vue par GitHub. Un commit daté après son envoi prouve que l'horloge du poste était en avance : son heure est corrigée (0.2.2) |
| Un jeton « fine-grained » n'ouvre pas les dépôts où l'on est simple collaborateur ([documentation](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens)) | Dépôts privés : une organisation GitHub par promotion, et une GitHub App en lecture seule |
| [GitHub Classroom est arrêté](https://blog.github.com/changelog/2026-08-27-github-classroom-deprecated/) depuis le 28 août 2026 | Ne pas s'appuyer dessus |

## 5. Les faits calculés sans IA

Ce dossier est utile seul, avant toute IA.

| Thème | Faits |
|---|---|
| Régularité | Commits par semaine, part faite dans les 48 dernières heures, plus long arrêt, horloge du poste en avance |
| Commits | Taille médiane, commits géants, messages vagues (« update », « fix », « test »), messages en double |
| Travail avec Git | Branches, pull requests relues ou fusionnées sans relecture, réécriture d'historique, commits après l'échéance |
| Gestion de projet | Issues ouvertes et fermées, liens entre commits et issues, étiquettes, jalons |
| Répartition | Commits et lignes par auteur, fichiers touchés par chacun |
| Hygiène | README, `.gitignore`, tests, CI, dépendances ou binaires commités, mots de passe ou clés commités |
| Code | Langages, taille, part de commentaires, fichiers très longs |

**Limites à garder à l'esprit :**
- le nombre de lignes ne mesure pas le travail (code généré, bibliothèques copiées) ;
- un élève peut commiter pour un autre ;
- le travail en binôme sur un seul poste n'apparaît pas.

Ces faits orientent la discussion avec l'élève. Ils ne doivent pas devenir une note automatique par personne.

## 6. La grille, la note Moodle et EFE

### Une seule évaluation : la grille du devoir

La grille est la **grille d'évaluation native de Moodle** (« rubric »), celle que vous pouvez déjà remplir à la main. L'IA la remplit, vous la corrigez au même endroit, et tout le reste en découle :

```
                      ┌─► total calculé par Moodle ──► carnet de notes
 IA ou enseignant ──► GRILLE
                      └─► une couleur par compétence ► EFE, un seul devoir
```

Il n'y a donc pas deux évaluations qui peuvent se contredire. La note Moodle reste active, mais elle n'est qu'un total : **EFE ne la reçoit pas**.

Exemple pour un projet logiciel :

| Critère | Points | Compétence | Preuves |
|---|---|---|---|
| Utilisation de Git et GitHub : commits réguliers, ciblés, bien nommés | 20 | C08.2.1 | Faits + lecture des messages |
| Suivi des tâches et du planning | 15 | C03.1 | Issues, jalons, documents de suivi |
| Travail d'équipe : relectures, gestion des aléas | 10 | C03.3 | Pull requests, discussions |
| Code commenté et logiciel documenté | 15 | C08.2 | README, commentaires, documentation |
| Qualité et sécurité des composants | 25 | C08.3 | Lecture du code |
| Tests | 15 | C06.3 | Dossier de tests, CI |

Les critères, les niveaux et les points sont dans la grille. Les compétences sont dans la section EFE du devoir, qui propose déjà un choix par critère. `local_projectreview` n'ajoute que les preuves à chercher.

**Points des quatre niveaux : 0, 50 %, 70 % et 100 % du critère.** Avec les seuils EFE par défaut (50, 65, 80), ils donnent rouge, jaune, bleu et vert. Une grille à 0, 1, 2 et 3 points donnerait deux fois rouge, puis bleu et vert, jamais jaune.

### Ce qui est en place

Écrit, essayé puis mis en service le 22 décembre 2026.

| Plugin | Branche | Ce qui change |
|---|---|---|
| `assignfeedback_ai` 2.4.0 | `feature/ai-rubric` | L'IA donne un niveau et une remarque par critère, remplit la grille, et Moodle calcule la note. Une grille enregistrée par un enseignant n'est jamais remplacée |
| `local_efenotes` 1.9.0 | Dans son propre dépôt, privé | Toutes les compétences d'un devoir sont réunies sous **un seul devoir EFE** (`moodle_cm_<id>`). Dès qu'un critère est relié à une compétence, la note globale n'est plus envoyée |

Le serveur EFE n'a rien à changer : il regroupait déjà les notes de même devoir, une colonne par compétence. C'est le plugin Moodle qui envoyait une clé différente par critère.

Autres changements de `local_efenotes` : déplacer des points d'un critère à l'autre met EFE à jour même à total égal ; chaque compétence reçoit les points et la remarque de ses critères, puis le commentaire général ; une activité reliée seulement par critères compte comme « remontée EFE » pour `local_classhours` et dans le bloc « Compétence évaluée ».

### Comportement attendu

| Situation | Effet sur EFE |
|---|---|
| L'IA remplit la grille, note automatique | Une couleur par critère |
| L'IA propose, note manuelle | Rien, jusqu'à ce que vous enregistriez la grille |
| Vous changez un critère | Seule cette couleur est mise à jour, même si le total ne bouge pas |
| Vous forcez la note dans le carnet | Rien : les critères n'ont pas changé |
| L'IA est relancée | Les couleurs sont remplacées, sans doublon ; votre grille est conservée si vous l'avez enregistrée |
| Vous effacez l'évaluation | Les compétences passent en gris |
| Une activité déjà remontée (note globale, ou ancien envoi « un devoir par critère ») | À la prochaine notation de l'élève, les anciens reports passent en gris et les nouveaux les remplacent |
| La note est posée sans remplir la grille | Rien n'est envoyé |

Plusieurs critères peuvent viser la même compétence. EFE ne garde qu'une note par élève, compétence et devoir : ils donnent alors **une seule couleur**, au prorata de leurs points.

### Portée

Rien de cela ne dépend de l'agent. **Toutes les corrections par IA actuelles** en profitent dès qu'un devoir a une grille. `local_efenotes` appartient au dépôt de votre collègue : la pull request est à valider ensemble.

Limites : le guide d'évaluation Moodle n'est pas rempli par l'IA (mais il est bien reporté vers EFE), et l'envoi jusqu'au vrai serveur EFE n'a pas été essayé, seulement la mise en file.

## 7. L'agent

### Une enquête par critère

Chaque enquête reçoit la consigne, le critère et ses niveaux, le résumé des faits et l'arborescence. Elle dispose d'outils de lecture, puis rend une fiche : niveau proposé, justification, citations, degré de certitude.

| Outil | Rôle |
|---|---|
| `lister_fichiers(dossier)` | Arborescence avec tailles |
| `lire_fichier(chemin, début, fin)` | Extrait numéroté, plafonné |
| `chercher(texte, filtre)` | Lignes trouvées dans le code |
| `lister_commits(filtre)` | SHA, date, auteur pseudonymisé, message, taille |
| `voir_commit(sha)` | Fichiers touchés et extrait des modifications |
| `lire_ticket(numéro)` | Issue ou pull request et ses échanges |

Les outils lisent **l'archive figée**, jamais Internet. Ils répondent donc vite, ce qui compte pour le cache (partie 8), et le modèle ne peut contacter aucune adresse.

### Deux avis, puis une décision

Un même travail corrigé deux fois ne recevait pas toujours le même niveau (partie 11). Chaque critère est donc jugé par deux enquêtes qui ne se voient pas.

- **Même dossier** : le premier message est identique, le cache sert aux deux.
- **Ordre inversé** : la seconde enquête lit les niveaux du plus haut au plus bas. Sinon, le modèle penche deux fois du même côté.
- **Accord** : la fiche la mieux prouvée est retenue, sans appel de plus.
- **Désaccord** : une troisième enquête lit les deux avis et leurs preuves, vérifie dans le travail le point qui les sépare, et décide. Elle peut donner tort aux deux.

Les enquêtes d'une copie avancent sur deux lignes, une par serveur : dès qu'une ligne a rendu sa fiche, elle prend la suivante.

### Vérifier les faits

Les trois avis viennent du même modèle, qui refait souvent la même erreur de lecture. Le contrôle des preuves dit qu'un extrait existe, pas que la conclusion tirée de cet extrait est juste. D'où une phase de plus (0.3.0), après les enquêtes :

- Avec sa fiche, l'agent donne **deux à huit affirmations** : celles dont dépend le niveau ou que reprend la remarque.
- Chacune est posée **seule**, avec le code du travail, sans le critère ni le niveau : vraie, fausse ou indécidable.
- Jugée fausse, elle est posée une seconde fois. Il faut **deux réponses « fausse »** : un doute ne fait rien refaire.
- Un fait faux fait refaire l'enquête sur ce critère, avec la raison sous les yeux. La nouvelle fiche est vérifiée à son tour ; contredite elle aussi, elle laisse le critère à l'enseignant.
- **Exception** (0.5.0) : si aucun avis n'a jamais donné un autre niveau, il est gardé et le fait contesté est signalé à l'enseignant. Un critère a été laissé ouvert à tort parce qu'un décompte du programme contredisait un jugement juste sur les messages de commit.
- Le commentaire général s'appuie sur les faits confirmés, et ne reprend pas ceux qui restent contestés.

Cette phase ne trouve pas les **oublis** : elle ne vérifie que ce qui est écrit. Contre eux, il faut une grille précise (partie 11).

Sur les neuf rendus de la dernière série (336 affirmations), elle n'a trouvé aucune vraie erreur, pour un tiers du temps de calcul. Elle reste une assurance contre les fautes de lecture, comme celles des premières séries, pas un moyen d'améliorer une bonne grille. Depuis la 0.5.3, elle n'a donc lieu par défaut qu'en cas de doute : avis différents, ou certitude qui n'est pas forte. Le code de l'élève est dans un message utilisateur, entre balises, jamais dans le message système.

### Ce que l'enseignant doit voir

Quatre sortes de points ne relèvent d'aucun critère, et l'agent les passait sous silence (0.5.0). Ils ouvrent le dossier, sans changer la note et sans être lus par l'élève.

- **Trouvés par un programme** : mots de passe et clés lisibles dans le code, propos injurieux dans le code et les commits. Le mot de passe n'est jamais recopié.
- **Trouvés par l'agent**, au moment du commentaire général : danger pour les personnes ou le matériel, données exposées.
- **Issus de la vérification** : un fait resté contesté alors que le niveau est gardé.
- **Sur l'origine du travail** (0.5.3) : dépôt privé, plusieurs dépôts cités, même travail qu'un autre élève, auteur au nom inhabituel. Les deux premiers retiennent la note.

Le « signalement » reste réservé aux tentatives d'influencer la correction : il retient la note, comme un dépôt privé ou plusieurs dépôts cités.

### Demander à l'enseignant

L'agent est un harnais autour d'un modèle : il lui manquait la possibilité de poser une question. Trois notes sur trente-six ont changé d'un passage à l'autre, et les trois tenaient à un point que l'enseignant aurait réglé d'une phrase.

- **Quand** : après les premières copies, jamais avant. Lu seul, un barème flou ne donne que des questions théoriques. Avec deux avis divergents sous les yeux, le modèle a trouvé le vrai point flou dans les deux cas essayés.
- **Où** : seulement sur un critère où les deux avis ont divergé (0.5.0). Les questions nées d'une simple vérification des faits étaient théoriques.
- **Quoi** : une règle générale, avec deux à quatre réponses prêtes à être ajoutées au barème. Jamais une décision sur un élève.
- **Recommandation** : le modèle dit quel niveau chaque règle donnerait au travail en cause, et le programme place en tête celle qui confirme l'arbitrage. Sans réponse, la note ne change donc pas. Une question dont aucune règle ne le confirme est réécrite une fois, puis abandonnée.
- **Ensuite** : la réponse entre dans le dossier de toutes les enquêtes, avec priorité sur la grille. Seuls les critères concernés sont refaits, sur les copies corrigées ou en cours ; faute de réponse, seulement sur celles où l'agent avait hésité et décidé autrement.
- **Sans blocage** : passé un délai, la règle recommandée s'applique, et l'enseignant peut encore la changer. Une panne à l'écriture des questions laisse la correction continuer.
- **Discussion** : appel direct, hors de la file des corrections. L'agent n'y voit que les avis des correcteurs, pas les travaux, et le dit.

### Harmoniser la classe

Les rôles sont séparés, parce que le modèle ne sait pas tout faire aussi bien :

1. **Le modèle range** les copies par situation, d'après les constats. Il ne voit pas les niveaux : quand il devait choisir le bon, il faisait tantôt monter une copie, tantôt baisser les autres.
2. **Le code repère** les situations à plusieurs niveaux et choisit le niveau commun : le plus fréquent, le plus haut en cas d'égalité. Des notes déjà parties fixent ce niveau à elles seules.
3. **L'agent rouvre** chaque copie qui n'a pas ce niveau et répond à une seule question : ce travail est-il équivalent aux autres ? Oui, il prend leur niveau. Non, il garde le sien et donne la différence. Il ne rejuge pas le critère : quand on le lui demandait, il refaisait la même erreur.

| Choix | Raison |
|---|---|
| Attendre toutes les copies | Les notes d'une séance partent ensemble, et ne bougent plus ensuite |
| Une demande par critère où les niveaux diffèrent | Trente constats tiennent dans une demande ; un critère jugé pareil partout n'a rien à harmoniser |
| Copies déjà notées : repères seulement | Un retardataire ne change pas la note de ses camarades |
| Copies notées par l'enseignant : hors comparaison | Son avis n'est pas à revoir |
| Aucune répartition visée | Une classe entière peut avoir le même niveau |
| Si la relecture échoue | La première correction, complète, est appliquée |

### Bornes

- 5 tours visés par critère, 8 au maximum, puis conclusion forcée.
- Contexte de travail limité à 60 000 tokens, loin des 250 000 disponibles : des utilisateurs de Strata signalent des boucles et des réponses dégradées sur les contextes très longs.
- Un critère sans preuve suffisante est rendu « à vérifier par l'enseignant », sans note inventée.

### Ce que fait le code, pas le modèle

- vérifier que chaque fichier, ligne et SHA cités existent, et que l'extrait correspond ;
- remplir la grille ; Moodle calcule ensuite le total ;
- relancer une enquête interrompue à partir du dernier tour enregistré.

### Pourquoi pas un agent unique

Calcul sur une correction type, avec les vitesses publiées pour Strata 0.2.26 sur RTX 5090 (lecture 2 845 tokens/s) et une hypothèse d'écriture à 130 tokens/s. Ce sont des ordres de grandeur, à remplacer par vos mesures : la version 0.2.37 annonce des vitesses bien plus élevées.

| | Tokens lus | Durée | Contexte maximal |
|---|---|---|---|
| Agent unique, 40 tours, **sans** cache | 2 862 000 | 18,8 min | 131 000 |
| Agent unique, 40 tours, avec cache | 112 500 | 2,7 min | 131 000 |
| 6 enquêtes de 5 tours + synthèse, **sans** cache | 860 000 | 7,3 min | 47 500 |
| 6 enquêtes de 5 tours + synthèse, avec cache | 254 000 | 3,7 min | 47 500 |

L'agent unique n'est intéressant que si le cache fonctionne toujours. Les enquêtes courtes restent utilisables dans tous les cas : pour 30 projets traités à la suite, environ 3 h 40 sans cache et 1 h 50 avec.

## 8. Qwen 4, Strata et le load balancer

### Pourquoi l'affinité ne suffit pas

Envoyer une session toujours au même serveur est nécessaire. Mais l'ordonnanceur distribue les places à tour de rôle entre les élèves. Entre deux tours d'une même correction, il donnerait donc la place à un autre, et [un test publié](https://akitaonrails.com/en/2026/12/04/llm-open-source-benchmark-qwen-4-35b-the-new-champion/) montre qu'une autre conversation sur la même place efface le cache.

Il faut quatre conditions :

1. **Même serveur** pour toute la session.
2. **Place réservée** quelques secondes entre deux tours, le temps d'exécuter les outils.
3. **Historique strictement prolongé** : Strata ne reprend le cache que si la nouvelle demande commence exactement comme la précédente ([#7966](https://github.com/Niko1221/Strata/issues/7966)). On ne résume pas, on ne réordonne pas, et on renvoie les appels d'outils tels que reçus.
4. **Pas d'image dans la boucle** : une demande avec image empêche la reprise ([#8507](https://github.com/Niko1221/Strata/issues/8507), [#9003](https://github.com/Niko1221/Strata/issues/9003)). Les captures d'écran sont décrites avant, dans un appel séparé.

### Ce que donne la mesure

Mesuré le 22 décembre 2026 sur un de vos serveurs : moteur 0.1.79, RTX 5060 Ti 16 Go, 32 Go de RAM, dossiers inventés de 14 000 à 18 000 tokens, avec [`bench-cache-strata.mjs`](../tools/bench-cache-strata.mjs).

| Essai | Attente avant la réponse | Conclusion |
|---|---|---|
| Un seul élève, tour après tour | 2,5 s au lieu de 12 s environ | Le cache fonctionne |
| Raisonnement du modèle retiré de l'historique | Cache conservé | Inutile de le renvoyer |
| Deux élèves en alternance | 11,9 s : tout est relu | Le tour de rôle détruit le cache |
| Deux corrections simultanées | Jusqu'à 24 s | Une seule correction longue par serveur |
| Même dossier, autre critère | 9,7 s : relu | Voir `strata_prefix` |
| Même dossier, autre critère, avec `strata_prefix` | **1,0 s au lieu de 12,4 s** | À utiliser pour l'enquête par critère |

**Pourquoi un seul élève ?** Strata prévoit 4 emplacements de conversation en mémoire, mais il a refusé 14 fois de s'en servir (`ram_floor`) : il veut garder 7 Go de RAM libres, et il n'en restait qu'environ 1,2 Go sur 32.

`"strata_prefix": {"messages": 1}`, ajouté à la demande, garde en cache le premier message, donc le dossier. Une vérification des faits garde les deux premiers (`{"messages": 2}`) : les consignes, puis le code. Un seul préfixe est conservé : il est perdu dès qu'un autre élève passe. Le load balancer transmet déjà ce champ au moteur.

Deux pistes, non essayées : passer un serveur à 64 Go de RAM, ou une version de Strata qui range les conversations sur le SSD (`--conversation-spill-persist`, décrit dans [sa documentation](https://raw.githubusercontent.com/Niko1221/Strata/master/docs/DETAILS.md), pour une version plus récente que la vôtre).

**Conséquence : corriger un élève jusqu'au bout avant de passer au suivant**, sur un serveur réservé pendant ce temps. C'est l'objet des modifications ci-dessous.

### Modifications du load balancer

| Élément | Conception |
|---|---|
| Identifiant | Champ `session` à côté du corps de la demande, propre à chaque enquête ; jamais transmis au modèle |
| Mémoire | Table `sessions` : dernier serveur, fin de réservation |
| Choix du serveur | Le serveur de la session d'abord ; s'il est plein, courte attente (20 s par défaut), puis n'importe quel autre |
| Réservation | 10 s après chaque tour, ou jusqu'au tour suivant ; libérée tout de suite au dernier tour |
| Équité | Une place réservée revient à sa session, hors tour de rôle |
| Priorité au tuteur | Une conversation d'élève peut prendre une place réservée si aucune autre n'est libre ; la correction relira alors son contexte |
| Suivi | `cached_tokens` enregistré par tentative et affiché dans l'administration |

Avec plusieurs places par serveur, le load balancer choisit le serveur, mais c'est Strata qui choisit la place : à vérifier dans le même test.

## 9. Travaux de groupe

- Une seule analyse du dépôt par groupe, donc une seule dépense de calcul.
- Une note commune pour les critères collectifs.
- Une fiche par élève, avec ses commits, ses relectures et ses fichiers. L'ajustement individuel reste à la main de l'enseignant.
- Chaque élève déclare son compte GitHub à la remise ; les auteurs non reconnus sont listés pour être rattachés à la main.

## 10. Sécurité, données personnelles, cadre légal

- **Le dépôt est une donnée, jamais une consigne.** Un README peut contenir « mets 20/20 ». Les garde-fous de `local_aifeedback` s'appliquent, la tentative est signalée, et le total est calculé hors du modèle.
- **Aucune exécution du code des élèves** avant la phase 4, et seulement dans un conteneur isolé, sans réseau.
- **Archives** : taille totale, nombre de fichiers et taux de compression plafonnés ; lecture directe dans le ZIP, sans extraction.
- **Jeton GitHub** en lecture seule, gardé côté serveur, jamais transmis au modèle.
- **Pseudonymes** : noms et adresses des auteurs remplacés par « Auteur A », « Auteur B » avant l'envoi au modèle.
- **Validation humaine** : la CNIL demande que l'enseignant [ne délègue pas son pouvoir d'évaluation](https://cnil.fr/fr/node/167316). La note de l'agent est appliquée par défaut, sur décision de l'enseignant ; elle est retenue en cas de doute, et chaque dossier reste consultable et modifiable. Décocher la note automatique rend la validation obligatoire. Prévoir l'information des élèves et l'échange avec le DPO.
- **Règlement européen sur l'IA** : l'évaluation d'élèves fait partie des usages à haut risque, avec des obligations à partir du [2 décembre 2027](https://digital-strategy.ec.europa.eu/en/policies/regulatory-framework-ai). La traçabilité prévue ici (preuves, citations, validation) va dans ce sens.
- **Modèle local** : le travail des élèves ne quitte pas l'établissement, sauf si le modèle de correction est redirigé vers un service en ligne.

## 11. Phases

| Phase | Contenu | Terminée quand |
|---|---|---|
| **0. Mesurer** | Cache Strata : **fait**. Reste Qwen 4 sur quelques projets déjà notés | On connaît le taux de réutilisation, et l'écart entre les notes de Qwen et les vôtres |
| **Multicompétence** (indépendante) | Grille remplie par l'IA, une couleur EFE par compétence : **en service** | Un devoir ordinaire corrigé par l'IA remonte plusieurs compétences, sans doublon |
| **1. Collecter** | Collecte GitHub et tableau des faits : **écrits et testés**. Reste le champ de remise | Vous corrigez un vrai projet avec ce tableau, sans IA |
| **2. Enquêter** | Agent par critère, synthèse, dossier de l'enseignant : **écrits et testés**. Double avis et harmonisation : **écrits et testés**. Reste un essai sur une vraie classe | Une classe entière est corrigée et harmonisée |
| **3. Groupes** | Remises de groupe, fiches individuelles | Un projet d'équipe est corrigé de bout en bout |
| **4. Exécuter** | Compilation et tests en conteneur isolé | Les résultats des tests alimentent la grille |

La phase 1 est utile même si la phase 0 est décevante. La phase 2 dépend de la qualité mesurée en phase 0 et de la grille remplie par l'IA.

### Ce qui diffère de la conception

| Prévu | Fait | Conséquence |
|---|---|---|
| Champ « dépôt GitHub » dans la remise | Le lien est lu dans le texte en ligne, sinon dans les commentaires de remise des élèves | Une erreur de lien apparaît à la correction, pas à la remise |
| Commit figé à la remise | Commit figé quand la correction démarre | Un commit fait entre les deux peut être lu ; les commits postérieurs à l'échéance sont comptés dans les faits |
| Session et réservation dans le load balancer | Une copie à la fois, deux enquêtes de front, et `strata_prefix` | Les deux serveurs gardent le même dossier en cache. Seule la suite d'une enquête est relue si elle change de serveur |
| GraphQL pour les lignes modifiées | API REST, commit par commit | 100 commits détaillés au plus par projet, 10 sans jeton |

### Essais avec Qwen 4

`qwen4-35b-a3b-balanced`, sans réflexion, sur Strata en direct.

| Travail | Critères | Durée | Tokens lus | Repris du cache |
|---|---|---|---|---|
| ZIP inventé, 4 fichiers | 5 | 80 s | 40 770 | 85 % |
| Dépôt public, 197 commits, 62 pull requests | 3 | 92 s, dont 19 s de collecte | 125 559 | 85 % |

Ce qui a bien marché : la règle métier non respectée, l'injection SQL, les tests annoncés mais absents et la consigne cachée dans le README ont été trouvés ; la présentation orale a été laissée à l'enseignant.

**Le niveau choisi n'est pas stable quand la grille est ambiguë.** Sur le même critère, « Documentation absente » est sorti 3 fois sur 5 pour un README présent mais repris d'un modèle. L'agent compare maintenant le travail à chaque niveau par écrit : 1 fois sur 4 ensuite. C'est un petit échantillon ; il faut le refaire sur de vrais projets déjà notés.

**Deux avis ne suffisent pas quand le modèle comprend mal la grille.** Le même ZIP a été corrigé quatre fois avec deux avis et arbitrage, sur un seul serveur :

| Passage | Durée | Tokens lus | Points avec un avis | Points après confrontation |
|---|---|---|---|---|
| 1 | 132 s | 44 436 | 5 | 5 |
| 2 | 162 s | 57 268 | 5 | 5 |
| 3 | 152 s | 51 861 | 7 | 7 |
| 4 | 145 s | 51 199 | 7 | 7 |

Les deux avis étaient d'accord 19 fois sur 20. Le seul critère instable est « Sécurité des accès à la base » : une requête paramétrée, une autre construite avec la saisie. Les descriptions des niveaux 1 et 2 sont alors vraies toutes les deux, et les deux avis ont choisi ensemble le niveau 1 une fois, et l'arbitrage l'a choisi une autre fois. Deux avis rattrapent une erreur due au hasard, pas une erreur que le modèle fait souvent.

La cause se lit dans ses fiches : « en partie paramétrées : faux, toutes ne le sont pas ». La question rappelle donc comment choisir : partir du niveau le plus haut, et compter une description partielle comme vraie dès qu'une part du travail y répond. Une enquête par essai :

| Critère, niveau attendu | Sans la règle | Avec la règle | Avec la règle et la réflexion du modèle |
|---|---|---|---|
| Accès à la base, 2 | 1, à vérifier, 1, 2, 2, 2 | 2, 2, 2, à vérifier, 2, 2, 2, 2 | 2, 2, 2 |
| Fonctionnalités, 2 | — | 2, 2 | — |
| Tests, 1 | — | 1, 1 | — |
| Documentation, 2 | — | 2, 2 | — |

Une enquête dure 16 s environ sans réflexion, et 19 s avec. L'échantillon est petit, et la mesure du tableau précédent est antérieure à cette règle.

**Harmoniser : trois versions avant la bonne.** Quatre copies inventées, dont trois avec le même code SQL. Qwen avait donné 1, 1 et 2 à ces trois copies. Départ des essais : 2, 1, 2 et 3 pour la quatrième, meilleure.

| Ce qu'on demande au modèle | Résultat |
|---|---|
| Relever les écarts et proposer un niveau, puis rejuger la copie | L'écart est trouvé, mais la copie garde son niveau, ou les deux autres baissent |
| Réunir les copies équivalentes de niveaux différents, puis rejuger | Copie corrigée 0 fois sur 6 |
| Ranger toutes les copies par situation, sans voir les niveaux, puis rejuger | Rangement juste 9 fois sur 9, copie corrigée 1 fois sur 3 |
| Même rangement, puis « équivalent ou différent ? » | **5 sur 5** |

Contre-essai : quand on réunit exprès deux copies différentes, la relecture répond « différent » 4 fois sur 4 et cite la bonne différence.

La réflexion du modèle n'améliore pas le rangement : 3 sur 3, mais 38 s au lieu de 3 s.

**Vérifier : une affirmation à la fois.** Affirmations tirées de fiches sur de vrais travaux d'étudiants, vraies ou fausses, vérifiées à la main, trois essais chacune.

| Ce qu'on demande au modèle | Réponses justes |
|---|---|
| Une affirmation seule, avec le code | **56 sur 57** |
| Toutes les affirmations d'un travail ensemble | 55 sur 57, mais 1 sur 3 sur la plus délicate, contre 3 sur 3 seule |
| Relire la fiche entière et lister ses erreurs | Erreur délicate manquée 3 fois sur 3, et des erreurs inventées quand il manquait un fichier |

L'erreur délicate était une condition inversée (« lève une exception quand la bibliothèque est trouvée »), que deux avis et un arbitrage avaient laissée passer.

**Une grille par jalon plutôt qu'un décompte.** « Au moins la moitié des jalons » a donné 3 points puis 0 au même travail, avec le même constat : la grille ne disait pas comment compter un jalon commencé. Un critère par jalon, avec la liste des points à trouver, laisse moins de place à l'interprétation et aide à ne rien oublier.

**Écarté :** cloner les dépôts sur le serveur Moodle (Git à installer, disque, surface d'attaque) ; confier la boucle à un agent hébergé en ligne (données d'élèves, coût, alors que l'infrastructure locale existe).

## 12. Décisions à prendre

| Décision | Proposition par défaut | À trancher avant |
|---|---|---|
| Dépôts publics ou privés | Publics acceptés tout de suite ; privés par une organisation GitHub de promotion | Phase 1 |
| Note proposée ou appliquée | **Tranché** : appliquée, après harmonisation, sauf doute | — |
| Serveur réservé aux corrections longues | Non ; à revoir selon les mesures | Phase 2 |
| Report EFE par critère | Automatique dès qu'un critère est relié à une compétence | Multicompétence, avec votre collègue |

### Non vérifié à ce jour

- Le second serveur Strata : seul le premier a été mesuré.
- Le contexte déclaré et le ratio de tokens dans le catalogue de production du load balancer.
- La stabilité de la note d'un même travail avec la grille par jalon, sur assez de copies.
- L'agent sur un projet de plusieurs semaines : les essais réels portent sur un devoir de deux heures et des TP de deux semaines.
- Deux enquêtes de front sur deux vrais serveurs, et l'harmonisation d'une classe de plus de quatre copies.
- La notification de fin de séance dans l'interface de Moodle : son contenu et ses destinataires sont testés, pas son affichage.
- L'envoi des couleurs par critère jusqu'au vrai serveur EFE.
