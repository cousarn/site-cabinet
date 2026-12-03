<?php
/** Consultation écrite en ligne — enregistrement de la demande et des pièces, puis instructions de règlement.
 *  Les pièces sont jointes au courriel du cabinet (_pieces.php) ; elles restent aussi sur le serveur, hors racine web. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_pieces.php';
exiger_post();
controle_anti_robot('consultation');
limiter_debit('consultation');

$formules = ['simple' => ['Question simple', 80], 'consultation' => ['Consultation', 120], 'approfondie' => ['Consultation approfondie', 349]];
$formule  = champ('formule', 20);
if (!isset($formules[$formule])) { $formule = 'consultation'; }
[$libelle, $prix] = $formules[$formule];

$domaine  = champ('domaine', 60);
$question = texte('question', 12000);
$nom      = champ('nom', 120);
$email    = champ('email', 200);
$cgv      = isset($_POST['cgv']);

if ($nom === '' || !email_valide($email)) { erreur('Nom et courriel valide sont nécessaires.'); }
if (mb_strlen($question) < 40) { erreur('Exposez votre situation et votre question en quelques lignes au moins : l’avocat ne peut pas répondre à une question trop courte.'); }
if (!$cgv) { erreur('Merci d’accepter les conditions de la consultation en ligne.'); }

$suspect = contenu_suspect($nom, $question);
$ref = reference();
$pieces = enregistrer_pieces('pieces', 'consultation-' . $ref);
$fichier = rtrim($CONFIG['stockage'], '/') . '/consultation-' . $ref . '/demande.txt';
@mkdir(dirname($fichier), 0700, true);
@file_put_contents($fichier, "Réf. $ref — " . date('c') . "\nFormule : $libelle ($prix €)\nDomaine : $domaine\nNom : $nom\nCourriel : $email\n\nQuestion :\n$question\n\nPièces : " . (implode(', ', $pieces) ?: 'aucune') . "\n");
// Version structurée, lue par paypal-ipn.php (prix attendu, nom et courriel du client) ; la question reste dans demande.txt.
@file_put_contents(dirname($fichier) . '/demande.json', json_encode(
    ['ref' => $ref, 'date' => date('c'), 'formule' => $formule, 'libelle' => $libelle, 'prix' => $prix, 'domaine' => $domaine, 'nom' => $nom, 'email' => $email, 'pieces' => $pieces, 'suspect' => $suspect],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

$virement = "Par virement de $prix € TTC, référence « $ref » :\n$CONFIG[rib]\nou par chèque à l'ordre de Maître Arnaud Cousin.";
$payer = null;
if ($CONFIG['paiement'] === 'paypal' && !empty($CONFIG['paypal_id'])) {
    $payer = lien_paypal($libelle, $prix, $ref, $formule);
    $instructions = "RÈGLEMENT DE $prix € TTC\n\n1. En ligne, par PayPal ou par carte bancaire (sans compte PayPal), en quelques secondes :\n$payer\n\n2. $virement\n\nLa consultation est lancée dès réception du règlement (délai de 5 jours ouvrés à compter de celle-ci).";
} elseif ($CONFIG['paiement'] === 'stripe') {
    $instructions = "Le lien de règlement par carte vous est adressé dans un courriel séparé."; // phase 2 : Stripe Checkout
} else {
    $instructions = "Règlement de $prix € TTC. $virement\nLa consultation est lancée dès réception du règlement (délai de 5 jours ouvrés à compter de celle-ci).";
}

$corpsClient = "Bonjour,\n\nVotre demande de consultation écrite est bien enregistrée (référence $ref).\n\nFormule : $libelle — $prix € TTC\nDomaine : $domaine\nPièces reçues : " . (implode(', ', $pieces) ?: 'aucune') . "\n\n"
    . "$instructions\n\n"
    . "L'avocat demeure libre de refuser la consultation (conflit d'intérêts, matière hors compétence) : vous en seriez informé(e) sous 48 heures et intégralement remboursé(e). "
    . "En demandant l'exécution immédiate, vous avez renoncé à votre droit de rétractation une fois la consultation délivrée.\n\n"
    . "Cabinet Arnaud Cousin — Avocat au Barreau de Rennes\n15 rue du Puits Mauger, 35000 Rennes · 02 30 96 33 35 · " . SITE_URL . "\n";
if (!$suspect) { envoyer_mail($email, "Votre demande de consultation écrite ($ref)", $corpsClient); } // suspect : les instructions de règlement restent affichées sur la page de remerciement

$corpsCabinet = ($suspect ? AVERTISSEMENT_SUSPECT : '') . "Consultation écrite — réf. $ref\n\nFormule : $libelle ($prix €)\nDomaine : $domaine\nNom : $nom\nCourriel : $email\nPièces : " . (implode(', ', $pieces) ?: 'aucune') . "\nDossier serveur : " . dirname($fichier) . "\n\nQuestion :\n$question\n";
// Pièces refusées à l'enregistrement (type non admis, plafond de 20 Mo, incident de téléversement) : le cabinet en est averti.
$recues  = count(array_filter((array)($_FILES['pieces']['name'] ?? []), fn($n): bool => is_string($n) && $n !== ''));
$perdues = max(0, $recues - count($pieces));
if ($perdues > 0) {
    $corpsCabinet = "⚠ $perdues pièce(s) jointe(s) par le client n'ont pas été enregistrées (type non admis, poids total supérieur à 20 Mo ou incident de téléversement) : elles sont à lui redemander.\n\n" . $corpsCabinet;
}
// Au-delà du nombre de fichiers admis par envoi (max_file_uploads), PHP écarte les suivants sans les signaler.
$plafondFichiers = (int)ini_get('max_file_uploads');
if ($plafondFichiers > 0 && $recues >= $plafondFichiers) {
    $corpsCabinet = "⚠ Le plafond de $plafondFichiers fichiers par envoi est atteint : d'autres pièces ont pu être écartées, à vérifier avec le client.\n\n" . $corpsCabinet;
}
// Les pièces partent jointes à ce courriel (_pieces.php). Au-delà du plafond horaire commun à tous les visiteurs, la
// demande part en texte seul et la veille quotidienne envoie les pièces.
$sujetCabinet = ($suspect ? '[SPAM ?] ' : '') . "[SITE] Consultation écrite — $libelle — $nom ($ref)";
if ($pieces !== [] && !pieces_quota_ok()) {
    $envoye = envoyer_mail($CONFIG['cabinet_email'], $sujetCabinet, "⚠ Pièces non jointes : trop de demandes à pièces dans l'heure. Elles restent sur le serveur ; la veille quotidienne les enverra.\n\n" . $corpsCabinet, $email);
    pieces_etat_ecrire(dirname($fichier), ['ref' => $ref, 'date' => date('c'), 'essais' => 0, 'jointes' => [], 'relayees' => [],
        'restantes' => array_map('basename', pieces_du_dossier(dirname($fichier))), 'demande_partie' => $envoye]);
    journal('pieces', 'plafond-horaire');
} else {
    $envoye = pieces_envoyer_au_cabinet(dirname($fichier), $ref, $nom, $sujetCabinet, $corpsCabinet, $email)['envoye'];
}

journal('consultation', ($envoye ? 'ok' : 'echec-mail') . ($suspect ? '-suspect' : ''));
merci('consultation', ['ref' => $ref, 'prix' => $prix] + ($payer ? ['payer' => $payer] : []));
