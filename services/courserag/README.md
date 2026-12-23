# Recherche dans les cours pour le Tuteur IA

V1 textuelle pour Moodle 5.2 : le plugin `local_courserag` sélectionne et autorise les sources ;
le service extrait, indexe et recherche ; `local_aichat` ajoute les extraits à sa génération existante.
L'activation est désactivée par défaut au site et au cours. Aucun changement de modèle génératif.

## Installation du pilote

Prévoir une VM Debian amd64 avec Docker Engine et Compose, 4 vCPU, 8 Go RAM, 50 Go SSD.
Ces ressources sont une cible de départ, pas une capacité mesurée. Autoriser HTTPS depuis Moodle
vers la VM ; réserver son accès aux administrateurs et à Moodle au pare-feu. Qdrant et les embeddings
n'ont aucun port publié. Le réseau des conteneurs applicatifs n'a pas de sortie Internet.

1. Copier ce répertoire sur la VM. Copier `.env.example` en `.env` et appliquer `chmod 600 .env`.
2. Générer deux valeurs distinctes avec `openssl rand -hex 24` (instance) et
   `openssl rand -hex 32` (secret). Définir `RAG_INSTANCE` et `RAG_TOKEN` dans `.env`.
3. Fournir un certificat TLS reconnu par le serveur Moodle et définir les chemins
   `TLS_CERT_FILE` et `TLS_KEY_FILE`. Le certificat doit correspondre au nom DNS du service.
4. Construire et démarrer :

   ```sh
   docker compose build
   docker compose up -d
   docker compose logs --tail=50 api worker embeddings
   ```

   La construction télécharge E5 (révision `d128750597153bb5987e10b1c3493a34e5a4502a`)
   et BM25 (`22b8d2af71a76161e18dd432d2cee0eefa66e412`). Les modèles sont inclus dans
   l'image et chargés hors ligne. Une seule instance du worker et du service embeddings est prévue.
   Le premier chargement prend plus de temps qu'une recherche à chaud.
5. Dans un **Moodle de test**, installer `local/courserag`, mettre à jour `local/aichat`, puis
   exécuter `php admin/cli/upgrade.php --non-interactive`. La mise à jour du tuteur ajoute `ragrefs`
   aux messages ; les conversations existantes restent conservées.
6. Dans `config.php`, avant l'inclusion de `lib/setup.php` :

   ```php
   $CFG->local_courserag_instance = 'LA_MEME_VALEUR_QUE_RAG_INSTANCE';
   $CFG->local_courserag_token = 'LA_MEME_VALEUR_QUE_RAG_TOKEN';
   ```

7. Dans Administration > Plugins locaux > Ressources du cours pour le Tuteur IA, saisir
   l'URL HTTPS de la VM et activer le réglage du site. Vérifier `/health/ready` avec
   l'en-tête `Authorization: Bearer ...` depuis un outil serveur, sans publier le secret.
8. Restaurer une copie du cours 67, sans données utilisateurs, dans l'environnement de test.
   La restauration laisse son RAG désactivé : vérifier les ressources puis l'activer dans
   la navigation du cours. Le cron Moodle doit tourner chaque minute.
9. Attendre l'état « Prête » des sources et utiliser un compte étudiant de test inscrit,
   depuis un TP d'entraînement dont le tuteur est actif. Valider la recette ci-dessous avant
   activation des TP du cours réel. Le pont MCP n'est pas utilisé comme autorité d'accès.

Les archives individuelles peuvent être produites depuis la racine du dépôt avec
`python tools/build-courserag-release.py`. Moodle attend une archive par plugin.

## Périmètre pédagogique et droits

- Sources : pages, chapitres de livres, leçons linéaires de contenu non notées, fichiers PDF
  textuels/DOCX/TXT/Markdown des ressources Fichier et Dossier, fichiers de ces formats réellement
  liés par `@@PLUGINFILE@@` aux contenus pris en charge. Liens de référence vers la ressource Moodle
  ou le chapitre/page ; la position PDF est indiquée dans le libellé.
- Aucun quiz, corrigé, dépôt étudiant, fichier du tuteur, fichier de devoir, site externe,
  OCR, image ou exécution de code. Les fichiers externes de référentiel sont exclus.
- Leçons refusées : questions, branchements, mot de passe, minuterie, dépendance interne,
  note maximale non nulle, navigation aléatoire ou menu conditionnel. Dates d'ouverture/fermeture
  et restrictions Moodle sont vérifiées à la recherche. Aucun état de tentative n'est modifié.
- Les modules/sections cachés et chapitres cachés (y compris les enfants d'un chapitre caché)
  sont exclus même lors de l'inventaire administrateur. Les conditions de groupe, date,
  achèvement et disponibilité restent évaluées par Moodle pour l'utilisateur réel, ainsi que les
  dérogations de date, de durée et de mot de passe des leçons.
- Une sélection restrictive vide n'autorise rien. Les exclusions du cours sont prioritaires ;
  une sélection par devoir ne peut jamais ouvrir une source inaccessible à l'étudiant.
- Un document visible qui contient un corrigé dans son propre texte doit être exclu par
  l'enseignant : la V1 n'effectue pas de classification sémantique « cours ou corrigé ».

Limites d'extraction : fichiers de 20 Mo maximum, PDF de 500 pages maximum, DOCX décompressé de
50 Mo maximum, texte extrait de deux millions de caractères maximum. Un PDF sans texte suffisant
est signalé `pdf_needs_ocr` ; les PDF partiellement scannés ne fournissent que leur couche textuelle.
Les fichiers TXT et Markdown sont lus en UTF-8, en UTF-16 ou, à défaut, en Windows-1252.
Le tableau de suivi regroupe les ressources non prises en charge, masquées ou exclues.

## Fonctionnement et contrats

La session Moodle fournit cours, activité et identité. Le modèle ne choisit aucun de ces identifiants.
Avant la recherche, Moodle calcule les droits et les empreintes du contenu actuel ; après le retour
du service, il les recalcule pour les activités citées. Les empreintes utilisent HTML brut, titres, section, URL ou `contenthash` File API.
Même un changement sans événement empêche ainsi la réutilisation d'un ancien extrait.

Les événements Moodle mettent une synchronisation en file. L'inventaire complet toutes les 15 minutes
couvre les événements manqués ; les traitements distants en attente sont suivis toutes les minutes.
Les révisions sont croissantes. Les reprises sont idempotentes, les versions anciennes sont refusées,
et les suppressions produisent des tombstones persistants. SQLite protège la publication dans Qdrant :
une révision n'est recherchable qu'après publication complète. Une panne peut retarder l'indexation,
mais ne justifie pas de revenir à des permissions ou un contenu périmés.

Toutes les routes requièrent le secret serveur ; `instance` doit correspondre à `RAG_INSTANCE` :

| Route | Données |
|---|---|
| `POST /v1/ingestions` | `instance`, `course_id`, `source_id`, `revision`, `content_hash`, `title`, `section`, `format`, `content` en base64 ; réponse `{id}` |
| `GET /v1/ingestions/{id}` | `{id, revision, status, error}` ; états `queued`, `running`, `done`, `failed`, `superseded` |
| `DELETE /v1/sources/{id}` | `instance`, `course_id`, nouvelle `revision` ; réponse `{id}` |
| `POST /v1/search` | `instance`, `course_id`, `query`, `allowed: [{source_id, revision, content_hash}]`, `limit` (1–6) |
| `GET /health/ready` | Disponibilité Qdrant et embeddings ; 503 en cas d'indisponibilité |

La recherche utilise 20 candidats denses et 20 BM25, fusion RRF, filtrage par similarité dense brute
et déduplication, puis six extraits maximum. `MIN_DENSE_SCORE=0.78` est une valeur **initiale non calibrée**,
pas une probabilité de pertinence. Le tokenizer E5 contrôle la limite de 512 tokens ; la cible est
440 tokens, chevauchement maximal de 50 quand possible. Les blocs de code courts sont conservés ;
les blocs longs portent une mention de découpage. Les en-têtes des tableaux sont répétés.

La requête contient la question, le titre du devoir et la question précédente (4 000 caractères au
maximum). Moodle limite les extraits à 12 000 caractères, soit environ 3 000 tokens estimés.
L'attente HTTP est limitée à huit secondes, hors contrôles Moodle. Les requêtes étudiantes ont priorité
entre les passages d'indexation du modèle CPU ; un traitement déjà commencé termine son passage.

Le tuteur reçoit les documents dans un message de données, distinct du prompt système. Les références
cliquables sont assemblées par Moodle à partir des extraits transmis et séparées des références Web.
Sans source ou pendant une panne, le tuteur est invité explicitement à le signaler et reste utilisable.
Les outils Web gardent leurs réglages. Le mode « Prompt système seul » désactive le RAG.
Les extraits ne sont pas ajoutés au quota étudiant ; la question et la réponse affichée suivent le
quota existant. Les anciennes réponses liées à une source révoquée, ainsi que les réponses suivantes
susceptibles de la paraphraser, sont retirées du contexte futur. Les transcriptions déjà vues ne sont
pas effacées rétroactivement.

## Vérification et évaluation

Tests du service (sans modèle génératif, Qdrant local réel, embeddings de test déterministes) :

```sh
python -m venv .venv
.venv/bin/pip install '.[test]'
.venv/bin/python -m pytest -q
php tests/php_contract.php
```

`test_models.py` ajoute des contrôles hors ligne du vrai tokenizer E5 et de BM25 lorsque leurs
fichiers figés sont disponibles sous `.validation/e5` et `.validation/bm25`. Les autres tests
n'effectuent aucun téléchargement. Les tests PHP autonomes vérifient des contrats sur des doubles
Moodle ; ils ne prouvent pas le comportement des restrictions natives.

Dans l'installation Moodle de test avec PHPUnit configuré :

```sh
vendor/bin/phpunit local/courserag/tests/access_test.php
```

Le fichier `evaluation/cpp67.json` fournit 40 questions synthétiques, dont dix sans réponse attendue,
réparties à l'avance entre calibration et validation (15 répondables + 5 absentes par groupe).
Les références attendues se fondent sur les titres et notions des leçons du cours 67 consultées le
12 novembre 2026 ; elles doivent être revues si le cours évolue. Aucun contenu de copie étudiante.

1. Sur la copie de test, produire un manifeste des sources autorisées pour un étudiant test :
   `php local/courserag/cli/evaluation_manifest.php --cmid=ID_TP --userid=ID_ETUDIANT > manifest.json`.
   Les droits de cet étudiant doivent couvrir les dix leçons utilisées par les questions. Ne pas
   modifier les ACL de production pour faire passer le benchmark. Régénérer après toute modification.
2. Pour la calibration uniquement, mettre `MIN_DENSE_SCORE=0`, recréer le conteneur API, puis lancer :

   ```sh
   python evaluate.py --url https://rag.exemple.fr --manifest manifest.json \
     --split calibration --report calibration.json
   ```

   Fournir `RAG_TOKEN` par l'environnement. Le rapport propose le seuil maximisant l'abstention tout
   en conservant un rappel d'au moins 90 %, ou `null` si cet objectif n'est pas atteint.
3. Fixer le seuil retenu dans `.env`, recréer l'API et lancer `--split validation --threshold VALEUR`.
   Ne pas ajuster le seuil à partir des résultats de validation ; corriger les causes et préparer un
   nouveau jeu indépendant si nécessaire. Le rappel compare source attendue et termes du passage.
4. Tester la charge avec `--split validation --concurrency 25 --repeat 5`. Le rapport donne p95,
   erreurs, rappel et abstention. Il ne mesure pas le temps de génération LLM.

Recette humaine obligatoire sur le tuteur : références cliquables correctes, aucune référence
inventée, indices progressifs, aucune solution de TP évalué, questions ambiguës, instructions
malveillantes dans une ressource, absence de source, panne du service, arrêt pendant la recherche
et pendant le streaming. Vérifier un groupe différent, une condition d'achèvement, un chapitre
masqué, une fenêtre de leçon fermée et le mode examen surveillé. Tester aussi suppression/modification
pendant une recherche et restauration/duplication avec remappage des listes restrictives.

Objectifs : rappel@6 ≥ 90 % sur la validation, aucune fuite dans les scénarios d'accès, recherche
p95 < 5 s avec 25 utilisateurs simulés. Un échec bloque l'activation pédagogique, pas le tuteur existant.
Voir `VALIDATION.md` pour distinguer les vérifications exécutées de la recette restante.

## Exploitation, sauvegarde et retour arrière

- Suivi enseignant : sources prêtes, en attente, en erreur, dernier inventaire ; erreurs techniques
  réduites à des codes. `processing_failed` se réessaie via Moodle après 5 min, 30 min, 3 h puis 18 h ;
  au cinquième échec, le document reste en échec. Un fichier abîmé (`unreadable_file`) ou un PDF sans
  texte l'est dès le premier. Il est repris quand l'enseignant le modifie ou relance l'indexation.
  « Réindexer » incrémente les révisions et relance tout.
- Une panne (`service_unavailable`) se réessaie sans limite, un document à la fois.
  `address_blocked` : l'adresse du service est refusée par la sécurité HTTP de Moodle (réglage
  « Hôtes cURL bloqués »). `not_configured` : adresse ou secret manquant.
- Les logs du service indiquent cours, nombre de passages et temps de recherche, sans question,
  extrait, identité ou secret. Les questions ne sont pas persistées dans SQLite. Les corps d'ingestion
  sont supprimés après traitement ; l'index conserve uniquement le contenu pédagogique.
- Sauvegarder la base Moodle, les volumes `jobs` et `vectors`, `.env` et les certificats dans leur
  emplacement sécurisé. Pour une sauvegarde cohérente des volumes, arrêter API et worker avant la
  copie, puis les redémarrer. Les modèles sont reconstructibles depuis les révisions figées.
- Après perte de Qdrant : recréer sa collection et déclencher « Réindexer » sur les cours activés.
  Après restauration ancienne de Moodle/SQLite ou clonage d'environnement, utiliser un **nouvel
  identifiant d'instance partagé** et réindexer, pour ne jamais réutiliser des identités/révisions anciennes.
  Conserver les tombstones de l'instance active. Purger les anciennes instances hors ligne après vérification.
- Une restauration de cours conserve les exclusions, remappe les ressources sélectionnées et laisse
  un nouveau cours désactivé. Une duplication isolée ne réutilise pas les anciens identifiants des
  ressources absentes de la restauration : sa sélection reste restrictive et doit être revue.
- Pour changer de modèle ou d'algorithme de découpage, créer un nouveau nom de collection, puis réindexer.
  Ne jamais mélanger des vecteurs de modèles différents. Les fichiers `requirements*.lock` ciblent
  Linux amd64/Python 3.12 ; reconstruire et tester les images avant de remplacer les versions.
- Retour arrière immédiat : désactiver le réglage RAG du site ou du devoir. Le tuteur retrouve son
  fonctionnement existant. Ne pas supprimer la colonne `ragrefs` : elle protège le contexte historique.
  Pour retirer les données distantes d'un cours, désactiver ce cours et laisser le cron purger avant
  d'arrêter le service ou de désinstaller le plugin.
