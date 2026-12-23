# Installation interne — 12 novembre 2026

VM Debian 12 `debian@172.29.254.23` : 8 vCPU, 16 Go RAM, 100 Go SSD, sans GPU.
Moodle : `172.29.254.1`. API prévue : `https://172.29.254.23`.

Répertoire serveur : `/opt/moodle-courserag/courserag`.
Docker Debian et Compose v1 sont installés. Utiliser :

```bash
cd /opt/moodle-courserag/courserag
sudo docker-compose -p moodle-courserag -f compose.deploy.yml ps
```

Le fichier de déploiement dérive de `compose.yml`, sans la clé `name` incompatible
avec Compose v1. Embeddings : 6 CPU, 8 Go maximum, 6 threads. Qdrant : 3 Go maximum.
Le frontal publie uniquement `172.29.254.23:443` et autorise uniquement l'adresse
source `172.29.254.1`. Les autres services restent sur le réseau Docker interne.

Mise à jour du service : remplacer seulement le dossier `courserag/` et `pyproject.toml`, porter
l'image de `api` et `worker` à `moodle-courserag:0.1.1` dans `compose.deploy.yml`, puis :

```bash
sudo docker-compose -p moodle-courserag -f compose.deploy.yml build api
sudo docker-compose -p moodle-courserag -f compose.deploy.yml up -d --no-deps api worker
sudo docker-compose -p moodle-courserag -f compose.deploy.yml restart gateway
```

Le frontal cherche l'adresse de l'API à son démarrage : sans ce dernier redémarrage, il peut répondre
502. Avant la mise à jour, copier le dossier du service, la base des travaux et le volume `vectors`
(conteneur `qdrant` arrêté). Pour revenir en arrière : remettre ces copies et l'image précédente.

L'image des embeddings (`moodle-courserag-embeddings:0.1.0`) ne change pas : ne pas la reconstruire,
sa construction télécharge les modèles. La base des travaux se met à niveau seule au démarrage.

Les secrets sont générés sur la VM et conservés dans `.env` (root, mode 600).
Les certificats se trouvent dans `/etc/ssl/courserag`. La clé de l'autorité reste
sur la VM. Seul le certificat public est disponible dans `/home/debian/courserag-ca.crt`.
Le certificat serveur contient l'IP dans son SAN ; aucune désactivation de TLS n'est nécessaire.

## Sur Moodle (Debian/Ubuntu)

```bash
scp debian@172.29.254.23:/home/debian/courserag-ca.crt /tmp/courserag-ca.crt
sudo install -m 0644 /tmp/courserag-ca.crt /usr/local/share/ca-certificates/courserag-ca.crt
sudo update-ca-certificates
```

Après démarrage du service, vérifier sans transmettre de secret :

```bash
curl --silent --show-error --output /dev/null --write-out '%{http_code}\n' https://172.29.254.23/health/ready
```

Le résultat attendu sans jeton est **401**. Cela valide TLS et l'accès réseau,
pas la disponibilité des modèles. Un 403 indique une adresse source non autorisée.
Si PHP utilise son propre magasin de certificats ou fonctionne en conteneur,
installer également l'autorité dans cet environnement.

Installer et configurer les plugins selon `README.md`. Les identifiants serveur
doivent être transférés confidentiellement dans `config.php`, jamais dans le navigateur
ni dans le dépôt. L'activation sur les cours attend les vérifications Moodle et
la calibration du jeu d'évaluation.

## Test VM

`deployment_smoke.py` s'exécute dans le conteneur API. Il utilise son environnement
sans afficher les secrets. Il indexe un document MQTT fictif, vérifie la recherche,
les restrictions et 25 requêtes simultanées, puis supprime la source de test.
Ce test réduit ne mesure pas la qualité pédagogique ni les performances d'un corpus réel.
Consulter `VALIDATION.md` pour distinguer les vérifications réalisées et restantes.
