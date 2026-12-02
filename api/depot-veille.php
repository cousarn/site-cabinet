<?php
/**
 * Veille du dépôt de pièces — à lancer en ligne de commande par la tâche planifiée OVH, une fois par jour :
 *   php /home/arnaudcoqa/prod/api/depot-veille.php
 * (Hébergement › Tâches planifiées ; en CLI, la configuration serveur est lue depuis /home/arnaudcoqa/config/.)
 * Envoie au cabinet un seul courriel « [SITE] Veille dépôts » quand quelque chose demande attention ; silencieuse sinon.
 * Reprend aussi l'envoi des pièces de consultations écrites qui n'ont pas pu partir (« [SITE] Consultation écrite — pièces »).
 * Refusée en HTTP : rien n'est exposé sur le web.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/_depot.php';
// Les deux veilles sont indépendantes : un incident dans l'une n'empêche pas l'autre.
try {
    $r = depot_veille(true);
    echo date('c') . ' — ' . count($r['points']) . " point(s)" . ($r['mail'] ? ', courriel envoyé' : '') . "\n";
    foreach ($r['points'] as $p) { echo "• $p\n"; }
} catch (\Throwable $e) {
    echo date('c') . ' — veille des dépôts en échec : ' . $e->getMessage() . "\n";
}
// Pièces des consultations écrites restées sur le serveur : nouvel envoi au cabinet (_pieces.php).
try {
    require __DIR__ . '/_pieces.php';
    foreach (pieces_rattraper() as $p) { echo "• $p\n"; }
} catch (\Throwable $e) {
    echo '• PIÈCES — reprise en échec : ' . $e->getMessage() . "\n";
}
