/**
 * Orientation du simulateur « Devis divorce amiable » : divorce sans juge (DCM) et éléments d'extranéité.
 *
 * Arbre de décision du 17/12/2026, sourcé par l'agent juriste : OneDrive du cabinet › DOSSIERS CABINET › _Site internet ›
 * DIP divorce sans juge › D-arbre-decision.md (§ 2 entrées, § 4 variables, § 5 règles, § 6 cas de contrôle).
 * N'ajouter aucune règle qui n'en vienne pas.
 *
 * Jumeau côté serveur : public/api/_devis-orientation.php, qui fait foi pour les courriels. Les deux doivent rendre la même
 * sortie : outils/devis-orientation/ fait passer les 19 cas de contrôle aux deux (node … tester.mjs, php … tester.php).
 * Pays, catégories et textes : public/api/_devis-dip.json, source unique.
 */
import dip from '../../public/api/_devis-dip.json' with { type: 'json' };

export type Sortie = 'DCM_OK' | 'DCM_OK_INTERNATIONAL' | 'DCM_VERIF' | 'JUGE_CONSEILLE' | 'JUGE_INTERNE' | 'DCM_IMPOSSIBLE' | 'CONSULTATION';
export type Categorie = 'UE' | 'CH' | 'UK' | 'JUGE' | 'NON_ETUDIE';

/** Réponses brutes du formulaire (noms des champs), avant contrôle. */
export type ReponsesBrutes = Partial<Record<
  'nat1' | 'nat2' | 'pays_nat1' | 'pays_nat2' | 'res1' | 'res2' | 'der_res_fr' | 'mariage_pays' | 'transcrit' | 'transcrit_pays'
  | 'effets_etranger' | 'loi_choisie' | 'protection' | 'enfant_audition', string>>;

/** Réponses contrôlées : toute valeur inattendue devient « nsp » (prudence) ; '' = question sans objet. */
export interface Reponses {
  nat1: string; nat2: string; pays_nat1: string; pays_nat2: string;
  res1: string; res2: string; der_res_fr: string;
  mariage_pays: string; mariage_transcrit: string;
  effets_etranger: string; loi_choisie: string; protection: string; enfant_audition: string;
}

export interface Orientation {
  sortie: Sortie;
  /** Numéro de la règle du § 5 qui a donné la sortie. */
  regle: number;
  reponses: Reponses;
  /** Pays liés (§ 4, `pays_lies`), dans l'ordre des questions. */
  paysLies: string[];
  /** Variantes des textes (§ 7) : clés `si` des paragraphes de _devis-dip.json. */
  conditions: { ue: boolean; ch: boolean; juge: string[]; effets: boolean; protection: boolean; enfant: boolean; nsp: boolean; lien: boolean; sans_lien: boolean; avertissement: boolean };
}

const CODES = new Set(dip.pays.map(([code]) => code));
const CATEGORIE = new Map<string, Categorie>(
  (Object.entries(dip.categories) as [Categorie, string[]][]).flatMap(([cat, codes]) => codes.map((c) => [c, cat] as [string, Categorie])),
);

export const categorie = (code: string): Categorie => CATEGORIE.get(code) ?? 'NON_ETUDIE';

const parmi = (v: string | undefined, permis: string[]) => (v !== undefined && permis.includes(v) ? v : 'nsp');
const pays = (v: string | undefined, permis: string[] = []) => (v !== undefined && (CODES.has(v) || permis.includes(v)) ? v : 'nsp');

export function normaliser(b: ReponsesBrutes): Reponses {
  const nat1 = parmi(b.nat1, ['fr', 'fr_autre', 'autre', 'nsp']);
  const nat2 = parmi(b.nat2, ['fr', 'fr_autre', 'autre', 'nsp']);
  const res1 = pays(b.res1, ['france']);
  const res2 = pays(b.res2, ['france']);
  const unSeulEnFrance = res1 !== 'nsp' && res2 !== 'nsp' && (res1 === 'france') !== (res2 === 'france');
  const transcrit = parmi(b.transcrit, ['non', 'oui', 'nsp']);
  return {
    nat1, nat2,
    pays_nat1: nat1 === 'fr_autre' || nat1 === 'autre' ? pays(b.pays_nat1) : '',
    pays_nat2: nat2 === 'fr_autre' || nat2 === 'autre' ? pays(b.pays_nat2) : '',
    res1, res2,
    der_res_fr: unSeulEnFrance ? parmi(b.der_res_fr, ['oui', 'non', 'nsp']) : '',
    mariage_pays: pays(b.mariage_pays, ['france']),
    mariage_transcrit: transcrit === 'oui' ? pays(b.transcrit_pays) : transcrit,
    effets_etranger: parmi(b.effets_etranger, ['non', 'ue', 'hors_ue', 'nsp']),
    loi_choisie: parmi(b.loi_choisie, ['non', 'oui', 'nsp']),
    protection: parmi(b.protection, ['oui', 'non']),
    enfant_audition: parmi(b.enfant_audition, ['oui', 'non']),
  };
}

export function orienter(brutes: ReponsesBrutes): Orientation {
  const r = normaliser(brutes);
  // § 4 — variables calculées
  const nbFr = [r.nat1, r.nat2].filter((n) => n === 'fr' || n === 'fr_autre').length;
  const resConnue = r.res1 !== 'nsp' && r.res2 !== 'nsp';
  const enFrance = [r.res1, r.res2].filter((x) => x === 'france').length;
  const residence = !resConnue ? null : enFrance === 2 ? 'R1' : enFrance === 1 ? 'R2' : 'R3';
  const paysLies = [...new Set([r.pays_nat1, r.pays_nat2, r.res1, r.res2, r.mariage_pays, r.mariage_transcrit].filter((c) => CODES.has(c)))];
  const loiFrPossible = residence === 'R1' || nbFr >= 1 || (residence === 'R2' && r.der_res_fr === 'oui');
  const nsp = Object.values(r).includes('nsp');
  // § 5, fin : une réponse « nsp » sur ce qui sert à nb_fr, residence ou loi_fr_possible écarte les règles 3 et 4.
  const incertain = r.nat1 === 'nsp' || r.nat2 === 'nsp' || !resConnue || (residence === 'R2' && r.der_res_fr === 'nsp');
  const juge = paysLies.filter((c) => categorie(c) === 'JUGE');

  const lien = paysLies.length > 0 || r.effets_etranger === 'ue' || r.effets_etranger === 'hors_ue' || r.loi_choisie === 'oui';
  const conditions: Orientation['conditions'] = {
    ue: paysLies.some((c) => categorie(c) === 'UE'),
    ch: paysLies.includes('CH'),
    juge,
    effets: r.effets_etranger === 'hors_ue',
    protection: r.protection === 'oui',
    enfant: r.enfant_audition === 'oui',
    nsp,
    lien,
    // Sans pays ni effet à l'étranger, DCM_VERIF ne naît que d'une réponse « je ne sais pas » : le lien n'est que possible.
    sans_lien: !lien,
    avertissement: r.nat1 === 'autre' || r.nat2 === 'autre',
  };
  const res = (sortie: Sortie, regle: number): Orientation => ({ sortie, regle, reponses: r, paysLies, conditions });

  // § 5 — règles, dans l'ordre : la première qui s'applique donne la sortie.
  if (r.protection === 'oui') return res('JUGE_INTERNE', 1);
  if (r.enfant_audition === 'oui') return res('JUGE_INTERNE', 2);
  if (!incertain && !loiFrPossible) return res('DCM_IMPOSSIBLE', 3);
  if (!incertain && residence === 'R3' && nbFr < 2) return res('CONSULTATION', 4);
  if (juge.length > 0) return res('JUGE_CONSEILLE', 5);
  if (r.effets_etranger === 'hors_ue') return res('JUGE_CONSEILLE', 6);
  if (nsp) return res('DCM_VERIF', 7);
  if (paysLies.some((c) => ['NON_ETUDIE', 'UK'].includes(categorie(c)))) return res('DCM_VERIF', 8);
  if (residence === 'R2') return res('DCM_VERIF', 9);
  if (r.effets_etranger === 'ue') return res('DCM_VERIF', 10);
  if (r.loi_choisie === 'oui') return res('DCM_VERIF', 11);
  if (paysLies.length > 0) return res('DCM_OK_INTERNATIONAL', 12);
  return res('DCM_OK', 13);
}
