// Mise en forme des réponses pour l'agent : les longs contenus HTML sont
// tronqués par défaut, pour rester sous la limite de taille d'une réponse
// d'outil MCP. Le contenu intégral passe par html: "full" ou par le snapshot.

import path from 'node:path';

/**
 * Copie de `value` où chaque chaîne plus longue que `max` est tronquée.
 *
 * @param {unknown} value
 * @param {number} max
 * @returns {unknown}
 */
export function truncateStrings(value, max) {
  if (typeof value === 'string') {
    if (value.length <= max) {
      return value;
    }
    return `${value.slice(0, max)}… [tronqué : ${value.length} caractères au total]`;
  }
  if (Array.isArray(value)) {
    return value.map((item) => truncateStrings(item, max));
  }
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, truncateStrings(item, max)]));
  }
  return value;
}

/** Réponse texte d'un outil MCP. */
export function textResult(data) {
  const text = typeof data === 'string' ? data : JSON.stringify(data, null, 2);
  return { content: [{ type: 'text', text }] };
}

/** Réponse d'erreur d'un outil MCP (l'agent voit le message). */
export function errorResult(error) {
  return { isError: true, content: [{ type: 'text', text: error?.message ?? String(error) }] };
}

/**
 * Nom d'un fichier de Moodle ramené à un nom de fichier local : ni dossier, ni
 * caractère interdit sous Windows ou qui changerait le sens d'un src HTML.
 *
 * @param {string} name
 */
export function localName(name) {
  // eslint-disable-next-line no-control-regex
  return String(name ?? '').replace(/[\\/:*?"<>|#%&'\x00-\x1f]/g, '_').replace(/[. ]+$/, '') || 'sans-nom';
}

/**
 * Chemin d'un fichier à écrire sous `root` ; refuse tout chemin qui en sortirait.
 *
 * @param {string} root
 * @param {string} relative
 */
export function insideRoot(root, relative) {
  const base = path.resolve(root);
  const target = path.resolve(base, relative);
  if (!target.startsWith(base.endsWith(path.sep) ? base : base + path.sep)) {
    throw new Error(`Chemin refusé, hors du dossier choisi : ${relative}`);
  }
  return target;
}

/**
 * Nom de fichier lisible et portable : sans accents, minuscules, tirets.
 *
 * @param {string} text
 * @param {number} [max]
 */
export function slugify(text, max = 50) {
  const slug = String(text ?? '')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, max)
    .replace(/-+$/g, '');
  return slug || 'sans-nom';
}
