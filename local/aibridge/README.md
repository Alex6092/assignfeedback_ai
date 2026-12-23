# local_aibridge — Pont IA (Claude Code, Codex)

Ce plugin expose des services web pour qu'un agent IA (Claude Code, Codex) **lise** un cours Moodle
dans le détail, réglages de nos plugins compris, et y **crée des brouillons** dans un bac à sable.
L'agent y accède par le serveur MCP local [`tools/moodle-mcp`](../../tools/moodle-mcp/README.md).

L'écriture est désactivée par défaut. Une fois activée, elle reste limitée aux catégories bac à
sable, tout y est créé **masqué**, et le pont ne modifie ou ne supprime que ses propres brouillons,
encore masqués et où aucun élève n'a travaillé.

Le pont ne renvoie **aucune donnée nominative d'élève** et **aucun secret** : les clés d'API et les
mots de passe sont masqués. Chaque appel est inscrit au journal, refus compris.

---

## Configuration pas à pas (administrateur)

Les menus cités sont ceux de Moodle 5.2 en français.

### 1. Installer le plugin

1. *Administration du site → Plugins → Installer des plugins* : déposer `local_aibridge.zip`.
   À défaut, copier le dossier dans `public/local/aibridge` sur le serveur.
2. *Administration du site → Notifications* : valider l'installation.

### 2. Activer les services web

*Administration du site → Serveur → Services web → Vue d'ensemble* :

1. **Activer les services web** : *Oui*.
2. **Activer les protocoles** : activer **REST**.

### 3. Créer le compte de service

*Administration du site → Utilisateurs → Comptes → Ajouter un utilisateur* :

- Nom d'utilisateur : par exemple `claude.pont`.
- Authentification : comptes manuels, avec un mot de passe fort. Ce mot de passe ne sert jamais à
  l'agent : il utilise le jeton.

Lui donner ensuite, dans chaque cours à lire (par exemple les parcours Kali et IA), un **rôle réduit à
la lecture**. Le rôle « enseignant non éditeur » fonctionne aussi, mais il donne accès aux copies et aux
notes, dont le pont n'a pas besoin.

1. *Administration du site → Utilisateurs → Permissions → Définition des rôles* → **Ajouter un rôle**,
   archétype **Aucun**, puis **Continuer**.
2. Nom abrégé `pontlecture`, nom complet « Pont IA (lecture) », types de contexte : **Catégorie** et
   **Cours**.
3. Autoriser ces cinq capacités, et rien d'autre :

   | Capacité | Pourquoi |
   |---|---|
   | `local/aibridge:read` | lire un cours par le pont |
   | `moodle/course:view` | entrer dans le cours sans y être inscrit |
   | `moodle/course:viewhiddencourses` | lire un cours encore masqué |
   | `moodle/course:viewhiddensections` | lire les sections masquées |
   | `moodle/course:viewhiddenactivities` | lire les activités masquées |

4. Attribuer ce rôle au compte dans chaque cours à lire : page *Participants*, menu déroulant du haut →
   **Autres utilisateurs** → **Attribuer des rôles** (sans l'inscrire au cours). Ou dans une catégorie
   entière : *Permissions → Attribuer les rôles*.

La capacité `local/aibridge:read` est aussi donnée par défaut aux rôles enseignant, enseignant éditeur
et gestionnaire.

### 4. Donner la capacité `webservice/rest:use` (rôle système)

1. *Administration du site → Utilisateurs → Permissions → Définition des rôles* → **Ajouter un rôle**.
2. « Utiliser un rôle ou archétype » : **Aucun**, puis **Continuer**.
3. Remplir :
   - Nom abrégé : `pontia` ;
   - Nom complet : « Pont IA (services web) » ;
   - Types de contexte : **Système** uniquement.
4. Filtrer sur `webservice/rest:use` et cocher **Autoriser**, puis **Créer ce rôle**.
5. *Administration du site → Utilisateurs → Permissions → Attribution des rôles système* :
   choisir « Pont IA (services web) », puis ajouter `claude.pont`.

Ce rôle ne donne accès à aucun cours : il autorise seulement le protocole REST.

### 5. Activer le service et y autoriser le compte

*Administration du site → Serveur → Services web → Services externes* :

1. Ligne « Pont IA (Claude Code, Codex) » → **Modifier** :
   - cocher **Activé** ;
   - laisser **Utilisateurs autorisés seulement** coché ;
   - **Enregistrer les modifications**.
2. Même ligne → lien **Utilisateurs autorisés** : sélectionner `claude.pont`, puis **Ajouter**.
   Si une capacité manquante s'affiche sous le compte, revoir l'étape 4.

### 6. Créer le jeton

*Administration du site → Serveur → Services web → Gérer les jetons* → **Créer un jeton** :

| Champ | Valeur |
|---|---|
| Utilisateur | `claude.pont` |
| Service | Pont IA (Claude Code, Codex) |
| Restriction IP | Facultative : l'IP publique du poste ou de l'établissement |
| Valide jusqu'au | Cocher, et choisir une date (fin d'année scolaire par exemple) |

Copier le jeton **immédiatement** : Moodle ne l'affiche plus en entier ensuite. Ne jamais l'écrire
dans un fichier du dépôt.

Le service ne donne accès qu'aux fonctions du pont : ni fonction du cœur de Moodle, ni téléchargement
direct de fichiers. En cas de doute sur un jeton, le supprimer sur cette même page.

### 7. Vérifier

*Administration du site → Serveur → Services web → Vue d'ensemble*, étape **« Vérifier les
capacités de l'utilisateur »** : choisir `claude.pont` et le service. Moodle signale tout droit
manquant.

### 8. Déclarer le serveur MCP sur le poste

Voir [`tools/moodle-mcp/README.md`](../../tools/moodle-mcp/README.md). Pour Claude Code :

```bash
claude mcp add moodle --scope user -e MOODLE_URL=https://VOTRE-MOODLE -e MOODLE_TOKEN=VOTRE_JETON -- node "D:/MoodleAIFeedback/v2/assignfeedback_ai/tools/moodle-mcp/src/index.js"
```

Ouvrir ensuite une nouvelle session : l'outil `moodle_site_info` doit répondre.

### 9. Activer l'écriture en bac à sable (facultatif)

1. *Plugins locaux → Pont IA* : cocher **Autoriser l'écriture** et la (ou les) **catégorie(s) bac à
   sable**. Leurs sous-catégories en font partie.
2. Donner au compte de service le rôle **Gestionnaire** dans la catégorie bac à sable : *Cours →
   Gérer les cours et catégories → la catégorie → Attribuer les rôles*. Ce rôle porte
   `local/aibridge:write`, la création de cours et la gestion des activités, dans cette catégorie
   seulement.
3. Sur le poste, passer `MOODLE_MCP_READONLY=0` au serveur MCP (voir son README) et rouvrir la
   session : les outils `moodle_create_course`, `moodle_upsert_section`, `moodle_create_module` et
   `moodle_delete_draft` apparaissent.

Vérification : `moodle_site_info` indique `bridge.enablewrites = 1` et `canwrite: true` pour la
catégorie.

---

## Réglages du plugin

*Administration du site → Plugins → Plugins locaux → Pont IA (Claude Code, Codex)* :

| Réglage | Rôle |
|---|---|
| Autoriser l'écriture | Désactivé par défaut. Création de cours, de sections et d'activités masqués. |
| Catégories bac à sable | Les seules catégories (et sous-catégories) où le pont peut créer ou modifier. |
| Conservation du journal | 90 jours par défaut ; 0 = illimitée. |

Le **journal** est dans *Plugins locaux → Journal du pont IA* : compte, fonction, cours, durée,
résultat et message d'erreur de chaque appel, y compris ceux que les droits ou le bac à sable refusent.

## Fonctions

| Fonction | Contenu |
|---|---|
| `local_aibridge_get_site_info` | Version, plugins du projet, réglages utiles, thème et classes CSS des parcours. |
| `local_aibridge_list_courses` | Cours lisibles par le compte. |
| `local_aibridge_get_course` | Réglages, heures de cours, groupes (effectifs), blocs, plan avec extensions. |
| `local_aibridge_get_module` | Détail complet d'une activité et de ses extensions (Correction IA et sa vérification VM, tuteur, EFE, surveillée…). |
| `local_aibridge_get_lesson_file` | Une image d'une page de leçon (0.6.2), parmi celles que `get_module` liste, 10 Mo au plus. Sert à l'export PDF. |
| `local_aibridge_get_questions` | Banques, catégories, questions, export Moodle XML. |
| `local_aibridge_get_efe_competences` | Référentiel EFE (N1, N2, N3). |
| `local_aibridge_create_course` | Écriture : cours masqué dans une catégorie bac à sable (format Thématique, achèvement activé). |
| `local_aibridge_upsert_section` | Écriture : section créée si elle manque (masquée), nom et résumé. Une section vierge (ni nom, ni résumé, ni activité) est prise en charge de la même façon. Une section que les élèves voient, ou créée à la main, n'est jamais modifiée : seules les valeurs qu'elle a déjà sont acceptées (0.6.2). |
| `local_aibridge_create_module` | Écriture : activité masquée (page, étiquette, URL, leçon, test, devoir, vidéo + QCM `videoqcm`) par `create_module()` du cœur, avec les champs de son formulaire ; Tuteur IA et EFE par leurs propres champs, Correction IA écrite après coup. Une section qui manque est créée masquée. Les mots de passe, les clés et l'adresse d'un autre serveur d'IA (`apiurl`) sont ignorés, avec un avertissement : ils se règlent dans Moodle. |
| `local_aibridge_set_lesson_pages` | Écriture : remplace les pages d'une leçon du pont (boutons Suivant / Précédent / Terminer), avec les images qu'elles citent en relatif (`files`, voir ci-dessous). |
| `local_aibridge_import_questions` | Écriture : Moodle XML dans une catégorie de la banque du cours (banque « système » créée masquée si besoin ; catégorie refusée si elle contient déjà des questions, simulation comprise ; question qui désigne son propre serveur d'IA refusée). |
| `local_aibridge_set_quiz_layout` | Écriture : remplit un test vide du pont (questions fixes par `idnumber` et `categoryid`, tirages aléatoires par catégorie, mélange). `categoryid` est obligatoire quand plusieurs catégories du cours ont une question de même `idnumber` (0.6.2). |
| `local_aibridge_set_module_extras` | Écriture : activité surveillée (code de séance, mode examen, date prévue), activités à achever d'abord (`requires` : conditions d'accès « achèvement », ajoutées aux conditions existantes), durée minimale, Avancement (date de rendu ; jamais recopiée dans la fermeture d'un test), vérification VM d'un devoir (`vm`, 0.5.0 : champs absents gardés), grille d'évaluation (`rubric`) et agent de correction (`agent`) d'un devoir (0.6.0). |
| `local_aibridge_delete_draft` | Écriture : supprime une activité, une section vide ou un cours créés par le pont et encore masqués ; ou (0.3.4) une catégorie de questions créée par le pont (`questioncategory`), avec ses sous-catégories et leurs questions, si toutes viennent du compte du pont et ne servent plus, tirages aléatoires compris (supprimer d’abord le test), pour réimporter au même nom ; la dernière catégorie d'une banque est vidée, pas supprimée. |

Chaque fonction d'écriture accepte `dryrun` : Moodle vérifie les droits, le bac à sable et les
réglages, puis renvoie ce qu'il aurait fait, sans rien écrire. Garde-fous, vérifiés côté serveur :
écriture activée, catégorie bac à sable, capacité `local/aibridge:write` sur la catégorie,
`visible = 0` imposé à la création et vérifié après, EFE refusé sans compétence ou en code N1.

### Ce qui n'est plus un brouillon (0.6.2)

Masquer une activité après une séance n'en refait pas un brouillon. Le pont refuse de modifier ou de
supprimer, simulation comprise :

- une activité où quelqu'un d'autre que le compte du pont a une **remise**, une **tentative** ou une
  **note**, ou une leçon qu'un élève a parcourue. La prévisualisation d'un test et la relecture d'une
  leçon par l'enseignant ne comptent pas. Pour `videoqcm`, seules les notes du carnet sont vérifiées ;
- une **banque de questions** ou un **test** où sont rangées des questions créées ou modifiées par un
  autre compte, ou dont les questions servent ailleurs ;
- un **cours** qui contient l'un ou l'autre.

La suppression se fait alors dans Moodle, par l'enseignant.

### Vérification VM de la Correction IA (0.5.0)

Avec `assignfeedback_ai` 2.3.0, un devoir peut confronter le rapport de TP à la VM de cours de
l'élève (`local_proxmoxvm`). Le pont :

- **lit** les champs `vmcheck`, `vmwindow`, `vmchecks`, `vmexpected`, `vmscript` (dans
  `extensions.aifeedback.config`) et leur lecture par le plugin (`extensions.aifeedback.vm` :
  `checks`, `expected`, `script_bytes`, `errors`, `available`, `course_enabled`, `active`) ; le résumé
  de l'activité devient « Correction IA + vérification VM », suivi de « (… !) » en cas d'erreur de
  réglage, de plugin Proxmox absent ou de cours non activé ;
- **contrôle** ces champs avant d'écrire, à la création (`assignfeedback_ai_vm*` dans `settings`) comme
  dans `local_aibridge_set_module_extras` (clé `vm`, sans préfixe), simulation comprise, avec les
  classes du plugin : un bloc mal formé, une expression régulière invalide ou un script de plus de
  12 000 octets refusent l'écriture (`error_vmsettings`) ; `vmwindow` doit être un entier de 0 à 8760 ;
  le script est converti en fins de ligne Unix ;
- **avertit**, sans refuser : `attendu: active` (« inactive » le contient), commande qui modifierait la
  VM (elles s'exécutent en root : `systemctl restart`, `ufw allow`, `rm`, `sed -i`…), plugin Proxmox
  absent, vérification non activée dans le cours, vérification VM sans Correction IA.

Sans les classes de la vérification VM sur le site, `vmcheck = 1` est refusé (`error_vmplugin`) ; le
pont reste utilisable sans `local_proxmoxvm` (réglages enregistrés, avec un avertissement).

### Grille d'évaluation et agent de correction (0.6.0)

Une grille se donne à la création d'un devoir (clé `rubric` de `settings`) ou sur un brouillon existant
(clé `rubric` de `local_aibridge_set_module_extras`) :

```json
{"name": "Projet capteur", "criteria": [
  {"description": "Tests du programme", "efe": "C08.4.D2.T4", "levels": [
    {"score": 0, "definition": "Aucun test."},
    {"score": 4, "definition": "Chaque fonctionnalité a au moins un test."}]}]}
```

- Elle est écrite par le contrôleur de grille de Moodle, comme avec son éditeur, et devient la méthode
  d'évaluation du devoir.
- `efe` relie un critère à une compétence (configuration de `local_efenotes` 1.9.0) : le report se fait
  alors critère par critère. Il faut que l'EFE soit réglé sur le devoir ; sinon, un avertissement.
- **Refus** (`error_rubric`), simulation comprise : champ inconnu, moins de deux niveaux, points en double
  ou illisibles, texte vide, code EFE N1, devoir non noté, autre méthode d'évaluation en place, grille
  **déjà utilisée pour noter**, grille **retouchée par un enseignant** (sauf `"replace": true`).
- Capacité demandée en plus : `moodle/grade:managegradingforms`.
- `local_aibridge_get_module` renvoie la grille sous la même forme (`content.grading`), avec le code EFE
  de chaque critère.

L'agent de correction (`local_projectreview`) se règle par les champs `assignfeedback_ai_agentmode`,
`assignfeedback_ai_agentharmony` et `assignfeedback_ai_agentnotes` à la création, ou par la clé `agent`
(sans préfixe, champs absents gardés) ensuite. Avertissements : plugin absent, aucun jeton GitHub sur le
site, pas de grille, vérification VM sur le même devoir. Le jeton n'est jamais lu ni renvoyé.

### Compétences évaluées ou travaillées (0.6.1)

`efenotes_competence` se donne sur tout type d'activité ayant une description (pas les étiquettes). Avec
`efenotes_enabled = 1` (activité notée), la note part vers EFE et la description affiche « Compétence
évaluée ». Avec `efenotes_enabled = 0`, rien n'est envoyé et elle affiche « Compétence travaillée »
(`local_efenotes` 1.10.0 ; avant, les codes sont gardés sans être affichés). Les codes sont contrôlés
dans les deux cas. Ce sont ces compétences que l'IA reçoit : le champ `assignfeedback_ai_competencies`
n'existe plus (assignfeedback_ai 2.7.0).

### Images des leçons (0.3.3)

`local_aibridge_set_lesson_pages` reçoit, à côté des pages, `files` : une liste JSON
`[{"filename": "schema.png", "content": "<base64>"}]`. Pour chaque page, le pont remplace les `src`
relatifs des balises `<img>` (`images/schema.png`, `./schema.png`) dont le dernier segment est le nom
d'un fichier envoyé par `@@PLUGINFILE@@/schema.png`, et range le fichier dans la zone de fichiers de
la page (`mod_lesson`, `page_contents`, `itemid` = id de la page) ; une image citée par deux pages est
rangée dans les deux. Les commentaires HTML et les `src` absolus (`http:`, `data:`, `/…`,
`@@PLUGINFILE@@`) ne sont pas touchés. Le retour liste les images de chaque page, et avertit d'un
`src` relatif sans fichier envoyé (laissé tel quel) ou d'un fichier cité par aucune page (ignoré).

Garde-fous, en plus de ceux de toute écriture (brouillon du pont encore masqué) :

| Contrôle | Règle |
|---|---|
| Nom | lettres, chiffres, point, tiret, tiret bas ; extension `png`, `jpg`, `jpeg`, `gif` ou `svg` ; unique dans l'appel |
| Contenu | base64 valide ; PNG, JPEG et GIF reconnus par `getimagesize` et conformes à l'extension ; SVG en UTF-8 avec une balise `<svg>`, sans script, gestionnaire `on…`, `javascript:`, objet incorporé ni entité XML |
| Poids | 2 Mo par image (ou moins si la limite du site, du cours ou de PHP est plus basse), 4 Mo et 40 images par appel : la requête, en base64, reste sous un `post_max_size` de 8 Mo |

Le journal ne garde que le nombre d'images, jamais leur contenu.

## Dépannage

| Symptôme | Cause probable |
|---|---|
| `Jeton invalide ou expiré` | Jeton supprimé, expiré ou créé pour un autre service. |
| `Accès refusé` (accessexception) | Service désactivé, ou compte absent des utilisateurs autorisés. |
| `webservice/rest:use` manquant | Rôle système de l'étape 4 non attribué. |
| `Droit manquant` / pas d'accès au cours | Compte non inscrit au cours. |
| Aucune ligne au journal | L'appel n'atteint pas le plugin : vérifier l'URL et les étapes 2 et 5. |
| `L'écriture par le pont est désactivée` | Réglage « Autoriser l'écriture » décoché (étape 9). |
| `n'est pas un bac à sable du pont` | Le cours ou la catégorie visés sont hors des catégories bac à sable. |
| `local/aibridge:write` manquant | Rôle Gestionnaire non attribué au compte dans la catégorie bac à sable. |
| `Unexpected keys (files)` sur les pages d'une leçon | Pont antérieur à 0.3.3 sur le site : le mettre à jour pour envoyer les images. |
| `Image … trop lourde` / `illisible` | Réduire ou compresser l'image (une capture passe souvent mieux en JPG) ; vérifier que l'extension correspond au format. |
| `Des élèves ont déjà travaillé dans cette activité` | Elle a été publiée, puis remasquée : ce n'est plus un brouillon. La modifier ou la supprimer dans Moodle. |
| `La section … est visible par les élèves, ou n'a pas été créée par le pont` | Reprendre son nom actuel dans le manifeste, sans résumé, ou la modifier dans Moodle. |
| `Plusieurs catégories du cours ont une question d'idnumber …` | Un ancien import est resté dans le cours : préciser `categoryid`, ou supprimer l'ancienne catégorie. |
| Outils d'écriture absents dans l'agent | `MOODLE_MCP_READONLY` n'est pas à `0` sur le poste, ou la session n'a pas été rouverte. |
