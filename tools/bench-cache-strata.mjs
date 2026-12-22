#!/usr/bin/env node
/**
 * Mesure de la réutilisation du cache de contexte d'un serveur d'inférence
 * (Strata, ou tout serveur compatible OpenAI), en conditions de correction
 * agentique : gros dossier de départ, appels d'outils, plusieurs tours.
 *
 *   node tools/bench-cache-strata.mjs --url http://serveur:port
 *
 * À lancer DIRECTEMENT sur un serveur d'inférence, sans passer par le load
 * balancer, et hors des heures de cours : le serveur est occupé par la mesure.
 * Seul du texte inventé est envoyé, aucune donnée d'élève.
 *
 * Clé éventuelle : variable d'environnement BENCH_API_KEY.
 * Aucune dépendance, Node 20 ou plus récent.
 */

import http from 'node:http';
import https from 'node:https';
import { randomBytes } from 'node:crypto';
import { writeFileSync } from 'node:fs';
import { parseArgs } from 'node:util';

const AIDE = `Mesure la réutilisation du cache de contexte d'un serveur d'inférence.

  node tools/bench-cache-strata.mjs --url http://serveur:port [options]

  --url URL           serveur d'inférence, avec ou sans /v1 (obligatoire)
  --modele NOM        modèle à tester (par défaut : le seul que le serveur annonce)
  --tokens N          taille du dossier de départ, en tokens (12000)
  --tours N           nombre de tours de la conversation principale (3)
  --places N          corrections simultanées à tester, et nombre d'élèves intercalés (2)
  --max-sortie N      tokens de sortie maximum par tour (4096)
  --sans-reflexion    envoie enable_thinking=false
  --delai N           secondes maximum par appel (900)
  --json FICHIER      enregistre aussi toutes les mesures

  Clé éventuelle : variable d'environnement BENCH_API_KEY.`;

const { values: opt } = (() => {
  try {
    return parseArgs({
      options: {
        url: { type: 'string' },
        modele: { type: 'string' },
        tokens: { type: 'string', default: '12000' },
        tours: { type: 'string', default: '3' },
        places: { type: 'string', default: '2' },
        'max-sortie': { type: 'string', default: '4096' },
        'sans-reflexion': { type: 'boolean', default: false },
        delai: { type: 'string', default: '900' },
        json: { type: 'string' },
        aide: { type: 'boolean', short: 'h', default: false },
      },
    });
  } catch (e) {
    console.error(`${e.message}\n\n${AIDE}`);
    process.exit(2);
  }
})();

if (opt.aide || !opt.url) {
  console.log(AIDE);
  process.exit(opt.aide ? 0 : 2);
}

function entier(nom, min, max) {
  const n = Number(opt[nom]);
  if (!Number.isInteger(n) || n < min || n > max) {
    console.error(`--${nom} : entier entre ${min} et ${max} attendu.`);
    process.exit(2);
  }
  return n;
}

const TOKENS = entier('tokens', 1000, 500000);
const TOURS = entier('tours', 2, 20);
const PLACES = entier('places', 1, 32);
const MAX_SORTIE = entier('max-sortie', 64, 100000);
const DELAI = entier('delai', 5, 7200) * 1000;
const CLE = process.env.BENCH_API_KEY || '';
const BASE = opt.url.replace(/\/+$/, '').replace(/\/v1$/, '');
if (!/^https?:\/\/[^/]/.test(BASE)) {
  console.error('--url : adresse http:// ou https:// attendue.');
  process.exit(2);
}

// ---------------------------------------------------------------------------
// Appels HTTP. node:http plutôt que fetch : fetch abandonne au bout de 5 min
// sans en-têtes, ce qu'une longue lecture de contexte peut dépasser.
// ---------------------------------------------------------------------------

function requete(methode, chemin, corps, surLigne) {
  return new Promise((resolve, reject) => {
    const url = new URL(BASE + chemin);
    const donnees = corps === undefined ? null : Buffer.from(JSON.stringify(corps));
    const entetes = { accept: surLigne ? 'text/event-stream' : 'application/json' };
    if (donnees) {
      entetes['content-type'] = 'application/json';
      entetes['content-length'] = donnees.length;
    }
    if (CLE) entetes.authorization = `Bearer ${CLE}`;
    const req = (url.protocol === 'https:' ? https : http).request(
      url,
      { method: methode, headers: entetes, agent: false },
      (res) => {
        res.setEncoding('utf8');
        const flux = surLigne && res.statusCode === 200;
        let tampon = '';
        res.on('data', (morceau) => {
          tampon += morceau;
          if (!flux) return;
          let fin;
          while ((fin = tampon.indexOf('\n')) >= 0) {
            const ligne = tampon.slice(0, fin).trim();
            tampon = tampon.slice(fin + 1);
            try {
              surLigne(ligne);
            } catch (e) {
              req.destroy(e);
              return;
            }
          }
        });
        res.on('error', reject);
        res.on('end', () => {
          clearTimeout(minuterie);
          if (res.statusCode !== 200) {
            reject(new Error(`HTTP ${res.statusCode} sur ${chemin} : ${tampon.slice(0, 400)}`));
          } else {
            resolve(tampon);
          }
        });
      },
    );
    const minuterie = setTimeout(
      () => req.destroy(new Error(`pas de réponse complète en ${DELAI / 1000} s (voir --delai)`)),
      DELAI,
    );
    req.on('error', (e) => {
      clearTimeout(minuterie);
      reject(e);
    });
    if (donnees) req.write(donnees);
    req.end();
  });
}

const OUTILS = [
  {
    type: 'function',
    function: {
      name: 'lire_fichier',
      description: "Lit un fichier du dépôt de l'élève.",
      parameters: {
        type: 'object',
        properties: { chemin: { type: 'string', description: 'Chemin du fichier' } },
        required: ['chemin'],
      },
    },
  },
];

/** Un tour de modèle : renvoie le message à remettre dans l'historique, et les mesures. */
async function generer(messages) {
  const corps = {
    model: modele,
    messages,
    tools: OUTILS,
    tool_choice: 'auto',
    temperature: 0,
    max_tokens: MAX_SORTIE,
    stream: true,
    stream_options: { include_usage: true },
  };
  if (opt['sans-reflexion']) {
    corps.enable_thinking = false;
    corps.chat_template_kwargs = { enable_thinking: false };
  }

  const debut = performance.now();
  let premier = null;
  let usage = null;
  let arret = null;
  let contenu = '';
  let champReflexion = null;
  let reflexion = '';
  const appels = [];

  await requete('POST', '/v1/chat/completions', corps, (ligne) => {
    if (!ligne.startsWith('data:')) return;
    const texte = ligne.slice(5).trim();
    if (!texte || texte === '[DONE]') return;
    const bloc = JSON.parse(texte);
    if (bloc.error) {
      throw new Error(`erreur du serveur : ${JSON.stringify(bloc.error).slice(0, 400)}`);
    }
    if (bloc.usage) usage = bloc.usage;
    const choix = bloc.choices?.[0];
    if (!choix) return;
    if (choix.finish_reason) arret = choix.finish_reason;
    const delta = choix.delta || {};
    const champ = ['reasoning_content', 'reasoning'].find((c) => delta[c]);
    // Un premier bloc vide (rôle seul) peut partir avant la lecture du
    // contexte : seul un vrai contenu arrête le chronomètre.
    if (premier === null && (delta.content || champ || delta.tool_calls?.length)) {
      premier = performance.now();
    }
    if (delta.content) contenu += delta.content;
    if (champ) {
      champReflexion = champ;
      reflexion += delta[champ];
    }
    for (const a of delta.tool_calls || []) {
      const i = a.index ?? 0;
      appels[i] ??= { id: '', type: 'function', function: { name: '', arguments: '' } };
      if (a.id) appels[i].id = a.id;
      if (a.function?.name) appels[i].function.name += a.function.name;
      if (a.function?.arguments) appels[i].function.arguments += a.function.arguments;
    }
  });

  const fin = performance.now();
  const outils = appels.filter(Boolean);
  outils.forEach((a, i) => (a.id ||= `appel_${i}`));
  const message = { role: 'assistant', content: contenu || (outils.length ? null : '') };
  if (reflexion) message[champReflexion] = reflexion;
  if (outils.length) message.tool_calls = outils;

  const caches = usage?.prompt_tokens_details?.cached_tokens;
  const compte = Number.isFinite(usage?.prompt_tokens);
  return {
    message,
    attente: ((premier ?? fin) - debut) / 1000,
    total: (fin - debut) / 1000,
    // Sans compteur, estimation grossière : 3,5 caractères par token.
    lus: compte ? usage.prompt_tokens : Math.round(JSON.stringify(messages).length / 3.5),
    estime: !compte,
    ecrits: Number.isFinite(usage?.completion_tokens) ? usage.completion_tokens : null,
    caches: Number.isFinite(caches) ? caches : null,
    arret,
    reflexion: reflexion.length > 0,
    outil: outils.length > 0,
  };
}

// ---------------------------------------------------------------------------
// Texte inventé
// ---------------------------------------------------------------------------

const MOTS = ('capteur mesure tension moteur trame client serveur file journal seuil alarme '
  + 'session requete reponse table index lecture ecriture canal vitesse position erreur').split(' ');

/** Générateur déterministe : le même texte pour la même graine. */
function hasard(graine) {
  let e = graine >>> 0 || 1;
  return (n) => {
    e = (Math.imul(e, 1664525) + 1013904223) >>> 0;
    return Math.floor((e / 4294967296) * n);
  };
}

function code(graine, tokens) {
  const r = hasard(graine);
  const lignes = [];
  let taille = 0;
  while (taille < tokens * 3) {
    const [a, b, c] = [MOTS[r(MOTS.length)], MOTS[r(MOTS.length)], MOTS[r(MOTS.length)]];
    const n = r(900);
    const l = [
      `int ${a}_${b}_${n}(int ${c}) {`,
      `    // Calcule ${a} a partir de ${b} (cas ${n})`,
      `    if (${c} > ${r(500)}) { return ${a}_${c}(${r(90)}); }`,
      `    return ${c} * ${r(40)} + ${r(1000)};`,
      '}',
      '',
    ].join('\n');
    lignes.push(l);
    taille += l.length;
  }
  return lignes.join('\n');
}

const jeton = () => randomBytes(12).toString('hex');

/** Conversation de départ. Le jeton en tête empêche toute reprise d'une mesure précédente. */
function depart(id, graine, consigne = 'la gestion des erreurs') {
  return [
    {
      role: 'system',
      content: `Session ${id}. Tu relis le projet d'un étudiant. Pour lire un fichier, appelle l'outil `
        + 'lire_fichier. Sois très bref : une phrase au maximum entre deux lectures.\n\n'
        + `Dossier du projet :\n\n${code(graine, TOKENS)}`,
    },
    {
      role: 'user',
      content: `Critère : ${consigne}. Commence par lire le fichier src/module1.c avec l'outil lire_fichier.`,
    },
  ];
}

/** Prolonge l'historique : résultat d'outil si le modèle en a demandé un, sinon nouvelle question. */
function suite(messages, reponse, tour, graine) {
  const extrait = code(graine + 7000 + tour, 1500);
  const prochain = `src/module${tour + 1}.c`;
  const ajout = [...messages, reponse];
  if (reponse.tool_calls?.length) {
    reponse.tool_calls.forEach((a, i) => ajout.push({
      role: 'tool',
      tool_call_id: a.id,
      content: i === 0 ? `${extrait}\n\n[Fin du fichier. Lis maintenant ${prochain}.]` : '[Fichier vide]',
    }));
  } else {
    ajout.push({ role: 'user', content: `${extrait}\n\nLis maintenant ${prochain} avec l'outil lire_fichier.` });
  }
  return ajout;
}

// ---------------------------------------------------------------------------
// Interprétation
// ---------------------------------------------------------------------------

/**
 * Part du contexte déjà connu que le serveur a réellement réutilisée.
 *
 * Deux indices indépendants : le compteur cached_tokens, et le temps avant le
 * premier token, comparé à une lecture complète à froid. Le temps sert de
 * contrôle, car le compteur peut être absent ou rester à zéro à tort.
 *
 * @param mesure  tour mesuré
 * @param connu   tokens déjà vus par le serveur dans cette conversation
 * @param froid   secondes par token lu, à froid
 */
function juger(mesure, connu, froid) {
  if (!mesure.lus || !connu) return { etat: 'inconnu', part: null, partTemps: null };
  const partCompteur = mesure.caches === null ? null : Math.min(1, mesure.caches / connu);
  let partTemps = null;
  if (froid > 0) {
    const relus = Math.min(mesure.lus, mesure.attente / froid);
    partTemps = Math.max(0, Math.min(1, (mesure.lus - relus) / connu));
  }
  const parCompteur = partCompteur === null ? null : partCompteur >= 0.5;
  const parTemps = partTemps === null ? null : partTemps >= 0.5;
  let etat;
  if (parCompteur === null && parTemps === null) etat = 'inconnu';
  else if (parCompteur === null) etat = parTemps ? 'oui' : 'non';
  else if (parTemps === null || parCompteur === parTemps) etat = parCompteur ? 'oui' : 'non';
  else etat = parTemps ? 'temps-seul' : 'compteur-seul';
  return { etat, part: partCompteur, partTemps };
}

const LIBELLES = {
  oui: 'réutilisé',
  non: 'TOUT RELU',
  'temps-seul': 'réutilisé (compteur muet)',
  'compteur-seul': 'DOUTEUX : annoncé, mais aussi lent',
  inconnu: 'indéterminé',
};
const bon = (j) => j.etat === 'oui' || j.etat === 'temps-seul';
const mediane = (t) => {
  const s = [...t].sort((a, b) => a - b);
  return s.length ? s[Math.floor(s.length / 2)] : null;
};
/** Vrai si tout est bon, faux si rien ou une partie manque, null si on ne sait pas. */
function bilan(jugements) {
  if (!jugements.length || jugements.some((j) => j.etat === 'inconnu' || j.etat === 'compteur-seul')) return null;
  return jugements.every(bon);
}

const journal = [];
function noter(essai, etape, m, jugement = null) {
  journal.push({ essai, etape, ...m, message: undefined, jugement });
  const nb = (v) => (v === null ? '?' : v.toLocaleString('fr-FR')).padStart(9);
  console.log(
    `  ${etape.padEnd(30)}${nb(m.lus)} lus ${nb(m.caches)} en cache `
    + `${m.attente.toFixed(2).padStart(8)} s  ${jugement ? LIBELLES[jugement.etat] : ''}`,
  );
  if (m.arret === 'length') coupures += 1;
}
const titre = (t) => console.log(`\n${t}`);

// ---------------------------------------------------------------------------
// Essais
// ---------------------------------------------------------------------------

let modele = opt.modele;
let coupures = 0;

async function choisirModele() {
  if (modele) return;
  const liste = (JSON.parse(await requete('GET', '/v1/models')).data || []).map((m) => m.id);
  if (liste.length !== 1) {
    throw new Error(liste.length
      ? `plusieurs modèles, choisissez avec --modele : ${liste.join(', ')}`
      : 'le serveur n\'annonce aucun modèle : précisez --modele');
  }
  [modele] = liste;
}

const vus = (m) => (m.lus ?? 0) + (m.ecrits ?? 0);
const resultats = {};

/** 1. Conversation normale, puis le même contexte relu à froid pour comparer. */
async function essaiReprise() {
  titre('1. Conversation de correction, un tour après l\'autre');
  const graine = 11;
  const id = jeton();
  let messages = depart(id, graine);
  const tours = [];
  for (let t = 1; t <= TOURS; t += 1) {
    const m = await generer(messages);
    tours.push(m);
    if (t < TOURS) messages = suite(messages, m.message, t, graine);
  }
  // Référence : dernier contexte, avec un autre jeton en tête, donc rien à reprendre.
  const froids = JSON.parse(JSON.stringify(messages));
  froids[0].content = froids[0].content.replace(id, jeton());
  const ref = await generer(froids);
  const froid = ref.lus ? ref.attente / ref.lus : 0;

  const jugements = [];
  tours.forEach((m, i) => {
    const j = i === 0 ? null : juger(m, vus(tours[i - 1]), froid);
    if (j) jugements.push(j);
    noter('reprise', `tour ${i + 1}`, m, j);
  });
  noter('reprise', 'même contexte, à froid', ref);
  resultats.reprise = bilan(jugements);
  resultats.compteurMuet = jugements.some((j) => j.etat === 'temps-seul');
  resultats.gain = { avec: tours.at(-1).attente, sans: ref.attente };
  resultats.reflexion = tours.some((m) => m.reflexion);
  resultats.outils = tours.some((m) => m.outil);
  return froid;
}

/** 2. D'autres conversations s'intercalent entre deux tours : le cas du tour de rôle. */
async function essaiIntrus(froid) {
  titre(`2. ${PLACES} autre(s) élève(s) entre deux tours`);
  const a = depart(jeton(), 21);
  const a1 = await generer(a);
  noter('intrus', 'élève A, tour 1', a1);
  for (let i = 1; i <= PLACES; i += 1) {
    noter('intrus', `autre élève ${i}`, await generer(depart(jeton(), 21 + i)));
  }
  const a2 = await generer(suite(a, a1.message, 1, 21));
  const j = juger(a2, vus(a1), froid);
  noter('intrus', 'élève A, tour 2', a2, j);
  resultats.intrus = bilan([j]);
}

/** 3. Historique renvoyé sans le raisonnement du modèle. */
async function essaiReflexion(froid) {
  if (!resultats.reflexion) {
    resultats.sansReflexion = undefined;
    return;
  }
  titre('3. Historique renvoyé sans le raisonnement du modèle');
  const a = depart(jeton(), 31);
  const a1 = await generer(a);
  noter('sans raisonnement', 'tour 1', a1);
  if (!a1.reflexion) {
    console.log('  Pas de raisonnement à ce tour : essai non concluant.');
    resultats.sansReflexion = null;
    return;
  }
  const { reasoning_content: _r, reasoning: _s, ...nu } = a1.message;
  const a2 = await generer(suite(a, nu, 1, 31));
  const j = juger(a2, vus(a1), froid);
  noter('sans raisonnement', 'tour 2, raisonnement retiré', a2, j);
  resultats.sansReflexion = bilan([j]);
}

/** 4. Deux critères sur le même projet : début identique, question différente. */
async function essaiPrefixe(froid) {
  titre('4. Deux critères sur le même projet (même dossier, question différente)');
  const id = jeton();
  const m1 = await generer(depart(id, 41, 'la gestion des erreurs'));
  noter('dossier commun', 'critère 1', m1);
  const m2 = await generer(depart(id, 41, 'la qualité des commentaires'));
  const j = juger(m2, m1.lus, froid);
  noter('dossier commun', 'critère 2', m2, j);
  resultats.prefixe = bilan([j]);
}

/** 5. Plusieurs corrections en même temps sur le même serveur. */
async function essaiParallele() {
  if (PLACES < 2) return;
  titre(`5. ${PLACES} corrections en même temps`);
  const sessions = Array.from({ length: PLACES }, (_, i) => ({ graine: 51 + i, messages: null, tours: [] }));
  for (const s of sessions) s.messages = depart(jeton(), s.graine);
  for (let t = 1; t <= 3; t += 1) {
    await Promise.all(sessions.map(async (s) => {
      const m = await generer(s.messages);
      s.tours.push(m);
      s.messages = suite(s.messages, m.message, t, s.graine);
    }));
  }
  const jugements = [];
  sessions.forEach((s, i) => {
    // Référence prise dans la même session : le premier tour subit la même concurrence.
    const froid = s.tours[0].lus ? s.tours[0].attente / s.tours[0].lus : 0;
    s.tours.forEach((m, t) => {
      const j = t === 0 ? null : juger(m, vus(s.tours[t - 1]), froid);
      if (j) jugements.push(j);
      noter('parallèle', `correction ${i + 1}, tour ${t + 1}`, m, j);
    });
  });
  resultats.parallele = bilan(jugements);
}

function conclure() {
  const dit = (v, oui, non, doute = 'Indéterminé : relancez, ou regardez le détail ci-dessus.') =>
    (v === true ? oui : v === false ? non : doute);
  const r = resultats;
  titre('=== CONCLUSION ===');

  const duree = (s) => `${s.toFixed(s < 10 ? 2 : 0)} s`;
  const lignes = [
    ['Reprise du cache', dit(r.reprise,
      `OUI. Dernier tour : ${duree(r.gain.avec)} d'attente, contre ${duree(r.gain.sans)} sans cache.`,
      'NON. Chaque tour relit une grande partie du contexte.')],
  ];
  if (r.reprise !== false) {
    lignes.push([`${PLACES} élève(s) intercalé(s)`, dit(r.intrus,
      'le cache survit.',
      'le cache est perdu.')]);
  }
  if (r.sansReflexion !== undefined) {
    lignes.push(['Raisonnement retiré', dit(r.sansReflexion,
      'le cache survit.',
      'le cache est perdu : renvoyer le raisonnement à chaque tour.')]);
  }
  if (r.prefixe !== undefined) {
    lignes.push(['Dossier commun', dit(r.prefixe,
      'relu une seule fois pour tous les critères d\'un projet.',
      'relu à chaque critère.')]);
  }
  if (r.parallele !== undefined) {
    lignes.push([`${PLACES} corrections ensemble`, dit(r.parallele,
      'chacune garde son cache.',
      'elles se gênent : une seule correction à la fois par serveur.')]);
  }
  for (const [nom, texte] of lignes) console.log(`  ${nom.padEnd(27)}${texte}`);

  console.log('\n  Pour le load balancer :');
  if (r.reprise === false) {
    console.log('  → Affinité inutile tant que le serveur ne reprend pas son cache.'
      + '\n    Mettre Strata à jour, essayer sans le module de vision, ou comparer avec llama.cpp.');
  } else if (r.reprise === null || r.intrus === null) {
    console.log('  → Pas de conclusion fiable avec cette mesure.');
  } else if (r.intrus) {
    console.log(`  → Affinité de session suffisante, tant que ${PLACES} autre(s) correction(s) au plus passent entre deux tours.`
      + '\n    Relancez avec un --places plus grand pour trouver la limite.');
  } else {
    console.log('  → Affinité de session ET réservation de la place entre deux tours.');
  }

  const alertes = [];
  if (r.compteurMuet) alertes.push('cached_tokens reste à zéro ou presque alors que le temps baisse : ne pas s\'y fier pour le suivi.');
  if (coupures) alertes.push(`${coupures} réponse(s) coupée(s) par --max-sortie : une coupure peut casser le cache, augmentez la limite.`);
  if (!r.outils) alertes.push('le modèle n\'a appelé aucun outil : les appels d\'outils n\'ont pas été testés.');
  if (journal.every((m) => m.caches === null)) alertes.push('le serveur ne renvoie pas cached_tokens : conclusions tirées du temps seul.');
  if (journal.some((m) => m.estime)) alertes.push('le serveur ne compte pas les tokens lus : valeurs estimées.');
  if (alertes.length) console.log(`\n  Attention :\n${alertes.map((a) => `  - ${a}`).join('\n')}`);
}

try {
  await choisirModele();
  console.log(`Serveur : ${BASE}\nModèle  : ${modele}\nDossier : environ ${TOKENS.toLocaleString('fr-FR')} tokens`
    + `\n\nLa colonne en secondes est l'attente avant le premier mot de la réponse.`);
  const froid = await essaiReprise();
  if (resultats.reprise === false) {
    console.log('\nAucune reprise dans le cas le plus simple : les essais suivants n\'apprendraient rien.');
  } else {
    await essaiIntrus(froid);
    await essaiReflexion(froid);
    await essaiPrefixe(froid);
    await essaiParallele();
  }
  conclure();
} catch (e) {
  console.error(`\nMesure interrompue : ${e.message}`);
  process.exitCode = 1;
} finally {
  if (opt.json && journal.length) {
    writeFileSync(opt.json, JSON.stringify({ date: new Date().toISOString(), modele,
      options: { tokens: TOKENS, tours: TOURS, places: PLACES, sansReflexion: opt['sans-reflexion'] },
      resultats, mesures: journal }, null, 2));
    console.log(`\nMesures enregistrées dans ${opt.json}`);
  }
}
