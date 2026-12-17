<?php
/** Estimation d'honoraires — divorce par consentement mutuel. Grille HT du cabinet dans $CONFIG['devis'], TVA dans $CONFIG['tva']. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_devis-orientation.php';
exiger_post();
controle_anti_robot('devis');
limiter_debit('devis');

// Étape 1 — situation : nationalités, résidences, mariage, effets à l'étranger, loi choisie, protection, audition de l'enfant.
// La sortie (devis chiffré ou orientation sans montant) est décidée ici par orientation_devis() (_devis-orientation.php,
// arbre de décision du 17/12/2026), jamais par le navigateur.
$cles = ['nat1', 'nat2', 'pays_nat1', 'pays_nat2', 'res1', 'res2', 'der_res_fr', 'mariage_pays', 'transcrit', 'transcrit_pays', 'effets_etranger', 'loi_choisie', 'protection', 'enfant_audition'];
$brutes = [];
foreach ($cles as $k) { $brutes[$k] = champ($k, 20); }
$o  = orientation_devis($brutes);
$tx = devis_textes($o);
$sortie = $o['sortie'];
$dip = devis_dip();

// Ancien formulaire resté en cache (question unique « international ») : ses réponses sont transmises telles quelles au cabinet.
$ancienne = champ('international', 20);
$precision = champ('precision', 500);

$mariage       = champ('mariage', 7);
$regime        = champ('regime', 60);
$enfants       = champ('enfants', 40);
$compensatoire = champ('compensatoire', 40);
$partage       = champ('partage', 80);
$accord        = champ('accord', 80);
$lieu          = champ('lieu', 60);
$email         = champ('email', 200);
if (!email_valide($email)) { erreur('Un courriel valide est nécessaire pour recevoir la réponse.'); }

$signature = "Cabinet Arnaud Cousin — Avocat au Barreau de Rennes\n15 rue du Puits Mauger, 35000 Rennes · 02 30 96 33 35 · " . SITE_URL . "/services/devis-divorce\n";

/** Réponses de l'étape 1, lisibles, telles que le simulateur les a retenues. $cabinet : libellés « Demandeur / Conjoint ». */
$lisibles = function (bool $cabinet) use ($o, $brutes): string {
    $r = $o['reponses'];
    $nsp = fn(string $cle, string $e = '') => ($brutes[$cle] ?? '') === 'nsp' ? 'ne sait pas' : "non renseigné$e";
    $pays = fn(string $v, string $cle) => $v === 'nsp' ? $nsp($cle) : devis_nom_pays($v);
    $nat = function (string $n, string $p, string $cleN, string $cleP) use ($nsp, $pays): string {
        $autre = '(' . ($p === 'nsp' ? 'pays ' . $nsp($cleP) : $pays($p, $cleP)) . ')';
        return match ($n) {
            'fr'       => 'française',
            'fr_autre' => "française et une autre $autre",
            'autre'    => "une autre que la française $autre",
            default    => $nsp($cleN, 'e'),
        };
    };
    $choix = fn(string $v, string $cle, array $libelles) => $libelles[$v] ?? $nsp($cle);
    $l = [];
    $l[] = ($cabinet ? 'Nationalité du demandeur' : 'Votre nationalité') . ' : ' . $nat($r['nat1'], $r['pays_nat1'], 'nat1', 'pays_nat1');
    $l[] = ($cabinet ? 'Nationalité du conjoint' : 'Nationalité de votre conjoint') . ' : ' . $nat($r['nat2'], $r['pays_nat2'], 'nat2', 'pays_nat2');
    $l[] = ($cabinet ? 'Pays où vit le demandeur' : 'Pays où vous vivez') . ' : ' . $pays($r['res1'], 'res1');
    $l[] = ($cabinet ? 'Pays où vit le conjoint' : 'Pays où vit votre conjoint') . ' : ' . $pays($r['res2'], 'res2');
    if ($r['der_res_fr'] !== '') { $l[] = 'Dernière résidence commune en France : ' . $choix($r['der_res_fr'], 'der_res_fr', ['oui' => 'oui', 'non' => 'non']); }
    $l[] = 'Pays du mariage : ' . $pays($r['mariage_pays'], 'mariage_pays');
    $t = $r['mariage_transcrit'];
    $l[] = 'Mariage déclaré ou transcrit auprès d’un autre pays : ' . match (true) {
        $t === 'non' => 'non',
        $t === 'nsp' && ($brutes['transcrit'] ?? '') === 'oui' => 'oui, pays non renseigné',
        $t === 'nsp' => $nsp('transcrit'),
        default => 'oui, ' . devis_nom_pays($t),
    };
    $l[] = 'Bien, enfant ou pension à l’étranger : ' . $choix($r['effets_etranger'], 'effets_etranger', ['non' => 'non', 'ue' => 'oui, dans l’Union européenne', 'hors_ue' => 'oui, hors de l’Union européenne']);
    $l[] = 'Loi d’un autre pays choisie par contrat ou par acte : ' . $choix($r['loi_choisie'], 'loi_choisie', ['non' => 'non', 'oui' => 'oui']);
    $l[] = 'Tutelle, curatelle ou habilitation familiale : ' . $choix($r['protection'], 'protection', ['non' => 'non', 'oui' => 'oui']);
    $l[] = 'Enfant mineur qui demande à être entendu : ' . $choix($r['enfant_audition'], 'enfant_audition', ['non' => 'non', 'oui' => 'oui']);
    return implode("\n", array_map(fn($x) => "  • $x", $l));
};

/** Texte de l'orientation (§ 7 de l'arbre), tel qu'affiché sur la page. */
$texteOrientation = $tx['titre'] . "\n\n" . implode("\n\n", $tx['paragraphes']) . ($sortie !== 'DCM_OK' ? "\n\n" . $dip['mention'] : '');
$entete = "ORIENTATION DU SIMULATEUR : $sortie (règle {$o['regle']} de l'arbre D du 17/12/2026)";
$ancien = $ancienne !== '' ? "\nAncien formulaire (question unique) : nationalité étrangère ou mariage à l'étranger : $ancienne" . ($precision !== '' ? " · Précisions : $precision" : '') . "\n" : '';
$juge = array_map('devis_nom_pays', $o['conditions']['juge']);

if (!$tx['montant']) {
    // Sorties sans montant (DCM_VERIF, JUGE_CONSEILLE, JUGE_INTERNE, DCM_IMPOSSIBLE, CONSULTATION) : orientation et premier rendez-vous.
    $ref = reference();
    $rdv = DEVIS_PREMIER_RDV_TTC . ' € TTC';
    $corpsClient = "Bonjour,\n\nVotre demande est bien arrivée au cabinet (référence $ref).\n\n"
        . "Voici l'orientation donnée par le simulateur, d'après vos réponses.\n\n$texteOrientation\n\n"
        . "Le site ne chiffre pas les honoraires dans votre situation. Un premier rendez-vous ($rdv, une heure au plus, au cabinet, en visio ou par téléphone) permet de l'examiner avec Maître Cousin : " . SITE_URL . "/services/rendez-vous\n\n"
        . "Le cabinet vous répond aussi par écrit sous 48 heures ouvrées.\n\n"
        . "Vos réponses :\n" . $lisibles(false) . "\n\n" . $signature;
    envoyer_mail($email, "Votre demande de divorce par consentement mutuel ($ref)", $corpsClient);

    // Questions du devis : présentes seulement si le navigateur n'a pas masqué cette étape (JavaScript désactivé).
    $autres = array_filter(['Mariage' => $mariage, 'Régime' => $regime, 'Enfants' => $enfants, 'Prestation compensatoire' => $compensatoire, 'Partage' => $partage, 'Accord' => $accord, 'Signature' => $lieu], fn($v) => $v !== '');
    $corpsCabinet = "⚠ $entete\n"
        . "Pas de devis : aucun montant n'a été envoyé au demandeur ; un premier rendez-vous ($rdv) lui a été proposé.\n"
        . $ancien
        . "\nDemande DCM — réf. $ref\n\nCourriel : $email\n\nRéponses :\n" . $lisibles(true) . "\n"
        . ($autres ? "\n" . implode(' · ', array_map(fn($k, $v) => "$k : $v", array_keys($autres), $autres)) . "\n" : '')
        . "\nTexte affiché et envoyé au demandeur :\n\n$texteOrientation\n\nRéponse écrite annoncée sous 48 h ouvrées.\n";
    $sujet = "[SITE] Devis DCM — ⚠ " . $tx['libelle'] . ($juge ? ' (' . implode(', ', $juge) . ')' : '') . " — pas de devis ($ref)";
    $envoye = envoyer_mail($CONFIG['cabinet_email'], $sujet, $corpsCabinet, $email);

    journal('devis', $envoye ? 'ok-' . strtolower($sortie) : 'echec-mail');
    merci('devis', ['ref' => $ref, 'orientation' => $sortie]);
}

// Sorties DCM_OK et DCM_OK_INTERNATIONAL : estimation chiffrée.
$g = $CONFIG['devis']; $tva = (float)$CONFIG['tva'];
$lignes = [['Forfait de base — divorce par consentement mutuel', (int)$g['base']]];
$notes  = [];
if (str_starts_with($enfants, 'Oui'))        { $lignes[] = ['Convention parentale (enfants mineurs ou à charge)', (int)$g['parentale']]; }
if (str_starts_with($compensatoire, 'Oui'))  { $lignes[] = ['Prestation compensatoire', (int)$g['compensatoire']]; }
elseif (str_starts_with($compensatoire, 'Je ne sais'))  { $notes[] = 'Si une prestation compensatoire est finalement prévue : + ' . $g['compensatoire'] . ' € HT.'; }
if (str_starts_with($partage, 'Oui'))        { $lignes[] = ['Partage du régime matrimonial ou convention d’indivision', (int)$g['partage']]; }
$dcmIncertain = false;
if (str_starts_with($accord, 'Il reste'))    { $lignes[] = ['Négociation — accord non encore obtenu à l’ouverture du dossier', (int)$g['negociation']]; }
elseif (str_starts_with($accord, 'Nous sommes loin')) { $lignes[] = ['Négociation — accord non encore obtenu à l’ouverture du dossier', (int)$g['negociation']]; $dcmIncertain = true; }
if (str_starts_with($lieu, 'Hors'))          { $notes[] = 'Signature hors Rennes : frais de déplacement en sus, au réel, précisés dans la convention d’honoraires.'; }

$ht  = array_sum(array_map(fn($l) => $l[1], $lignes));
$ttc = (int)round($ht * (1 + $tva));
$ref = reference();
$eur = fn(int $n) => number_format($n, 0, ',', ' ') . ' €';

$detail = implode("\n", array_map(fn($l) => sprintf('  %-66s %9s HT', $l[0], $eur($l[1])), $lignes));
$situation = "Mariage : $mariage · Régime : $regime · Enfants : $enfants · Prestation compensatoire : $compensatoire · Partage : $partage · Accord : $accord · Signature : $lieu";

$corpsClient = "Bonjour,\n\nVoici l'estimation demandée sur le site du cabinet (référence $ref).\n\n$detail\n\n"
    . "  Total HT : " . $eur($ht) . "   TVA 20 % : " . $eur($ttc - $ht) . "   Total TTC : " . $eur($ttc) . "\n\n"
    . ($notes ? implode("\n", array_map(fn($n) => "• $n", $notes)) . "\n\n" : '')
    . ($dcmIncertain ? "Vous indiquez être loin d'un accord. Le divorce par consentement mutuel suppose un accord complet sur tout — enfants, pension, prestation compensatoire, partage. Le cabinet peut conduire cette négociation (ligne ci-dessus) ; si elle n'aboutit pas, un divorce judiciaire reste possible (dès 1 800 € TTC pour une situation simple).\n\n" : '')
    . "Ce montant est un ordre de grandeur, ni une promesse ni un plafond. Il ne comprend pas les honoraires de l'avocat de votre conjoint (un avocat par époux est obligatoire), les émoluments du notaire (dépôt de la convention ; acte de partage si immobilier) ni les éventuels actes d'huissier.\n\n"
    . "Orientation donnée par le simulateur, d'après vos réponses :\n\n$texteOrientation\n\n"
    . "Maître Cousin confirme ou ajuste cette estimation par écrit sous 48 heures ouvrées, puis vous propose un rendez-vous de cadrage (cabinet, visio ou téléphone).\n\n"
    . "Votre situation telle que déclarée :\n" . $lisibles(false) . "\n  • $situation\n\n" . $signature;
envoyer_mail($email, "Votre estimation de divorce par consentement mutuel ($ref)", $corpsClient);

$corpsCabinet = ($sortie === 'DCM_OK' ? $entete : "⚠ $entete — " . $tx['libelle']) . "\n" . $ancien
    . "\nDemande d'estimation DCM — réf. $ref\n\nCourriel : $email\n\nRéponses :\n" . $lisibles(true) . "\n\n$situation\n\n$detail\n\n  Total HT : " . $eur($ht) . " · TTC : " . $eur($ttc) . ($dcmIncertain ? "\n  ⚠ Loin d'un accord : DCM incertain." : '') . "\n" . ($notes ? "\n" . implode("\n", $notes) . "\n" : '')
    . ($sortie !== 'DCM_OK' ? "\nTexte affiché et envoyé au demandeur :\n\n$texteOrientation\n" : '')
    . "\nÀ confirmer ou ajuster sous 48 h ouvrées.\n";
$envoye = envoyer_mail($CONFIG['cabinet_email'], "[SITE] Devis DCM — " . $eur($ttc) . " TTC" . ($sortie === 'DCM_OK' ? '' : ' — ' . $tx['libelle']) . " ($ref)", $corpsCabinet, $email);

journal('devis', $envoye ? ($sortie === 'DCM_OK' ? 'ok' : 'ok-' . strtolower($sortie)) : 'echec-mail');
merci('devis', ['ref' => $ref, 'estimation' => $ttc, 'ht' => $ht, 'orientation' => $sortie] + ($dcmIncertain ? ['dcm' => 'incertain'] : []));
