// Outils MCP exposés à l'agent : lecture, et écriture en bac à sable quand
// MOODLE_MCP_READONLY=0. Les garde-fous de l'écriture (réglage du site,
// catégories bac à sable, masquage, suppression des seuls brouillons) sont
// vérifiés par Moodle : ces outils ne font que transmettre.

import path from 'node:path';
import { z } from 'zod';
import { withFiles, readField } from './content.js';
import { deployModule, readLesson, splitAiQuestions } from './deploy.js';
import { exportLessonsPdf } from './pdf.js';
import fs from 'node:fs/promises';
import { errorResult, textResult, truncateStrings } from './shape.js';
import { snapshotCourse } from './snapshot.js';
import { readNotebookBundle } from './notebook.js';
import { readOptional, readRubric } from './rubric.js';

/** Longueur au-delà de laquelle un contenu est tronqué (mode html: "truncate"). */
export const TRUNCATE_AT = 1500;

const READ = { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: true };
const CREATE = { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true };
const DELETE = { readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true };

const dryRun = z.boolean().default(false)
  .describe('Simulation : Moodle vérifie tout (droits, bac à sable, réglages) et renvoie ce qui serait fait, sans rien écrire.');

const htmlMode = z.enum(['truncate', 'full']).default('truncate')
  .describe('« truncate » (défaut) coupe les contenus longs ; « full » les renvoie en entier (réponse volumineuse).');

/**
 * Enregistre les outils sur le serveur MCP.
 *
 * @param {import('@modelcontextprotocol/sdk/server/mcp.js').McpServer} server
 * @param {import('./moodle-client.js').MoodleClient} client
 * @param {{log?: (msg: string) => void, readonly?: boolean}} [options]
 */
export function registerTools(server, client, { log = () => {}, readonly = true } = {}) {
  const safe = (fn) => async (args) => {
    try {
      return await fn(args ?? {});
    } catch (error) {
      return errorResult(error);
    }
  };
  const shaped = (data, html) => textResult(html === 'full' ? data : truncateStrings(data, TRUNCATE_AT));

  server.registerTool('moodle_get_notebook_validation', {
    title: 'Moodle : validation du notebook',
    description: 'État et rapport de vérification du corrigé, sans copie élève ni secret.',
    inputSchema: { versionid: z.number().int().positive() }, annotations: READ,
  }, safe(async ({ versionid }) => textResult(await client.callJson('local_aibridge_get_notebook_validation', { versionid }))));

  server.registerTool('moodle_site_info', {
    title: 'Moodle : informations du site',
    description: 'Version de Moodle, plugins du projet installés (IA, heures de cours, EFE...) avec leur version, '
      + 'réglages utiles à la conception d\'un parcours, thème et classes CSS des parcours présentes, état du pont '
      + '(écriture, bac à sable) et compte du jeton. À appeler en premier.',
    inputSchema: {
      theme_css: z.boolean().default(false)
        .describe('Renvoyer le SCSS du thème en entier (sinon seulement sa taille).'),
    },
    annotations: READ,
  }, safe(async ({ theme_css: themeCss }) => {
    const site = await client.callJson('local_aibridge_get_site_info');
    if (!themeCss && site.theme) {
      site.theme.scsspre = `[${(site.theme.scsspre ?? '').length} caractères — theme_css: true pour l'obtenir]`;
      site.theme.scss = `[${(site.theme.scss ?? '').length} caractères — theme_css: true pour l'obtenir]`;
    }
    return textResult(site);
  }));

  server.registerTool('moodle_list_courses', {
    title: 'Moodle : lister les cours',
    description: 'Cours que le pont peut lire, avec leur catégorie. Filtre texte sur le nom complet, le nom abrégé '
      + 'et le numéro d\'identification.',
    inputSchema: {
      search: z.string().default('').describe('Texte à chercher (vide : tous les cours).'),
    },
    annotations: READ,
  }, safe(async ({ search }) => textResult(await client.callJson('local_aibridge_list_courses', { search }))));

  server.registerTool('moodle_get_course', {
    title: 'Moodle : plan d\'un cours',
    description: 'Réglages d\'un cours (format, achèvement, groupes, blocs, carnet de notes), heures de cours, '
      + 'puis le plan : sections et activités dans l\'ordre, conditions d\'accès décodées et résumé des extensions '
      + 'de chaque activité (Correction IA, Tuteur IA, EFE, activité surveillée, verrous...).',
    inputSchema: {
      courseid: z.number().int().positive().describe('Identifiant du cours.'),
      html: htmlMode,
    },
    annotations: READ,
  }, safe(async ({ courseid, html }) => shaped(await client.callJson('local_aibridge_get_course', { courseid }), html)));

  server.registerTool('moodle_get_module', {
    title: 'Moodle : détail d\'une activité',
    description: 'Tout le détail d\'une activité : réglages communs (achèvement, accès, groupes), enregistrement de '
      + 'l\'instance (dates, tentatives, délais...), éléments de note, contenu propre au type (pages de leçon avec '
      + 'sauts, structure du test avec questions et options IA, relecture décodée, plugins du devoir, grille '
      + 'd\'évaluation...) et réglages des extensions (Correction IA, Tuteur IA et son brief, EFE, activité '
      + 'surveillée, durée minimale...).',
    inputSchema: {
      cmid: z.number().int().positive().describe('Identifiant de l\'activité (course_modules.id, « id » de l\'URL view.php).'),
      html: htmlMode,
    },
    annotations: READ,
  }, safe(async ({ cmid, html }) => shaped(await client.callJson('local_aibridge_get_module', { cmid }), html)));

  server.registerTool('moodle_get_questions', {
    title: 'Moodle : banques de questions',
    description: 'Banques de questions d\'un cours (activités Banque de questions et banques des tests), catégories, '
      + 'questions (dernière version, étiquettes) et, sur demande, leur export Moodle XML (options IA comprises, '
      + 'sans clé d\'API).',
    inputSchema: {
      courseid: z.number().int().positive(),
      categoryids: z.array(z.number().int().positive()).default([]).describe('Catégories (vide : toutes).'),
      questionids: z.array(z.number().int().positive()).default([]).describe('Questions précises (vide : toutes).'),
      include_banks: z.boolean().default(true).describe('Renvoyer l\'inventaire des banques et catégories.'),
      include_xml: z.boolean().default(false).describe('Renvoyer l\'export Moodle XML des questions sélectionnées.'),
      html: htmlMode,
    },
    annotations: READ,
  }, safe(async ({ courseid, categoryids, questionids, include_banks: includebanks, include_xml: includexml, html }) => {
    const data = await client.callJson('local_aibridge_get_questions', {
      courseid, categoryids, questionids, includebanks, includexml,
    });
    // Le XML est toujours renvoyé en entier : tronqué, il serait inutilisable.
    const xml = data.xml;
    delete data.xml;
    const shapedData = html === 'full' ? data : truncateStrings(data, TRUNCATE_AT);
    if (xml !== undefined) {
      shapedData.xml = xml;
    }
    return textResult(shapedData);
  }));

  server.registerTool('moodle_get_efe_competences', {
    title: 'Moodle : référentiel EFE',
    description: 'Compétences du référentiel EFE proposées par local_efenotes (N1 = compétences C01..., N2 = '
      + 'critères Cxx.n, N3 = tâches et items des enseignants). Codes à utiliser pour le report EFE d\'une activité.',
    inputSchema: {
      levels: z.array(z.enum(['n1', 'n2', 'n3'])).default(['n1', 'n2'])
        .describe('Niveaux à renvoyer (n3 peut être long).'),
    },
    annotations: READ,
  }, safe(async ({ levels }) => {
    const data = await client.callJson('local_aibridge_get_efe_competences');
    for (const level of ['n1', 'n2', 'n3']) {
      if (!levels.includes(level)) {
        data[level] = `[${(data[level] ?? []).length} éléments — ajouter « ${level} » à levels pour les obtenir]`;
      }
    }
    return textResult(data);
  }));

  server.registerTool('moodle_snapshot_course', {
    title: 'Moodle : photographier un cours',
    description: 'Écrit sur le disque tout ce que le pont sait lire d\'un cours : plan (README.md), réglages, détail '
      + 'JSON de chaque activité, contenus HTML bruts (pages de leçon, pages, consignes), questions de chaque test et '
      + 'de chaque banque en Moodle XML, SCSS du thème, référentiel EFE. Sert à comparer Moodle aux fichiers sources '
      + 'd\'un parcours. Ne modifie rien dans Moodle ; écrase un snapshot précédent du même cours.',
    inputSchema: {
      courseid: z.number().int().positive(),
      outdir: z.string().min(1).describe('Dossier de destination (absolu de préférence) ; un sous-dossier au nom '
        + 'abrégé du cours y est créé.'),
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
  }, safe(async ({ courseid, outdir }) => {
    const result = await snapshotCourse(client, courseid, path.resolve(outdir), { log });
    return textResult({
      dossier: result.root,
      activites: result.modules,
      fichiers: result.files,
      avertissements: result.warnings,
      suite: 'Lire README.md dans le dossier pour le plan du cours et les liens vers chaque fichier.',
    });
  }));

  server.registerTool('moodle_export_lessons_pdf', {
    title: 'Moodle : leçons en PDF',
    description: 'Exporte les leçons d\'un cours en PDF sur le poste : un PDF par leçon et un PDF de tout le parcours '
      + '(une leçon par page), avec la mise en page de Moodle (feuille de style du thème, balisage de mod_lesson, règles '
      + 'd\'impression de local_lessonexport). Images des leçons comprises. Imprimé par Edge ou Chrome sans fenêtre. '
      + 'Ne modifie rien dans Moodle.',
    inputSchema: {
      courseid: z.number().int().positive(),
      outdir: z.string().min(1).describe('Dossier de destination ; un sous-dossier « <nom abrégé>-lecons-pdf » y est créé.'),
      include_hidden: z.boolean().default(true).describe('Exporter aussi les leçons masquées aux élèves.'),
    },
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
  }, safe(async ({ courseid, outdir, include_hidden: includeHidden }) => textResult(
    await exportLessonsPdf(client, courseid, path.resolve(outdir), { includeHidden, log }),
  )));

  if (!readonly) {
    registerWriteTools(server, client, safe);
  }
}

/**
 * Outils d'écriture (bac à sable). Tout ce qu'ils créent est masqué ; seul ce
 * qu'ils ont créé, encore masqué, peut être supprimé.
 */
function registerWriteTools(server, client, safe) {
  const call = async (fn, params) => textResult(await client.callJson(fn, params));

  server.registerTool('moodle_set_notebook_assignment', {
    title: 'Moodle : importer un TP notebook',
    description: 'Importe une nouvelle version privée du sujet, des tests et du barème dans un devoir brouillon du pont.',
    inputSchema: { cmid: z.number().int().positive(), bundle_file: z.string(), dry_run: dryRun }, annotations: CREATE,
  }, safe(async ({ cmid, bundle_file, dry_run: dryrun }) => call('local_aibridge_set_notebook_assignment', {
    cmid, bundle: JSON.stringify(await readNotebookBundle(bundle_file)), dryrun,
  })));
  server.registerTool('moodle_validate_notebook_assignment', {
    title: 'Moodle : vérifier un TP notebook',
    description: 'Exécute le corrigé et une copie vide dans le correcteur isolé. Consulter ensuite le rapport.',
    inputSchema: { versionid: z.number().int().positive() }, annotations: CREATE,
  }, safe(async ({ versionid }) => call('local_aibridge_validate_notebook_assignment', { versionid })));

  server.registerTool('moodle_create_course', {
    title: 'Moodle : créer un cours (bac à sable)',
    description: 'Crée un cours MASQUÉ dans une catégorie bac à sable du pont : format Thématique, achèvement '
      + 'activé. Refusé hors bac à sable ou si l\'écriture est désactivée sur le site.',
    inputSchema: {
      categoryid: z.number().int().positive().describe('Catégorie bac à sable (voir moodle_site_info, bridge.sandboxcategories).'),
      fullname: z.string().min(1),
      shortname: z.string().min(1).describe('Unique sur le site.'),
      idnumber: z.string().default(''),
      summary: z.string().default('').describe('Résumé HTML.'),
      numsections: z.number().int().min(0).max(52).default(0).describe('Sections à créer en plus de la section 0.'),
      startdate: z.string().regex(/^\d{4}-\d{2}-\d{2}$/).optional().describe('Date de début AAAA-MM-JJ (défaut : aujourd\'hui).'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ categoryid, fullname, shortname, idnumber, summary, numsections, startdate, dry_run: dryrun }) => call(
    'local_aibridge_create_course',
    { categoryid, fullname, shortname, idnumber, summary, numsections, startdate: startdate ? localMidnight(startdate) : 0, dryrun },
  )));

  server.registerTool('moodle_upsert_section', {
    title: 'Moodle : créer ou renommer une section',
    description: 'Crée la section n° « section » si elle manque (MASQUÉE, avec celles qui la précèdent), puis règle '
      + 'son nom et son résumé. Une section vierge (ni nom, ni résumé, ni activité) est prise en charge de la même façon. '
      + 'Une section visible par les élèves, ou créée à la main, n\'est jamais modifiée : seul son nom actuel est accepté '
      + '(pont 0.6.2).',
    inputSchema: {
      courseid: z.number().int().positive(),
      section: z.number().int().min(0).max(100),
      name: z.string().optional().describe('Nom (absent : inchangé). Convention : « M2 - Titre du module ».'),
      summary: z.string().optional().describe('Résumé HTML (absent : inchangé).'),
      summary_file: z.string().optional().describe('Fichier du résumé (HTML : contenu entre les marqueurs).'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ courseid, section, name, summary, summary_file: summaryFile, dry_run: dryrun }) => {
    const text = summaryFile ? await readField(summaryFile) : summary;
    return call('local_aibridge_upsert_section', { courseid, section, name, summary: text, dryrun });
  }));

  server.registerTool('moodle_create_module', {
    title: 'Moodle : créer une activité (bac à sable)',
    description: 'Crée une activité MASQUÉE (page, label, url, lesson, quiz, assign, videoqcm) dans une section d\'un cours bac à '
      + 'sable. Vidéo + QCM (videoqcm) : champs youtubeurl, questions et livequestions (listes), allowtablet, grade, completionfinish. « settings » reçoit les champs du formulaire de l\'activité (noms des champs Moodle : attempts, delay1, '
      + 'duedate, assignsubmission_onlinetext_enabled, aichatenabled, efenotes_enabled, efenotes_competence...). '
      + 'Compétences : efenotes_competence (codes EFE N2 ou N3), efenotes_enabled = 1 si la note est reportée dans EFE '
      + '(« évaluée »), 0 sinon (« travaillée ») ; c\'est là que la Correction IA et le tuteur les lisent. '
      + 'Dates au format AAAA-MM-JJTHH:MM (heure de Paris) ; « grade »: {"scale": "Barème officiel"} pour un barème ; '
      + '« activity » pour les instructions d\'un devoir. « settings_files » lit un champ dans un fichier (HTML : '
      + 'contenu entre les marqueurs). Vérification VM de la Correction IA (devoir) : assignfeedback_ai_vmcheck, '
      + 'assignfeedback_ai_vmwindow (heures, 0 : depuis l\'ouverture des remises), assignfeedback_ai_vmchecks, '
      + 'assignfeedback_ai_vmexpected, assignfeedback_ai_vmscript ; contrôlés par le pont, une erreur de lecture refuse '
      + 'la création. Grille d\'évaluation d\'un devoir : « rubric_file » (grille.json). Agent de correction (projets, gros '
      + 'rendus) : assignfeedback_ai_agentmode, assignfeedback_ai_agentharmony, assignfeedback_ai_agentnotes. Utiliser d\'abord dry_run pour voir les champs transmis.',
    inputSchema: {
      courseid: z.number().int().positive(),
      section: z.number().int().min(0).max(100),
      modname: z.enum(['page', 'label', 'url', 'lesson', 'quiz', 'assign', 'videoqcm']),
      name: z.string().describe('Nom affiché (peut être vide pour une étiquette).'),
      intro: z.string().default('').describe('Description HTML.'),
      intro_file: z.string().optional().describe('Fichier de la description (remplace « intro »).'),
      settings: z.record(z.string(), z.unknown()).default({}).describe('Champs du formulaire de l\'activité.'),
      settings_files: z.record(z.string(), z.string()).default({})
        .describe('Champ → fichier, ex. {"content": "M5/page.html", "assignfeedback_ai_expectedanswer": "M5/tp1/corrige.txt", '
          + '"assignfeedback_ai_vmscript": "M5/tpe1/vm-script.sh"}.'),
      rubric_file: z.string().optional()
        .describe('Grille d\'évaluation du devoir : fichier grille.json (critères, niveaux, points, compétence EFE par critère).'),
      before_cmid: z.number().int().min(0).default(0).describe('Placer avant cette activité de la même section (0 : à la fin).'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async (args) => {
    const intro = args.intro_file ? await readField(args.intro_file) : args.intro;
    const settings = await withFiles(args.settings, args.settings_files);
    if (args.rubric_file) {
      settings.rubric = await readRubric(args.rubric_file);
    }
    return call('local_aibridge_create_module', {
      courseid: args.courseid,
      section: args.section,
      modname: args.modname,
      name: args.name,
      intro,
      settings: JSON.stringify(settings),
      dryrun: args.dry_run,
      beforecmid: args.before_cmid,
    });
  }));

  server.registerTool('moodle_set_lesson_pages', {
    title: 'Moodle : pages d\'une leçon',
    description: 'Remplace les pages d\'une leçon créée par le pont (encore masquée) par les blocs entre marqueurs '
      + 'd\'un fichier lecon.html : une page par bloc, titre = texte du <h1> (sans emoji ni « Module n — »), '
      + 'boutons Suivant / Précédent / Terminer. Les images citées en relatif (src="images/schema.png", png, jpg, gif '
      + 'ou svg ; 2 Mo par image, 4 Mo par leçon) partent avec les pages : Moodle les range dans la page qui les cite.',
    inputSchema: {
      cmid: z.number().int().positive(),
      file: z.string().describe('lecon.html du module (images lues à côté).'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ cmid, file, dry_run: dryrun }) => {
    const { pages, files } = await readLesson(file);
    return call('local_aibridge_set_lesson_pages', {
      cmid, pages: JSON.stringify(pages), dryrun, ...(files.length ? { files: JSON.stringify(files) } : {}),
    });
  }));

  server.registerTool('moodle_import_questions', {
    title: 'Moodle : importer des questions',
    description: 'Importe un fichier Moodle XML dans une catégorie de la banque de questions du cours (banque créée '
      + 'masquée si besoin ; catégorie créée si besoin, et refusée si elle contient déjà des questions). Avec '
      + 'split_ai, les questions corrigées par IA vont dans la sous-catégorie « <catégorie> — IA » (tirage à part). '
      + 'Renvoie les identifiants (categoryid, questions) pour moodle_set_quiz_layout.',
    inputSchema: {
      courseid: z.number().int().positive(),
      file: z.string().describe('Fichier Moodle XML.'),
      category: z.string().min(1).describe('Catégorie de destination, ex. « M5 - Entraînement ».'),
      parent: z.string().default('').describe('Catégorie parente (vide : à la racine de la banque).'),
      split_ai: z.boolean().default(false),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ courseid, file, category, parent, split_ai: splitAi, dry_run: dryrun }) => {
    const xml = await fs.readFile(path.resolve(file), 'utf8');
    if (!splitAi) {
      return call('local_aibridge_import_questions', { courseid, category, parent, xml, dryrun });
    }
    const split = splitAiQuestions(xml);
    const regular = split.regular ? await client.callJson('local_aibridge_import_questions',
      { courseid, category, parent, xml: split.regular, dryrun }) : null;
    try {
      const ai = split.ai ? await client.callJson('local_aibridge_import_questions',
        { courseid, category: `${category} — IA`, parent: category, xml: split.ai, dryrun }) : null;
      return textResult({ regular, ai });
    } catch (error) {
      throw regular?.categoryid ? new Error(`${error.message}\nLes autres questions sont déjà importées dans `
        + `« ${category} » (questioncategory ${regular.categoryid}).`) : error;
    }
  }));

  server.registerTool('moodle_set_quiz_layout', {
    title: 'Moodle : questions d\'un test',
    description: 'Remplit un test VIDE créé par le pont : emplacements fixes repérés par idnumber et categoryid (dans '
      + 'l\'ordre, avec leurs points ; categoryid est obligatoire si le cours a plusieurs questions de même idnumber) et/ou tirages aléatoires dans une catégorie (categoryid renvoyé par moodle_import_questions). '
      + 'shufflequestions mélange l\'ordre des questions (test sommatif).',
    inputSchema: {
      cmid: z.number().int().positive(),
      slots: z.array(z.union([
        z.object({ idnumber: z.string().min(1), categoryid: z.number().int().positive().optional(), maxmark: z.number().optional() }),
        z.object({ random: z.object({ categoryid: z.number().int().positive() }), count: z.number().int().positive(),
          maxmark: z.number().optional() }),
      ])).min(1),
      shufflequestions: z.boolean().default(false),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ cmid, slots, shufflequestions, dry_run: dryrun }) => call('local_aibridge_set_quiz_layout',
    { cmid, layout: JSON.stringify({ slots, shufflequestions }), dryrun })));

  server.registerTool('moodle_set_module_extras', {
    title: 'Moodle : surveillance, activités à achever, durée minimale, Avancement, vérification VM, agent',
    description: 'Réglages hors formulaire d\'une activité créée par le pont : activité surveillée (code de séance, mode '
      + 'examen, pas de rattrapage, date prévue), activités à achever d\'abord (condition d\'accès « achèvement », ex. le TP bonus après les '
      + 'TP évalués), durée minimale attendue (secondes), Avancement (suivi du cours, date de rendu ; sur un '
      + 'test ou une leçon, la date de rendu ne ferme jamais l\'activité), vérification VM de la Correction IA d\'un '
      + 'devoir (champs absents : valeur enregistrée gardée ; une erreur de lecture refuse tout ; pont 0.5.0), '
      + 'agent de correction d\'un devoir (« agent » ; pont 0.6.0). Grille d\'évaluation : moodle_set_rubric.',
    inputSchema: {
      cmid: z.number().int().positive(),
      supervised: z.object({
        planned: z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/).optional(),
        sessioncode: z.boolean().default(true),
        exammode: z.boolean().default(true),
        nocatchup: z.boolean().optional()
          .describe('Pas de rattrapage : l\'activité n\'est jamais « à rattraper » (TP fait en classe, TP bonus) ; '
            + 'absent : réglage de l\'activité gardé (pont 0.5.1, local_classhours 0.6.0).'),
      }).optional(),
      requires: z.array(z.number().int().positive()).optional()
        .describe('Activités (cmid du même cours) à achever avant d\'accéder à celle-ci ; ajoutées aux conditions existantes.'),
      minduration_seconds: z.number().int().min(0).optional(),
      avancement_duedate: z.string().regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/).optional()
        .describe('Date de rendu dans l\'Avancement (déclenche le report EFE « après la date de rendu »).'),
      avancement: z.boolean().default(true).describe('Inscrire l\'activité au bloc Avancement (suivi du cours activé).'),
      vm: z.object({
        vmcheck: z.boolean().optional().describe('Activer la vérification VM (local_proxmoxvm, cours autorisé).'),
        vmwindow: z.number().int().min(0).max(8760).optional()
          .describe('Trace des N dernières heures ; 0 : depuis l\'ouverture des remises (7 jours sinon).'),
        vmchecks: z.string().optional().describe('Vérifications d\'état : blocs [libellé] / cmd: / attendu:.'),
        vmexpected: z.string().optional().describe('Traces attendues dans l\'historique : une par ligne, fragment ou re:regex.'),
        vmscript: z.string().optional().describe('Script d\'analyse bash (ok, ko, info, check) ; 12 000 octets au plus.'),
      }).optional().describe('Vérification VM de la Correction IA (devoir) ; voir aussi vm_files. Pour ne changer '
        + 'que la vérification VM, passer avancement=false.'),
      vm_files: z.object({
        vmchecks: z.string().optional(),
        vmexpected: z.string().optional(),
        vmscript: z.string().optional(),
      }).optional().describe('Champs VM lus dans des fichiers (remplacent ceux de « vm ») : vm-verifications.txt, '
        + 'vm-attendues.txt, vm-script.sh d\'un dossier de TP.'),
      agent: z.object({
        agentmode: z.boolean().optional().describe('Correction approfondie par l\'agent : dépôt GitHub, archive, gros rendu.'),
        agentharmony: z.boolean().optional()
          .describe('Attendre toutes les copies et les comparer avant d\'appliquer les notes.'),
        agentnotes: z.string().optional().describe('Conseils : où chercher, ce qui est fourni par l\'enseignant.'),
        notes_file: z.string().optional().describe('Conseils lus dans un fichier (agent.txt).'),
      }).strict().optional().describe('Agent de correction (devoir avec Correction IA) ; champs absents gardés. '
        + 'Pour ne changer que l\'agent, passer avancement=false.'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async (args) => {
    const extras = {};
    if (args.vm || args.vm_files) {
      extras.vm = { ...(args.vm ?? {}) };
      if (extras.vm.vmcheck !== undefined) {
        extras.vm.vmcheck = extras.vm.vmcheck ? 1 : 0;
      }
      for (const [field, file] of Object.entries(args.vm_files ?? {})) {
        extras.vm[field] = (await fs.readFile(path.resolve(file), 'utf8'))
          .replace(/^﻿/, '').replace(/\r\n?/g, '\n').replace(/\s+$/, '');
      }
    }
    if (args.agent) {
      const { notes_file: notesFile, agentnotes, ...flags } = args.agent;
      extras.agent = Object.fromEntries(Object.entries(flags).map(([field, value]) => [field, value ? 1 : 0]));
      const notes = notesFile ? await readOptional(path.resolve(notesFile)) : agentnotes;
      if (notes === null) {
        throw new Error(`${notesFile} : fichier introuvable.`);
      }
      if (notes !== undefined) {
        extras.agent.agentnotes = notes;
      }
    }
    if (args.supervised) {
      extras.supervised = args.supervised;
    }
    if (args.requires?.length) {
      extras.requires = args.requires;
    }
    if (args.minduration_seconds !== undefined) {
      extras.minduration = args.minduration_seconds;
    }
    if (args.avancement || args.avancement_duedate) {
      extras.avancement = args.avancement_duedate ? { duedate: args.avancement_duedate } : {};
    }
    return call('local_aibridge_set_module_extras', { cmid: args.cmid, extras: JSON.stringify(extras), dryrun: args.dry_run });
  }));

  server.registerTool('moodle_set_rubric', {
    title: 'Moodle : grille d\'évaluation d\'un devoir',
    description: 'Crée ou remplace la grille d\'évaluation (critères, niveaux décrits, points) d\'un devoir créé par le '
      + 'pont et encore masqué. Chaque critère peut porter un code EFE (« efe », N2 ou N3) : le report se fait alors '
      + 'critère par critère, si l\'EFE est activé sur le devoir. La Correction IA et l\'agent choisissent un niveau par '
      + 'critère, Moodle calcule la note. L\'élève peut lire la grille avant de rendre : aucun élément de corrigé '
      + 'dedans. Refusé si la grille a déjà servi à noter ; une grille retouchée par un enseignant demande '
      + 'replace=true. Lire une grille : moodle_get_module (content.grading). Pont 0.6.0 au moins ; toujours un dry_run '
      + 'd\'abord.',
    inputSchema: {
      cmid: z.number().int().positive(),
      file: z.string().optional().describe('Fichier grille.json (format moodle-ciel/grille@1) ; ou bien « rubric ».'),
      rubric: z.object({
        name: z.string().optional(),
        description: z.string().optional(),
        criteria: z.array(z.object({
          description: z.string().describe('Ce qui est évalué, en une phrase.'),
          efe: z.string().optional().describe('Code EFE du critère, ex. C08.3 ou C08.3.D4.T5.'),
          levels: z.array(z.object({
            score: z.number().min(0).describe('Points de ce niveau.'),
            definition: z.string().describe('Ce qu\'on observe à ce niveau ; les niveaux doivent s\'exclure.'),
          })).min(2).describe('Du plus bas (0 point) au plus haut.'),
        })).min(1),
        options: z.record(z.string(), z.unknown()).optional().describe('Options d\'affichage de Moodle (défaut : celles de Moodle).'),
      }).optional().describe('Grille donnée directement, sans fichier.'),
      replace: z.boolean().default(false).describe('Remplacer une grille modifiée par un enseignant.'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ cmid, file, rubric, replace, dry_run: dryrun }) => {
    if (!file === !rubric) {
      throw new Error('Donner « file » ou « rubric », l\'un des deux.');
    }
    const grid = { ...(file ? await readRubric(file) : rubric), ...(replace ? { replace: true } : {}) };
    return call('local_aibridge_set_module_extras', { cmid, extras: JSON.stringify({ rubric: grid }), dryrun });
  }));

  server.registerTool('moodle_deploy_module', {
    title: 'Moodle : déployer un module du skill',
    description: 'Déploie un module du skill moodle-ciel à partir de son manifeste module.deploy.json : section, puis '
      + 'chaque activité dans l\'ordre avec les réglages de son rôle (reglages-moodle.md), ses contenus (leçon, '
      + 'questions, TP ; images de la leçon et liens @@CM:clé@@ remplacés par l\'URL des activités ; vérification VM '
      + 'd\'un TP avec « vm » et ses fichiers vm-verifications.txt, vm-attendues.txt, vm-script.sh ; grille d\'évaluation avec '
      + '« rubric » et grille.json ; agent de correction avec « agent » et agent.txt), sa surveillance et '
      + 'l\'Avancement ; relit enfin chaque activité et renvoie les écarts au '
      + 'manifeste. Tout est créé MASQUÉ dans un cours bac à sable. Toujours lancer d\'abord dry_run, et contrôler le '
      + 'module avec scripts/check-module.mjs du skill.',
    inputSchema: {
      manifest: z.string().describe('Chemin de module.deploy.json (les fichiers sont lus à côté).'),
      courseid: z.number().int().positive().optional().describe('Cours cible (sinon course.id du manifeste).'),
      dry_run: dryRun,
    },
    annotations: CREATE,
  }, safe(async ({ manifest, courseid, dry_run: dryRun2 }) => textResult(
    await deployModule(client, manifest, { courseid, dryRun: dryRun2 }),
  )));

  server.registerTool('moodle_delete_draft', {
    title: 'Moodle : supprimer un brouillon du pont',
    description: 'Supprime un objet que le pont a créé et qui est encore MASQUÉ : activité (cm), section vide '
      + '(section : id de course_sections) ou cours entier (course : seulement s\'il ne contient que des brouillons '
      + 'du pont). Moodle refuse tout objet publié ou créé à la main, une activité où un élève a travaillé (remise, '
      + 'tentative, note), même remasquée, et une banque qui contient des questions de l\'enseignant. questioncategory (id de '
      + 'question_categories, voir moodle_get_questions) : catégorie créée par le pont, avec ses sous-catégories et '
      + 'leurs questions, pour réimporter au même nom ; refusé si une question vient d\'un autre compte ou sert encore, '
      + 'tirage aléatoire compris (supprimer d\'abord le test). Pont 0.3.4 au moins.',
    inputSchema: {
      objecttype: z.enum(['cm', 'section', 'course', 'questioncategory']),
      objectid: z.number().int().positive(),
      dry_run: dryRun,
    },
    annotations: DELETE,
  }, safe(async ({ objecttype, objectid, dry_run: dryrun }) => call(
    'local_aibridge_delete_draft', { objecttype, objectid, dryrun },
  )));
}

/** « AAAA-MM-JJ » → horodatage de minuit, heure locale du poste. */
export function localMidnight(date) {
  const [year, month, day] = date.split('-').map(Number);
  return Math.floor(new Date(year, month - 1, day).getTime() / 1000);
}
