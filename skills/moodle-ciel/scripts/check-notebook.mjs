#!/usr/bin/env node
import fs from 'node:fs/promises';

// Self-contained so the installed skill does not depend on the repository's MCP package.
// Same rules as tools/moodle-mcp/src/notebook.js (its tests compare the two).
const file = process.argv[2];
if (!file) { console.error('Usage: node check-notebook.mjs bundle.json'); process.exit(2); }
try {
  const b = JSON.parse(await fs.readFile(file, 'utf8'));
  if (b.master?.nbformat !== 4 || !Array.isArray(b.master.cells) || !b.master.cells.length || b.master.cells.length > 300
      || typeof b.rubric !== 'string' || !b.rubric.trim() || (b.profile ?? 'python') !== 'python') {
    throw new Error('Notebook (nbformat 4, 1 à 300 cellules), profil ou barème invalide.');
  }
  if (!Number.isInteger(b.tests_weight ?? 70) || (b.tests_weight ?? 70) < 0 || (b.tests_weight ?? 70) > 100) {
    throw new Error('Pondération invalide.');
  }
  const ids = new Set();
  let points = 0;
  for (const c of b.master.cells) {
    const m = c.metadata?.nbgrader ?? {};
    if (m.solution || m.grade) {
      if (!/^[a-zA-Z0-9_-]{1,80}$/.test(m.grade_id ?? '') || ids.has(m.grade_id)) {
        throw new Error('Identifiant de cellule (grade_id) manquant, mal formé ou dupliqué.');
      }
      ids.add(m.grade_id);
    }
    if (m.grade && c.cell_type === 'code') {
      if (!Number.isFinite(m.points) || m.points <= 0) throw new Error('Points invalides.');
      points += m.points;
    }
  }
  if (!points) throw new Error('Aucun test noté.');
  const files = b.files ?? {};
  if (Array.isArray(files) || typeof files !== 'object' || Object.keys(files).length > 100) throw new Error('Fichiers invalides (100 au plus).');
  for (const [name, value] of Object.entries(files)) {
    if (!/^[A-Za-z0-9][A-Za-z0-9_./-]{0,179}$/.test(name) || name.split('/').some((p) => !p || p.startsWith('.'))
        || !/\.(py|csv|json|txt|png|jpg|npy|ipynb)$/i.test(name) || name === 'assignment.ipynb'
        || typeof value !== 'string' || !/^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$/.test(value)) {
      throw new Error(`Fichier « ${name} » : nom ou encodage base64 invalide.`);
    }
  }
  if (Buffer.byteLength(JSON.stringify(b)) > 20 * 1024 * 1024) throw new Error('Dossier supérieur à 20 Mio.');
  console.log(`Structure valide : ${b.master.cells.length} cellules, ${points} points de tests. Validation exécutée requise sur Moodle.`);
} catch (error) { console.error(error.message); process.exit(1); }
