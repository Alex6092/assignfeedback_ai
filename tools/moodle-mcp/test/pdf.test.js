import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { exportLessonsPdf, lessonDocument, lessonSection, themeCssFromLoginPage, waitForPdf } from '../src/pdf.js';

test('lessonSection reprend le balisage de mod_lesson et n\'ajoute pas de titre si la page a son <h1>', () => {
  const html = lessonSection({ course: 'Cours', section: 'M5', name: 'Leçon', pages: [
    { title: 'Page 1', html: '<h1>Titre</h1><p>a</p>', question: false },
    { title: 'Une question', html: '<p>Combien ?</p>', question: true },
  ] });
  assert.match(html, /<div class="box py-3 contents"><div class="no-overflow"><h1>Titre<\/h1>/);
  assert.doesNotMatch(html, /lessonexport-pagetitle">Page 1/);
  assert.match(html, /lessonexport-pagetitle">Une question/);
  assert.match(html, /sans les réponses/);
});

test('themeCssFromLoginPage lit l\'adresse de la feuille de style compilée', async () => {
  const fetchImpl = async () => ({ text: async () => '<link rel="stylesheet" type="text/css" '
    + 'href="https://m.test/theme/styles.php/boost/1791622000_1/all" />' });
  assert.equal(await themeCssFromLoginPage('https://m.test', fetchImpl), 'https://m.test/theme/styles.php/boost/1791622000_1/all');
  assert.equal(await themeCssFromLoginPage(undefined, fetchImpl), null);
});

test('waitForPdf : attend la fin de l\'écriture, puis abandonne au délai', async () => {
  const file = path.join(await fs.mkdtemp(path.join(os.tmpdir(), 'pdf-')), 'a.pdf');
  setTimeout(() => fs.writeFile(file, '%PDF-1.7 …'), 50);
  setTimeout(() => fs.writeFile(file, '%PDF-1.7 … %%EOF\n'), 500);
  const start = Date.now();
  await waitForPdf(file, start + 10000);
  assert.ok(Date.now() - start >= 400);
  await assert.rejects(waitForPdf(`${file}.absent`, Date.now() + 100), /absent ou incomplet/);
});

test('lessonDocument : ni script, ni cadre vers un fichier du poste, ni redirection', () => {
  const html = lessonDocument({ title: 'L', css: [], sections: ['<p>a</p><META http-equiv="refresh" content="0;url=file:///C:/x.txt">'
    + '<pre>&lt;meta charset="utf-8"&gt;</pre>'] });
  assert.match(html, /Content-Security-Policy" content="script-src 'none'; object-src 'none'; frame-src https:;/);
  assert.doesNotMatch(html, /refresh/);
  assert.match(html, /&lt;meta charset="utf-8"&gt;/, 'le code montré aux élèves reste');
});

/** Cours d'une leçon dont la page a une image de nom donné ; readFile : réponse à local_aibridge_get_lesson_file. */
const oneImage = (filename, readFile, cmid = 1) => ({
  async callJson(fn, params) {
    switch (fn) {
      case 'local_aibridge_get_course': return { course: { shortname: 'C', fullname: 'C' },
        sections: [{ name: 'M1', cms: [{ cmid, modname: 'lesson', name: 'L', visible: 1 }] }] };
      case 'local_aibridge_get_site_info': return { theme: { cssurl: 'https://m.test/theme.css' } };
      case 'local_aibridge_get_lesson_file': return readFile(params);
      default: return { content: { pages: [{ id: 7, type: 'content', title: 'P', files: [{ filepath: '/', filename }],
        contents: `<img src="@@PLUGINFILE@@/${encodeURIComponent(filename)}">` }] } };
    }
  },
});
const printing = { browser: 'edge', fetchImpl: async () => ({ ok: true, text: async () => '' }),
  print: async (browser, html, pdf) => fs.writeFile(pdf, '%PDF') };

test('exportLessonsPdf : un nom de fichier venu du serveur ne sort jamais du dossier choisi', async () => {
  const outdir = await fs.mkdtemp(path.join(os.tmpdir(), 'pdf-'));
  for (const name of ['../../../dehors.cmd', '..\\..\\..\\dehors.cmd', 'a#b%.png']) {
    const result = await exportLessonsPdf(oneImage(name, () => ({ content: 'eA==' })), 1, path.join(outdir, 'choisi'), printing);
    const [image] = await fs.readdir(path.join(result.dossier, 'images'));
    const html = await fs.readFile(path.join(result.dossier, '01-l.html'), 'utf8');
    assert.ok(html.includes(`src="images/${image}"`), image);
    assert.deepEqual(await fs.readdir(outdir), ['choisi']);
    await fs.rm(path.join(outdir, 'choisi'), { recursive: true });
  }
  await exportLessonsPdf(oneImage('x.png', () => ({ content: 'eA==' }), '../../../9'), 1, path.join(outdir, 'choisi'), printing);
  assert.deepEqual(await fs.readdir(outdir), ['choisi']);
});

test('exportLessonsPdf : une image refusée par le pont est un avertissement, le reste est imprimé', async () => {
  const outdir = await fs.mkdtemp(path.join(os.tmpdir(), 'pdf-'));
  const result = await exportLessonsPdf(oneImage('x.png', () => { throw new Error('trop lourde'); }), 1, outdir, printing);
  assert.equal(result.lecons.length, 1);
  assert.match(result.avertissements.join(), /image « x\.png » non récupérée \(pont 0\.6\.2 au moins\) : trop lourde/);
});

test('exportLessonsPdf : un PDF par leçon, le parcours complet, images locales', async () => {
  const outdir = await fs.mkdtemp(path.join(os.tmpdir(), 'pdf-'));
  const printed = [];
  const client = {
    async callJson(fn, params) {
      if (fn === 'local_aibridge_get_lesson_file') {
        return { content: Buffer.from(`${params.cmid}/${params.pageid}${params.filepath}${params.filename}`).toString('base64') };
      }
      if (fn === 'local_aibridge_get_course') {
        return { course: { shortname: 'IA-01', fullname: 'Parcours IA' }, sections: [
          { name: 'M1', cms: [{ cmid: 1, modname: 'lesson', name: 'Leçon 1', visible: 1 }, { cmid: 2, modname: 'quiz', name: 'QCM' }] },
          { name: 'M2', cms: [{ cmid: 3, modname: 'lesson', name: 'Leçon 2', visible: 0 }] },
        ] };
      }
      if (fn === 'local_aibridge_get_site_info') {
        return { theme: { cssurl: 'https://m.test/theme.css' } };
      }
      return { contextid: 40 + params.cmid, content: { pages: [
        { id: 7, type: 'content', title: 'P', contents: '<h1>T</h1><img src="@@PLUGINFILE@@/sch%C3%A9ma.png">',
          files: [{ filepath: '/', filename: 'schéma.png' }] },
        { id: 8, type: 'endofbranch', title: 'fin', contents: '', files: [] },
      ] } };
    },
  };
  const result = await exportLessonsPdf(client, 57, outdir, {
    browser: 'edge',
    fetchImpl: async () => ({ ok: true, text: async () => '.objectif{}' }),
    print: async (browser, html, pdf) => { printed.push(path.basename(pdf)); await fs.writeFile(pdf, '%PDF'); },
  });
  assert.deepEqual(printed, ['01-lecon-1.pdf', '02-lecon-2.pdf', '00-parcours-complet.pdf']);
  assert.deepEqual(result.lecons.map((l) => l.pages), [1, 1]);
  const html = await fs.readFile(path.join(result.dossier, '01-lecon-1.html'), 'utf8');
  assert.match(html, /<link rel="stylesheet" href="theme.css">/);
  assert.match(html, /src="images\/1-7-schéma.png"/);
  assert.equal(String(await fs.readFile(path.join(result.dossier, 'images', '1-7-schéma.png'))),
    '1/7/schéma.png');
  assert.equal(String(await fs.readFile(path.join(result.dossier, 'images', '3-7-schéma.png'))),
    '3/7/schéma.png');
  assert.match(result.avertissements.join('\n'), /Leçon 2 : leçon masquée/);
});
