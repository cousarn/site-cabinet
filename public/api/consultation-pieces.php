<?php
/**
 * Renvoi au cabinet des pièces d'une consultation écrite réglée — rattrapage à la main (courriel perdu, demande
 * antérieure à l'envoi automatique des pièces) :
 *   curl -d ref=AAMMJJ-XXXX -d txn=<numéro de transaction PayPal> https://arnaudcousin-avocat.fr/api/consultation-pieces.php
 * La référence et le numéro de transaction figurent dans le message « [SITE] Paiement reçu ». Les pièces ne partent qu'à
 * l'adresse du cabinet fixée par la configuration du serveur ; rien n'est affiché, sinon un compte. Cinq renvois au plus
 * par demande. Les demandes non réglées sont reprises par la veille quotidienne (depot-veille.php).
 */
declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_pieces.php';
exiger_post();
header('X-Robots-Tag: noindex');
limiter_debit('consultation-pieces', 6, true);

$ref = champ('ref', 20);
$txn = champ('txn', 40);
$dossier = rtrim((string)$CONFIG['stockage'], '/') . '/consultation-' . $ref;
$refus = function (string $motif): never { journal('consultation-pieces', $motif); json_reponse(['ok' => false], 404); };
if (!preg_match('/^\d{6}-[A-Z0-9]{4}$/', $ref) || !preg_match('/^[A-Za-z0-9]{8,40}$/', $txn) || !is_dir($dossier)) { $refus('refus'); }

// Le numéro de transaction n'est pas un secret : il réserve l'appel à qui détient le message de paiement (cabinet, client,
// PayPal). L'appel ne fait que renvoyer les pièces à l'adresse du cabinet. La trace écrite par paypal-ipn.php doit porter
// un règlement abouti. Une trace du bac à sable PayPal s'obtient sans rien payer, alors que le stockage et la boîte du
// cabinet sont communs à la préproduction et à la production : elle n'est admise qu'en préproduction et avec la clé de
// la console d'administration (champ « cle »).
$trace = json_decode((string)@file_get_contents($dossier . '/paiement-' . $txn . '.json'), true);
if (!is_array($trace) || ($trace['statut'] ?? '') !== 'Completed') { $refus('refus'); }
if (!empty($trace['sandbox'])) {
    $cle = (string)($CONFIG['depot']['cle_admin'] ?? '');
    if (!str_starts_with($_SERVER['HTTP_HOST'] ?? '', 'preprod.') || strlen($cle) < 12 || !hash_equals($cle, champ('cle', 200))) { $refus('refus-test'); }
}

// Un seul renvoi à la fois par demande : le compteur est lu, contrôlé et écrit sous verrou. La veille quotidienne prend le
// même verrou (pieces_rattraper()) : pendant qu'elle traite cette demande, le renvoi à la main est refusé (409).
$verrou = @fopen($dossier . '/.pieces-verrou', 'c');
if ($verrou && !flock($verrou, LOCK_EX | LOCK_NB)) {
    journal('consultation-pieces', 'en-cours');
    json_reponse(['ok' => false, 'erreur' => 'Un renvoi est déjà en cours pour cette demande.'], 409);
}
$etat = pieces_etat_lire($dossier) ?? [];
$renvois = (int)($etat['renvois'] ?? 0);
if ($renvois >= 5) {
    journal('consultation-pieces', 'plafond');
    json_reponse(['ok' => false, 'erreur' => 'Nombre de renvois atteint pour cette demande.'], 429);
}
$presentes = array_map('basename', pieces_du_dossier($dossier));
if ($presentes === []) {
    journal('consultation-pieces', 'sans-piece');
    json_reponse(['ok' => true, 'jointes' => 0, 'relayees' => 0, 'restantes' => 0]);
}
pieces_etat_ecrire($dossier, array_merge($etat, ['renvois' => $renvois + 1]));

// Les pièces déjà classées dans SharePoint n'y sont pas déposées une seconde fois : le courriel rappelle où elles sont.
$classees  = array_values(array_intersect(is_array($etat['relayees'] ?? null) ? $etat['relayees'] : [], $presentes));
$aRenvoyer = array_values(array_diff($presentes, $classees));
$adresse   = is_string($etat['sharepoint_url'] ?? null) ? $etat['sharepoint_url'] : '';

$dem  = pieces_demande($dossier);
$nom  = $dem['nom'] !== '' ? $dem['nom'] : 'client non identifié';
$spam = pieces_suspecte($dossier);
$corps = ($spam ? AVERTISSEMENT_SUSPECT : '') . "Pièces de la consultation écrite — réf. $ref (renvoi demandé)\n\n"
       . ($dem['libelle'] !== '' ? "Formule : $dem[libelle]\n" : '') . "Nom : $nom\n" . ($dem['email'] !== '' ? "Courriel : $dem[email]\n" : '')
       . ($classees !== [] ? "\nDéjà classées dans SharePoint, non renvoyées :\n  - " . implode("\n  - ", $classees) . "\n" . ($adresse !== '' ? $adresse . "\n" : '') : '')
       . "\nLa question du client figure dans le message « [SITE] Consultation écrite » de même référence.\nDossier serveur : $dossier\n";
$r = pieces_envoyer_au_cabinet($dossier, $ref, $nom, ($spam ? '[SPAM ?] ' : '') . "[SITE] Consultation écrite — pièces — $nom ($ref)", $corps,
    email_valide($dem['email']) ? $dem['email'] : null, $aRenvoyer);

if (!$r['envoye'] && $r['jointes'] === [] && $r['relayees'] === []) {
    // Rien n'est parti : ce renvoi n'est pas décompté.
    $apres = pieces_etat_lire($dossier) ?? [];
    pieces_etat_ecrire($dossier, array_merge($apres, ['renvois' => $renvois]));
}
journal('consultation-pieces', $r['envoye'] ? 'ok' : 'echec-mail');
json_reponse(['ok' => $r['envoye'], 'jointes' => count($r['jointes']), 'relayees' => count($r['relayees']), 'restantes' => count($r['restantes'])]);
