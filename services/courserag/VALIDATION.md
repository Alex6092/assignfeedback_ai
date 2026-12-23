# État de livraison

## Version 0.1.1 — 23 décembre 2026

Plugin `local_courserag` 0.1.1 (2026122700), service 0.1.1 (API et worker ; image des embeddings
inchangée). Sur le poste de développement : 25 tests Python réussis ; dans un Moodle 5.2 de test,
26 vérifications réussies avec l'API, la file et le worker réels en HTTPS local, Qdrant en mémoire
et un modèle factice (documents illisibles, pannes, droits, dérogations de leçon, coût, cours
supprimé, mise à niveau). Rien n'a été essayé sur la VM ni avec les vrais modèles pour cette version.

## Version 0.1.0 — 12 novembre 2026

Service installé sur la VM Debian `172.29.254.23`
(8 vCPU, 16 Go de RAM, 100 Go SSD, CPU seul).
Le Moodle réel n'a pas été modifié ; seuls son inventaire et les leçons nécessaires au jeu
d'évaluation ont été consultés. Le raccordement de Moodle `172.29.254.1` sera effectué
par l'administrateur via SSH ; aucun accès SSH Moodle n'a été fourni à l'agent.

## Vérifications exécutées

Sur la VM, les cinq conteneurs ont démarré. E5 sur CPU et Qdrant ont indexé, retrouvé
et supprimé un document MQTT fictif. Le test a vérifié l'isolation par cours,
la liste de sources vide et le rejet d'un jeton invalide. Les 25 recherches
simultanées ont réussi (p95 2,619 s sur ce document). La connexion TLS à
l'adresse de l'API a été vérifiée depuis la VM et le frontal a renvoyé 403,
comme attendu pour une adresse autre que celle de Moodle.

| Vérification | Résultat et portée |
|---|---|
| Tests Python | **20 réussis** : API, autorisation par instance/cours/source/révision, révocation pendant une recherche, publication, suppression, idempotence, reprise, panne et confidentialité des questions |
| Qdrant | Client 1.16.2 en mode local réel ; vecteurs synthétiques déterministes. Fusion dense/BM25 testée, y compris un résultat lexical hors du top 20 dense |
| Extraction | HTML, tableaux, code avec indentation, DOCX et détection d'un PDF sans texte ; découpage des longs blocs sans troncature silencieuse |
| Modèles | Vrai tokenizer E5 et vrai BM25 français aux révisions figées téléchargés et testés hors ligne ; limite de 512 tokens contrôlée. Les poids E5 n'ont pas été chargés ici |
| Service embeddings | Contrats HTTP testés avec doubles d'inférence : préfixes query/passage, refus des passages trop longs, découpage complet puis lots de huit passages |
| PHP autonome | **15 vérifications réussies** sous PHP 8.3.36 : sélection, empreintes actuelles, visibilité, livres, leçons exclues, historique révoqué et contexte multimodal. Utilise des doubles Moodle |
| Syntaxe PHP | Tous les fichiers PHP ajoutés et modifiés contrôlés avec PHP 8.3 |
| JavaScript | `node --check local/aichat/js/chat.js` réussi |
| Schémas XML | Installation des deux plugins : XML lisible, colonnes des clés et index existantes |
| Docker Compose | YAML analysé : cinq services, seul le frontal TLS publie un port. Pas de construction ni de démarrage Docker local |
| Évaluation | 40 questions synthétiques vérifiées structurellement ; deux groupes fixes de 15 questions répondables et 5 absentes. Aucun score pédagogique annoncé |

Les deux avertissements pytest concernent une dépréciation interne de Starlette/AnyIO et
l'absence d'effet des index de payload dans Qdrant local. Ils ne constituent pas une mesure
du comportement du serveur Qdrant Docker.

## Réception à faire sur la VM et Moodle de test

1. Vérifier TLS depuis Moodle, la persistance des volumes et la reprise après
   redémarrage du worker.
2. Installer les plugins dans Moodle 5.2 et exécuter les tests PHPUnit de
   `local/courserag/tests/access_test.php`. Ils couvrent droits courants, sélection vide,
   exclusions, groupes, dates, chapitres masqués, leçons avec questions, fichiers liés et
   révocation de l'historique. Ils sont écrits mais n'ont pas été exécutés ici.
3. Vérifier les événements réels, les tâches ad hoc, le cron, les restaurations et duplications.
   Contrôler le remappage des listes de ressources ; un cours restauré reste désactivé.
4. Vérifier les conditions d'achèvement, les plugins d'heures de cours et le mode examen,
   ainsi que la révocation entre recherche et génération avec deux sessions concurrentes.
5. Exécuter calibration puis validation sur la copie du cours C++, et le test de 25 utilisateurs
   simultanés. Le seuil initial `0.78`, le rappel ≥ 90 % et le p95 < 5 s ne sont **pas validés**.
6. Contrôler dans le widget streaming, file d'attente, arrêt, panne, sources, pièces jointes,
   quotas et comportement pédagogique du modèle effectivement configuré.

Le guide `README.md` fournit les commandes et le scénario de réception. L'activation sur les TP
du cours réel intervient après cette recette ; la désactivation RAG conserve le tuteur existant.
