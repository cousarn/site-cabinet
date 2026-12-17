<?php
/**
 * Orientation du simulateur « Devis divorce amiable » : décide, côté serveur, si le demandeur reçoit une estimation.
 * Jumeau de src/scripts/devis-orientation.ts (affichage dans le navigateur) : les deux doivent rester identiques,
 * mais c'est cette fonction qui fait foi pour les courriels.
 *
 * Règle actuelle (17/12/2026) : « Non » à la question préalable → 'estimation' ; toute autre réponse, absente comprise → 'verification'.
 * L'arbre de décision de droit international privé viendra de l'agent juriste, sourcé : n'ajouter ici aucune règle qui n'en vienne pas.
 */
declare(strict_types=1);

/** @param array{international: string} $r @return 'estimation'|'verification' */
function orientation_devis(array $r): string {
    return ($r['international'] ?? '') === 'Non' ? 'estimation' : 'verification';
}
