# moodle-mcp — relier Claude Code et Codex à Moodle

Serveur MCP local (stdio) qui donne à un agent IA un accès **en lecture** à un site Moodle
équipé du plugin [`local_aibridge`](../../local/aibridge). L'agent voit un cours dans le détail,
réglages de nos plugins compris : Correction IA, Tuteur IA et son brief, EFE, activités
surveillées, verrous, durée minimale, questions IA, etc. Avec `MOODLE_MCP_READONLY=0`, il peut
aussi **créer des brouillons masqués** dans les catégories bac à sable du pont.

```
Claude Code / Codex ──stdio──> moodle-mcp (Node ≥ 20) ──HTTPS POST + jeton──> Moodle : local_aibridge
```

Le pont ne renvoie **aucune donnée nominative d'élève** : ni noms, ni copies, ni notes, ni
tiers-temps individuels. Il ne renvoie **aucun secret** non plus : les clés d'API et les mots de
passe de test sont masqués. Chaque appel est inscrit au journal du pont, dans Moodle.

## Outils

| Outil | Rôle |
|---|---|
| `moodle_site_info` | Version de Moodle, plugins du projet et leur version, réglages utiles, thème et classes CSS des parcours, état du pont. À appeler en premier. |
| `moodle_list_courses` | Cours lisibles par le pont, avec filtre texte. |
| `moodle_get_course` | Réglages du cours, heures de cours, groupes, blocs, plan (sections et activités) avec le résumé des extensions de chaque activité. |
| `moodle_get_module` | Détail complet d'une activité : instance, note, achèvement, accès, contenu (pages de leçon, structure du test, plugins du devoir, grille…), extensions. Correction IA avec vérification VM : champs `vmcheck`, `vmwindow`, `vmchecks`, `vmexpected`, `vmscript` dans `config`, et leur lecture par le plugin dans `vm` (nombre de vérifications, de traces attendues, taille du script, erreurs, `local_proxmoxvm` présent, cours activé). |
| `moodle_get_questions` | Banques, catégories, questions, export Moodle XML (options IA comprises, sans clé). |
| `moodle_get_efe_competences` | Référentiel EFE (N1, N2, N3) proposé par `local_efenotes`. |
| `moodle_snapshot_course` | Écrit tout un cours sur le disque (plan `README.md`, JSON, HTML bruts, XML, SCSS du thème) pour le comparer aux fichiers sources d'un parcours. |
| `moodle_export_lessons_pdf` | Un PDF par leçon et un PDF du parcours complet, avec la mise en page de Moodle (feuille de style du thème, règles d'impression de `local_lessonexport`), images comprises (pont 0.6.2 au moins). Ni script, ni fichier du poste cité par une leçon ne passent dans le PDF. Imprimé par Edge ou Chrome sans fenêtre, avec un profil temporaire (`MOODLE_PDF_BROWSER` pour un autre navigateur). Ne modifie rien dans Moodle. |

Les contenus HTML longs sont tronqués par défaut (`html: "truncate"`), pour ne pas dépasser la
taille maximale d'une réponse d'outil. Pour le texte intégral, passer `html: "full"`, ou faire un
snapshot.

Outils d'écriture, proposés seulement avec `MOODLE_MCP_READONLY=0` (et refusés par Moodle hors bac
à sable ou si l'écriture n'y est pas activée) :

| Outil | Rôle |
|---|---|
| `moodle_create_course` | Cours masqué dans une catégorie bac à sable. |
| `moodle_upsert_section` | Section créée si elle manque (masquée), nom et résumé (`summary_file` : un fichier HTML). Une section visible par les élèves, ou créée à la main, n'est jamais modifiée (pont 0.6.2). |
| `moodle_create_module` | Activité masquée (`page`, `label`, `url`, `lesson`, `quiz`, `assign`, `videoqcm`) : `settings` = champs du formulaire Moodle de l'activité ; `settings_files` lit un champ dans un fichier (HTML du skill : contenu entre les marqueurs). Champs `assignfeedback_ai_vm*` d'un devoir contrôlés par le pont (0.5.0) : une erreur de lecture refuse la création, simulation comprise. `rubric_file` : grille d'évaluation du devoir (pont 0.6.0). Compétences : `efenotes_competence` (codes EFE), avec `efenotes_enabled` à 1 si la note est reportée, 0 sinon ; la Correction IA lit ces codes, son ancien champ `assignfeedback_ai_competencies` n'existe plus. |
| `moodle_set_lesson_pages` | Pages d'une leçon depuis `lecon.html` (un bloc entre marqueurs = une page, titre = `<h1>`), avec les images qu'elles citent en relatif (`images/…` : PNG, JPG, GIF, SVG ; 2 Mo par image, 4 Mo par leçon ; pont 0.3.3 au moins). |
| `moodle_import_questions` | Fichier Moodle XML → catégorie de la banque du cours (`split_ai` : questions IA dans « <catégorie> — IA »). |
| `moodle_set_quiz_layout` | Questions d'un test vide : fixes par idnumber et `categoryid` (celui que renvoie l'import), ou tirées au hasard dans une catégorie. |
| `moodle_set_module_extras` | Activité surveillée, activités à achever d'abord (`requires`), durée minimale, Avancement, vérification VM d'un devoir (`vm`, `vm_files` ; champs absents gardés ; pont 0.5.0), agent de correction (`agent` ; pont 0.6.0). |
| `moodle_set_rubric` | Grille d'évaluation d'un devoir : critères, niveaux, points, compétence EFE par critère, depuis `grille.json` (`file`) ou en ligne (`rubric`). Refusé si la grille a déjà servi à noter ; `replace` pour une grille retouchée par un enseignant. Pont 0.6.0. |
| `moodle_deploy_module` | Déploie tout un module du skill depuis `module.deploy.json` (réglages de chaque rôle dans `src/roles.js`, images de la leçon comprises, liens `@@CM:clé@@` et `@@CM:cmid@@` remplacés par l'URL des activités ; TP avec `vm` : fichiers `vm-verifications.txt`, `vm-attendues.txt`, `vm-script.sh` de son dossier ; `rubric` : `grille.json` ; `agent` : `agent.txt` ; `efe` : compétences évaluées, ou travaillées avec `"report": false` ; un ancien `competences.txt` est ignoré), relit et renvoie les écarts. Si une étape échoue en route, l'erreur liste les activités et les catégories déjà créées. |
| `moodle_delete_draft` | Supprime un brouillon du pont encore masqué (activité, section vide, cours), sauf si un élève y a travaillé, ou une catégorie de questions du pont dont les questions ne servent plus (`questioncategory`, pont 0.3.4 au moins). |

Tous acceptent `dry_run: true` : Moodle vérifie tout et renvoie ce qu'il ferait, sans rien écrire.

## 1. Côté Moodle (une fois, par l'administrateur)

1. Copier `local/aibridge` du dépôt dans `public/local/aibridge` du site (Moodle 5.x), puis
   **Administration du site → Notifications**.
2. **Administration du site → Serveur → Services web → Vue d'ensemble** : activer les services web
   et le protocole **REST**.
3. Créer un compte de service, par exemple `claude.pont` (authentification manuelle, mot de passe
   fort). Lui donner dans les cours à lire un rôle réduit à la lecture : les cinq capacités sont dans
   [`local/aibridge/README.md`](../../local/aibridge/README.md), étape 3.
4. **Services externes** : activer le service **« Pont IA (Claude Code, Codex) »**, puis dans
   **Utilisateurs autorisés**, ajouter `claude.pont`. Le compte a aussi besoin de la capacité
   `webservice/rest:use`, par exemple via un rôle système dédié.
5. **Gérer les jetons** : créer un jeton pour `claude.pont`, sur ce service, avec une **date
   d'expiration**. Restreindre l'IP si possible.
6. Vérifier : **Administration du site → Plugins → Plugins locaux → Journal du pont IA**. Les
   appels y apparaissent dès le premier usage.

## 2. Installer le serveur (une fois, sur le poste)

```bash
cd tools/moodle-mcp
npm install
npm test
```

## 3. Déclarer le serveur

Variables d'environnement :

| Variable | Rôle |
|---|---|
| `MOODLE_URL` | Adresse du site, en `https` (par exemple `https://moodle.lycee.fr`). |
| `MOODLE_TOKEN` | Jeton du service `local_aibridge`. **Ne jamais le committer.** |
| `MOODLE_TIMEOUT_MS` | Délai maximal d'un appel, par défaut `120000`. |
| `MOODLE_ALLOW_HTTP` | `1` pour accepter `http` sur un réseau de confiance. Sinon, `http` n'est accepté que pour `localhost`. |
| `MOODLE_MCP_READONLY` | Lecture seule par défaut. Les outils d'écriture ne sont proposés qu'avec `0` (le `.mcp.json` du dépôt lit cette variable dans l'environnement Windows). |

### Claude Code

```bash
claude mcp add moodle --scope user -e MOODLE_URL=https://moodle.lycee.fr -e MOODLE_TOKEN=VOTRE_JETON -- node "D:/MoodleAIFeedback/v2/assignfeedback_ai/tools/moodle-mcp/src/index.js"
```

Puis redémarrer la session et vérifier avec `/mcp` que `moodle` est connecté.

### Codex

Dans `~/.codex/config.toml` :

```toml
[mcp_servers.moodle]
command = "node"
args = ["D:/MoodleAIFeedback/v2/assignfeedback_ai/tools/moodle-mcp/src/index.js"]
env = { MOODLE_URL = "https://moodle.lycee.fr", MOODLE_TOKEN = "VOTRE_JETON" }
```

Ou, en une commande :

```bash
codex mcp add moodle --env MOODLE_URL=https://moodle.lycee.fr --env MOODLE_TOKEN=VOTRE_JETON -- node "D:/MoodleAIFeedback/v2/assignfeedback_ai/tools/moodle-mcp/src/index.js"
```

## 4. Premier essai

Demander à l'agent :

> Avec le serveur moodle, donne-moi les informations du site, puis photographie le cours
> « Parcours Cyber Kali » dans `C:\Users\alexg\Desktop\Nouveaux cours\_snapshots`.

Le snapshot crée un dossier au nom abrégé du cours :

```
README.md                plan du cours, extensions de chaque activité, liens
site.json, course.json   site et cours
theme/                   « Code SCSS initial » et « SCSS brut » du thème
modules/*.json           détail de chaque activité
contenus/*/*.html        HTML brut : pages de leçon, pages, consignes (@@PLUGINFILE@@ conservé)
questions/*.xml          questions de chaque test (ordre des emplacements) et de chaque banque
efe-competences.json     référentiel EFE
```

## Dépannage

| Message | Cause probable |
|---|---|
| `Jeton invalide ou expiré` | Jeton supprimé, expiré, ou créé pour un autre service. |
| `Accès refusé : le service « local_aibridge » doit être activé…` | Service désactivé, ou compte absent des utilisateurs autorisés. |
| `Droit manquant…` / `n'a pas accès à ce cours` | Le compte n'est pas inscrit au cours, ou n'a pas `local/aibridge:read`. |
| `Réponse non JSON` | Site en maintenance, ou URL qui ne pointe pas sur la racine de Moodle. |
| `Moodle redirige vers …` | `MOODLE_URL` n'est pas l'adresse finale du site (`http` au lieu de `https`, `www` en trop…) : mettre celle du message. |
| `Moodle injoignable` | Réseau, VPN, certificat, ou `MOODLE_URL` erronée. |
