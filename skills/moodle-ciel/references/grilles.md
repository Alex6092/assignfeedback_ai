# Grilles d'évaluation et agent de correction

## Sommaire

1. Ce que change une grille
2. Quand en proposer une
3. Écrire des critères et des niveaux
4. Le fichier `grille.json`
5. Compétences EFE par critère
6. L'agent de correction : projets GitHub et gros rendus
7. Fichiers et manifeste
8. Contrôler, déployer, modifier

## 1. Ce que change une grille

Une grille d'évaluation Moodle a des **critères**, et chaque critère a des **niveaux** décrits, avec
des points. Dès qu'un devoir en a une :

- la Correction IA choisit **un niveau par critère** et écrit une remarque ; **Moodle calcule la note** ;
- le barème chiffré de `corrige.txt` **ne compte plus** (« noter sur 100 », `[40 pts]`) : ce fichier
  dit seulement ce qui est attendu. Deux barèmes qui se contredisent embrouillent l'IA ;
- **l'élève lit la grille** avant de rendre, puis voit ses niveaux : c'est utile, mais rien du corrigé
  ne doit s'y trouver ;
- l'enseignant peut corriger un niveau dans le formulaire de notation habituel.

Note obtenue avec l'échelle « Barème officiel » (4 niveaux), selon la part des points de la grille :

| Part des points | Note |
|---|---|
| moins de 37,5 % | 1er niveau (le plus bas) |
| de 37,5 % à moins de 62,5 % | 2e niveau |
| de 62,5 % à moins de 87,5 % | 3e niveau |
| 87,5 % et plus | 4e niveau |

Vérifie sur la grille ce que donne une copie moyenne, par exemple le niveau du milieu partout.

## 2. Quand en proposer une

| Cas | Grille |
|---|---|
| Projet, dépôt GitHub, dossier long corrigé par l'agent (§ 6) | **oui** : sans elle, l'agent n'a pas de niveaux décrits |
| TP qui évalue **plusieurs compétences** à reporter séparément dans EFE | **oui** (§ 5) |
| L'enseignant demande une grille, ou des critères visibles par l'élève | oui |
| TP court à une compétence | non : le barème sur 100 suffit, c'est le défaut |

Ne l'ajoute pas d'office : propose-la à l'étape de la carte ou du module, avec la raison.

## 3. Écrire des critères et des niveaux

**Critères** : 3 à 6. Chacun porte sur **une seule chose**, observable dans ce qui est rendu.
« Qualité du code et tests » fait deux critères.

**Niveaux** : 3 ou 4 par critère, du plus bas au plus haut, le premier à **0 point** (rien de rendu).
Le correcteur lit chaque description et garde **le plus haut niveau vrai** : deux descriptions vraies en
même temps donnent un résultat qui change d'une correction à l'autre. Dans nos essais, c'est la première
cause d'écart entre deux corrections d'un même travail.

- **Des niveaux qui s'excluent.** Dis dans chaque niveau ce qui manque pour le suivant.
- **Des faits, pas des adjectifs.** Évite « en partie », « globalement », « satisfaisant », « assez
  bien », « de qualité ». Écris « aucune », « une au moins, mais pas toutes », « toutes ».
- **Un seuil compté quand c'est possible** : « trois commits ou plus », « chaque fonction a un test ».
- **Un seul sujet par niveau.** Si deux conditions sont réunies par « et », prévois le cas où une seule
  est remplie.
- **Pas de corrigé** : « le mot de passe est haché » donne la réponse si l'énoncé ne le demande pas.
  Écris « le mot de passe est protégé comme le demande le cahier des charges ».
- Texte simple, tutoiement inutile, pas de HTML : Moodle affiche le texte tel quel.

| À éviter | Préférer |
|---|---|
| 0 « Insuffisant » · 2 « Tests en partie faits » · 4 « Bons tests » | 0 « Aucun test. » · 2 « Des tests existent, mais au moins une fonctionnalité obligatoire n'est pas testée. » · 4 « Chaque fonctionnalité obligatoire a au moins un test. » |

**Points** : le maximum d'un critère dit son poids. Un total rond aide l'enseignant (20), mais n'est pas
obligatoire : Moodle calcule une proportion.

Ne confonds pas les **niveaux de la grille** avec les « Niveau 1, 2, 3 » de la consigne d'un TP évalué,
qui sont des étapes du sujet. Dans une grille de TP évalué, un critère par étape du sujet marche bien.

## 4. Le fichier `grille.json`

Dans le dossier du TP. Gabarit : `templates/projet/grille.json`.

```json
{
  "format": "moodle-ciel/grille@1",
  "name": "TP évalué M3.1",
  "description": "",
  "criteria": [
    {
      "description": "Ce qui est évalué, en une phrase",
      "efe": "C08.3.D2.T3",
      "levels": [
        { "score": 0, "definition": "Ce qu'on observe au plus bas." },
        { "score": 2, "definition": "…" },
        { "score": 4, "definition": "Ce qu'on observe au plus haut." }
      ]
    }
  ]
}
```

`name` et `description` : lus par l'enseignant et l'élève. `efe` : facultatif. `options` (facultatif) :
options d'affichage de Moodle ; les valeurs par défaut conviennent.

## 5. Compétences EFE par critère

Le lien entre un critère et une compétence EFE se fait par le champ `efe` du critère : il est enregistré
dans la configuration EFE du devoir. Le report se fait alors **critère par critère** : la couleur d'une
compétence vient des points obtenus sur les points possibles des critères qui la portent.

- Codes N2 au minimum, N3 de préférence, comme partout (`referentiel-ciel.md` § 4).
- Plusieurs critères peuvent porter le même code : leurs points s'ajoutent.
- **Dès qu'un critère porte un code, la note globale n'est plus reportée.** Un critère sans code compte
  dans la note, mais ne remonte pas : vérifie que c'est voulu.
- La clé `efe` reste nécessaire dans le manifeste (elle active le report). Sans `competences`, elle
  reprend les codes de la grille.
- `competences.txt` est autre chose : il guide le jugement de l'IA et n'est **jamais** envoyé à EFE. Mets-y
  les compétences des critères, au format « Cxx — Libellé ».
- La règle « une compétence par activité notée » ne vaut plus avec une grille ; reste sobre : 2 à 4 codes.

## 6. L'agent de correction : projets GitHub et gros rendus

Plugin `local_projectreview` (`moodle_site_info` dit s'il est installé). L'agent lit le dépôt GitHub dont
l'élève a collé le lien, une archive ZIP ou des fichiers, puis enquête **critère par critère** en citant
fichiers, lignes et commits. Chaque critère est jugé deux fois ; un désaccord est tranché.

- **Quand** : projet, dépôt GitHub, archive de code, long rapport. Pour un TP court, la Correction IA
  ordinaire suffit et coûte bien moins : l'agent demande **plusieurs minutes par copie**.
- **Grille** : indispensable en pratique, 6 critères au plus (chaque critère est une enquête, faite deux fois).
- **Conseils** (`agent.txt`) : où chercher pour chaque critère, ce qui est fourni par l'enseignant et ne
  doit pas être évalué. L'élève ne les voit pas.
- **Harmonisation** (activée par défaut) : les notes attendent que toute la classe ait rendu, puis les
  copies sont comparées. `"agent": { "harmony": false }` applique chaque note dès sa correction.
  L'attente prend fin à la **date limite** (`overrides.cutoffdate`), pas à la date de remise : pose-la pour
  un travail fait à la maison. L'enseignant a aussi un bouton « Harmoniser sans attendre ».
- **Dépôt** : public, sur `github.com`. La consigne dit de coller le lien dans le texte en ligne.
- **Travail de groupe** : `overrides.teamsubmission = 1`. L'agent note le projet, pas la part de chacun.
- **Il ne regarde pas** les images, les schémas ni les vidéos, et **n'exécute jamais** le code : pas de
  critère du type « le programme s'exécute sans erreur » ou « l'interface est claire ». Demande plutôt un
  document de tests avec les résultats obtenus.
- **Incompatible** avec la vérification VM (inactive) et les notebooks.

Critères qui se prêtent bien à l'agent, avec leurs codes : fonctionnalités présentes (C08.3), utilisation
de Git (C08.2), tests (C08.4), suivi des tâches par tickets (C03.1), documentation livrée (C03.4).

## 7. Fichiers et manifeste

| Fichier du dossier du TP | Option du manifeste | Devient |
|---|---|---|
| `grille.json` | `"rubric": true` | la grille d'évaluation du devoir |
| `agent.txt` (facultatif) | `"agent": true` ou `{ "harmony": false }` | Conseils à l'agent |

Un fichier présent sans son option n'est pas envoyé : le contrôle et le déploiement le signalent.

**Projet** : même rôle `tp`, gabarits dans `templates/projet/` (`projet.deploy.json` est un manifeste prêt
à adapter). Ce qui le distingue des trois sortes de TP :

| Champ | Projet |
|---|---|
| Nom | `Projet Mn - Titre` |
| Remise | `"submission": { "type": "onlinetext+file" }` : lien du dépôt, ou archive (`.zip,.pdf` par défaut) |
| Grille, agent | `"rubric": true`, `"agent": true` |
| Dates | `duedate`, et `overrides.cutoffdate` quelques jours après |
| EFE | `"efe": { "after_due": true }`, compétences tirées de la grille. Un projet se fait en partie à la maison, donc peut-être avec une IA : **demande à l'enseignant** s'il doit remonter à EFE |
| Tuteur IA | à décider avec l'enseignant ; coupé si le projet est évalué (`overrides.aichatenabled = 0`) |

**TP évalué avec une grille** : dans `tp-evalues.mjs`, donne `grille` à la place de `bareme` ;
`make-tpe.mjs` écrit `grille.json`, l'option et la fiche enseignant.

## 8. Contrôler, déployer, modifier

- `check-module.mjs` contrôle la grille : niveaux, points, codes EFE, formulations floues, passages du
  corrigé repris, barème chiffré en double.
- `moodle_deploy_module` crée la grille avec le devoir, puis relit chaque critère. Pont 0.6.0 au moins.
- **Devoir existant** : `moodle_set_rubric` crée ou remplace la grille d'un brouillon du pont encore masqué.
  Il refuse si la grille a déjà servi à noter ; si un enseignant l'a modifiée, demande-lui avant de passer
  `replace: true`. Réglages de l'agent : `moodle_set_module_extras` avec `agent` et `avancement: false`.
- **Lire ou reprendre une grille existante** : `moodle_get_module`, champ `content.grading` ; ses
  `criteria` ont la même forme que ceux de `grille.json`.
- **Après le déploiement, à dire à l'enseignant** : relire la grille comme un élève ; pour un projet,
  vérifier le jeton GitHub du site et faire corriger un dépôt d'essai avant de publier.
