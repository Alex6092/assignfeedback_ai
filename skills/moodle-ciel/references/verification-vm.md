# Vérification VM : confronter le rapport de TP à la VM de cours

## Sommaire

1. Ce que fait la vérification
2. Quand l'activer
3. Fichiers et manifeste
4. Vérifications d'état : `vm-verifications.txt`
5. Traces attendues : `vm-attendues.txt`
6. Script d'analyse : `vm-script.sh`
7. Modèles SécuVM
8. Pièges
9. Contrôle, déploiement, ce que fait l'enseignant

## 1. Ce que fait la vérification

Dans un parcours où chaque élève travaille sur **sa VM de cours** (`local_proxmoxvm`, une VM par élève
et par cours, parcours SécuVM par exemple), la Correction IA d'un TP peut confronter le rapport rendu à la
VM réelle. À la **remise**, Moodle inspecte la VM par l'agent invité QEMU (sans réseau ni SSH) ; il la
démarre si elle est éteinte, sans l'ouvrir à l'élève, puis la rééteint. L'inspection lit :

- la **trace** de la période : commandes tapées avec leur heure (kit de traçabilité, historiques du
  shell), sudo, paquets installés, connexions, services, fail2ban, fichiers modifiés ;
- l'**état** de la VM, par les vérifications et le script que l'enseignant a écrits pour ce TP
  (sections 4 à 6), exécutés **en root**.

Moodle compare ensuite, sans IA : commandes citées dans le rapport et retrouvées dans la trace, invites
et adresses des captures (une capture prise sur la machine d'un camarade a un autre nom d'hôte),
traces attendues, résultat de chaque vérification. Le tout est transmis à la Correction IA, qui rend
un verdict (`concordant`, `partiel`, `discordant`, `indetermine`) et **en tient compte dans la note** :
une étape du rapport que rien ne confirme, ou une configuration revendiquée qu'une vérification
contredit, est « non prouvée ». Si la VM n'a pas pu être lue (agent muet, pas de VM), le verdict est
`indetermine`, **sans pénalité**.

Ce que voit qui :
- **l'enseignant** : un badge dans le tableau des notes et le panneau « Vérification de la VM de cours »
  (vérifications, script, commandes retrouvées, chronologie) ; « Revérifier la VM » relance une
  inspection (état actuel) ;
- **l'élève** : un avertissement sur le devoir (ses commandes sont enregistrées, la VM est vérifiée
  à la correction) ; jamais le verdict ni le panneau. Son feedback reste factuel, sans accusation.

La preuve est **figée à la remise** : une recorrection la réutilise. L'élève est root dans sa VM : un
élève déterminé peut falsifier la trace ; le dispositif attrape le copier-coller du cours, le rapport
généré, les captures d'une autre machine, et signale une trace vide face à un rapport complet.

Prérequis sur le site : `assignfeedback_ai` 2.3.0, `local_proxmoxvm` 0.7.0 avec la vérification
**activée dans le cours** et le kit de traçabilité installé dans les VM (§ 9), `local_aibridge` 0.5.0
pour le déploiement.

## 2. Quand l'activer

| TP | Vérification VM |
|---|---|
| TP évalué ou bonus fait sur la VM de cours (durcissement SSH, fail2ban, pare-feu, routage, services…), avec un rapport (PDF avec captures, ou texte en ligne) | **oui** |
| TP d'entraînement (maison) | non par défaut : l'IA y est tolérée, et chaque remise réveille une VM (charge du cluster) ; seulement si l'enseignant le demande |
| TP fait ailleurs que sur la VM de cours (autre VM, Packet Tracer, code compilé, analyse de document) | non : la VM ne prouve rien |
| TP qui casse ou réinitialise la VM | non |

La VM de cours sert à **plusieurs TP successifs** : limite la trace à la séance du TP
(`window_hours`, 4 pour un TP évalué en séance de 3 h), et vérifie l'état que **ce** TP doit établir.

## 3. Fichiers et manifeste

Dans le dossier du TP (`tpe1/`, `tpb/`…), à côté de la consigne, trois fichiers **facultatifs** :

| Fichier | Champ de la Correction IA | Contenu |
|---|---|---|
| `vm-verifications.txt` | Vérifications d'état (`vmchecks`) | blocs `[libellé]` / `cmd:` / `attendu:` (§ 4) |
| `vm-attendues.txt` | Traces attendues (`vmexpected`) | une commande attendue dans l'historique par ligne (§ 5) |
| `vm-script.sh` | Script d'analyse (`vmscript`) | bash, avec `ok`, `ko`, `info`, `check` (§ 6) |

Dans le manifeste, sur l'activité du TP : `"vm": true`, ou `"vm": { "window_hours": 4 }` (trace des
4 heures avant la remise ; 0 ou absent : depuis l'ouverture des remises, 7 jours sans date d'ouverture).
Sans `vm`, les fichiers sont ignorés (avertissement). Avec `make-tpe.mjs`, écris-les dans
`tp-evalues.mjs` :

```js
vm: {
  window_hours: 4,
  verifications: `[fail2ban actif]
cmd: systemctl is-active fail2ban
attendu: re:^active$`,
  attendues: 'fail2ban-client status sshd',
  script: 'check "Configuration sshd valide" sshd -t',
},
```

Le script génère les trois fichiers, `vm` dans `tp-evalues.deploy.json`, et une section « Vérification
VM » dans la fiche enseignant.

## 4. Vérifications d'état : `vm-verifications.txt`

```
# Une vérification par bloc ; les lignes en # sont des commentaires.
[fail2ban actif]
cmd: systemctl is-active fail2ban
attendu: re:^active$

[Connexion root SSH interdite]
cmd: sshd -T | grep -i '^permitrootlogin'
attendu: permitrootlogin no

[Ports en écoute]
cmd: ss -tlnp
```

- **Libellé** : court (60 octets au plus), unique (sinon suffixé « #2 ») ; c'est ce que l'enseignant lit
  dans le panneau. `@script` est réservé.
- **`cmd:`** : **une** ligne (1000 caractères au plus), lancée par `bash --noprofile --norc -c` en root,
  environnement propre (`PATH` système, `LANG=C.UTF-8`) ; tubes, `&&` et `;` permis ; 15 s par
  commande, 90 s pour toutes ; 4 Ko de sortie gardés. Une seule `cmd:` par bloc.
- **`attendu:`** (facultatif, répétable : toutes les conditions doivent être vraies), sur la sortie
  standard et la sortie d'erreur réunies :

  | Forme | Réussit quand |
  |---|---|
  | `texte` | la sortie **contient** le texte (casse et espaces ignorés) |
  | `re:regex` | la sortie correspond à l'expression régulière (PCRE, insensible à la casse, `^` et `$` en début et fin de **ligne**) |
  | `exit:N` | le code de sortie vaut N |
  | `!…` | négation de l'une des formes ci-dessus |

- **Sans `attendu:`**, la sortie est transmise à l'IA à titre d'**information** (non comptée) : utile pour
  `ss -tlnp`, `ufw status numbered`, qu'elle rapproche du rapport.
- 30 vérifications au plus. Un bloc mal formé fait **refuser** le déploiement par le pont (le formulaire
  de Moodle, lui, l'ignore en le signalant).

## 5. Traces attendues : `vm-attendues.txt`

Une ligne par commande que le TP doit avoir fait taper : un **fragment** (retrouvé dans une commande
de la trace, après normalisation de `sudo`, des espaces et des guillemets) ou `re:regex`. 50 au plus.

```
fail2ban-client status sshd
re:ufw\s+(allow|limit)\s+22
```

À réserver aux commandes **incontournables** : un élève peut atteindre le bon état par une autre voie
valable (éditer un fichier plutôt que lancer une commande). L'état se prouve mieux par une vérification.

## 6. Script d'analyse : `vm-script.sh`

Pour les contrôles qu'une ligne ne suffit pas à écrire (boucles, plusieurs fichiers, comparaisons). Le
script s'exécute **avant** les vérifications, en root, 60 s au plus, 32 Ko de sortie ; 12 000 octets au
plus (fins de ligne Unix : le déploiement convertit). Quatre fonctions sont définies avant lui :

| Appel | Résultat |
|---|---|
| `ok "libellé" ["détail"]` | point réussi |
| `ko "libellé" ["détail"]` | point échoué |
| `info "libellé" ["détail"]` | information (non comptée) |
| `check "libellé" commande args…` | réussi si la commande sort avec 0, échoué sinon ; sa sortie devient le détail |
| `check "libellé" "chaîne"` | idem, la chaîne est évaluée par bash : tubes, `&&`, fonctions du script |

Chaque appel devient une ligne du panneau, et les points réussis ou échoués comptent avec les
vérifications d'état ; le reste de la sortie (6 000 caractères) va tel quel à l'IA.

```bash
# Durcissement SSH du TP évalué M3.1
check "Configuration sshd valide" sshd -t
for opt in "permitrootlogin no" "passwordauthentication no" "pubkeyauthentication yes"; do
  check "sshd : $opt" "sshd -T | grep -qx '$opt'"
done
keys=$(find /root /home -maxdepth 3 -name authorized_keys -size +0 2>/dev/null)
if [ -n "$keys" ]; then ok "Clé publique déposée" "$keys"; else ko "Clé publique déposée" "aucun authorized_keys non vide"; fi
info "Prison sshd" "$(fail2ban-client status sshd 2>&1 | head -n 12)"
```

Préfère une vérification d'état quand une ligne suffit : elle se lit mieux dans le panneau (attendu et
sortie côte à côte).

## 7. Modèles SécuVM

À adapter (noms de service, ports, utilisateurs imposés par la consigne). Toutes ces commandes sont en
**lecture seule**.

| Objet | `cmd:` | `attendu:` |
|---|---|---|
| Service actif | `systemctl is-active fail2ban` | `re:^active$` (ou `exit:0`) |
| Service au démarrage | `systemctl is-enabled fail2ban` | `re:^enabled$` |
| Paquet installé | `dpkg-query -W -f='${Status}' fail2ban` | `install ok installed` |
| Prison fail2ban | `fail2ban-client status sshd` | `Currently banned` (prison chargée) |
| Réglage de la prison | `fail2ban-client get sshd maxretry` | `re:^[1-5]$` |
| sshd : configuration valide | `sshd -t` | `exit:0` |
| sshd : connexion root | `sshd -T \| grep -i '^permitrootlogin'` | `permitrootlogin no` |
| sshd : mot de passe | `sshd -T \| grep -i '^passwordauthentication'` | `passwordauthentication no` |
| sshd : port | `sshd -T \| grep -i '^port '` | `port 2222` |
| ufw | `ufw status verbose` | `Status: active` ; `re:deny \(incoming\)` ; `re:22/tcp\s+(ALLOW\|LIMIT)` |
| nftables | `nft list ruleset` | `re:hook input.*policy drop` ; `re:tcp dport 22 .*accept` |
| iptables | `iptables -S INPUT` | `re:^-P INPUT DROP` |
| Ports en écoute | `ss -tlnp` | sans attendu (information), ou `re::22\s` ; `!re::23\s` (telnet fermé) |
| Routage IPv4 | `sysctl -n net.ipv4.ip_forward` | `re:^1$` |
| Route par défaut | `ip route` | `re:^default via 192\.168\.10\.1` |
| NAT | `nft list ruleset` | `masquerade` |
| Compte et groupe | `id admin` | `re:\(sudo\)` |
| Droits d'un fichier | `stat -c '%a %U' /etc/ssh/sshd_config` | `re:^6[04]0 root$` |
| Échecs SSH (information) | `journalctl -u ssh --since=-4h --no-pager \| grep -c 'Failed password'` | sans attendu |

Le nom du service SSH varie (`ssh` sur Debian, `sshd` ailleurs) : vérifie sur le gabarit des VM.

## 8. Pièges

- **« active » est contenu dans « inactive »** : `attendu: active` réussit sur un service arrêté
  (`systemctl is-active`, `ufw status`), et `attendu: !active` échoue toujours. Écris
  `attendu: re:^active$` ou `attendu: exit:0` ; pour ufw, `attendu: Status: active`. Le contrôle du
  module le refuse, le pont le signale.
- **« contient » cherche aussi dans les erreurs** : « Unit fail2ban.service could not be found »
  contient « fail2ban ». Préfère `exit:0` ou une expression ancrée.
- **Une négation seule réussit quand la commande échoue** (sortie vide, commande absente) : associe
  `!…` à `exit:0` ou à une autre condition positive.
- **Lecture seule** : chaque commande s'exécute en root dans la VM de l'élève. Jamais de `restart`,
  `install`, `ufw allow`, `rm`, `sed -i`, `tee`, `useradd`… Le contrôle du module et le pont signalent
  ces commandes ; une vérification ne doit rien changer à ce qu'elle mesure.
- **Pas de commande interactive ni sans fin** : `--no-pager`, `ping -c 2`, jamais `tail -f`, `read` ou
  un éditeur (15 s, puis « délai dépassé », non compté).
- **Ce qui se teste depuis une autre machine** (attaque SSH, scan) n'apparaît dans la VM qu'en creux
  (bannissements, échecs de connexion) ; l'IA ne pénalise pas son absence.
- **Pas de nom d'utilisateur deviné** : seulement ceux que la consigne impose.
- **Une ligne par `cmd:`** : pas de here-doc ni de suite de lignes ; au-delà, écris le script.
- **Limite de l'agent invité** (64 Kio pour le script d'inspection, le script d'analyse et les
  vérifications) : avec un long script et beaucoup de longues vérifications, les dernières peuvent
  être écartées (« non exécutée »). Reste sous une vingtaine de vérifications avec un script.

## 9. Contrôle, déploiement, ce que fait l'enseignant

- `scripts/check-module.mjs` lit les fichiers `vm-*` avec les règles du plugin : bloc mal formé, `exit:`
  invalide, piège « active », taille du script = **erreur** ; commande qui modifie la VM, regex que
  JavaScript refuse (à vérifier en PCRE), script sans `ok`/`ko`/`info`/`check`, fichiers sans `vm` =
  avertissement.
- **Simulation** (`moodle_deploy_module` avec `dry_run`) : le pont contrôle les champs et **refuse** la
  création sur une erreur (« Réglages de vérification VM refusés : … »). Il renvoie pour chaque TP un
  résumé `vm` (vérifications, traces attendues, taille du script, `local_proxmoxvm` présent, cours
  activé) et ses avertissements : vérification non activée dans le cours, plugin absent.
- **Après création** : `moodle_get_course` affiche « Correction IA + vérification VM » (suivi de
  « (… !) » en cas de problème) ; `moodle_get_module` donne les champs (`extensions.aifeedback.config`)
  et leur lecture (`extensions.aifeedback.vm` : `errors` vide, `course_enabled` vrai). Le rapport d'écart
  compare le nombre de vérifications et la taille du script.
- **Corriger un brouillon** sans le recréer : `moodle_set_module_extras` avec `vm` (ou `vm_files` pour
  lire les fichiers), `avancement: false` ; les champs absents gardent leur valeur.
- **À la main, par l'enseignant ou un gestionnaire** :
  1. page des VM de cours (`local_proxmoxvm`), section « Vérification des TP » : cocher « Autoriser
     l'inspection des VM de cours pour la correction », puis « Installer ou mettre à jour le kit de
     traçabilité » (ou l'intégrer au gabarit des VM) ;
  2. faire le TP une fois sur une VM de test, rendre un rapport, et relire le panneau de la Correction
     IA : chaque vérification doit réussir sur une VM correcte et échouer sur une VM non configurée.
