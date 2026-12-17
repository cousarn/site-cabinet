<?php
/**
 * Orientation du simulateur « Devis divorce amiable » : divorce sans juge (DCM) et éléments d'extranéité.
 *
 * Arbre de décision du 17/12/2026, sourcé par l'agent juriste : OneDrive du cabinet › DOSSIERS CABINET › _Site internet ›
 * DIP divorce sans juge › D-arbre-decision.md (§ 2 entrées, § 4 variables, § 5 règles, § 6 cas de contrôle).
 * N'ajouter aucune règle qui n'en vienne pas.
 *
 * Jumeau de src/scripts/devis-orientation.ts (affichage) ; c'est cette fonction qui fait foi pour les courriels.
 * Les deux doivent rendre la même sortie : outils/devis-orientation/ leur fait passer les 19 cas de contrôle.
 * Pays, catégories et textes : _devis-dip.json (même dossier), source unique, protégé par api/.htaccess.
 */
declare(strict_types=1);

/** Premier rendez-vous proposé quand le site ne chiffre pas : même valeur que $prix de rendez-vous.php et bookings.prix de cabinet.ts. */
const DEVIS_PREMIER_RDV_TTC = 132;

/** Données du simulateur (pays, catégories, textes), lues une fois. */
function devis_dip(): array {
    static $d = null;
    if ($d === null) {
        $d = json_decode((string)file_get_contents(__DIR__ . '/_devis-dip.json'), true, 32, JSON_THROW_ON_ERROR);
    }
    return $d;
}

/** Nom français d'un pays (code ISO) ; 'france' → France. */
function devis_nom_pays(string $code): string {
    if ($code === 'france') return 'France';
    foreach (devis_dip()['pays'] as [$c, $nom]) { if ($c === $code) return $nom; }
    return $code;
}

/** Catégorie d'un pays (§ 3) : UE, CH, UK, JUGE ou NON_ETUDIE. */
function devis_categorie(string $code): string {
    foreach (devis_dip()['categories'] as $cat => $codes) { if (in_array($code, $codes, true)) return $cat; }
    return 'NON_ETUDIE';
}

/** Réponses contrôlées : toute valeur inattendue devient « nsp » (prudence) ; '' = question sans objet. */
function devis_normaliser(array $b): array {
    static $codes = null;
    $codes ??= array_column(devis_dip()['pays'], 0);
    $parmi = fn($v, array $permis) => (is_string($v) && in_array($v, $permis, true)) ? $v : 'nsp';
    $pays  = fn($v, array $permis = []) => (is_string($v) && (in_array($v, $codes, true) || in_array($v, $permis, true))) ? $v : 'nsp';
    $nat1 = $parmi($b['nat1'] ?? null, ['fr', 'fr_autre', 'autre', 'nsp']);
    $nat2 = $parmi($b['nat2'] ?? null, ['fr', 'fr_autre', 'autre', 'nsp']);
    $res1 = $pays($b['res1'] ?? null, ['france']);
    $res2 = $pays($b['res2'] ?? null, ['france']);
    $unSeulEnFrance = $res1 !== 'nsp' && $res2 !== 'nsp' && (($res1 === 'france') !== ($res2 === 'france'));
    $transcrit = $parmi($b['transcrit'] ?? null, ['non', 'oui', 'nsp']);
    return [
        'nat1' => $nat1, 'nat2' => $nat2,
        'pays_nat1' => in_array($nat1, ['fr_autre', 'autre'], true) ? $pays($b['pays_nat1'] ?? null) : '',
        'pays_nat2' => in_array($nat2, ['fr_autre', 'autre'], true) ? $pays($b['pays_nat2'] ?? null) : '',
        'res1' => $res1, 'res2' => $res2,
        'der_res_fr' => $unSeulEnFrance ? $parmi($b['der_res_fr'] ?? null, ['oui', 'non', 'nsp']) : '',
        'mariage_pays' => $pays($b['mariage_pays'] ?? null, ['france']),
        'mariage_transcrit' => $transcrit === 'oui' ? $pays($b['transcrit_pays'] ?? null) : $transcrit,
        'effets_etranger' => $parmi($b['effets_etranger'] ?? null, ['non', 'ue', 'hors_ue', 'nsp']),
        'loi_choisie' => $parmi($b['loi_choisie'] ?? null, ['non', 'oui', 'nsp']),
        'protection' => $parmi($b['protection'] ?? null, ['oui', 'non']),
        'enfant_audition' => $parmi($b['enfant_audition'] ?? null, ['oui', 'non']),
    ];
}

/**
 * @param array $brutes champs du formulaire (nat1, nat2, pays_nat1, pays_nat2, res1, res2, der_res_fr, mariage_pays,
 *                      transcrit, transcrit_pays, effets_etranger, loi_choisie, protection, enfant_audition)
 * @return array{sortie: string, regle: int, reponses: array, pays_lies: string[], conditions: array}
 */
function orientation_devis(array $brutes): array {
    $r = devis_normaliser($brutes);
    $codes = array_column(devis_dip()['pays'], 0);
    // § 4 — variables calculées
    $nbFr = count(array_filter([$r['nat1'], $r['nat2']], fn($n) => $n === 'fr' || $n === 'fr_autre'));
    $resConnue = $r['res1'] !== 'nsp' && $r['res2'] !== 'nsp';
    $enFrance = count(array_filter([$r['res1'], $r['res2']], fn($x) => $x === 'france'));
    $residence = !$resConnue ? null : ($enFrance === 2 ? 'R1' : ($enFrance === 1 ? 'R2' : 'R3'));
    $paysLies = array_values(array_unique(array_filter(
        [$r['pays_nat1'], $r['pays_nat2'], $r['res1'], $r['res2'], $r['mariage_pays'], $r['mariage_transcrit']],
        fn($c) => in_array($c, $codes, true)
    )));
    $loiFrPossible = $residence === 'R1' || $nbFr >= 1 || ($residence === 'R2' && $r['der_res_fr'] === 'oui');
    $nsp = in_array('nsp', $r, true);
    // § 5, fin : une réponse « nsp » sur ce qui sert à nb_fr, residence ou loi_fr_possible écarte les règles 3 et 4.
    $incertain = $r['nat1'] === 'nsp' || $r['nat2'] === 'nsp' || !$resConnue || ($residence === 'R2' && $r['der_res_fr'] === 'nsp');
    $juge = array_values(array_filter($paysLies, fn($c) => devis_categorie($c) === 'JUGE'));

    $lien = $paysLies !== [] || in_array($r['effets_etranger'], ['ue', 'hors_ue'], true) || $r['loi_choisie'] === 'oui';
    $conditions = [
        'ue' => (bool)array_filter($paysLies, fn($c) => devis_categorie($c) === 'UE'),
        'ch' => in_array('CH', $paysLies, true),
        'juge' => $juge,
        'effets' => $r['effets_etranger'] === 'hors_ue',
        'protection' => $r['protection'] === 'oui',
        'enfant' => $r['enfant_audition'] === 'oui',
        'nsp' => $nsp,
        'lien' => $lien,
        // Sans pays ni effet à l'étranger, DCM_VERIF ne naît que d'une réponse « je ne sais pas » : le lien n'est que possible.
        'sans_lien' => !$lien,
        'avertissement' => $r['nat1'] === 'autre' || $r['nat2'] === 'autre',
    ];
    $res = fn(string $sortie, int $regle) => ['sortie' => $sortie, 'regle' => $regle, 'reponses' => $r, 'pays_lies' => $paysLies, 'conditions' => $conditions];

    // § 5 — règles, dans l'ordre : la première qui s'applique donne la sortie.
    if ($r['protection'] === 'oui') return $res('JUGE_INTERNE', 1);
    if ($r['enfant_audition'] === 'oui') return $res('JUGE_INTERNE', 2);
    if (!$incertain && !$loiFrPossible) return $res('DCM_IMPOSSIBLE', 3);
    if (!$incertain && $residence === 'R3' && $nbFr < 2) return $res('CONSULTATION', 4);
    if ($juge !== []) return $res('JUGE_CONSEILLE', 5);
    if ($r['effets_etranger'] === 'hors_ue') return $res('JUGE_CONSEILLE', 6);
    if ($nsp) return $res('DCM_VERIF', 7);
    foreach ($paysLies as $c) { if (in_array(devis_categorie($c), ['NON_ETUDIE', 'UK'], true)) return $res('DCM_VERIF', 8); }
    if ($residence === 'R2') return $res('DCM_VERIF', 9);
    if ($r['effets_etranger'] === 'ue') return $res('DCM_VERIF', 10);
    if ($r['loi_choisie'] === 'oui') return $res('DCM_VERIF', 11);
    if ($paysLies !== []) return $res('DCM_OK_INTERNATIONAL', 12);
    return $res('DCM_OK', 13);
}

/** Paragraphes à afficher pour une orientation (§ 7), variantes résolues, puis l'avertissement commun s'il y a lieu. */
function devis_textes(array $o): array {
    $d = devis_dip();
    $s = $d['sorties'][$o['sortie']];
    $c = $o['conditions'];
    $p = [];
    foreach ($s['paragraphes'] as $para) {
        $si = $para['si'] ?? null;
        if ($si === 'juge') {
            foreach ($c['juge'] as $code) { $p[] = str_replace('{adjectif}', $d['adjectifs'][$code] ?? $code, $para['texte']); }
        } elseif ($si === null || !empty($c[$si])) {
            $p[] = $para['texte'];
        }
    }
    if ($c['avertissement']) { $p[] = $d['avertissement']; }
    return ['titre' => $s['titre'], 'paragraphes' => $p, 'montant' => (bool)$s['montant'], 'libelle' => $s['libelle']];
}
