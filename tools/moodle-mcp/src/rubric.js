// Grille d'évaluation d'un devoir (grille.json, format « moodle-ciel/grille@1 ») :
// critères, niveaux, points, et compétence EFE de chaque critère. Le contrôle
// détaillé est fait par le pont (rubric_writer) et par check-module.mjs ; ici,
// seulement ce qu'il faut pour lire le fichier et relire ce que Moodle a gardé.

import fs from 'node:fs/promises';
import path from 'node:path';

/** Fichiers facultatifs du dossier d'un TP. */
export const RUBRIC_FILE = 'grille.json';
export const AGENT_FILE = 'agent.txt';
export const RUBRIC_FORMAT = 'moodle-ciel/grille@1';

/** Texte d'un fichier (sans BOM, fins de ligne Unix), ou null s'il n'existe pas. */
export async function readOptional(file) {
  try {
    return (await fs.readFile(file, 'utf8')).replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n').trim();
  } catch (error) {
    if (error.code === 'ENOENT') {
      return null;
    }
    throw error;
  }
}

/**
 * Lit une grille.
 *
 * @param {string} file
 * @param {string} [baseDir] dossier de référence d'un chemin relatif
 */
export async function readRubric(file, baseDir = process.cwd()) {
  const text = await readOptional(path.resolve(baseDir, file));
  if (text === null) {
    throw new Error(`${file} : grille d'évaluation introuvable.`);
  }
  let rubric;
  try {
    rubric = JSON.parse(text);
  } catch (error) {
    throw new Error(`${file} : JSON illisible (${error.message}).`);
  }
  if (rubric?.format !== RUBRIC_FORMAT) {
    throw new Error(`${file} : format « ${RUBRIC_FORMAT} » attendu.`);
  }
  if (!Array.isArray(rubric.criteria) || !rubric.criteria.length) {
    throw new Error(`${file} : « criteria » doit être une liste non vide.`);
  }
  return rubric;
}

/** Codes EFE des critères, sans doublon, dans l'ordre de la grille. */
export function rubricCodes(rubric) {
  return [...new Set(rubric.criteria.map((c) => String(c.efe ?? '').trim()).filter(Boolean))];
}

/** Une ligne par critère, niveaux du plus bas au plus haut : sert à comparer une grille à ce que Moodle a enregistré. */
export function rubricLines(criteria) {
  const text = (value) => String(value ?? '').replace(/\r\n?/g, '\n').trim();
  return (criteria ?? []).map((c) => [`${text(c.description)} [${text(c.efe) || 'sans compétence'}]`,
    ...[...(c.levels ?? [])].sort((a, b) => Number(a.score) - Number(b.score))
      .map((l) => `${Number(l.score)} pt : ${text(l.definition)}`)].join(' | '));
}
