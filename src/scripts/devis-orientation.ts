/**
 * Orientation du simulateur « Devis divorce amiable » (étape 1 → résultat).
 *
 * Point d'entrée unique côté navigateur ; son jumeau côté serveur est public/api/_devis-orientation.php,
 * qui décide seul de ce qui est envoyé (le navigateur ne fait qu'afficher). Les deux doivent rester identiques.
 *
 * Règle actuelle (17/12/2026) : « Non » à la question préalable → estimation ; toute autre réponse → vérification par l'avocat.
 * L'arbre de décision de droit international privé (nationalités, résidences habituelles, lieu et enregistrement du mariage,
 * biens à l'étranger) viendra de l'agent juriste, sourcé : n'ajouter ici aucune règle qui n'en vienne pas.
 * Sorties prévues : 'estimation' (pas d'obstacle apparent), 'verification' (l'avocat vérifie, repli par défaut),
 * puis une sortie « divorce sans juge déconseillé, voie judiciaire amiable » quand l'arbre sera validé.
 */

export type Orientation = 'estimation' | 'verification';

export interface ReponsesSituation {
  /** Nationalité étrangère (double comprise), mariage célébré ou enregistré à l'étranger ou auprès d'un consulat. */
  international: string;
}

export function orienter(r: ReponsesSituation): Orientation {
  return r.international === 'Non' ? 'estimation' : 'verification';
}
