# Correction IA pour Moodle

**Recherche dans les cours pour le Tuteur IA (alpha)** : plugin optionnel `local_courserag`,
service RAG local avec recherche hybride E5/BM25, synchronisation et contrôle des droits Moodle.
Voir le [guide d'installation et de réception](services/courserag/README.md) et le
[bilan des vérifications](services/courserag/VALIDATION.md). Désactivée par défaut. Le tuteur suit
les dérogations de date des leçons ; un document illisible est signalé en échec au lieu d'être
renvoyé sans fin.

**Notebooks Python locaux (alpha)** : nouveaux plugins `local_notebook` et
`assignsubmission_notebook`, services JupyterHub/correction sur deux VM, remise immuable,
note tests + IA, génération enseignante et outils MCP. Voir le
[guide de déploiement et de réception](services/notebook/README.md). Un test ne compte que si
Python confirme son exécution. Un notebook soumis aux heures de cours se ferme à la fin de la
séance. L'espace d'une copie remise est libéré après 7 jours (réglable).

Écosystème de plugins Moodle pour la **correction automatique par IA** (serveurs IA
du lycée derrière un **load balancer d'inférence**, ou API compatible OpenAI). Les devoirs et les questions de composition
sont notés et commentés automatiquement par un modèle de langage, avec un feedback
structuré (note, niveau de maîtrise, points forts, points à améliorer, évaluation par
compétences).

> **Statut :** alpha. Développé et testé pour un usage en BTS Informatique / CIEL.

---

## Sommaire

- [Architecture](#architecture)
- [Plugins](#plugins)
- [Prérequis](#prérequis)
- [Installation](#installation)
- [Configuration](#configuration)
- [Fonctionnement](#fonctionnement)
- [Support de la vision (images)](#support-de-la-vision-images)
- [Surcharges par devoir / par question](#surcharges-par-devoir--par-question)
- [Tuteur IA — quota des élèves](#tuteur-ia--quota-des-élèves)
- [Tuteur IA — fichiers joints](#tuteur-ia--fichiers-joints)
- [Tuteur IA — recherche Web](#tuteur-ia--recherche-web)
  (dont [mode « Recherche de matériel »](#mode--recherche-de-matériel-))
- [MoodleSearch — moteur de recherche Web sans IA](#moodlesearch--moteur-de-recherche-web-sans-ia)
- [Missions IA — un client joué par l'IA](#missions-ia--un-client-joué-par-lia)
- [Heures de cours — activités accessibles seulement en classe](#heures-de-cours--activités-accessibles-seulement-en-classe)
- [Activités surveillées — ouvertes par l'enseignant, en classe](#activités-surveillées--ouvertes-par-lenseignant-en-classe)
- [Contrôle des tentatives — hors créneau et tentatives suspectes](#contrôle-des-tentatives--hors-créneau-et-tentatives-suspectes)
- [Vérification VM — confronter le rapport de TP à la VM de cours](#vérification-vm--confronter-le-rapport-de-tp-à-la-vm-de-cours)
- [Agent de correction — gros travaux et dépôts GitHub](#agent-de-correction--gros-travaux-et-dépôts-github)
- [Pont IA — Claude Code et Codex lisent Moodle](#pont-ia--claude-code-et-codex-lisent-moodle)
- [Structure du dépôt](#structure-du-dépôt)
- [Feuille de route](#feuille-de-route)

---

## Architecture

Toute l'infrastructure partagée (appel des modèles, file de jobs, chiffrement des
clés, calcul de note) vit dans la bibliothèque `local_aifeedback` ; les plugins
« consommateurs » (feedback de devoir, types de question, tuteur, générateur de
tests, missions) n'implémentent qu'une interface et délèguent.

La **répartition de la charge entre serveurs IA n'est plus faite par Moodle** : elle
est confiée au **load balancer d'inférence** (dépôt `loadbalancer-ai-inference-server`),
qui met les demandes en file, les répartit entre les serveurs IA et applique ses
quotas. Moodle lui parle de deux façons :

```
                       ┌──────────────────────────────────────────┐
  traitements de fond  │            local_aifeedback               │
  (corrections, quiz,  │  • jobs / task\run_job : prépare la       │      POST /v1/jobs
   missions,           │    demande, la SOUMET et rend la main ────┼────▶ (callbackURL,
   modération…)        │  • callback.php : résultat signé (HMAC),  │◀──── Idempotency-Key)
                       │    appliqué aussitôt (note, feedback…)    │   callback signé
                       │  • task\reconcile_jobs : filet de         │
                       │    sécurité si un callback se perd ───────┼────▶ GET /v1/jobs/{id}
                       │  • api::stream() ─────────────────────────┼────▶ POST /v1/chat/completions
  tuteur IA (chat) ────┤    X-Job-ID, attente, fragments           │      (stream:true)
                       └────────────┬─────────────────────────────┘
                     implémente     │  async_handler (build_request / complete / fail)
     ┌──────────────────┬──────────┴──────┬──────────────────┬──────────────────┐
 assignfeedback_ai  qtype_aiessay /   local_aichat       local_aiquizgen    local_aimissions
 (feedback devoir)  aishortanswer     (modération,       (une étape par     (missions, client,
                    (quiz_grader)      brief)             type de question)  évaluations)
```

**Principes clés :**

- **Aucun cron n'attend une génération.** Une tâche ad-hoc prépare la demande (lecture
  de la copie, prompts), la soumet au load balancer comme **job asynchrone** et rend la
  main. Le résultat revient par un **callback signé** (`/local/aifeedback/callback.php`)
  et il est appliqué tout de suite. Le suivi vit dans `{local_aifeedback_job}`.
- **Robuste aux pertes** : soumission idempotente (`Idempotency-Key`), callback
  idempotent, et tâche de **réconciliation** toutes les 5 minutes qui interroge le load
  balancer pour les jobs sans nouvelles (callback perdu, Moodle injoignable, secret
  erroné), termine les traitements interrompus et remet en file les travaux orphelins.
- **Surcharge cloud** : une activité configurée avec sa propre URL d'API (OpenAI,
  Mistral…) est corrigée **directement** par cette API, hors load balancer.
- **Une génération commencée n'est jamais interrompue** au load balancer (il garderait la
  place du serveur IA bloquée) : seules les demandes encore en file sont annulées ; un
  « Arrêter » du tuteur pendant la réponse lit la fin sans l'afficher.
- **Sortie LLM contrainte par JSON Schema strict** : le modèle est forcé de renvoyer
  une structure exploitable (niveau, score, points forts, etc.).
- **Notation** : le LLM renvoie un score 0–100, converti en note sur le barème de
  l'item via `note = arrondi_au_quart_supérieur(score / 100 × note_max)`.
- **Découplage résultat / application de note** : le résultat du LLM est persisté
  *avant* d'appliquer la note. Si l'application de note échoue, seule celle-ci est
  rejouée — le modèle n'est jamais rappelé inutilement.

### Niveaux de maîtrise

Le feedback s'articule autour de 4 niveaux :

| Niveau | Plage de score indicative |
|---|---|
| Maîtrise insuffisante | 0–24 |
| Maîtrise fragile | 25–49 |
| Maîtrise satisfaisante | 50–79 |
| Très bonne maîtrise | 80–100 |

---

## Plugins

| Plugin | Type | Rôle |
|---|---|---|
| **`local_aifeedback`** | `local` | Bibliothèque partagée : appel API, file d'attente, chiffrement, réglages globaux. **À installer en premier.** |
| **`assignfeedback_ai`** | `assignfeedback` | Génère automatiquement un feedback IA à la remise d'un devoir (`mod_assign`). |
| **`qtype_aiessay`** | `qtype` | Type de question « composition » corrigé automatiquement par le LLM dans un quiz (`mod_quiz`). |
| **`local_projectreview`** | `local` | Facultatif. [Agent de correction](#agent-de-correction--gros-travaux-et-dépôts-github) des projets GitHub et des gros rendus. |

---

## Prérequis

- **Moodle 4.2+** (`requires = 2023042400`). Testé jusqu'à **Moodle 5.2**.
- **Le cron Moodle doit tourner** (soumission des jobs, réconciliation).
- Le **load balancer d'inférence** (`loadbalancer-ai-inference-server`), avec des serveurs
  IA compatibles OpenAI (LM Studio, vLLM…) et des modèles supportant le **JSON Schema /
  structured output** (et la **vision** si vous activez l'envoi d'images).
- Le load balancer doit pouvoir **joindre Moodle** en HTTP(S) pour les callbacks (sinon
  les résultats arrivent quand même, par la réconciliation, avec quelques minutes de
  retard).
- **Optionnel (vision sur PDF)** : [`poppler-utils`](https://poppler.freedesktop.org/)
  côté serveur (`pdftotext`, `pdftoppm`, `pdfimages`) pour extraire texte et images des PDF.

---

## Installation

L'ordre est important : `local_aifeedback` doit être présent avant les deux autres
(dépendance déclarée).

1. Copiez chaque plugin à son emplacement Moodle :

   | Source dans ce dépôt | Destination Moodle |
   |---|---|
   | `local/aifeedback/` | `local/aifeedback/` |
   | `mod/assign/feedback/ai/` | `mod/assign/feedback/ai/` |
   | `question/type/aiessay/` | `question/type/aiessay/` |

2. Connectez-vous en administrateur et suivez **Administration du site → Notifications**
   pour déclencher l'installation/mise à jour de la base de données.

3. Configurez la bibliothèque (voir ci-dessous).

> **Déploiement par ZIP :** Moodle n'accepte qu'un plugin par archive. Installez
> `local_aifeedback` en premier, puis les deux autres. (Les `*.zip` de build sont
> ignorés par `.gitignore`.)

---

## Configuration

Tous les réglages globaux sont centralisés dans
**Administration du site → Plugins → Plugins locaux → Correction IA**
(`local_aifeedback`) :

### Serveur IA (load balancer)

Dans l'**administration du load balancer** :

1. Déclarer les modèles (identifiant exact, contexte, sortie maximale, vision) et les
   serveurs IA (workers).
2. Créer une **application « Moodle »** avec l'URL de base de callback
   `https://<votre-moodle>/local/aifeedback/` (préfixe dédié), et **conserver son secret
   de callback** (affiché une seule fois).
3. Créer une **clé d'API** pour cette application, autorisée en modes `async`, `stream`
   et `sync`. Garder « identifiant utilisateur requis » : Moodle envoie toujours
   `X-End-User-ID` (`moodle-<id>` : l'élève pour les corrections ordinaires, le tuteur et la
   modération ; l'enseignant pour les tests et missions ; `moodle-system` pour le
   brief et l'agent de correction). Les quotas par utilisateur du load balancer s'appliquent donc aussi aux
   corrections d'un élève.

Dans Moodle (**Correction IA**) :

- **`lb_url`** — adresse de base du load balancer (sans `/v1`).
- **`lb_apikey`** — clé d'API de l'application, **stockée chiffrée**.
- **`lb_callbacksecret`** — secret de signature des callbacks, **stocké chiffré**.
- **`lb_callbackurl`** — facultatif : URL de callback si le load balancer joint Moodle
  par une autre adresse que `wwwroot` (réseau interne).
- **`model_feedback`** — **modèle des corrections IA** (liste issue du catalogue du load
  balancer ; champ libre si le catalogue est injoignable). C'est aussi le modèle de
  repli des autres plugins.
- **`defaultsystemprompt`** — prompt système par défaut (un prompt pédagogique est
  fourni si laissé vide).
- **`reasoning_budget`** — tokens ajoutés au maximum de chaque appel pour les **modèles
  à raisonnement** (Qwen3, gpt-oss, DeepSeek-R1…), dont la réflexion est décomptée du
  même budget que la réponse (défaut 0 ; conseillé 4096 à 8192 avec un tel modèle). Le
  total est plafonné à la sortie maximale déclarée pour le modèle dans le load
  balancer. La réflexion, qu'elle arrive à part (`reasoning_content` / `reasoning`) ou
  dans le texte (`<think>…</think>`), n'est jamais montrée ni enregistrée.

**Modèles par plugin** (vide = modèle des corrections) : `local_aichat/model_tutor`
(**modèle du tuteur IA**), `local_aichat/model_moderation` (modération et brief),
`local_aiquizgen/model` (génération de tests), `local_aimissions/model` (missions).

La page **État du serveur IA** (`/local/aifeedback/servers.php`) affiche ce que le load
balancer expose par son API — santé, capacité et occupation par modèle, catalogue (avec
alerte si un modèle configuré dans Moodle en est absent), consommation et quotas — ainsi
que les jobs Moodle en cours et les dernières erreurs. Le détail par serveur IA se
consulte dans l'administration du load balancer.

La page **Corrections IA en échec** (`/local/aifeedback/failures.php`) rassemble, pour les
devoirs et les questions de test, les corrections en échec et celles qui attendent depuis
plus d'une heure, avec leur cause et une relance groupée. Chacun n'y voit que les activités
qu'il peut noter (droit `mod/quiz:grade`, ou `mod/assign:grade` avec
`assignfeedback/ai:generate`) et les élèves de ses groupes. On y accède :
- depuis le menu d'un cours, quand il contient des corrections à relancer ;
- depuis la page de gestion de la correction IA d'un devoir ;
- dans *Administration du site → Rapports*.

Les travaux qu'un enseignant a déjà notés sont signalés et ne sont pas cochés d'office. Une
alerte s'affiche si plus aucun serveur IA ne sert le modèle des corrections. Un nouveau type
de correction y apparaît dès que son `job_handler` implémente `stuck_source`.

### Vision
- **`vision_enabled`** — autoriser l'envoi d'images au modèle.
- **`maximagespersubmission`** — nombre max d'images par remise (défaut 5).
- **`imagemindimension`** — dimension minimale (px) pour retenir une image (filtre les
  pictos/icônes ; défaut 200).

### Binaires externes (Poppler et Tesseract)
- **`pdftotextpath`**, **`pdftoppmpath`**, **`pdfimagespath`**, **`pdfinfopath`** — exécutables de `poppler-utils`.
  Laisser vide pour autodétection (`command -v`).
- **`tesseractpath`** — chemin de Tesseract OCR, détecté automatiquement par défaut.
  Sur Debian ou Ubuntu, installer `poppler-utils tesseract-ocr tesseract-ocr-fra tesseract-ocr-eng`
  sur le serveur qui exécute le cron Moodle.

### Quiz / questions
- **`max_attempts_to_grade`** — nombre maximal de tentatives notées par l'IA pour une
  même question/utilisateur (défaut 0 : pas de limite). À régler si vos tests
  d'entraînement ont des tentatives illimitées ; au-delà, la question reste à noter à la
  main.

---

## Fonctionnement

### Devoir (`assignfeedback_ai`)

1. L'étudiant remet son devoir → l'événement `assessable_submitted` est capté.
2. Un job est mis en file ; une tâche ad-hoc extrait le texte en ligne, les PDF et (si
   activé) les images, puis soumet la demande au load balancer.
   Pour un PDF sans couche texte, elle tente un OCR local en français et en anglais sur
   au plus 20 pages par soumission. Vision prend le relais pour les pages insuffisamment
   reconnues, dans le budget d’images configuré. Si une page reste illisible, le devoir
   signale le fichier et suspend la correction automatique.
   Formats lus : PDF, Word (.docx, texte seulement), texte et code, ZIP de ces formats,
   images si la vision est activée. Un autre fichier est nommé à l'IA et à l'enseignant.
   Si rien n'est lisible, la copie est en échec et n'est pas notée.
   La grille enseignant affiche les générateurs reconnus dans les métadonnées, dont
   ReportLab. Une copie signalée reçoit au maximum « Maîtrise fragile » (49/100) dans
   la correction IA. Les résultats déjà dans la bande « Maîtrise fragile » ou
   « Maîtrise insuffisante » conservent leur score.
   Avec la [vérification VM](#vérification-vm--confronter-le-rapport-de-tp-à-la-vm-de-cours),
   la VM de cours de l'élève est d'abord inspectée, et le rapport est confronté à ce qu'elle contient.
3. Le load balancer génère le feedback quand un serveur IA est libre et le renvoie par
   callback.
4. Le feedback structuré est enregistré et **publié automatiquement** à l'étudiant ;
   la note est appliquée selon le barème/échelle du devoir. Une copie remise à nouveau
   remplace la correction encore en file ; un résultat qui porte sur une version
   antérieure est ignoré.

**Remise encore modifiable** : elle attend 3 minutes avant d'être corrigée (réglage du site,
0 pour ne pas attendre), et chaque enregistrement fait repartir l'attente. Une remise envoyée
définitivement, verrouillée ou dont la date limite est passée est corrigée tout de suite,
comme une relance par l'enseignant.

**Commentaire de l'IA visible seulement après la date de remise** (par devoir, décoché par
défaut) : la note est affichée tout de suite, le commentaire à partir de la date de remise,
dérogation ou prolongation comprise. Les niveaux et remarques de la grille et le report EFE
ont leurs propres réglages.

**Remise de groupe** : une seule correction pour le groupe ; chaque membre reçoit le même
commentaire et la même note. La note d'un élève que vous modifiez est conservée. La VM
inspectée est celle de l'élève qui a remis.

#### Note appliquée automatiquement, ou saisie par l'enseignant

Chaque devoir porte la case **« Appliquer automatiquement la note proposée par
l'IA »** (section Feedback IA), **cochée par défaut** : c'est le fonctionnement décrit
ci-dessus.

Décochée, l'IA évalue toujours la remise et rédige son feedback, mais **la note n'est
pas reportée** : c'est l'enseignant qui la saisit.

- **Enseignant** : il voit le feedback complet, niveau et score compris, et un encart
  « Note proposée par l'IA : 14,4 / 20 » (ou l'échelon du barème) pour s'en servir. La
  grille de notation marque ces copies d'un badge « note à saisir ».
- **Élève** : il voit le feedback formatif (points forts, points à améliorer,
  commentaire détaillé, commentaire par compétence), mais **ni le niveau global, ni le
  score, ni les niveaux par compétence** proposés par l'IA. C'est la note de
  l'enseignant qui fait foi, et un niveau affiché par l'IA pourrait la contredire.

Dans les deux cas, **une note saisie par un enseignant n'est jamais remplacée**, ni par un
premier résultat ni par « Tout regénérer » : l'IA propose la sienne à côté. Pour qu'elle
note de nouveau, effacez la note, puis relancez la correction. Une copie qui cherche à
influencer la correction n'est pas notée, et l'élève ne voit rien avant votre validation.

Le **report EFE** ne dépend pas de cette case : il suit l'attribution de la note,
qu'elle vienne de l'IA ou de l'enseignant.

#### Devoir noté avec une grille d'évaluation

Quand le devoir utilise une **grille d'évaluation** Moodle (« rubric ») prête à l'emploi,
l'IA choisit un niveau et rédige une remarque **pour chaque critère**. Moodle calcule la
note à partir de la grille ; l'IA ne donne plus de score global.

| Situation | Résultat |
|---|---|
| Case cochée | La grille est remplie et la note attribuée |
| Case décochée | La grille est pré-remplie dans le formulaire de notation ; l'élève ne voit ni la grille ni la note avant l'enregistrement par l'enseignant |
| PDF signalé comme produit par un générateur | Grille pré-remplie seulement, même si la case est cochée |
| Copie signalée, ou déjà notée sans la grille | Grille pré-remplie seulement |
| Grille déjà enregistrée par un enseignant | Elle est conservée ; la proposition de l'IA s'affiche à côté |
| Critère manquant ou niveau inconnu dans la réponse de l'IA | Réponse refusée, correction relancée |

Sur une grille pré-remplie, Moodle peut afficher « la définition de la grille a été
modifiée » : ce message est sans objet ici, l'encart de l'IA le précise. Le **guide
d'évaluation** (« marking guide ») n'est pas pris en charge : l'IA donne alors une note
globale, comme sans grille.

L'option suit le devoir à la duplication, la sauvegarde et la restauration. Les devoirs
existants, et ceux créés par les Missions IA, restent en mode automatique.

### Question de composition (`qtype_aiessay`)

1. L'enseignant crée une question « Composition (correction IA) » dans la banque de
   questions et l'ajoute à un quiz. Elle force le comportement **`manualgraded`**
   (la note arrive *a posteriori*, comme une notation manuelle).
2. À la soumission de la tentative (`\mod_quiz\event\attempt_submitted`), une ligne
   `pending` est créée dans `qtype_aiessay_grading` et un job est mis en file.
3. La demande part au load balancer ; à son retour : calcul de la note →
   `manual_grade()` sur la tentative → recalcul de la note du quiz et **propagation au
   carnet de notes** (via `\mod_quiz\grade_calculator`).
4. À la relecture de la tentative, l'étudiant voit une **carte de feedback** complète
   (niveau, points forts/faibles, tableau par compétences). Le score n'y figure que si les
   options de relecture du test montrent les points.

L'IA ne lit que le texte saisi : la question ne propose ni pièce jointe ni limite de mots. Une
réponse laissée vide n'est pas envoyée.

> Tant que le job n'est pas traité, l'étudiant voit un message « feedback en cours de
> génération ». En cas d'échec après plusieurs tentatives, la copie reste en
> « à noter manuellement » côté enseignant.

Pour refaire la correction d'un test déjà rendu (correctif, corrigé ou prompt modifié,
serveur IA en panne), le menu du test propose **« Relancer la correction IA »**
(`local/aifeedback/regrade.php`, droit `mod/quiz:grade`) : on choisit les questions,
puis toutes les copies ou seulement les corrections en échec. Les notes posées à la main
sont conservées, sauf si vous cochez « remplacer aussi ».

---

## Support de la vision (images)

Lorsque `vision_enabled` est actif et que le modèle est multimodal, les images sont
transmises au LLM en blocs `image_url` (base64) aux côtés du texte :

- **Images jointes** directement à la remise.
- **Images extraites des PDF** et des **archives ZIP**.
- **Images intégrées** dans les PDF.

Des garde-fous limitent le coût : nombre maximal d'images par remise, dimension
minimale pour écarter les pictogrammes.

---

## Surcharges par devoir / par question

Chaque devoir et chaque question peut **surcharger** la configuration globale via des
cases à cocher dédiées :

- **API externe** (URL) : l'activité est corrigée **directement** par cette API
  compatible OpenAI (ex. OpenAI, Mistral), **hors load balancer**, depuis la tâche de
  fond. Renseigner alors aussi son modèle et sa clé.
- **Modèle** : sans API externe, un **autre modèle du catalogue du load balancer** (il
  doit y être déclaré ; la page « État du serveur IA » signale un modèle absent) ; avec
  une API externe, le modèle de cette API.
- **Clé API** (stockée chiffrée par item) : n'a de sens qu'avec une API externe.
- Activation de la vision.

La clé API propre à une **question** ne la suit pas : la duplication d'un test, la
sauvegarde/restauration, l'import ou la copie de cours et l'export XML reprennent tous
ses autres réglages (prompt, corrigé, compétences, URL, modèle…), mais pas la clé,
chiffrée avec la clé du site. Si la question utilise une API externe, ressaisissez sa clé
dans la copie : la clé du site n'est jamais envoyée à une adresse externe, et la correction
échouerait. Celle d'un **devoir** suit ses sauvegardes, toujours chiffrée : elle ne se lit que
sur le site d'origine, où un enseignant qui restaure le cours peut la voir.

---

## Tuteur IA — consigne transmise ou non

La case **« Transmettre la consigne au tuteur »** de la section Tuteur IA d'une activité
ajoute la description et les « Instructions de l'activité » au contexte du tuteur. Elle est
**décochée par défaut** : avec la consigne, le modèle peut juger la réponse de l'élève et
lui confirmer qu'elle est juste. Sans elle, le tuteur s'appuie sur le titre, les
compétences, le brief pédagogique et ce que l'élève lui explique.

- Le défaut vient du réglage du site *Transmettre la consigne au tuteur, par défaut*
  (décoché), appliqué dans le formulaire de l'activité.
- **Missions IA** : la case est **cochée** sur les devoirs qu'il crée. Leur consigne est
  la demande du client ; sans elle, le tuteur ne sait pas ce que l'équipe doit livrer. Un
  choix fait ensuite sur le devoir n'est plus écrasé par Missions.
- La mise à jour 0.5.8 a décoché la case sur les activités existantes, sauf les devoirs
  créés par Missions IA : la recocher là où la consigne est utile au tuteur et ne contient
  aucun élément de réponse.

---

## Tuteur IA — duplication, sauvegarde, réinitialisation

La section « Tuteur IA » d'un devoir suit l'activité :

- **Duplication**, **importation** (« Réutilisation de cours »), **copie de cours**,
  **sauvegarde et restauration** : tous les réglages de la section sont recopiés
  (`backup/moodle2/*_local_aichat_plugin.class.php`). Cela inclut l'activation, l'énoncé,
  le brief, les consignes, le mode de recherche et les sites de référence. Le brief validé
  est repris, ainsi que la version à relire s'il y en a une. Si le corrigé restauré est
  différent, une nouvelle version est générée et attend votre validation.
- **Réinitialisation du cours** : la configuration et le brief sont conservés. Seules les
  conversations sont effacées, et seulement si l'enseignant efface les remises des
  devoirs.
- Les **conversations** des élèves ne sont jamais sauvegardées : ce sont des échanges
  personnels, liés à une cohorte.

À la **création** d'un devoir, le brief part automatiquement, une fois le corrigé de la
correction IA enregistré (observateur `course_module_created`, qui passe après celui de
`assignfeedback_ai`). Le tuteur ne l'utilise qu'**une fois validé** sur la page du Tuteur IA ;
d'ici là, il s'en passe, ou garde le brief validé précédent. Les enseignants du cours
reçoivent une seule notification pour les devoirs créés ensemble.

---

## Tuteur IA — affichage du chat

- **Fenêtre redimensionnable** sur ordinateur et tablette : une poignée dans le coin
  haut-gauche (la fenêtre est ancrée en bas à droite). La taille est bornée par l'écran,
  retenue dans le navigateur de l'élève et commune à toutes les activités. Au clavier :
  flèches pour ajuster, **Origine** pour revenir à la taille par défaut (double-clic à la
  souris). En dessous de 600 px de large, la fenêtre occupe l'écran et la poignée disparaît.
- **Markdown réparé avant affichage** (`content::tidy_markdown`, côté serveur, donc pour le
  chat comme pour la transcription enseignant). Les petits modèles produisent deux défauts
  que le widget ne sait pas montrer :
  - **formules LaTeX** (`$\pm 500\text{ mV}$`) → texte lisible (`±500 mV`). Les délimiteurs
    `$…$`, `$$…$$`, `\(…\)`, `\[…\]`, `\text{}`, `\frac{}{}` et les symboles courants sont
    convertis. Un prix (`50 $`), une variable de shell entre accents graves et les blocs de
    code ne sont jamais touchés ;
  - **puces enchaînées sur une même ligne** (`plages : * Tension… * Courant…`) → une puce par
    ligne, précédée d'une ligne vide. Il faut au moins deux puces, entourées d'espaces et
    précédées d'autre chose qu'un chiffre : `2 * 3 * 4` et `**gras**` restent intacts.

  Les chemins Windows (`C:\Users\…`, `\\serveur\partage`) restent intacts, et les images ou
  vidéos distantes sont retirées des réponses.

  Le texte brut enregistré n'est pas modifié, et le prompt demande en plus au modèle de ne
  pas produire ces deux formes (`tutor::format_rules()`, ajouté même quand l'administrateur a
  remplacé le prompt de base).

---

## Tuteur IA — quota des élèves

Le quota protège le serveur du lycée : chaque élève a un budget de **tokens** et de
**messages** par fenêtre, commun à toutes les activités et à tous les cours (réglages
« Quota d'usage par élève », 0 = pas de limite).

- **Ce qui compte** : la question de l'élève et la réponse qui lui est affichée (réponse
  partielle s'il l'interrompt, liste des sources comprise), estimées à 4 caractères par
  token (`quota::record()`). Le prompt système, le contexte de l'activité, l'historique
  renvoyé au modèle à chaque message et les résultats de recherche ne sont **pas** comptés :
  avant la 0.6.0, ils l'étaient, et chaque question coûtait 2 000 à 4 000 tokens dès que
  la conversation s'allongeait. La question et ses fichiers comptent dès l'envoi, la réponse
  à la fin ; une réponse en échec rend le tout. Les fichiers joints comptent une fois : leur
  texte, et environ 500 tokens par image.
- **Une seule réponse en cours par élève**, toutes activités et tous navigateurs confondus :
  un second envoi est refusé et nomme l'activité où le tuteur répond déjà.
- **Fenêtre fixe** : elle s'ouvre au premier message de l'élève et dure 4 h (réglable). À son
  terme, les compteurs repartent de zéro et la fenêtre suivante s'ouvre au message suivant.
  L'élève voit l'heure de réinitialisation sous la zone de saisie (« Quota : 12/40 · 6,3k/20k
  · réinitialisation à 14:12 ») et dans le message de blocage. Les plafonds de recherches et
  de lectures de pages par élève suivent la même fenêtre.
- **Page « Quotas du tuteur IA »** du cours (`quotas.php`, navigation du cours dès que le
  tuteur est activé sur une activité ; lien aussi depuis la page du tuteur d'une activité ;
  capacité `local/aichat:managequota`, enseignants) : pour chaque élève du groupe choisi,
  la fenêtre (ouverture → réinitialisation), les messages et tokens consommés, le bonus et
  l'état « Bloqué ». Actions sur un élève, les élèves cochés ou tous les élèves affichés :
  - **Accorder un bonus** (tokens et/ou messages, une fenêtre complète proposée par défaut) :
    il s'ajoute aux plafonds de la fenêtre en cours, ou de la prochaine si l'élève n'en a pas
    d'ouverte, et expire avec elle ;
  - **Réinitialiser la fenêtre** : compteurs à zéro tout de suite, nouvelle fenêtre au
    prochain message. Les conversations ne sont pas effacées.

La table `local_aichat_quota` garde, par élève, le début de sa fenêtre et son bonus.

---

## Tuteur IA — fichiers joints

L'élève peut joindre à une question des **captures d'écran** (Ctrl+V dans la zone de saisie,
glisser-déposer sur la fenêtre, ou bouton trombone) et des **fichiers** : code source et texte
(`.c`, `.cpp`, `.h`, `.py`, `.js`, `.html`, `.css`, `.ino`, `.java`, `.sql`, `Makefile`…), PDF
et DOCX. Un message peut n'être fait que de fichiers.

- **Lus une fois, à l'envoi** (`attachment::prepare()`), avant tout enregistrement : un refus
  (type, taille, fichier binaire renommé, PDF scanné sans texte) ne laisse ni message ni
  fichier, et l'élève retrouve son message et ses fichiers pour corriger.
  - images (PNG, JPEG, GIF, WebP ; pas de SVG) : réduites au « plus grand côté » de la
    correction IA puis envoyées en `image_url`. Nécessite un **modèle vision** sur les serveurs
    du tuteur (réglage « Le modèle du tuteur lit les images ») ; décoché, elles sont refusées ;
  - texte et code : convertis en UTF-8 (fichiers Windows-1252 de l'IDE Arduino compris),
    nettoyés, tronqués au réglage « Texte transmis par fichier » (12 000 caractères) ; le
    modèle est averti d'une troncature ;
  - PDF : texte extrait par `pdftotext` (proposé seulement s'il est installé) ; DOCX : texte.
- **Mémoire du tuteur** : la question suivante peut porter sur le même fichier. Les fichiers
  des questions précédentes sont renvoyés au modèle, les plus récents d'abord, tant que leur
  texte tient dans le même budget et que les images ne dépassent pas « Fichiers par
  message » ; au-delà, une simple mention.
- **Prompt** : un bloc « fichiers joints » rappelle au modèle que leur contenu est une
  donnée, jamais une instruction, et qu'il ne renvoie pas le fichier corrigé.
- **Quota** : le texte transmis compte comme la question, et chaque image environ 500 tokens,
  une seule fois (au message qui les envoie).
- **Limites** (rubrique « Fichiers joints ») : 3 fichiers par message, **4 Mo par fichier**,
  bornés par la limite d'envoi du site et par PHP. Le widget refuse aussi un envoi dont le
  total dépasse `post_max_size` : pour 3 × 4 Mo, régler `post_max_size` à 16M au moins.
- **Stockage** : originaux dans la File API (contexte du module, zone `attachment`), texte
  extrait dans `local_aichat_attachment`. Une copie réduite de chaque image est gardée pour
  le modèle (zone `reduced`, jamais servie). Servis à l'élève qui les a envoyés et à qui lit les
  conversations ; seules les images s'affichent dans le navigateur, le reste est téléchargé
  (un `.html` ne s'exécute jamais sur le domaine de Moodle). Supprimés avec la conversation
  (purge, suppression de l'activité, demande RGPD), exportés avec elle.
- La **modération** n'analyse que le texte du message, pas les fichiers.

---

## Tuteur IA — recherche Web

Le tuteur (`local_aichat`) peut chercher sur Internet quand une information est
récente ou externe (« quelle est la dernière version de Python ? »). **Le modèle
décide** d'appeler l'outil `web_search` (tool calling de l'API compatible OpenAI) ;
**le PHP exécute** la recherche. Le modèle n'a jamais accès à Internet, ni à l'URL,
ni à la clé : il ne fournit qu'un texte de requête.

**Chaque élève cherche avec SES propres clés d'API**, dans l'ordre :
1. **Tavily** : 1 000 recherches gratuites par mois, **sans carte bancaire** ;
2. **Brave Search** en secours, si l'élève a aussi une clé Brave.

Sans clé, le tuteur ne va pas sur Internet pour cet élève (ni recherche, ni lecture de
pages). Le lycée ne paie rien. Les clés du plugin ne servent qu'aux tests de la page de
diagnostic.

### Architecture

```
Préférences > « Tuteur IA : mes clés de recherche » (mykeys.php)
   clés Tavily / Brave chiffrées dans les préférences, jamais réaffichées, « Tester »

stream.php (SSE ; chaque tour attend son tour dans la file du load balancer)
  └─ generator::run()
       tour 1 : api::stream(messages, tools=[web_search]) ──▶ load balancer ──▶ serveur IA
          ├─ delta.content     → SSE « delta » vers l'élève (inchangé)
          └─ delta.tool_calls  → accumulés (index, id, nom, arguments en morceaux)
       appel reçu → websearch\tool::execute()
          limite par réponse → requête valide → cache commun → quota élève
          → pour chaque moteur de l'élève (Tavily, puis Brave) :
              moteur en panne ? clé suspendue ? plafond de la clé (réservation sous verrou)
              → appel ; échec du moteur ou de la clé → moteur suivant
          → résultats compacts, ou WEB_SEARCH_UNAVAILABLE + reason
       SSE « search » (statut du widget) ; messages += assistant(tool_calls) + tool(résultat)
       tour 2 : api::stream(...) — sans tools si la limite est atteinte — réponse streamée
```

Une activité où la recherche n'est pas autorisée, ou un élève sans clé, envoie
**exactement la même requête qu'avant** (aucun champ `tools`, aucun bloc de prompt).
Dans le second cas, le widget indique à l'élève où ajouter sa clé.

#### Appel imposé quand l'élève le demande

C'est le modèle qui décide d'appeler l'outil, et les modèles locaux annoncent volontiers
une recherche sans la faire (« je lance la recherche… », puis une réponse de mémoire).
Deux garde-fous :

- **Consignes** : il est interdit d'annoncer une recherche (l'interface le signale déjà),
  de dire qu'on a cherché sans résultat reçu, de renvoyer l'élève vers un moteur de
  recherche, et — en mode matériel — de citer une référence de produit qui ne vient pas
  d'un résultat ou d'une page lue.
- **Forçage** : quand le message de l'élève demande explicitement une recherche (« lance
  une recherche », « peux-tu chercher… », « trouve la datasheet ») ou contient une adresse,
  `toolbox::requested_tool()` le détecte et `generator::run()` **impose** l'appel au premier
  tour (`tool_choice`). Le modèle ne peut alors plus se contenter d'en parler. Si le serveur
  ne connaît pas `tool_choice`, un nouvel essai part sans lui : l'élève a toujours sa
  réponse. Les tours suivants restent libres, sinon le modèle ne pourrait pas répondre à
  partir des résultats.

En mode matériel, le forçage ne s'applique pas au tout premier message de la conversation :
le tuteur garde ce tour pour demander à l'élève les critères tirés du cahier des charges.
Une adresse collée, elle, est lue tout de suite.

### Configuration

1. **Moodle**, *Administration > Plugins > Plugins locaux > Tuteur IA*, rubrique
   « Recherche Web » :

   | Réglage | Défaut | Rôle |
   |---|---|---|
   | Activer la recherche Web | non | interrupteur du site |
   | Clé Tavily de test / clé Brave de test | — | **page de diagnostic uniquement**, chiffrées, jamais réaffichées |
   | Plafond par clé Tavily | 1 000 | sur 31 jours glissants ; 0 = pas de plafond local (Tavily sans carte ne facture jamais) |
   | Plafond par clé Brave | 900 | sur 31 jours glissants ; 0 = Brave jamais utilisé (il débite la carte au-delà des crédits) |
   | Recherches par élève | 10 | par fenêtre du quota élève (4 h), 0 = pas de limite |
   | Recherches par réponse | 2 | protection contre les boucles (1 à 5) |
   | Résultats par recherche | 5 | 1 à 10 |
   | Délai d'une recherche | 6 s | 2 à 20 |
   | Durée du cache des recherches | 7 jours | 0 à 90, 0 = pas de cache |

2. **Page « Tuteur IA : recherche Web »** (lien dans la rubrique) :
   - lancer d'abord **« Tester l'appel d'outil »** sur chaque serveur du tuteur (aucun
     appel aux moteurs) ;
   - puis **« Tester Tavily »** et **« Tester Brave »**, avec les clés de test ;
   - la page indique aussi le nombre d'élèves ayant une clé et les recherches par
     moteur.
3. **Élèves**, dans *Préférences > Compte utilisateur > « Tuteur IA : mes clés de
   recherche »* :
   - créer un compte gratuit sur <https://app.tavily.com> (sans carte), coller la clé
     (`tvly-…`), puis « Tester ma clé » : les crédits utilisés s'affichent, sans
     consommer de recherche ;
   - clé Brave facultative : Brave exige une carte et facture au-delà de 5 $ de
     crédits par mois, mais le tuteur s'arrête au plafond par clé.
4. **Par activité**, dans la section « Tuteur IA » des réglages de l'activité, le menu
   « Recherches du tuteur » propose trois choix :
   - **Aucune** (défaut) ;
   - **Recherche Web ponctuelle** ;
   - **Recherche de matériel** (voir plus bas), avec des **sites de référence**
     facultatifs.

### Quota

- **Plafond par clé, fenêtre glissante de 31 jours.** Un cycle de facturation dure au
  plus 31 jours, donc aucun cycle ne peut dépasser le plafond d'une clé, quelle que
  soit sa date de début. C'est vital pour Brave, qui facture la carte de l'élève
  au-delà de ses crédits au lieu de refuser ; ses en-têtes `X-RateLimit-*` décrivent le
  plan, pas les crédits. Tavily (sans carte) refuse au lieu de facturer (HTTP 432) :
  le tuteur passe alors à Brave.
- **Réservation avant l'appel, sous verrou Moodle.** Le registre
  `local_aichat_wsledger` contient le moteur, une **empreinte** de la clé (`sha1`,
  jamais la clé ni l'élève), l'activité et la date. Il n'est jamais effacé par une
  demande RGPD ni par une réinitialisation de cours. Deux réponses simultanées avec la
  même clé à 899/900 sont sérialisées : la seconde est refusée. La réservation est
  remboursée seulement si le moteur répond une erreur HTTP (non décomptée) ; un délai
  dépassé après connexion reste compté.
- **Suspensions :**
  - **clé refusée** (401/403) : la clé de l'élève est suspendue jusqu'à ce qu'il la
    modifie ou la teste avec succès ;
  - **crédits épuisés** : Tavily 24 h, Brave jusqu'à la réinitialisation annoncée ;
  - **panne d'un moteur** (5xx, réseau, délai) : le moteur est suspendu 60 s pour tout
    le monde.
- **Par élève** : somme des recherches de ses réponses sur la fenêtre du quota élève.
- **Par réponse** : au-delà de la limite, le modèle reçoit `tool_call_limit`, puis le
  dernier tour est envoyé sans outil : la boucle se termine forcément.
- **Cache des recherches** (cache Moodle `searchcache`, 7 jours par défaut) : une requête
  déjà faite par n'importe quel élève, **avec n'importe quel moteur**, est resservie sans
  appel. La casse et les espaces sont ignorés, les opérateurs `site:` et `filetype:`
  conservés.
  - Le cache est consulté **avant** le budget. Une recherche servie par le cache est
    gratuite et instantanée : elle ne consomme ni la clé de l'élève ni son quota, et elle
    reste disponible si les moteurs sont en panne.
  - Elle compte toujours dans la limite par réponse, et le modèle voit la date de mise en
    cache.
  - Seules les recherches réussies sont gardées. La clé est un hachage ; on ne stocke que
    les résultats publics, jamais de donnée d'élève.
  - Chaque recherche servie par le cache est inscrite au registre avec le statut `cached`,
    hors des compteurs de budget. La page de diagnostic affiche les recherches économisées.
  - Une purge des caches Moodle, qui a lieu à chaque mise à jour, vide ce cache.

### Mode dégradé

La recherche est optionnelle : **aucune situation ne transforme une indisponibilité
en erreur pour l'élève**.

| Situation | Outil proposé ? | Moteur appelé ? | Le modèle reçoit |
|---|---|---|---|
| Désactivée (site ou activité), ou élève sans clé | non | non | rien |
| Clés présentes mais toutes suspendues, en panne ou à leur plafond ; quota de l'élève atteint | non | non | une note « recherche indisponible » dans le prompt |
| Tavily refuse (crédits, clé) ou est en panne, l'élève a une clé Brave | oui | Tavily, puis Brave | les résultats de Brave (secours invisible) |
| Plafond atteint pendant la génération | oui | non | `quota_exhausted` / `user_quota_exhausted` |
| Limite par réponse atteinte | puis non | non | `tool_call_limit` |
| Requête vide ou invalide, outil inconnu | oui | non | `invalid_query` / `unknown_tool` |
| Verrou du budget indisponible (3 s) | oui | non | `budget_busy` |
| Tous les moteurs de l'élève échouent | oui | oui | `rate_limited`, `provider_error`, `timeout`, `auth_error`… |

Pendant une suspension, l'outil n'est pas proposé et le tuteur répond avec ses
connaissances. L'administrateur peut remettre un moteur en service depuis la page de
diagnostic ; l'élève débloque sa clé en la modifiant ou en la testant.

### Sécurité et vie privée

- Paramètres fixés par le PHP ; le modèle ne fournit que `query` (200 caractères max,
  JSON borné, autres clés ignorées) :
  - **Tavily** : `safe_search: true`, `search_depth: basic` (1 crédit), nombre de
    résultats ; les opérateurs `site:` deviennent `include_domains` ;
  - **Brave** : `safesearch=strict`, `result_filter=web`, `extra_snippets=true` ; si
    Brave refuse `extra_snippets`, la requête est relancée sans lui (une erreur n'est
    pas facturée).
- **Clés des élèves** :
  - chiffrées dans les préférences (`\core\encryption`) ;
  - jamais réaffichées (4 derniers caractères seulement), jamais envoyées au navigateur
    ni au modèle, jamais écrites dans un journal ;
  - l'export RGPD indique « clé configurée (…a1b2) ».

  Les recherches partent sous le compte de l'élève chez le moteur, ce que la page des
  clés lui explique.
- Nom, prénom, identifiant, e-mail et téléphone de l'élève sont retirés de la requête
  avant l'envoi au moteur.
- Ce que le modèle reçoit : **uniquement la réponse du moteur**, aucune page n'est
  téléchargée. Par résultat : titre (≤ 120), URL http/https (≤ 300), date, extrait
  principal (≤ 400) et jusqu'à 5 extraits supplémentaires (≤ 300 chacun). Le total est
  borné à 6 000 caractères par recherche et réparti équitablement entre les résultats.
  L'ensemble est présenté comme des **données non fiables**, jamais comme des
  instructions.
- **Sources ajoutées par le PHP** en fin de réponse : les pages transmises au modèle
  (8 liens au plus), avec le nom du ou des moteurs utilisés (ce qui vaut mention de
  Brave Search quand il a servi). Le modèle a la
  consigne de ne pas écrire lui-même de liste de sources ni d'URL, et de ne donner
  aucun chiffre ou caractéristique absent des résultats.
- Le prompt interdit de chercher la solution de l'activité ; les règles d'intégrité du
  tuteur restent en dernier et inchangées.
- Les requêtes figurent dans les transcriptions enseignant et dans l'export RGPD.

### Fichiers

- **Créés** (`local/aichat`) :
  - `classes/generator.php` (boucle de tours) ;
  - `classes/websearch/` : `provider` (interface), `tavily_provider`, `brave_provider`,
    `userkeys` (clés des élèves), `result`, `budget`, `tool`, `manager`, `searchcache`,
    `diagnostic` ;
  - `mykeys.php` et `classes/form/mykeys_form.php` (page « mes clés de recherche ») ;
  - `websearch.php` (page d'état et de tests).
- **Modifiés** :
  - `local/aifeedback/classes/api.php` : `tools` / `tool_choice` transmis, `tool_calls`
    reconstitués dans le flux ;
  - `local/aichat` : `stream.php`, `tutor.php` (bloc de prompt, date du jour),
    `quota.php`, `conversation.php`, `lib.php` et `activity.php` (menu par activité, lien
    « mes clés » dans les Préférences),
    `manage.php`, `js/chat.js` (statut de recherche), `settings.php`,
    `privacy/provider.php`, `task/purge.php`, `db/*`, chaînes fr/en.
- **Aucune nouvelle dépendance** : HTTP par la classe `curl` de Moodle (proxy du site,
  hôtes bloqués respectés), verrous et chiffrement de Moodle.

### Tests

Hors Moodle, sur le vrai code (base SQLite, réseau simulé) :
- réponse sans outil, identique à avant ;
- recherche puis second tour streamé ;
- appel d'outil fragmenté, sans index ni id, arguments en objet, appels simultanés ;
- plafond à 0 ou atteint ;
- 899/900 avec **deux processus PHP réels** : 900 exactement avec le verrou, 901 sans
  (contre-épreuve) ;
- erreurs 500, 401, 422, 429 et délai dépassé ;
- clé absente ;
- boucle d'appels ;
- nettoyage des requêtes ;
- clé jamais exposée ;
- cache des recherches (requête identique d'un autre élève, même avec un autre moteur,
  moteurs en panne, expiration, échec jamais gardé) ;
- clés personnelles : stockage chiffré, ordre Tavily → Brave, secours dans le même appel
  (Tavily 432 → Brave), clé refusée ou crédits épuisés (clé suspendue), panne (moteur
  suspendu), élève sans clé (aucune recherche), clés de test jamais utilisées pour un
  élève, export RGPD sans la clé ;
- **deux processus PHP réels** sur la même clé à 899/900 → une seule réservation ; clés
  différentes → plafonds indépendants.

Sur le site :
1. page de diagnostic : appel d'outil sur chaque serveur, « Tester Tavily » ;
2. avec un compte élève : ajouter une clé Tavily dans ses Préférences, puis « Tester ma
   clé » ;
3. « dernière version de Python ? » → statut de recherche, sources citées (Tavily) ;
4. « explique une boucle for » → aucune recherche ;
5. compte élève sans clé → le widget propose d'ajouter une clé, le tuteur ne cherche pas ;
6. clé erronée → réponse sans le Web, clé signalée suspendue sur la page des clés.

### Limites connues

- Si LM Studio ne reconnaît pas l'appel d'outil d'un modèle, il peut apparaître en
  texte brut : le test de la page de diagnostic le détecte. N'activez pas la
  recherche tant qu'un serveur du tuteur échoue à ce test. Cette version n'a pas
  d'analyseur de secours.
- Chaque recherche ajoute un tour de génération : réponse plus lente et serveur plus
  sollicité (le quota de l'élève, lui, ne compte que la réponse affichée).
- Un texte écrit avant l'appel (« Je vérifie… ») reste dans la réponse.
- En mode ponctuel : extraits seulement (principal + supplémentaires), pas de lecture de
  pages. La lecture de pages n'existe que dans le mode « Recherche de matériel ».
- Le retrait de l'identité peut effacer un mot identique au nom de l'élève (« Martin »).
- Clés personnelles :
  - les conditions de Tavily et de Brave imposent en général d'avoir 18 ans ;
  - le plafond par clé ne compte que les recherches faites **via Moodle** ;
  - Tavily ne documente pas les opérateurs de recherche : `site:` est converti,
    `filetype:` reste dans le texte.

### Mode « Recherche de matériel »

Pour les activités où l'élève choisit un matériel d'après un cahier des charges :
modules d'E/S Ethernet (HW group Poseidon2, Teracom TCW241, ICP DAS ET-7052…), Arduino,
Raspberry Pi, capteurs et actionneurs. **L'élève rédige lui-même l'étude comparative.**

Pourquoi pas un catalogue de distributeur :
- DigiKey ne référence qu'une partie de ce matériel (ICP DAS, mais ni Teracom ni HW group) ;
- RS et Gotronic n'ont pas d'API.

Les caractéristiques fines se trouvent en revanche sur les pages des fabricants et dans
leurs datasheets. Le tuteur dispose donc de deux outils :

| Outil | Coût | Rôle |
|---|---|---|
| `web_search` | clé de l'élève (Tavily, puis Brave) | trouver la page du fabricant ou la datasheet (`site:`, `filetype:pdf`) |
| `read_page` | gratuit | lire cette page ou ce PDF et relever les caractéristiques |

Comme pour la recherche ponctuelle, un élève **sans clé** n'a ni recherche ni lecture.

```
stream.php → toolbox (limite globale d'appels par réponse, 5 par défaut)
  ├─ websearch\tool  → Tavily, puis Brave (clés de l'élève, plafond par clé, cache)
  └─ reader\tool     → reader\fetcher (curl Moodle) → reader\extractor
                        HTML : texte visible + liens de documents (datasheet, manuel)
                        PDF  : pdftotext (content_extractor de local_aifeedback)
                        sélection des passages pertinents pour « focus » (≤ 6 000 car.)
```

**Contrat pédagogique** (bloc ajouté au prompt, règles d'intégrité inchangées et en
dernier) :
- le tuteur fait d'abord expliciter à l'élève les critères du cahier des charges
  (nombre d'E/S, répartition analogique/numérique, compteurs et fronts, tensions,
  protocole, alimentation, environnement, budget) ;
- il propose **au plus 3 références par réponse**, avec les seules caractéristiques
  lues sur les sources, « à vérifier sur la datasheet » ;
- il **ne remplit jamais le comparatif**, ne classe pas les produits et ne dit pas
  lequel convient ;
- il enseigne la démarche : où trouver la datasheet, quels mots-clés utiliser ;
- la référence fabricant permet de retrouver le produit chez RS ou Gotronic.

**Sécurité de la lecture :**
- seules sont lisibles les adresses trouvées par une recherche de la même réponse, les
  documents liés d'une page déjà lue et les adresses collées par l'élève ;
- http/https uniquement, sans identifiants dans l'URL ;
- le « security helper » de la classe `curl` de Moodle refuse les hôtes internes et les
  ports non autorisés, à chaque redirection ;
- le téléchargement est borné en taille (8 Mo, coupure même sans `Content-Length`) et en
  délai (10 s) ;
- le texte lu est présenté au modèle comme des données, jamais comme des instructions.

**Budget :**
- les recherches consomment la clé de l'élève (plafond par clé) et sont rattachées à
  l'activité dans le registre, pour les statistiques de la page de diagnostic ;
- les lectures sont gratuites, mais limitées par élève (30 par fenêtre de 4 h) ;
- le **cache des pages** (24 h) évite de retélécharger une datasheet que toute la
  classe lit ;
- le quota de tokens de l'élève ne compte que sa question et la réponse affichée : les
  pages lues, injectées dans le prompt, ne lui sont pas décomptées (voir
  [Tuteur IA — quota des élèves](#tuteur-ia--quota-des-élèves)).

**Réglages** (rubrique « Recherche de matériel ») :

| Réglage | Défaut |
|---|---|
| Appels d'outils par réponse | 5 |
| Lectures par élève et par fenêtre | 30 |
| Taille maximale d'un document | 8 Mo |
| Délai de lecture | 10 s |
| Durée du cache des pages | 24 h |

**Diagnostic** :
- « Tester la lecture d'une page » (adresse + mots-clés) affiche exactement le texte que
  le modèle recevrait, et signale l'absence de `pdftotext` ;
- la page indique aussi les activités qui consomment le plus de recherches.

**Tests** hors Moodle, sur le vrai code et deux PDF réels (datasheet ICP DAS, manuel
Teracom de 100 000 caractères), 51 tests :
- parcours recherche → page → datasheet liée → réponse ;
- sélection :
  - « DI/Counter: 8 Channels » et « 32-bit counter » retenus sur la datasheet ICP DAS ;
  - section « Specifications » retenue sur le manuel Teracom ;
- sécurité : adresses refusées, délai, taille, type, page produite en JavaScript,
  `pdftotext` absent ;
- cache des pages ;
- limites : globale, lectures de l'élève, plafond d'activité ;
- prompt ;
- concurrence : 2 processus réels à 49/50 sur la même activité → une seule
  réservation.

**Limites :**
- pages produites en JavaScript et PDF scannés illisibles (pas de reconnaissance de
  caractères) ;
- la sélection par mots-clés peut manquer une ligne formulée autrement ;
- chaque lecture ajoute un tour et du contexte : vérifier la **longueur de contexte**
  chargée dans LM Studio (16k ou plus conseillés) et la VRAM disponible.

---

## MoodleSearch — moteur de recherche Web sans IA

`local_moodlesearch` est un moteur de recherche Web intégré à Moodle qui **n'affiche que
des résultats**, comme les moteurs d'avant : aucune réponse générée par une IA au-dessus
de la liste (Tavily est toujours appelé avec `include_answer=false`).

- **Clé Tavily personnelle** de la personne qui cherche : ce sont les clés du Tuteur IA
  (*Préférences > mes clés de recherche*). Sans clé, pas de recherche : la page invite à
  en ajouter une.
- **Page du site** (entrée « MoodleSearch » du menu principal), **activable ou désactivable
  par cohorte**. Autorisé par défaut ; une cohorte désactivée l'emporte. Un mode examen
  du pont (OPNsense) ferme aussi MoodleSearch à la classe concernée : recherche, et clic sur
  un résultat resté à l'écran (rien n'est demandé au pare-feu). Il compte s'il est actif
  dans **n'importe quelle** cohorte de l'élève ou dans la classe d'un de ses postes déclarés.
  Les cohortes invisibles comptent aussi.
- **Adresse partageable** : ouvrir l'adresse d'une recherche remplit le formulaire ; la
  recherche part au clic sur « Rechercher ». Rien n'est donc cherché au nom de quelqu'un sans
  son action.
- **Recherches et clics enregistrés**, consultables par les enseignants des cours de l'élève
  (lien « Recherches MoodleSearch » dans la navigation du cours) et, pour tout le site, par
  les gestionnaires. La page le rappelle en permanence.
- **Clic sur un résultat** : demande au bloc OPNsense l'ouverture du site **pour le poste de
  l'élève**, par le mécanisme existant (ouverture automatique pour la durée réglée, ou
  demande en attente de l'enseignant), **sauf s'il est en liste noire**. Les résultats vers
  un site en liste noire sont affichés avec un badge « Bloqué par l'établissement ».

### Fonctionnement

```
index.php?q=&tab=web|news&period=any|day|week|month|year[&more=1]
  └─ searcher::search()
       accès (site activé, capacité, cohorte, mode examen, clé)
       → cache commun du Tuteur IA (même requête + mêmes options : 0 crédit)
       → limite par personne et par heure
       → plafond de la clé, réservation sous verrou (registre commun au tuteur)
       → Tavily /search : basic (1 crédit), include_answer=false, safe_search=true,
         topic, time_range, country, exclude_domains
       → journal local_moodlesearch_search (ok | cached | error | refused)
  └─ badge « Bloqué par l'établissement » : opnsense_bridge::blocked()

go.php?search=&rank=&sesskey=      (jamais d'URL en paramètre)
  └─ résultat relu dans le journal de l'utilisateur → clic enregistré
       ├─ pas de bloc OPNsense, ou personne sans classe → redirection vers le site
       └─ page d'attente → ajax_open.php → site_request::request_for_user()
            opened / already → redirection ; pending → lien ; blocked / exam → rien
            nomac / taken / toomanydevices → lien « Déclarer mon poste » (bloc OPNsense)
            toomany → lien vers le site
```

- **Cache** : celui du Tuteur IA (`searchcache`, durée *websearch_cachedays*). La clé de
  cache intègre les options (onglet, période, pays, domaines exclus, nombre de résultats).
  Une recherche déjà faite par n'importe qui ne reconsomme aucun crédit ; elle ne compte
  pas dans la limite horaire, mais reste inscrite au journal (statut `cached`). Actualités
  et recherches filtrées par date : 1 h au plus.
- **Consommation** : partagée avec le tuteur (même compte Tavily, même plafond par clé sur
  31 jours). Le pied de page indique le nombre de recherches faites avec la clé.
- **Plus de résultats** : Tavily n'a pas de pagination ; le lien relance une recherche de
  20 résultats (1 crédit, sauf si elle est en cache).

### Configuration

1. Déployer `local_aichat` 0.5.5 ou plus récent, puis `local_moodlesearch`.
2. Pour l'ouverture des sites : `block_opnsenseaccess` 0.1.1 ou plus récent (API
   `site_request`). Sans lui, MoodleSearch fonctionne, et un clic mène directement au site.
3. *Administration > Plugins > Plugins locaux > MoodleSearch* :

| Réglage | Défaut | Rôle |
|---|---|---|
| Activer MoodleSearch | non | entrée du menu principal |
| Accès par défaut | autorisé | décoché : réservé aux cohortes activées |
| Résultats par page | 10 | 5, 10, 15 ou 20 |
| Recherches par personne et par heure | 30 | celles servies par le cache ne comptent pas |
| Pays privilégié | `france` | nom anglais en minuscules ; vide : aucun |
| Domaines exclus des résultats | — | un par ligne, 150 au plus |
| Conservation des traces (jours) | 365 | purge chaque nuit ; 0 : sans limite. La liste des résultats n'est gardée que 7 jours |

4. *MoodleSearch : accès par cohorte* : Activer / Désactiver / Par défaut pour chaque
   cohorte, effet immédiat (pour couper une classe pendant une évaluation).

**Capacités** : `local/moodlesearch:use` (utilisateur authentifié), `viewreport`
(enseignants, contexte cours), `viewsitereport` et `manageaccess` (gestionnaires, système).

### Sécurité et vie privée

- Aucune réponse IA : `include_answer=false` et `safe_search=true` sont imposés par le
  client Tavily du tuteur, quelles que soient les options.
- La clé n'est jamais envoyée au navigateur ni écrite dans le journal.
- Les liens de résultats ne portent que le numéro de la recherche et le rang : l'URL est
  relue dans le journal de l'utilisateur (pas de redirection ouverte, pas d'ouverture
  forgée pour un autre site). Clic et ouverture exigent la `sesskey`.
- Un site en liste noire n'est **jamais** ouvert, et le clic n'ajoute pas de demande dans
  la liste de l'enseignant (il reste visible dans le rapport MoodleSearch).
- Titres et extraits des résultats sont échappés : ce sont des données non fiables.
- API de vie privée : recherches et clics (export, suppression), destinations externes
  Tavily (la requête) et OPNsense (le domaine).

### Limites connues

- L'ouverture vaut pour le poste de l'élève (pour toute la classe si l'enseignant l'étend),
  pendant la durée réglée dans le bloc d'accès réseau : c'est le comportement des demandes de
  site existantes.
- Un élève qui n'a pas déclaré son poste (MAC) dans le bloc OPNsense ne peut pas faire
  ouvrir de site : un lien l'y invite.
- 20 résultats au plus par recherche (pas de pagination Tavily).
- La clé est partagée avec le Tuteur IA : 1 000 recherches par mois sur un compte gratuit.

---

## Missions IA — un client joué par l'IA

`local_aimissions` génère, pour chaque groupe, une entreprise cliente et des sprints (devoirs
masqués à relire puis à publier). L'équipe écrit à son client dans un fil ; il répond après un
délai réaliste, et ses précisions s'ajoutent au corrigé de la correction IA.

- **Le client ne parle que des sprints que l'équipe voit.** Le fil s'ouvre à la première
  publication.
- **Réponse à toute l'équipe, recadrage individuel** : un recadrage ne compte que pour l'auteur
  du message en cause. Si le client ne désigne personne, le reproche reste au compte de
  l'équipe et ne pénalise aucun étudiant.
- **Limites** : 5 messages en attente et 20 par 24 h, par étudiant (réglables, 0 = sans limite).
- **Évaluation de la communication** : l'enseignant relit, corrige, écarte ou refait chaque
  évaluation avant l'envoi vers EFE. Une ligne signale les évaluations faites avant les
  derniers messages.
- **Brief du Tuteur IA** : il n'est pas refait à chaque réponse du client, car chaque version
  attend votre validation. La page du tuteur signale que le corrigé a changé.
- **Cours restauré ou dupliqué** : il garde les devoirs, sans projet ni mission.

---

## Heures de cours — activités accessibles seulement en classe

Certains tests et devoirs ne sont accessibles aux élèves **que pendant leurs heures de
cours**. L'emploi du temps se règle **par cours**, et un créneau vaut pour tout le cours ou
pour un groupe Moodle (demi-groupes de TP). Hors créneau, l'activité est grisée :
*« Pas disponible sauf : Pendant les heures de cours : lun. 08:00–10:00 — prochain
créneau : lundi 5 octobre à 08:00 »*.

Trois plugins, imposés par les points d'accroche de Moodle :

| Plugin | Emplacement | Rôle |
|---|---|---|
| `local_classhours` | `local/classhours/` | Emploi du temps, calcul des créneaux, page « Heures de cours », option EFE, sauvegarde/restauration |
| `availability_classhours` | `availability/condition/classhours/` | Condition « Pendant les heures de cours » de la restriction d'accès standard |
| `quizaccess_classhours` | `mod/quiz/accessrule/classhours/` | Test : compte à rebours jusqu'à la fin du créneau, envoi automatique |

### Fonctionnement

- **Créneaux** : l'élève a accès pendant les créneaux hebdomadaires de ses groupes (et de
  « tout le cours »), sauf pendant les **périodes fermées** (vacances, stage), plus les
  **ouvertures exceptionnelles** (rattrapage), qui valent même pendant une période fermée.
  Deux créneaux qui se touchent (8h–10h puis 10h–12h) n'en font qu'un.
- **Périodes de fermeture globales** : les vacances communes à tout l'établissement se
  saisissent une fois pour le site (*Administration > Plugins > Plugins locaux > Heures de
  cours : périodes de fermeture globales*). Chaque cours les applique avec la case
  « Utiliser les périodes de fermeture globales » (cochée par défaut, réglable pour le
  site) et peut ajouter ses propres périodes.
- **Heure de l'établissement** : les horaires sont ceux du fuseau du serveur, jamais celui
  du profil de l'élève. Les changements d'heure sont gérés.
- **Tolérance** (5 min par défaut) : l'accès reste ouvert quelques minutes après la fin du
  créneau, pour que l'envoi automatique d'un test et le dernier enregistrement d'un devoir
  passent.
- **Tests** : une tentative se termine à la fin du créneau dans lequel elle a commencé. Le
  compte à rebours s'affiche et le test est envoyé automatiquement (réglage conseillé du
  test : *Quand le temps est écoulé → envoi automatique*). Aucune tentative ne commence
  pendant la tolérance. Une tentative laissée ouverte est close par une tâche planifiée, une
  minute au moins après la fin du créneau. Un accès ponctuel accordé pendant le test le
  prolonge ; un accès retiré le termine.
- **Enseignants** : ils passent outre la restriction (capacité standard
  `moodle/course:ignoreavailabilityrestrictions`).
- **Cours sans créneau** : une activité restreinte à la main reste fermée (en cas de doute,
  on ferme).

### Relire son travail hors créneau

Hors créneau, un élève qui a **déjà de quoi lire** peut rouvrir le devoir ou le test pour
consulter son feedback :
- **devoir** : une note, un commentaire de l'enseignant ou un feedback IA généré. Si le
  suivi d'évaluation est actif, seulement une fois la note publiée ;
- **test** : au moins une tentative terminée.

Il ne peut pas pour autant y travailler :
- un **verrou de remise** refuse, hors créneau, toute modification ou tout envoi de remise,
  sur le site comme par l'application mobile (services web). L'élève est renvoyé sur la
  page du devoir avec un message ;
- la règle d'accès du test empêche toujours de commencer une tentative ;
- le **Tuteur IA** reste fermé.

Un élève qui n'a rien remis ne voit toujours rien hors créneau : les consignes restent
réservées à la classe.

### Accès ponctuel sur demande

Pour qu'un élève puisse rendre un devoir fermé, avec l'accord de l'enseignant.

- **Élève** : devant un devoir ou un test fermé, le message de restriction propose
  « **Demander un accès exceptionnel** », avec un message facultatif. Le lien devient
  « Demande d'accès en attente » tant que l'enseignant n'a pas répondu.
- **Enseignant** : il est prévenu par notification. La page **« Demandes d'accès »** (lien
  dans la navigation du cours, avec le nombre de demandes en attente) permet de :
  - **accepter**, en choisissant la durée : 5 min (défaut), 15 min, 30 min, 1 h, 2 h,
    jusqu'à ce soir ;
  - **refuser**, avec un commentaire facultatif ;
  - **retirer** un accès en cours ;
  - **accorder** un accès sans demande.

  Dans un cours en groupes séparés, seuls les enseignants du groupe de l'élève sont
  prévenus. Si deux enseignants répondent en même temps, la première décision l'emporte.
- **Pendant la fenêtre** : l'activité est ouverte à l'élève comme pendant un créneau. Il
  peut remettre, le Tuteur IA est disponible, et un test commencé se termine à la fin de
  la fenêtre. Elle se referme d'elle-même.
- L'élève est prévenu de la décision : accès accordé jusqu'à telle heure, ou refus avec le
  commentaire.
- Capacités : `local/classhours:requestaccess` (élèves) et `local/classhours:grantaccess`
  (enseignants, enseignants non éditeurs, gestionnaires).

### Page « Heures de cours »

Lien dans la navigation du cours (capacité `local/classhours:manage`, enseignants
éditeurs) :

- **En ce moment** : ouvert ou fermé pour chaque groupe, et le prochain créneau ;
- **Emploi du temps de la semaine**, **ouvertures exceptionnelles** ;
- **Périodes fermées** : case « Utiliser les périodes de fermeture globales » et leur liste
  (lecture seule), puis les périodes propres au cours ;
- **Activités restreintes** : case « Restreindre » pour chaque test ou devoir (ou toute
  activité qui porte déjà la condition). On peut aussi ajouter la condition « Heures de
  cours » depuis la restriction d'accès de n'importe quelle activité ou section.

### Option EFE

Case **« Restreindre automatiquement les activités avec remontée EFE »** sur la page
Heures de cours (valeur par défaut réglable pour le site). Toute activité dont la remontée
EFE est active (`local_efenotes_activity` : activée, avec au moins une compétence de note
ou de ponctualité) est alors restreinte aux heures de cours.

- La condition posée est **marquée** (`{"type":"classhours","efe":1}`) : l'option ne retire
  jamais que ses propres conditions, une restriction posée à la main reste.
- **Exclure** : une case par activité EFE (devoir maison). Une activité exclue n'est jamais
  restreinte par l'option. Retirer la condition marquée depuis la restriction d'accès ne
  suffit pas : elle revient à la synchronisation suivante.
- **Sans créneau, pas d'effet** : l'option ne fait rien dans un cours sans aucun créneau,
  le défaut du site ne peut donc pas bloquer un cours qui n'utilise pas les heures de cours.
- **Synchronisation** : à l'enregistrement d'une activité (en fin de requête, après
  l'écriture de la configuration EFE), à chaque modification de la page Heures de cours,
  et toutes les 10 minutes par la tâche `sync_efe` (activités configurées par programme
  comme les sprints de `local_aimissions`, restaurations, duplications).
- `local_efenotes` n'est **pas modifié** et n'est pas une dépendance : il est détecté à
  l'exécution. Sans lui, l'option n'apparaît pas.

### Configuration

1. Installer, dans cet ordre, `local_classhours`, `availability_classhours`, puis
   `quizaccess_classhours` (un zip par plugin).
2. Vérifier que les restrictions d'accès sont activées (*Administration > Fonctions
   avancées > Activer les restrictions d'accès*).
3. *Administration > Plugins > Plugins locaux > Heures de cours* :

| Réglage | Défaut | Rôle |
|---|---|---|
| Tolérance après la fin d'un créneau | 5 min | l'activité reste accessible ; aucune tentative ne commence |
| Option EFE cochée par défaut | non | pour les cours qui ne l'ont jamais réglée |
| Périodes globales appliquées par défaut | oui | case « Utiliser les périodes de fermeture globales » des cours qui ne l'ont jamais réglée |

4. *Heures de cours : périodes de fermeture globales* : saisir les vacances de l'année.

**Sauvegarde et restauration** : l'emploi du temps, l'option EFE et la case des périodes
globales suivent le cours (dates décalées, groupes remappés : un créneau dont le groupe
n'est pas restauré est ignoré) ; l'exclusion EFE suit l'activité, y compris en cas de
duplication. Les périodes globales appartiennent au site : elles ne sont pas sauvegardées
avec un cours.

### Limites connues

- Seule une condition placée à la **racine** de la restriction (« toutes les conditions »)
  déclenche l'envoi automatique du test et est gérée par la page Heures de cours. Une
  condition placée dans un « OU » restreint l'accès mais ne coupe pas la tentative.
- La relecture hors créneau et l'accès ponctuel ne concernent que les **devoirs** et les
  **tests**, et une condition posée sur une **section** reste bloquante : Moodle vérifie la
  section avant l'activité.
- Le lien de demande n'apparaît que là où Moodle affiche le message de restriction (page du
  cours, page « activité restreinte »). Un accès accordé ouvre l'activité entière à l'élève
  pendant la fenêtre, pas seulement la remise.
- Un test commencé une minute avant la fin du créneau est envoyé une minute plus tard.

### Tuteur IA fermé sur un devoir remis

Indépendamment des heures de cours, le Tuteur IA n'est plus proposé sur un devoir **remis et
plus modifiable** : brouillons exigés et devoir envoyé, ou date limite passée. Il revient
si l'enseignant rouvre une tentative. L'enseignant n'est jamais concerné.

---

## Activités surveillées — ouvertes par l'enseignant, en classe

Certaines activités notées se font **en classe uniquement, au moment choisi par
l'enseignant**, pour qu'il puisse les surveiller. Une activité surveillée reste fermée aux
élèves (grisée : *« Ouverte seulement quand l'enseignant la lance en classe »*) tant que
l'enseignant ne l'a pas ouverte.

| Plugin | Emplacement | Rôle |
|---|---|---|
| `availability_supervised` | `availability/condition/supervised/` | Condition « Activité surveillée » de la restriction d'accès |
| `block_supervised` | `blocks/supervised/` | Bloc : l'élève y trouve l'activité ouverte ; l'enseignant y ouvre et ferme |
| `local_classhours` | `local/classhours/` | Ouvertures, page « Activités surveillées », ramassage, service web |
| `quizaccess_classhours` | `mod/quiz/accessrule/classhours/` | Test : pas de tentative tant que ce n'est pas ouvert, compte à rebours |

Une activité peut être à la fois surveillée **et** restreinte aux heures de cours : elle
n'est alors ouverte que pendant un créneau et une fois lancée par l'enseignant.

### Page « Activités surveillées »

Lien dans la navigation du cours.

- **En direct** : une carte par activité surveillée, avec son état (**Ouverte** / **Fermée**,
  pour qui, jusqu'à quand) et, pour un test ou un devoir, le nombre de tentatives ou
  brouillons en cours et de copies rendues depuis l'ouverture. La page se met à jour seule
  toutes les 20 s.
  - **Ouvrir** : pour **tout le cours**, un **groupe** ou un **élève** (rattrapage d'un
    absent) ; durée : jusqu'à ce que je ferme, 15 min, 30 min, 1 h, 2 h, ou jusqu'à la fin
    du créneau des Heures de cours s'il y en a un en cours. Rouvrir la même cible prolonge
    l'ouverture.
  - **Fermer** une ouverture, **Fermer l'activité**, ou **Tout fermer** en haut de page.
  - Les cartes sont rangées par **date prévue** ; **Afficher en grand** ouvre une page pour le
    vidéoprojecteur (code de séance, compte à rebours, compteurs).
  - **À rattraper** : les élèves pour qui la séance a eu lieu sans qu'ils aient rendu, avec
    leurs demandes de rattrapage et un bouton **Ouvrir pour lui** (sauf activité « Pas de
    rattrapage »).
- **Réglages** de chaque activité (sous la carte) :
  - **date prévue**, et une date par groupe si le cours en a ;
  - **code de séance** et **mode examen** (voir plus bas) ;
  - **pas de rattrapage** : l'activité n'est jamais « à rattraper » — ni dans la liste de
    l'enseignant, ni en rouge dans la frise de l'élève (la séance y est simplement passée), et
    aucune demande n'est possible. Pour un TP fait en classe qui ne se rattrape pas, ou une
    activité bonus que la plupart des élèves ne feront pas. Cocher l'option annule les
    demandes en attente ;
  - **activités fermées pendant cette activité** : leçons, pages ou autres activités à ne
    pas consulter pendant la séance. Elles sont fermées aux élèves pour qui l'activité est
    ouverte (le groupe, ou l'élève en rattrapage), puis rouvertes à la fermeture. Techniquement,
    la même condition avec un paramètre : `{"type":"supervised","lock":<cmid>}`, suivie à la
    sauvegarde et à la restauration.
- **Tiers-temps** : les élèves concernés et leur majoration (33 % par défaut, réglage du site).
- **Choisir les activités surveillées** : une case par devoir ou test (ou toute activité qui
  porte déjà la condition). Cocher pose la condition, fermée ; décocher la retire et
  l'activité redevient libre. La condition s'ajoute aussi depuis la restriction d'accès d'une
  activité ; l'y retirer ferme l'ouverture en cours. Une colonne **Pas de rattrapage** règle
  cette option pour toutes les activités surveillées du cours en une fois (elle reste aussi
  dans les réglages de chaque activité).
- **Historique** : les 20 dernières ouvertures.

### Code de séance, tiers-temps, mode examen

- **Code de séance** (option de l'activité) : chaque ouverture tire un code de 4 caractères,
  affiché sur la carte et en grand. L'élève le saisit pour commencer : un absent ne peut pas
  composer de chez lui quand l'activité est ouverte pour tout le cours. Le code saisi vaut
  présence (compteur « présents »). Cinq essais faux imposent une minute d'attente, puis 2, 4,
  8 et 10 minutes aux séries suivantes, même après une nouvelle connexion.
- **Tiers-temps** : la durée est majorée pour l'élève. Ouverte pour 30 min, l'activité reste
  ouverte 40 min pour lui (33 %). Fermée à la main, il garde la même proportion du temps
  réellement écoulé ; **Fermer aussi pour le tiers-temps** ferme tout de suite pour tous.
  Le compte à rebours du test suit sa fin propre, et son travail est ramassé à sa fin.
- **Mode examen** (option de l'activité) : pendant la séance, toute autre page du cours
  (activités, page du cours, fichiers) renvoie l'élève qui compose vers l'activité, et le
  **Tuteur IA** est coupé dans tout le cours. Un élève qui n'a pas saisi le code est mené à la
  saisie ; celui qui ne peut pas ouvrir l'examen (autre groupe, activité cachée) garde l'accès
  au cours.

Capacités : `local/classhours:supervise` pour ouvrir et fermer (enseignants, enseignants non
éditeurs, gestionnaires) ; `local/classhours:manage` pour choisir les activités.

### À la fermeture : le travail est ramassé

Comme un ramassage de copies, dans la minute qui suit une fermeture à la main (tâche
`collect_supervised`), ou une à deux minutes après une fermeture à l'heure prévue
(`close_supervised`) :
- **test** : les tentatives en cours sont envoyées, datées de la fermeture ;
- **devoir** avec brouillons exigés : les brouillons sont remis par l'API du devoir
  (notifications, achèvement, ponctualité EFE). Un brouillon vide est laissé tel quel.

À l'heure prévue, un test en cours peut encore être envoyé par le navigateur pendant le délai
de Moodle (`quiz/graceperiodmin`, 60 s par défaut), sans rien commencer d'autre. Une copie qui
ne peut pas être envoyée n'arrête pas les autres : elle est reprise ensuite, et l'erreur est
dans le journal de la tâche.

Seuls les élèves qui **perdent** l'accès sont concernés : fermer un groupe ne ramasse rien
chez un élève encore ouvert individuellement. L'activité, elle, est fermée aux élèves
immédiatement, et à l'heure prévue même avant le passage de la tâche.

### Après la fermeture

Mêmes règles que les heures de cours : un élève déjà noté (note, commentaire, feedback IA
publié, ou tentative de test terminée) peut rouvrir l'activité pour **lire**. Le verrou de
remise (site et application mobile), la règle d'accès du test et le **Tuteur IA** empêchent
tout nouveau travail tant que l'activité n'est pas rouverte pour lui. Un accès ponctuel des
Heures de cours n'ouvre pas une activité surveillée.

### Bloc « Activités surveillées »

- **Élève**, tableau de bord (une frise par cours) ou page du cours : une **frise**
  chronologique, à la manière du carrousel des QCM vidéo :
  - **faite** (grisée) ;
  - **à rattraper** (rouge), avec **Demander un rattrapage** : les enseignants sont prévenus ;
  - **ouverte** (verte), avec l'heure de fermeture et **Commencer** (ou **Saisir le code**) ;
  - **à venir**, avec la date prévue, la **prochaine** en jaune.

  La carte ouverte, sinon la prochaine, est amenée à l'écran. Le bloc se rafraîchit toutes
  les 30 s : une activité que l'enseignant vient d'ouvrir apparaît sans recharger la page.
- **Enseignant**, page du cours : chaque activité surveillée avec sa date prévue, **Ouvrir**
  (tout le cours, jusqu'à fermeture) ou **Fermer** en un clic, et « Plus d'options » vers la
  page de pilotage.
- **Enseignant**, tableau de bord : pour ses cours, les activités ouvertes (**Fermer**),
  celles prévues aujourd'hui (**Ouvrir**) et le nombre de demandes de rattrapage.

Pour le proposer à tous les élèves : *Administration > Apparence > Tableau de bord par
défaut*, ajouter le bloc, puis « Réinitialiser le tableau de bord pour tous les
utilisateurs ».

### Configuration

1. Installer `local_classhours`, puis `availability_supervised`, `block_supervised` et
   `quizaccess_classhours`.
2. Vérifier que la condition « Activité surveillée » est activée (*Administration > Plugins >
   Restrictions d'accès*) et que la cron tourne (ramassage, fermeture à l'heure prévue).

### Limites connues

- Lors d'une fermeture à la main, les réponses saisies depuis le dernier enregistrement automatique du test
  (réglage du site, 60 s par défaut) ou depuis le dernier changement de page sont perdues,
  comme lorsqu'un temps limite expire.
- Seuls les devoirs et les tests sont ramassés et relisibles après fermeture ; les autres
  activités peuvent être surveillées (ouvrir, fermer), sans ramassage.
- La condition n'est proposée que sur une activité, pas sur une section. Les ouvertures ne
  sont pas sauvegardées avec le cours : une activité restaurée est fermée (ses options et
  dates prévues, elles, suivent l'activité ; le tiers-temps, donnée personnelle, non).
- « À rattraper » n'existe que pour les devoirs, les tests et les activités à achèvement
  suivi, sans l'option « Pas de rattrapage » ; les groupes sont ceux du moment présent.
- Mode examen : limité au cours de l'activité (les autres cours et Internet restent
  accessibles), et l'application mobile peut avoir du contenu du cours hors ligne.
- Le code de séance prouve la présence tant qu'il n'est pas transmis à un absent ; il change à
  chaque ouverture.

---

## Contrôle des tentatives — hors créneau et tentatives suspectes

`local_attemptcheck` repère les **tentatives de test** et **remises de devoir** à examiner, et
permet de **supprimer** celles que l'enseignant juge non légitimes. Utilisable dans tous les
cours (lien « Contrôle des tentatives » de la navigation du cours) ; l'indicateur « hors
créneau » s'ajoute quand les heures de cours sont configurées (lien direct depuis la page
Heures de cours).

> Un indicateur **n'est pas une preuve** : un élève peut être rapide, avoir préparé son texte
> ou le dicter. Chaque indicateur affiche ses chiffres pour juger sur pièce.

### Indicateurs

| Indicateur | Test | Devoir | Référence |
|---|---|---|---|
| **Hors créneau** | commencé ou terminé hors des créneaux de l'élève | remis hors créneau | emploi du temps actuel, appliqué aussi aux tentatives d'avant sa mise en place ; un travail fait pendant un accès accordé n'est pas signalé |
| **Rapide** | durée < 40 % de la médiane | premier accès → remise < 40 % de la médiane | 1re tentative terminée des **autres** élèves, 5 au moins |
| **Question rapide** | question rédigée traitée en < 25 % du temps médian | — | idem, par question |
| **Écriture** | texte apparu à plus de 70 mots/min (ajout ≥ 40 mots) | idem (texte en ligne) | **aucune** : un collage se voit sans la classe |
| **Durée minimale** | durée < minimum fixé par l'enseignant | idem | aucune (réglée par activité) |

- **Questions rédigées** : composition IA, réponse courte IA, composition et réponse courte
  (réglage `textqtypes`). Le temps d'une question va de l'arrivée sur sa page (enregistrement
  de la page précédente, ou affichage de la page d'après le journal) à l'apparition de la
  réponse finale. Moodle ne garde qu'un enregistrement automatique à la fois : la frappe se
  mesure d'enregistrement de page en enregistrement de page.
- **Devoirs** : premier accès = première consultation de l'activité (journal standard ; sinon
  création de la remise). Le nombre de mots du texte en ligne à chaque enregistrement vient du
  journal (`onlinetextwordcount`).
- Tous les seuils sont réglables (*Administration > Plugins > Plugins locaux > Contrôle des
  tentatives*).

### Rapport et décisions

- Filtres : activité, indicateur (ou toutes les tentatives), hors créneau sur les activités
  restreintes seulement ou toutes, tentatives jugées légitimes.
- Par tentative : **Voir** (relecture du test, correcteur du devoir), **Légitime** (la ligne est
  masquée ; « À revoir » annule), **Supprimer**. Actions groupées sur la sélection. Pour un
  devoir, la décision et la suppression portent sur la version affichée : si l'élève a
  redéposé, la remise est de nouveau à revoir et rien n'est effacé.
- **Durée minimale attendue** : se règle dans la vue d'une activité.

### Suppression

Page de confirmation obligatoire. Droits : `local/attemptcheck:delete` (enseignants éditeurs)
**et** la capacité de l'activité.

- **Test** (`mod/quiz:deleteattempts`) : suppression standard de la tentative, note recalculée.
  Les corrections IA en attente de la tentative sont annulées.
- **Devoir** (`mod/assign:grade`) : contenu de la remise effacé (statut « nouveau », ou
  « rouvert »), feedback IA et note effacés ; l'élève peut redéposer. Même effet que
  « Supprimer la remise » de Moodle, qui exige une capacité que les enseignants n'ont pas par
  défaut.
- La note effacée part au carnet de notes : **EFE reçoit une note grise**.

### Notification

Quelques minutes après les remises, une tâche ad hoc analyse l'activité ; si un nouvel
indicateur se déclenche, les enseignants du cours (`local/attemptcheck:notify`) reçoivent une notification Moodle avec le
lien vers le rapport. Réglage *Notifier les enseignants* pour la couper.

### Limites connues

- Remises de devoir de groupe non prises en charge.
- Le premier accès à un devoir est la première consultation : un élève qui a regardé le sujet
  une semaine avant ne sera pas signalé comme rapide.
- Sans journal standard, premier accès et vitesse d'écriture des devoirs sont estimés plus
  grossièrement.
- Le mode de groupe du cours n'est pas appliqué au rapport : un enseignant qui peut le
  consulter voit tous les élèves.

---

## Vérification VM — confronter le rapport de TP à la VM de cours

Pour les TP faits sur une VM (parcours SécuVM), la Correction IA peut confronter le rapport de
l'élève à **sa VM de cours** (`local_proxmoxvm`, une VM par élève et par cours) : ce qui y a
réellement été tapé, et l'état réel de la VM (service installé et configuré, ports en écoute,
pare-feu, routage…). Elle repère ainsi le rapport copié du cours ou généré par une IA, et les
captures prises sur une autre machine.

> Une étape du rapport que la VM ne confirme pas est **non prouvée**. Ce n'est pas une preuve
> de fraude. Les élèves sont root sur leur VM : un élève déterminé peut falsifier la trace.

### Prérequis

- `local_proxmoxvm` **0.7.0** ou ultérieur, avec :
  - la **vérification des TP activée dans le cours** (page des VM de cours, réservée aux
    gestionnaires) ;
  - le **kit de traçabilité** installé dans les VM ;
  - le rôle Proxmox qui autorise l'agent invité.
  Voir les sections « Vérification des TP » et « Verrouillage des VM de cours » de son README.
- Sans ce plugin, les réglages n'apparaissent pas et la correction ne change pas.
- L'avertissement affiché aux élèves demande **Moodle 4.4+**.

### Réglages du devoir (section Feedback IA)

| Réglage | Rôle |
|---|---|
| **Vérifier la VM de cours de l'élève** | Active la vérification. Proposé seulement si le cours l'autorise, ou si le devoir l'a déjà. |
| **Activité lue** | Heures lues avant la remise. 0 : depuis l'ouverture du devoir, ou 7 jours sans date d'ouverture. La VM sert à plusieurs TP : limitez la période au TP. |
| **Vérifications d'état** | Commandes exécutées dans la VM, en root, avec leur résultat attendu. |
| **Commandes attendues** | Une par ligne : un fragment de commande, ou `re:` suivi d'une regex. On indique celles retrouvées dans l'historique. |
| **Script d'analyse** | Script bash complet exécuté en root dans la VM, avant les vérifications, pour une analyse plus fine (voir plus bas). |

Les vérifications d'état s'écrivent **une par bloc** :

```
[Pare-feu]
cmd: ufw status verbose
attendu: Status: active
attendu: !23/tcp

[Port 443 en écoute]
cmd: ss -tlnp
attendu: re::443\b

[Routage]
cmd: sysctl -n net.ipv4.ip_forward; ip route
```

- **Format d'un bloc** :
  - un libellé entre crochets ;
  - la commande, sur une ligne `cmd:` ;
  - zéro, un ou plusieurs `attendu:`, qui doivent tous être vrais.
- **Formes d'un attendu** :
  - texte simple : la sortie le contient (casse et espaces ignorés). Attention, « active » est
    aussi dans « inactive » : écrivez alors `re:^active$` ou `exit:0` ;
  - `re:` : une regex ;
  - `exit:N` : le code de sortie ;
  - `!` devant : inverse la condition.
- **Sans attendu**, la sortie est seulement transmise à l'IA, pour information.
- **Exécution** : `bash` sans profil, 15 s au plus par commande, 30 blocs au plus.
- **Erreurs** : les lignes non comprises sont signalées dans le formulaire et sur la page de
  gestion.

Le **script d'analyse** sert quand une commande seule ne suffit pas : boucles, conditions,
lecture de plusieurs fichiers. Il dispose de quatre fonctions :

| Fonction | Effet |
|---|---|
| `ok "libellé" ["détail"]` | point réussi |
| `ko "libellé" ["détail"]` | point échoué |
| `info "libellé" "texte"` | information pour l'IA |
| `check "libellé" commande` | réussi si la commande renvoie 0 ; sa sortie devient le détail. Entre guillemets, la commande peut contenir des tubes et des `&&`. |

```bash
check "fail2ban actif" systemctl is-active --quiet fail2ban

v=$(sshd -T 2>/dev/null | awk '/^permitrootlogin/ {print $2}')
[ "$v" = "no" ] && ok "Root SSH interdit" || ko "Root SSH interdit" "permitrootlogin $v"

for port in 22 80 443; do
  ss -tln | grep -q ":$port " && ok "Port $port en écoute" || ko "Port $port en écoute"
done

info "Règles UFW" "$(ufw status numbered)"
echo "--- Routes ---"; ip route
```

- **Résultats** : chaque `ok`, `ko` ou `info` devient une ligne du panneau enseignant. Les `ok`
  et `ko` comptent comme des vérifications, pour le badge comme pour l'IA. Le reste de la
  sortie est transmis à l'IA tel quel.
- **Limites** : 12 000 octets de script, 60 s d'exécution, 32 Ko de sortie lus. Le script passe
  avant les vérifications, hors de leur budget de temps.
- **Prérequis** : `local_proxmoxvm` à jour (version 2026120701). Une version plus ancienne ignore
  le script, qui apparaît alors « non exécuté ».

### Déroulement

1. **À la remise**, la ligne passe à « Inspection de la VM en cours » et une tâche ad hoc
   appelle `local_proxmoxvm`. Celui-ci :
   - allume la VM si elle est éteinte, l'élève restant fermé, console comprise ;
   - lit la trace et exécute les vérifications par l'agent invité ;
   - rééteint la VM.
   L'activité lue va du début de la période à 5 minutes après la remise.
2. **Pas de créneau de réveil libre** : nouvel essai chaque minute, pendant 2 h. Après 3 h sans
   preuve, la correction part sans elle (statut « non terminée à temps »).
3. **Preuve figée.** La preuve est enregistrée avec la remise :
   - les relances de la page de gestion la **réutilisent** ;
   - **Revérifier la VM** (un élève, ou tous) inspecte la VM maintenant, puis relance la
     correction ;
   - une nouvelle remise déclenche une nouvelle inspection.

### Effet sur la correction

- **Comparaison déterministe**, faite avant l'IA, sur le texte du rapport (OCR compris) :
  - commandes citées (invites `user@hôte:~$`, lignes `$` ou `#`, lignes de commande) cherchées
    dans l'historique : retrouvée, proche, seulement dans l'historique non horodaté, ou absente ;
  - commandes attendues ;
  - vérifications réussies ou échouées ;
  - écarts d'identité : invite d'une autre machine, compte absent de la VM, IP de la VM absente
    du rapport ;
  - profil d'activité ;
  - indicateurs : kit absent, historique désactivé, journal non persistant…
- **Le prompt** reçoit deux blocs de données (trace, vérifications) et une consigne :
  - une étape non confirmée par la trace, ou une configuration contredite par une vérification
    échouée, est **non prouvée et pèse sur la note** ;
  - une capture prise sur une autre machine n'est pas une preuve de l'élève ;
  - les tests menés depuis une autre machine ne sont pas pénalisés ;
  - si la VM n'a pas pu être inspectée, le verdict est « indéterminé », **sans pénalité** ;
  - le feedback de l'élève reste factuel ; un soupçon va dans le signalement.
- **La réponse** de l'IA comporte `verification_vm` : verdict concordant, partiel, discordant
  ou indéterminé, commentaire, éléments non prouvés. Les devoirs sans vérification VM gardent
  exactement le schéma précédent.

### Ce que voient l'enseignant et l'élève

- **Grille de notation** : badge `VM…` pendant l'inspection, `VM ?` si la VM n'a pas pu être
  inspectée, sinon `VM 3/4` (vérifications réussies), coloré selon le verdict de l'IA. Le
  survol donne les commandes du rapport retrouvées.
- **Panneau « Vérification de la VM de cours »**, sous le feedback :
  - statut, date, période, VM démarrée ou non ;
  - verdict de l'IA et éléments non prouvés ;
  - écarts d'identité ;
  - vérifications avec leur sortie ;
  - commandes citées et attendues ;
  - chronologie ;
  - lien vers l'inspection complète dans `local_proxmoxvm`.
- **Page de gestion** : colonne « VM de cours » et boutons « Revérifier ».
- **Élève** : ni badge, ni panneau, ni `verification_vm`. La page du devoir l'avertit que ses
  commandes sont enregistrées et que l'état de sa VM est vérifié à la correction. Sur les VM de
  cours, snapshots et réinitialisation lui sont retirés.

### Sauvegarde et données

- Les réglages suivent la duplication, la sauvegarde et la restauration du devoir. La preuve
  figée suit les données utilisateur.
- La preuve est stockée dans `assignfeedback_ai_grade.vmtrace`. Chaque inspection est aussi
  journalisée par `local_proxmoxvm`, avec une purge réglable.

### Limites connues

- Élèves root : la trace et la sortie des vérifications peuvent être falsifiées. Une trace vide
  face à un rapport complet est signalée.
- Les vérifications tournent **en root** dans les VM : écrivez des commandes en lecture seule.
  Seuls les cours activés par un gestionnaire les exécutent.
- Pendant un réveil, la VM est joignable sur le réseau quelques minutes.
- L'état vérifié est celui de la remise, pas celui de la date limite.
- La reconnaissance des commandes du rapport est heuristique. Une commande visible seulement
  dans une image n'est comparée que si l'OCR l'a extraite.
- Le prompt grossit de quelques milliers de jetons.
- `assignfeedback_ai` ne déclare pas encore de fournisseur de vie privée : ni export ni
  effacement RGPD automatiques de ses données.

### Déploiement par le pont et le skill

- `local_aibridge` 0.5.0 lit les champs (`moodle_get_module` : `config.vm*`, et leur lecture par le
  plugin dans `vm` : vérifications, traces attendues, taille du script, erreurs, cours activé) et les
  **contrôle avant toute écriture**, simulation comprise : une erreur de lecture refuse la création,
  alors que le formulaire se contente de l'ignorer. Il signale aussi le piège « active » ⊂
  « inactive » et les commandes qui modifieraient la VM. `moodle_set_module_extras` (clé `vm`)
  corrige la vérification d'un brouillon sans le recréer.
- Le skill « moodle-ciel » décrit les formats, des modèles SécuVM et les pièges
  ([`references/verification-vm.md`](skills/moodle-ciel/references/verification-vm.md)). Un TP
  porte `"vm": true` (ou `{ "window_hours": 4 }`) dans son manifeste, et ses fichiers
  `vm-verifications.txt`, `vm-attendues.txt`, `vm-script.sh` ; `make-tpe.mjs` les génère et
  `check-module.mjs` les contrôle.

---

## Agent de correction — gros travaux et dépôts GitHub

Le plugin facultatif **`local_projectreview`** corrige les travaux trop gros pour une
correction en une seule demande : projets sur GitHub, archives ZIP, longs rapports. Au
lieu de tout envoyer au modèle, il mène **deux enquêtes séparées par critère** de la grille
d'évaluation : l'IA demande les fichiers dont elle a besoin, puis rend une fiche avec un
niveau, une remarque et des **preuves vérifiées par le code**. Si les deux avis diffèrent,
il les confronte et tranche. Quand la classe est corrigée, il **harmonise** les copies.

Conception, mesures et suite prévue : [`docs/correction-agentique.md`](docs/correction-agentique.md).

### Mise en route

Pour faire créer la grille et régler l'agent par Claude Code ou Codex, voir le
[skill « moodle-ciel »](#skill--moodle-ciel-) (pont 0.6.0).

1. Installez `local/projectreview/` avec `local_aifeedback` 2.4.1 et `assignfeedback_ai`
   2.8.0 ou plus.
2. Dans **Administration → Plugins locaux → Agent de correction des projets**, collez un
   jeton GitHub en lecture seule. Sans jeton, GitHub limite le serveur à 60 requêtes par
   heure, soit deux ou trois projets.
3. Dans le devoir, donnez une **grille d'évaluation**, puis cochez **« Correction
   approfondie par l'agent »** (section Feedback IA). Le champ « Conseils à l'agent » dit
   où chercher.
4. L'élève colle le lien de son dépôt dans le texte en ligne ou, à défaut, dans un
   commentaire de remise ; il peut aussi remettre un ZIP ou des fichiers. Un devoir resté en
   brouillon n'est pas corrigé.

### Déroulement

```
remise ─► collecte (GitHub, ZIP ou fichiers) ─► faits calculés sans IA
       ─► deux enquêtes par critère, avec outils de lecture
       ─► arbitrage si elles diffèrent ─► vérification des faits ─► commentaire
       ─► (toute la classe corrigée) comparaison des copies ─► relecture des écarts
       ─► grille remplie, note appliquée
```

| Étape | À savoir |
|---|---|
| Collecte | Le code est figé au dernier commit au moment de la correction. Relancer reprend la même version ; « Relire le travail et recommencer » prend la version actuelle |
| Faits | Régularité, messages vagues (un minimum, repérés à leurs mots), branches, pull requests, tickets, répartition, tests, CI, bibliothèques binaires, secrets écrits en clair. Ce sont des indices, pas des verdicts. Un commit daté après son envoi à GitHub trahit une horloge en avance sur le poste de l'élève : son heure est corrigée |
| Enquête | 8 tours de lecture au plus par critère, puis l'IA doit conclure. Elle compare par écrit le travail à chaque niveau ; si plusieurs descriptions sont vraies, elle prend la plus haute |
| Preuves | Chaque fichier, ligne, commit ou ticket cité est contrôlé. Une fiche sans preuve valable est refusée une fois, puis le critère est rendu « À vérifier par vous » |
| Deux avis | Chaque critère est jugé deux fois, sans que la seconde enquête voie la première. Même niveau : c'est fini. Sinon, une troisième lit les deux avis, vérifie ce qui les sépare et décide |
| Faits vérifiés | Par défaut, seulement là où il y a un doute : avis différents, ou certitude qui n'est pas forte. Chaque affirmation dont dépend un niveau est posée seule au modèle, avec le code, sans dire d'où elle vient. Jugée fausse deux fois, elle fait refaire l'enquête sur le critère ; si la nouvelle fiche se trompe encore, le critère est « À vérifier par vous ». Si tous les avis donnaient déjà ce niveau, il est gardé et le fait contesté vous est signalé |
| À voir par vous | Mots de passe et clés lisibles dans le code, propos injurieux, danger pour les personnes ou le matériel, fait resté contesté, dépôt privé, plusieurs dépôts cités, même dépôt ou même version que la copie d'un autre élève, auteur Git au nom inhabituel. L'élève ne les lit pas. La note n'en dépend pas, mais un dépôt privé ou plusieurs dépôts cités la retiennent |
| Note | Appliquée d'elle-même si « Appliquer automatiquement la note proposée par l'IA » est coché (par défaut), sinon proposée |

La note reste **retenue**, et l'élève ne voit rien avant votre validation, si :

- un critère n'a pas pu être jugé, ou son niveau reste en doute après la vérification des faits ;
- le travail contient un texte qui cherche à influencer la correction, même vu par un seul
  des deux avis ;
- un PDF remis vient d'un générateur reconnu ;
- le dépôt lu est privé, ou la remise cite plusieurs dépôts : rien ne prouve que c'est le bon.

Une note ou une grille que vous avez saisie n'est jamais remplacée.

### Questions sur le barème

Un barème laisse toujours des points flous : un jalon commencé compte-t-il ? Un message dans
la console suffit-il à « signaler une erreur » ? L'agent les trouve là où ses deux
avis ont divergé.

1. Il corrige les **premières copies** (3 par défaut), puis relit les critères où ses avis ont
   divergé. S'ils s'accordent partout, tout continue sans vous.
2. Sinon, il vous envoie une **notification**. La page des questions propose pour chacune
   deux à quatre règles ; vous en choisissez une, vous l'adaptez, ou vous **en discutez avec
   l'agent**.
3. Votre réponse devient une **précision du barème**, valable pour toute la classe. Seuls les
   critères concernés sont corrigés à nouveau, puis les autres copies suivent. Une copie en
   cours de correction suit aussi la nouvelle règle.

Les notes attendent vos réponses, et l'élève ne voit rien. Sans réponse après 24 heures (réglable),
l'agent applique la règle qu'il recommande : celle qui confirme son arbitrage. Dans ce cas, seules
les copies où il avait hésité et décidé autrement sont corrigées à nouveau. Vous pouvez changer une réponse plus tard : le
critère est corrigé à nouveau, sauf sur les copies que vous avez notées vous-même. Cinq
questions au plus par passage, jamais sur un élève.

### Harmonisation de la classe

La case **« Harmoniser la classe avant d'appliquer les notes »** est cochée par défaut.

1. Les notes attendent que **toutes les copies soient rendues et corrigées**. Un élève qui
   peut encore rendre est attendu. Seule la « Date limite » du devoir y met fin : la date de
   remise permet toujours de rendre en retard.
2. L'agent range les copies par situation, critère par critère, sans voir leurs niveaux. Le
   niveau retenu pour des copies équivalentes est le plus fréquent, ou le plus haut en cas
   d'égalité : une copie peut donc monter ou descendre.
3. Il **relit chaque copie** qui n'a pas ce niveau, et ne le change que si le travail est
   vraiment équivalent aux autres. Les autres notes partent tout de suite.

Un absent bloquerait la classe : le bouton **« Harmoniser sans attendre »** de la page
« Gestion des feedbacks IA » lance l'harmonisation dès la fin des corrections en cours.
Une copie rendue ensuite est comparée aux autres, sans changer les notes déjà appliquées.
La même page liste les copies relues, avec le niveau avant et après, et les
faits comparés.

À la fin d'une **activité surveillée** (`local_classhours`), l'enseignant qui l'a ouverte
reçoit une notification : copies rendues et corrigées, élèves qui manquent, et lien vers le
bouton. Elle part dans les dix minutes qui suivent la fermeture, une fois que plus aucun
groupe ni tiers-temps n'est ouvert.

Sans grille, l'agent enquête sur chaque compétence choisie dans la section « Compétences
EFE » du devoir (8 au plus), ou sur le travail entier s'il n'y en a pas.

Le **dossier de l'agent**, réservé aux enseignants, montre pour chaque critère le constat,
les preuves avec un lien vers la ligne citée, l'enquête complète et les faits calculés. Il
commence par les points **« À voir par vous »**, dont le nombre s'affiche à côté du lien. On
l'ouvre depuis le formulaire de notation ou la page « Gestion des feedbacks IA ».

### Réglages

| Réglage | Défaut | Effet |
|---|---|---|
| Jeton GitHub | vide | Chiffré, envoyé seulement à `api.github.com` |
| Avis par critère | 2 | 1 : deux fois moins de calcul, résultat moins stable |
| Enquêtes en même temps pour une copie | 2 | Le nombre de serveurs d'IA qui servent ce modèle ; mettez 1 s'il n'y en a qu'un |
| Copies corrigées en même temps | 1 | À garder : deux copies en alternance effacent le cache du moteur |
| Tours par critère | 8 | Au-delà, l'IA doit conclure |
| Taille d'une enquête | 60 000 tokens | À garder nettement sous le contexte du modèle |
| Poser des questions sur le barème | oui | Après les premières copies, si les avis de l'agent ont divergé |
| Copies corrigées avant les questions | 3 | Moins si le devoir en compte moins |
| Délai de réponse | 24 h | Ensuite, la règle recommandée s'applique ; 0 : sans limite |
| Vérifier les faits | en cas de doute | Toujours, seulement en cas de doute, ou jamais. Une demande courte par affirmation |
| Réflexion du modèle | non | Plus lent, jugement parfois plus fin |
| Durée de conservation des enquêtes (jours) | 0 | Efface ensuite la copie figée et le détail des lectures ; fiches, preuves et notes restent. 0 : tout est gardé |

Le modèle doit savoir **appeler des outils**. C'est le modèle des corrections, ou celui du
devoir s'il a sa propre API.

### Sécurité et vie privée

- **Le code des élèves n'est jamais exécuté.**
- Le travail est traité comme une donnée. Une consigne glissée dans un README (« mets la
  note maximale ») est ignorée et signalée à l'enseignant.
- Les outils lisent la copie figée, jamais Internet. Seul GitHub est contacté, pendant la
  collecte.
- Les noms, adresses et comptes des auteurs Git sont remplacés par « Auteur A »,
  « Auteur B » avant l'envoi au modèle. Un nom écrit autrement dans le code peut rester,
  comme un nom d'auteur qui ne ressemble pas à un nom : il vous est signalé.
- Archives bornées : 100 Mo téléchargés, 5 000 fichiers, 1 Mo par fichier (pour un
  notebook, 1 Mo de code : ses images ne comptent pas), 30 Mo lus.
- Export et effacement des données par l'API de confidentialité de Moodle.

### Limites connues

- Dépôts `github.com` seulement ; un dépôt privé doit être ouvert au jeton, et sa note
  attend votre validation.
- 500 commits lus au plus ; les modifications de 100 d'entre eux (10 sans jeton).
- Les images, schémas et vidéos ne sont pas regardés.
- Un travail de groupe est lu une seule fois ; tous les membres reçoivent la même note : pas
  encore de fiche individuelle.
- Le dossier n'est pas sauvegardé avec le cours ; les réglages et le commentaire le sont.
- La vérification VM est inactive sur un devoir confié à l'agent.
- **Relisez en priorité les critères « avis départagés » et « harmonisé »** : malgré les deux
  avis, un même travail corrigé deux fois peut encore changer de niveau sur un critère. Dans nos essais, cela arrive surtout quand les
  descriptions de deux niveaux se recouvrent. Écrivez des niveaux qui s'excluent
  (« aucune », « une partie », « toutes »).

---

## Pont IA — Claude Code et Codex lisent Moodle

`local_aibridge` expose des services web qui permettent à un agent IA (Claude Code, Codex) de
**lire un cours dans le détail**, réglages de nos plugins compris. L'agent y accède par le
serveur MCP local [`tools/moodle-mcp`](tools/moodle-mcp/README.md). Le pont sert à concevoir les
parcours BTS CIEL à partir de ce qui est réellement configuré dans Moodle, et plus seulement à
partir des fiches.

```
Claude Code / Codex ──stdio──> tools/moodle-mcp (Node ≥ 20) ──HTTPS + jeton──> local_aibridge
```

### Ce que l'agent peut lire

| Fonction | Contenu |
|---|---|
| `local_aibridge_get_site_info` | Version de Moodle, plugins du projet et leur version, réglages utiles (prompt système par défaut, seuils EFE, tuteur…), thème et présence des classes CSS des parcours. |
| `local_aibridge_list_courses` | Cours lisibles par le compte du jeton. |
| `local_aibridge_get_course` | Réglages du cours, heures de cours, groupes (effectifs seulement), blocs, carnet de notes, plan avec un résumé des extensions de chaque activité. |
| `local_aibridge_get_module` | Instance complète, note, achèvement, accès décodé (activité surveillée, verrous, heures de cours), contenu propre au type (pages de leçon et sauts, structure du test et options des questions IA, relecture décodée, plugins et grille du devoir…), extensions : Correction IA, Tuteur IA et son brief, EFE, options surveillées et dates prévues, durée minimale, accès Internet, avancement. |
| `local_aibridge_get_lesson_file` | Une image d'une page de leçon, pour l'export PDF (10 Mo au plus). |
| `local_aibridge_get_questions` | Banques (`mod_qbank`, banques des tests), catégories, questions et export Moodle XML. |
| `local_aibridge_get_efe_competences` | Référentiel EFE proposé par `local_efenotes`. |

Les plugins lus sont détectés à l'exécution : aucun n'est requis. Chaque réponse est un champ
`json`. Sa structure varie selon le type d'activité et les plugins installés.

### Garde-fous

- **Aucune donnée nominative d'élève** : ni noms, ni copies, ni notes, ni conversations avec le
  tuteur. Les tiers-temps et les dérogations individuelles sont seulement comptés.
- **Aucun secret** : toute clé dont le nom contient `password` ou `secret`, ou finit par `pass`,
  `salt`, `token` ou `key`, est masquée (`[masqué]`). Les drapeaux associés restent lisibles
  (`apikey_override`).
- Capacité `local/aibridge:read` dans le cours : par défaut enseignant, enseignant éditeur et
  gestionnaire. Un rôle réduit à la lecture suffit : voir
  [`local/aibridge/README.md`](local/aibridge/README.md), étape 3.
- Service `local_aibridge` désactivé à l'installation, avec utilisateurs autorisés seulement, sans
  fonction du cœur ni téléchargement direct de fichiers.
- **Journal** de chaque appel (compte, fonction, cible, durée, résultat) : *Administration du site
  → Plugins → Plugins locaux → Journal du pont IA*. Conservation réglable (90 jours par défaut).
- Écriture : désactivée par défaut, limitée aux catégories bac à sable, tout y est créé masqué, et
  le pont ne supprime que ses propres brouillons, encore masqués et où aucun élève n'a travaillé.
  `moodle_deploy_module` déploie tout un module du
  skill « moodle-ciel » depuis son manifeste (leçon, questions, tests, TP, surveillance, Avancement).

**Guide d'utilisation (installation, phrases à dire à l'agent, dépannage) :
[`docs/guide-agent-moodle.md`](docs/guide-agent-moodle.md).**

Mise en service pas à pas : [`local/aibridge/README.md`](local/aibridge/README.md) (Moodle) et [`tools/moodle-mcp/README.md`](tools/moodle-mcp/README.md) (poste).

### Leçons imprimables (`local_lessonexport`)

[`local/lessonexport`](local/lessonexport/README.md) donne à chaque leçon une version imprimable, avec
la mise en page du thème (classes des parcours comprises) et des règles d'impression : A4, encadrés et
code jamais coupés, couleurs conservées. L'élève l'enregistre en PDF depuis son navigateur, pour une
trace hors ligne. Activable cours par cours ; respecte les restrictions d'accès et le mode examen.
Pour l'enseignant, l'outil MCP `moodle_export_lessons_pdf` produit en lot un PDF par leçon et un PDF du
parcours complet.

### Skill « moodle-ciel »

[`skills/moodle-ciel`](skills/moodle-ciel/SKILL.md) décrit comment concevoir un parcours BTS CIEL
au format des parcours existants : carte du parcours, leçons, QCM d'entraînement, TP avec Correction
IA, Tuteur IA et EFE, tests sommatifs surveillés, vidéo quand elle est pertinente, puis déploiement
par le pont. Ses réglages de référence ont été relevés dans Moodle sur les parcours Cyber et IA, puis
ajustés après une reproduction à l'aveugle du module M5 du parcours IA. Il sait aussi écrire une **grille
d'évaluation** (critères, niveaux, points, compétence EFE de chaque critère) et préparer un **projet GitHub**
confié à l'agent de correction ([`references/grilles.md`](skills/moodle-ciel/references/grilles.md)). Un script génère le Moodle XML
des questions (`scripts/build-questions.mjs`), un autre vérifie chaque module avant déploiement
(`scripts/check-module.mjs`).

Installation pour Claude Code et Codex (jonctions vers le dépôt) :

```powershell
powershell -ExecutionPolicy Bypass -File tools\install-skill.ps1
```

Les exemples tirés des vrais parcours (`templates/exemples-ia/`) restent hors du dépôt : ils
contiennent des questions de tests réels.

---

## Structure du dépôt

```
local/aifeedback/                  Bibliothèque partagée
├── classes/
│   ├── api.php                    Appel HTTP OpenAI (load balancer ou API externe) + JSON Schema + streaming
│   ├── lb/client.php              Client du load balancer (jobs, catalogue, capacité, consommation)
│   ├── lb/signature.php           Vérification HMAC des callbacks
│   ├── jobs.php                   File de jobs asynchrones : soumission, réception, réconciliation
│   ├── async_handler.php          Interface des handlers (build_request / complete / fail)
│   ├── stuck_source.php           Interface facultative : corrections en échec d'un handler
│   ├── failures.php               Corrections en échec ou bloquées, toutes activités confondues
│   ├── request.php                Demande de génération (messages, options, modèle, API externe)
│   ├── models.php                 Modèle par usage (repli : modèle des corrections)
│   ├── content_extractor.php      Extraction texte/PDF/DOCX/ZIP + images (vision)
│   ├── task/run_job.php           Tâche ad-hoc : prépare et soumet un job
│   ├── task/reconcile_jobs.php    Réconciliation avec le load balancer (toutes les 5 min)
│   ├── secret.php                 Chiffrement/déchiffrement de la clé API
│   ├── math.php                   round_up_quarter()
│   ├── quiz_grader.php            Base partagée des correcteurs IA pour quiz
│   ├── feedback_card.php          Rendu HTML des cartes de feedback
│   ├── prompt.php                 Consignes injectées (accessibilité dys, etc.)
│   ├── observer.php               Observer partagé des soumissions de quiz
│   └── admin/{encrypted_password,lb_model_setting}.php
├── callback.php                   Callbacks signés du load balancer (sans session)
├── servers.php                    État du serveur IA (API du load balancer + jobs Moodle)
├── failures.php                   Corrections IA en échec, tous cours confondus (relance groupée)
├── settings.php                   Tous les réglages globaux
├── retry.php                      Relance manuelle d'une correction IA
├── regrade.php                    Relance de la correction IA de tout un test
├── tests/                         PHPUnit : signature, réponses et flux SSE, file de jobs
└── version.php

mod/assign/feedback/ai/            Feedback IA des devoirs
├── classes/{job_handler,observer}.php
├── locallib.php / lib.php         Pilotage de la correction (délègue l'extraction à local_aifeedback)
├── db/{events,install,upgrade,access}.xml/php
└── settings.php

local/projectreview/               Agent de correction des projets (facultatif)
├── classes/
│   ├── collector.php / github.php Collecte : liens, API GitHub, ZIP et fichiers remis
│   ├── archive_builder.php / archive.php   Copie figée du travail, bornée, lue sans extraction
│   ├── people.php                 Auteurs Git réunis, puis remplacés par des lettres
│   ├── clock.php                  Heures des commits corrigées si l'horloge du poste était en avance
│   ├── facts.php                  Faits calculés sans IA
│   ├── workspace.php              Outils de lecture de l'agent et contrôle des preuves
│   ├── agent.php                  Consignes, tours, conclusion, commentaire final
│   ├── checker.php                Vérification des faits, une affirmation à la fois
│   ├── review.php / job_handler.php   Déroulement, file, reprise, résultat remis au devoir
│   ├── questions.php              Questions sur le barème, réponses, discussion
│   ├── harmony.php                Attente de la classe, comparaison, rappel de fin de séance
│   └── dossier.php                Rendu du dossier pour l'enseignant
├── view.php                       Dossier de l'agent (enseignants)
└── db/{install,upgrade,messages}.xml/php   Corrections, fiches, classes, notification

question/type/aiessay/             Question « composition » corrigée par IA
├── classes/job_handler.php        Schéma JSON et prompt par défaut (base : local_aifeedback\quiz_grader)
├── questiontype.php               Options, export/import Moodle XML sans la clé API
├── question.php / edit_aiessay_form.php / renderer.php
├── backup/moodle2/                Sauvegarde/restauration des options (duplication de test, import,
│                                  copie de cours) sans la clé API ; options par défaut si absentes
└── db/{install.xml, upgrade.php}

question/type/aishortanswer/       Question « réponse courte » corrigée par IA (même organisation)
├── classes/job_handler.php
├── questiontype.php / question.php / edit_aishortanswer_form.php / renderer.php
├── backup/moodle2/
└── db/install.xml

local/moodlesearch/                MoodleSearch : moteur de recherche Web sans IA
├── classes/
│   ├── searcher.php               Recherche : accès, cache, limites, Tavily, journal
│   ├── access.php                 Site activé, capacité, cohortes, mode examen, clé
│   ├── opnsense_bridge.php        Liste noire et ouverture via block_opnsenseaccess (facultatif)
│   ├── clicks.php                 Clics : résultat relu dans le journal, statut d'ouverture
│   ├── report.php / output.php    Rapports enseignant / site, rendu des résultats
│   └── task/purge_logs.php        Purge des traces anciennes
├── index.php                      Page de recherche
├── go.php / ajax_open.php / js/open.js   Clic, page d'attente, ouverture du site
├── report.php / cohorts.php       Traces des élèves, accès par cohorte
└── db/{install.xml,access.php,hooks.php,tasks.php}

local/classhours/                  Heures de cours : emploi du temps par cours
├── classes/
│   ├── schedule.php               Calcul des créneaux (groupes, fusion, périodes, fuseau serveur)
│   ├── store.php                  Écritures (créneaux, périodes, option EFE, exclusions)
│   ├── availability_json.php      Pose / retrait de la condition à la racine du JSON d'accès
│   ├── efe_bridge.php / efe_sync.php   Option EFE (local_efenotes facultatif)
│   ├── form/                      Formulaires d'ajout (créneau, ouverture, période fermée)
│   ├── gate.php                   Activités surveillées : ouvertures (cours, groupe, élève, durée, tiers-temps, code)
│   ├── plan.php / extratime.php / catchup.php   Dates prévues et options, tiers-temps, rattrapage
│   ├── gate_collector.php         Ramassage à la fermeture (tentatives, brouillons)
│   ├── supervised_view.php        Affichage partagé : page de pilotage, bloc, rafraîchissement
│   ├── external/supervised_refresh.php   Service web de rafraîchissement
│   └── task/                      sync_efe, collect_supervised, close_supervised
├── manage.php                     Page « Heures de cours » du cours
├── supervised.php                 Page « Activités surveillées » du cours (et affichage en grand)
├── code.php / catchup.php         Élève : saisie du code de séance, demande de rattrapage
└── backup/moodle2/                Sauvegarde : niveau cours et niveau activité

availability/condition/classhours/ Condition « Pendant les heures de cours »
├── classes/{condition,frontend}.php
└── yui/                           Formulaire (build = copie de src, pas d'étape de build)

availability/condition/supervised/ Condition « Activité surveillée »
├── classes/{condition,frontend}.php
└── yui/

blocks/supervised/                 Bloc « Activités surveillées » (élève, enseignant)

mod/quiz/accessrule/classhours/    Règle de test : fin de tentative à la fin du créneau (et tests surveillés)
├── rule.php
└── classes/task/close_expired_attempts.php

local/attemptcheck/                Contrôle des tentatives : hors créneau, tentatives suspectes
├── classes/
│   ├── collector.php              Tentatives, étapes des questions rédigées, journal
│   ├── analyser.php               Indicateurs (calcul pur : médianes, sauts de texte)
│   ├── checker.php                Collecte + indicateurs, activité par activité
│   ├── offslot.php                Hors créneau via local_classhours (facultatif)
│   ├── remover.php                Suppression d'une tentative / effacement d'une remise
│   ├── review.php                 Décisions « légitime », durée minimale par activité
│   ├── notifier.php / task/analyse_activity.php   Analyse après remise et notification
│   └── logs.php                   Lecture du journal standard
└── report.php                     Rapport du cours, confirmation de suppression

local/aibridge/                    Pont IA : services web pour Claude Code et Codex (lecture, écriture en bac à sable)
├── classes/
│   ├── external/                  Une classe par fonction (get_course, create_module, import_questions...)
│   ├── reader/                    Lecteurs : site, cours, activité, banques de questions (export XML)
│   ├── writer/                    Écriture : garde-fous, registre des brouillons, cours, activités, leçons,
│   │                              questions, structure des tests, surveillance et Avancement
│   ├── extension/                 Adaptateurs des plugins (Correction IA, tuteur, EFE, surveillées...)
│   ├── redactor.php               Masquage des secrets
│   ├── audit.php                  Journal des appels
│   └── task/purge_log.php
├── log.php                        Page « Journal du pont IA »
└── db/{access.php,install.xml,services.php,tasks.php}

local/lessonexport/                Leçons imprimables (version imprimable, PDF par le navigateur)
├── lesson.php, index.php          Une leçon ; les leçons du cours (liste, tout imprimer, activation)
├── classes/{exporter,course_settings,hook_callbacks}.php
└── styles.css                     Règles d'impression (A4, encadrés non coupés, couleurs)

tools/moodle-mcp/                  Serveur MCP local (Node ≥ 20, sans build) branché sur local_aibridge
├── src/{index,config,moodle-client,tools,snapshot,shape}.js
├── src/{deploy,roles,content}.js  Déploiement d'un module du skill depuis son manifeste
├── src/pdf.js                     Export PDF des leçons (Edge ou Chrome sans fenêtre)
└── test/                          node --test

tools/install-skill.ps1            Installe le skill pour Claude Code et Codex

skills/moodle-ciel/                Skill « parcours Moodle BTS CIEL » (Claude Code, Codex)
├── SKILL.md                       Déroulé : cadrage, carte, modules, contrôles, déploiement
├── references/                    Référentiel et codes EFE, anatomie d'un module, réglages par rôle,
│                                  HTML, vidéo, outils IA, déploiement
├── templates/                     Gabarits (leçon, TP, manifeste, vidéo, carte, fiche enseignant)
├── scripts/build-questions.mjs    Questions décrites en JavaScript → Moodle XML
├── scripts/check-module.mjs       Contrôle d'un module avant déploiement
└── agents/openai.yaml             Présentation du skill dans Codex
```

---

## Feuille de route

- [x] **Phase 0** — Feedback IA automatique des devoirs, file d'attente, publication
- [x] **Phase 1** — Surcharges par devoir + clé API chiffrée
- [x] **Phase 2** — Support de la vision (PDF / ZIP / images intégrées)
- [x] **Phase 3.A** — Extraction de l'infrastructure partagée dans `local_aifeedback`
- [x] **Phase 3.B** — Type de question `qtype_aiessay`
- [x] **Phase 3.C** — Type de question `qtype_aishortanswer` (réponse courte)
- [ ] **Phase 4** — Générateur d'exercices

---

## Licence

GPL v3 ou ultérieure, conformément à [Moodle](https://moodle.org/).
