<?php
/**
 * Cabinet Arnaud Cousin — pièces jointes des consultations écrites : envoi automatique au cabinet.
 *
 * Les pièces qu'un client joint à sa demande (consultation.php) sont enregistrées hors racine web, puis jointes au
 * courriel « [SITE] Consultation écrite » du cabinet. Au-delà de PIECES_MAX_COURRIEL par courriel, elles partent sur
 * plusieurs courriels de même référence ; une pièce trop lourde pour un courriel est relayée vers SharePoint (_graph.php),
 * après les courriels, et un message « — pièces lourdes » donne l'adresse de son dossier. Ce qui n'a pas pu partir reste
 * sur le serveur, est signalé au cabinet et repris par la veille quotidienne (depot-veille.php → pieces_rattraper()).
 * État de l'envoi : <dossier de la demande>/pieces-envoi.json (jamais servi par le web).
 */
declare(strict_types=1);
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_graph.php';

/** Taille cumulée des pièces d'un même courriel, avant encodage. OVH refuse un courriel de plus de 10 Mo, en-têtes et
 *  encodage compris : 6 Mio de pièces font environ 8,6 Mo une fois encodés en base64. */
const PIECES_MAX_COURRIEL = 6 * 1024 * 1024;

/** Nombre d'essais d'envoi par demande, envoi d'origine compris. */
const PIECES_ESSAIS_MAX = 5;

/** Types MIME par extension : celles que pose enregistrer_pieces() (_lib.php). Tout autre fichier du dossier est ignoré. */
const PIECES_TYPES = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'png'  => 'image/png',
    'heic' => 'image/heic',
    'webp' => 'image/webp',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'doc'  => 'application/msword',
];

/** Pièces enregistrées dans le dossier d'une demande : chemins complets, triés (demande.txt et les .json internes sont exclus). */
function pieces_du_dossier(string $dossier): array {
    $dossier = rtrim($dossier, '/');
    $pieces = [];
    foreach (@scandir($dossier) ?: [] as $nom) {
        $f = $dossier . '/' . $nom;
        if (!is_file($f)) { continue; }
        if (isset(PIECES_TYPES[strtolower(pathinfo($nom, PATHINFO_EXTENSION))])) { $pieces[] = $f; }
    }
    return $pieces;
}

/** Taille lisible. */
function pieces_taille(int $octets): string {
    if ($octets >= 1048576) { return number_format($octets / 1048576, 1, ',', ' ') . ' Mo'; }
    return max(1, (int)round($octets / 1024)) . ' Ko';
}

/** « nom (taille) » pour chaque chemin. */
function pieces_libelles(array $chemins): array {
    return array_map(fn(string $f): string => basename($f) . ' (' . pieces_taille((int)@filesize($f)) . ')', $chemins);
}

/**
 * Répartit les pièces en lots d'au plus $max octets (un lot = un courriel).
 * Renvoie [lots, trop lourdes] : une pièce plus lourde que $max à elle seule ne part pas par courriel.
 */
function pieces_lots(array $chemins, int $max = PIECES_MAX_COURRIEL): array {
    $lots = []; $lot = []; $poids = 0; $lourdes = [];
    foreach ($chemins as $f) {
        $t = (int)@filesize($f);
        if ($t > $max) { $lourdes[] = $f; continue; }
        if ($lot !== [] && $poids + $t > $max) { $lots[] = $lot; $lot = []; $poids = 0; }
        $lot[] = $f; $poids += $t;
    }
    if ($lot !== []) { $lots[] = $lot; }
    return [$lots, $lourdes];
}

/**
 * Plafond commun à tous les visiteurs : au plus $max demandes à pièces jointes par heure partent avec leurs pièces.
 * Au-delà, la demande part en texte seul et ses pièces sont reprises par la veille (protection de la boîte du cabinet).
 */
function pieces_quota_ok(int $max = 6, int $maxParVisiteur = 2): bool {
    if (!is_dir(DOSSIER_CACHE)) { @mkdir(DOSSIER_CACHE, 0700, true); }
    $h = @fopen(DOSSIER_CACHE . '/pieces-quota.txt', 'c+');
    if (!$h) { return true; }
    flock($h, LOCK_EX);
    $limite = time() - 3600;
    // Une ligne par envoi : « horodatage empreinte de l'adresse ». Un même visiteur ne prend pas plus de $maxParVisiteur
    // des $max places de l'heure : il ne peut pas, à lui seul, retarder les pièces de tous les autres.
    $moi = substr(hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'cli')), 0, 16);
    $lignes = []; $miennes = 0;
    foreach (explode("\n", (string)stream_get_contents($h)) as $l) {
        $p = explode(' ', trim($l));
        if ((int)$p[0] <= $limite) { continue; }
        $lignes[] = (int)$p[0] . ' ' . ($p[1] ?? '');
        if (($p[1] ?? '') === $moi) { $miennes++; }
    }
    $ok = count($lignes) < $max && $miennes < $maxParVisiteur;
    if ($ok) { $lignes[] = time() . ' ' . $moi; }
    ftruncate($h, 0); rewind($h); fwrite($h, implode("\n", $lignes));
    flock($h, LOCK_UN); fclose($h);
    return $ok;
}

/** Courriel texte UTF-8 accompagné de fichiers joints (multipart/mixed, mail() d'OVH). $fichiers : chemins locaux. */
function envoyer_mail_pieces(string $a, string $sujet, string $corps, array $fichiers, ?string $repondreA = null): bool {
    global $CONFIG;
    $b = 'p' . bin2hex(random_bytes(12));
    $entetes = [
        'From: ' . mb_encode_mimeheader($CONFIG['from_name'], 'UTF-8') . ' <' . $CONFIG['from_email'] . '>',
        'MIME-Version: 1.0',
        "Content-Type: multipart/mixed; boundary=\"$b\"",
        'X-Mailer: site-cabinet',
    ];
    if ($repondreA && email_valide($repondreA)) { $entetes[] = 'Reply-To: ' . $repondreA; }
    $message = "--$b\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode($corps), 76, "\n");
    foreach ($fichiers as $f) {
        $contenu = @file_get_contents($f);
        if (!is_string($contenu)) { return false; } // pièce illisible : rien ne part, l'appelant bascule sur le courriel texte
        $type = PIECES_TYPES[strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $nom  = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename($f)) ?: 'piece';
        $message .= "--$b\nContent-Type: $type; name=\"$nom\"\nContent-Transfer-Encoding: base64\nContent-Disposition: attachment; filename=\"$nom\"\n\n"
                  . chunk_split(base64_encode($contenu), 76, "\n");
        unset($contenu);
    }
    $message .= "--$b--\n";
    return mail($a, mb_encode_mimeheader($sujet, 'UTF-8'), $message, implode("\r\n", $entetes), '-f' . $CONFIG['from_email']);
}

/** État de l'envoi des pièces d'une demande (null : aucun état enregistré). */
function pieces_etat_lire(string $dossier): ?array {
    $f = rtrim($dossier, '/') . '/pieces-envoi.json';
    if (!is_file($f)) { return null; }
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}

function pieces_etat_ecrire(string $dossier, array $etat): void {
    $f = rtrim($dossier, '/') . '/pieces-envoi.json';
    @file_put_contents($f, json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($f, 0600);
}

/** Nom, courriel et formule d'une demande (demande.json écrit par consultation.php). */
function pieces_demande(string $dossier): array {
    $d = ['nom' => '', 'email' => '', 'libelle' => ''];
    $j = json_decode((string)@file_get_contents(rtrim($dossier, '/') . '/demande.json'), true);
    if (is_array($j)) {
        foreach (array_keys($d) as $k) { $d[$k] = is_scalar($j[$k] ?? null) ? trim(str_replace(["\r", "\n", "\0"], ' ', (string)$j[$k])) : ''; }
    }
    return $d;
}

/**
 * Demande signalée suspecte à son dépôt ([SPAM ?]) ? Demandes antérieures au champ : même contrôle qu'au dépôt, sur le nom
 * et la question relevés dans demande.txt — ni l'adresse du client ni les noms des pièces, où « www. » n'a rien de suspect.
 */
function pieces_suspecte(string $dossier): bool {
    $dossier = rtrim($dossier, '/');
    $j = json_decode((string)@file_get_contents($dossier . '/demande.json'), true);
    if (is_array($j) && array_key_exists('suspect', $j)) { return (bool)$j['suspect']; }
    $txt   = (string)@file_get_contents($dossier . '/demande.txt');
    $debut = strpos($txt, "\n\nQuestion :\n");
    $fin   = strrpos($txt, "\n\nPièces : ");
    if ($debut === false || $fin === false || $fin < $debut) { return contenu_suspect($txt); } // format inattendu : tout le texte
    $nom = preg_match('/^Nom : (.*)$/m', substr($txt, 0, $debut), $m) ? $m[1] : '';
    return contenu_suspect($nom, substr($txt, $debut, $fin - $debut));
}

/**
 * Relaie des pièces vers SharePoint, dossier « <racine>/Consultations écrites/<réf> <nom> ».
 * Renvoie ['url' => adresse du dossier, 'ok' => [noms], 'ko' => [noms]] ; sans relais configuré, tout est « ko ».
 */
function pieces_relayer(array $fichiers, string $ref, string $nom): array {
    global $CONFIG;
    $noms = array_map('basename', $fichiers);
    if ($fichiers === []) { return ['url' => '', 'ok' => [], 'ko' => []]; }
    if (!graph_configure()) { return ['url' => '', 'ok' => [], 'ko' => $noms]; }
    // Nom de dossier sûr pour SharePoint ; les longues suites de chiffres sont retirées pour que l'agent de rattachement
    // Secib, qui reconnaît un dossier à son numéro, ne prenne jamais ce sous-dossier pour celui d'une affaire.
    $client = preg_replace('/[\x00-\x1F"*:<>?\/\\\\|#%~{}]+/u', ' ', $nom) ?? '';
    $client = preg_replace('/\d{6,}/', '', $client) ?? '';
    $client = str_replace('_vti_', 'vti', trim(preg_replace('/\s+/u', ' ', $client) ?? '', ' .'));
    $client = rtrim(mb_substr($client, 0, 60), ' .');
    $chemin = trim((string)$CONFIG['graph']['racine'], '/') . '/Consultations écrites/' . $ref . ($client !== '' ? ' ' . $client : '');
    $r = ['url' => '', 'ok' => [], 'ko' => []];
    try {
        [, $r['url']] = graph_dossier($chemin);
    } catch (\Throwable $e) {
        $msg = $client !== '' ? str_replace($client, '[client]', $e->getMessage()) : $e->getMessage();
        error_log('site-cabinet pièces ' . $ref . ' : dossier SharePoint refusé — ' . mb_substr($msg, 0, 300));
        $r['ko'] = $noms;
        return $r;
    }
    foreach ($fichiers as $f) {
        try {
            graph_envoyer($f, $chemin, basename($f));
            $r['ok'][] = basename($f);
        } catch (\Throwable $e) {
            error_log('site-cabinet pièces ' . $ref . ' : relais SharePoint en échec — ' . mb_substr($e->getMessage(), 0, 300));
            $r['ko'][] = basename($f);
        }
    }
    return $r;
}

/**
 * Envoie au cabinet le courriel d'une demande, pièces jointes.
 *   $dossier   dossier de la demande (hors racine web) ; $ref, $nom : référence et nom du client ;
 *   $sujet, $corps : le courriel du cabinet, tel qu'il partait sans pièce ; $repondreA : adresse du client ;
 *   $seulement : noms de fichiers à traiter (reprise partielle) ; null = toutes les pièces du dossier.
 * Ordre : le courriel du cabinet d'abord (avec le premier lot ; en texte seul, avec un avertissement, si les pièces ne
 * peuvent pas être jointes), puis les lots suivants, puis le relais SharePoint des pièces lourdes, qui peut être lent.
 * Renvoie ['envoye' => bool, 'jointes' => [noms], 'relayees' => [noms], 'restantes' => [noms]].
 */
function pieces_envoyer_au_cabinet(string $dossier, string $ref, string $nom, string $sujet, string $corps, ?string $repondreA = null, ?array $seulement = null): array {
    global $CONFIG;
    $dossier = rtrim($dossier, '/');
    $a = (string)$CONFIG['cabinet_email'];
    $pieces = pieces_du_dossier($dossier);
    if ($seulement !== null) { $pieces = array_values(array_filter($pieces, fn(string $f): bool => in_array(basename($f), $seulement, true))); }
    if ($pieces === []) {
        return ['envoye' => envoyer_mail($a, $sujet, $corps, $repondreA), 'jointes' => [], 'relayees' => [], 'restantes' => []];
    }
    @set_time_limit(300);
    $avant   = pieces_etat_lire($dossier) ?? [];
    // Dernier essai automatique : compteur au plafond, ou demande trop ancienne pour être reprise par la veille (quinze jours).
    $repere  = is_file($dossier . '/demande.txt') ? $dossier . '/demande.txt' : $dossier;
    $dernier = (int)($avant['essais'] ?? 0) + 1 >= PIECES_ESSAIS_MAX || time() - (int)@filemtime($repere) > 14 * 86400;
    $suite   = $dernier ? "aucun nouvel essai automatique n'aura lieu : elles sont à récupérer sur le serveur" : "la veille quotidienne tentera de nouveau l'envoi";
    [$lots, $lourdes] = pieces_lots($pieces);
    $n = count($lots);
    $jointes = []; $echecs = [];

    // En tête du courriel : seulement ce qui sort de l'ordinaire (pièces lourdes, plusieurs courriels).
    $tete = '';
    if ($lourdes !== []) {
        $tete .= "Pièces trop lourdes pour un courriel (un message « — pièces lourdes » de même référence dit où elles sont classées) :\n  - "
               . implode("\n  - ", pieces_libelles($lourdes)) . "\n\n";
    }
    if ($n > 1) { $tete .= "Les pièces jointes sont réparties sur $n courriels de même référence.\n\n"; }

    // Courriel principal, avec le premier lot.
    $premier = $lots[0] ?? [];
    $envoye = false;
    if ($premier !== []) {
        try { $envoye = envoyer_mail_pieces($a, $sujet, $tete . $corps, $premier, $repondreA); }
        catch (\Throwable $e) { error_log('site-cabinet pièces ' . $ref . ' : courriel à pièces jointes en échec — ' . mb_substr($e->getMessage(), 0, 300)); }
        if ($envoye) { $jointes = $premier; } else { $echecs = $premier; }
    }
    if (!$envoye && ($premier !== [] || $seulement === null)) {
        // Pièces non jointes, ou demande dont toutes les pièces sont lourdes : le courriel part en texte seul.
        $alerte = $premier !== [] ? "⚠ Les pièces n'ont pas pu être jointes à ce courriel : elles restent sur le serveur et $suite.\nDossier serveur : $dossier\n\n" : '';
        $envoye = envoyer_mail($a, $sujet, $alerte . $tete . $corps, $repondreA);
    }
    // Lots suivants : un courriel par lot, même sujet suivi du rang.
    $manquantes = [];
    for ($i = 1; $i < $n; $i++) {
        $rang = ($i + 1) . '/' . $n;
        $ok = false;
        try {
            $ok = envoyer_mail_pieces($a, "$sujet — pièces $rang", "Suite des pièces de la demande $ref (courriel $rang).\n\n  - " . implode("\n  - ", pieces_libelles($lots[$i])) . "\n", $lots[$i], $repondreA);
        } catch (\Throwable $e) { error_log('site-cabinet pièces ' . $ref . ' : courriel de pièces ' . $rang . ' en échec — ' . mb_substr($e->getMessage(), 0, 300)); }
        if ($ok) { $jointes = array_merge($jointes, $lots[$i]); } else { $echecs = array_merge($echecs, $lots[$i]); $manquantes = array_merge($manquantes, $lots[$i]); }
    }
    if ($manquantes !== []) {
        envoyer_mail($a, "$sujet — pièces manquantes", "⚠ Ces pièces de la demande $ref n'ont pas pu partir : elles restent sur le serveur et $suite.\n  - "
            . implode("\n  - ", pieces_libelles($manquantes)) . "\nDossier serveur : $dossier\n", $repondreA);
    }

    // Pièces lourdes : relais vers SharePoint, après les courriels (un relais lent ne retient plus la demande).
    $relais = pieces_relayer($lourdes, $ref, $nom);
    $okLourdes = false;
    if ($lourdes !== []) {
        $t = '';
        if ($relais['ok'] !== []) {
            $t .= "Pièces trop lourdes pour un courriel, classées dans SharePoint :\n  - " . implode("\n  - ", $relais['ok']) . "\n"
                . ($relais['url'] !== '' ? $relais['url'] . "\n" : '') . "\n";
        }
        if ($relais['ko'] !== []) {
            $t .= '⚠ Pièces trop lourdes pour un courriel, restées sur le serveur ('
                . (!graph_configure() ? 'le relais SharePoint n\'est pas configuré : elles sont à récupérer sur le serveur'
                    : ($dernier ? "aucun nouvel essai automatique n'aura lieu : elles sont à récupérer sur le serveur" : 'la veille quotidienne tentera de nouveau de les classer dans SharePoint'))
                . ") :\n  - " . implode("\n  - ", $relais['ko']) . "\nDossier serveur : $dossier\n";
        }
        $okLourdes = envoyer_mail($a, "$sujet — pièces lourdes", "Demande $ref.\n\n" . $t, $repondreA);
        if ($premier === [] && $seulement !== null) { $envoye = $okLourdes; }
    }

    $nomsJointes = array_map('basename', $jointes);
    $restantes   = array_values(array_unique(array_merge(array_map('basename', $echecs), $relais['ko'])));
    $avant       = pieces_etat_lire($dossier) ?? $avant;
    $traitees    = array_map('basename', $pieces);
    $liste       = fn(string $cle): array => is_array($avant[$cle] ?? null) ? $avant[$cle] : [];
    // Un essai n'est décompté que si quelque chose est parti (courriel accepté par mail() ou pièce relayée) : pendant une
    // panne d'envoi, la demande reste à reprendre par la veille, entière (question comprise) si aucun essai n'a abouti.
    // « demande_partie » dit si le courriel qui porte la question du client est parti (envoi complet seulement). Il repasse
    // à faux quand une pièce vient d'être classée dans SharePoint sans que le message « — pièces lourdes », qui donne
    // l'adresse de son dossier, soit parti : la veille renvoie alors la demande, qui rappelle cette adresse.
    $parti = $envoye || $okLourdes || $jointes !== [] || $relais['ok'] !== [];
    pieces_etat_ecrire($dossier, array_merge($avant, $parti ? ['essais' => (int)($avant['essais'] ?? 0) + 1] : [], [
        'ref'            => $ref,
        'date'           => date('c'),
        'jointes'        => array_values(array_unique(array_merge($liste('jointes'), $nomsJointes))),
        'relayees'       => array_values(array_unique(array_merge($liste('relayees'), $relais['ok']))),
        'restantes'      => array_values(array_unique(array_merge(array_diff($liste('restantes'), $traitees), $restantes))),
        'sharepoint_url' => $relais['url'] !== '' ? $relais['url'] : (string)($avant['sharepoint_url'] ?? ''),
    ], $seulement === null ? ['demande_partie' => $envoye] : [],
       ($relais['ok'] !== [] && !$okLourdes) ? ['demande_partie' => false] : []));
    journal('pieces', ($restantes === [] ? 'ok' : 'reste') . ' ' . count($nomsJointes) . '+' . count($relais['ok']) . '/' . count($pieces));
    return ['envoye' => $envoye, 'jointes' => $nomsJointes, 'relayees' => $relais['ok'], 'restantes' => $restantes];
}

/**
 * Renvoie au cabinet, en texte seul, le courriel d'une demande dont l'envoi d'origine a été refusé, ou dont le message
 * « — pièces lourdes » a été refusé après le classement des pièces : la demande enregistrée est reproduite, avec l'adresse
 * des pièces déjà classées dans SharePoint. Note dans l'état que la demande est partie.
 */
function pieces_renvoyer_demande(string $dossier, string $ref, array $etat, array $presentes): bool {
    global $CONFIG;
    $dem  = pieces_demande($dossier);
    $nom  = $dem['nom'] !== '' ? $dem['nom'] : 'client non identifié';
    $spam = pieces_suspecte($dossier);
    $classees = array_values(array_intersect(is_array($etat['relayees'] ?? null) ? $etat['relayees'] : [], $presentes));
    $adresse  = is_string($etat['sharepoint_url'] ?? null) ? $etat['sharepoint_url'] : '';
    $corps = ($spam ? AVERTISSEMENT_SUSPECT : '')
           . "⚠ Un précédent courriel de cette demande a été refusé à l'envoi : la demande enregistrée est reproduite ci-dessous.\n"
           . ($classees !== [] ? "Pièces trop lourdes pour un courriel, classées dans SharePoint :\n  - " . implode("\n  - ", $classees) . "\n" . ($adresse !== '' ? $adresse . "\n" : '') : '')
           . "Dossier serveur : $dossier\n\n" . mb_substr(trim((string)@file_get_contents($dossier . '/demande.txt')), 0, 14000) . "\n";
    $parti = envoyer_mail((string)$CONFIG['cabinet_email'],
        ($spam ? '[SPAM ?] ' : '') . '[SITE] Consultation écrite — ' . ($dem['libelle'] !== '' ? $dem['libelle'] . ' — ' : '') . "$nom ($ref)",
        $corps, email_valide($dem['email']) ? $dem['email'] : null);
    if ($parti) { pieces_etat_ecrire($dossier, array_merge(pieces_etat_lire($dossier) ?? $etat, ['demande_partie' => true])); }
    return $parti;
}

/**
 * Veille quotidienne : reprend les pièces restées sur le serveur (courriel refusé, relais SharePoint en échec, plafond
 * horaire atteint) et celles des demandes récentes dont l'envoi n'a jamais été mené à son terme (demande antérieure à
 * l'envoi automatique, envoi interrompu) : pour celles-ci, la demande enregistrée est reproduite dans le courriel.
 * $joursMax : âge au-delà duquel une demande n'est plus reprise ; $essaisMax : essais par demande, envoi d'origine compris.
 * Dix demandes au plus par passe. Renvoie les lignes du compte rendu (une par demande traitée).
 */
function pieces_rattraper(int $joursMax = 15, int $essaisMax = PIECES_ESSAIS_MAX): array {
    global $CONFIG;
    $points = [];
    $base = rtrim((string)$CONFIG['stockage'], '/');
    $verrou = @fopen($base . '/.pieces-veille.verrou', 'c');
    if ($verrou && !flock($verrou, LOCK_EX | LOCK_NB)) { return ['PIÈCES — une reprise est déjà en cours : rien fait']; }
    $maintenant = time();
    // Les consultations réglées (paye.json) passent d'abord, puis les autres, par ordre de référence. Un paye.json du bac à
    // sable PayPal (essai en préproduction, dont le stockage est celui de la production) ne vaut pas règlement.
    $candidates = array_values(array_filter(@scandir($base) ?: [], fn(string $d): bool => (bool)preg_match('/^consultation-\d{6}-[A-Z0-9]{4}$/', $d)));
    $nonReglee = [];
    foreach ($candidates as $c) {
        $p = json_decode((string)@file_get_contents("$base/$c/paye.json"), true);
        $nonReglee[$c] = (int)!(is_array($p) && empty($p['sandbox']));
    }
    usort($candidates, fn(string $x, string $y): int => [$nonReglee[$x], $x] <=> [$nonReglee[$y], $y]);
    $traitees = 0;
    $verrouDemande = null;
    foreach ($candidates as $d) {
        if (is_resource($verrouDemande)) { fclose($verrouDemande); } // libère la demande précédente
        $verrouDemande = null;
        if ($traitees >= 10) { $points[] = 'PIÈCES — dix demandes traitées : le reste à la prochaine passe'; break; }
        $dossier = $base . '/' . $d; $ref = substr($d, strlen('consultation-'));
        if (!is_dir($dossier)) { continue; }
        $repere = is_file($dossier . '/demande.txt') ? $dossier . '/demande.txt' : $dossier;
        $age = $maintenant - (int)@filemtime($repere);
        if ($age > $joursMax * 86400) { continue; }
        $presentes = array_map('basename', pieces_du_dossier($dossier));
        if ($presentes === []) { continue; }
        // Même verrou que le renvoi à la main (consultation-pieces.php) : s'il tourne, la demande attend la passe suivante,
        // et l'état est lu sous verrou. Sans cela, les mêmes pièces pouvaient partir deux fois au cabinet.
        $verrouDemande = @fopen($dossier . '/.pieces-verrou', 'c');
        if ($verrouDemande && !flock($verrouDemande, LOCK_EX | LOCK_NB)) {
            $points[] = "PIÈCES — consultation $ref : un renvoi à la main est en cours, reprise à la prochaine passe";
            continue;
        }
        $etat = pieces_etat_lire($dossier);
        $jamais = ($etat === null || !isset($etat['essais'])); // aucun envoi mené à son terme
        $comptee = false;
        if ($jamais) {
            if ($age < 900) { continue; } // demande en cours d'enregistrement : consultation.php envoie lui-même
            $aEnvoyer = $presentes;
        } else {
            // Courriel portant la demande refusé à l'envoi (demande_partie = false) : la veille le renvoie d'abord, sans
            // consommer d'essai ; les pièces suivent ensuite le circuit ordinaire.
            if (($etat['demande_partie'] ?? true) === false) {
                $traitees++; $comptee = true;
                if (!pieces_renvoyer_demande($dossier, $ref, $etat, $presentes)) {
                    $points[] = "PIÈCES — consultation $ref : le message de la demande est toujours refusé à l'envoi";
                    continue;
                }
                $points[] = "PIÈCES — consultation $ref : message de la demande renvoyé au cabinet";
            }
            if ((int)$etat['essais'] >= $essaisMax) { continue; }
            $aEnvoyer = array_values(array_intersect(is_array($etat['restantes'] ?? null) ? $etat['restantes'] : [], $presentes));
            // Sans relais, une pièce trop lourde pour un courriel ne peut pas partir : inutile de réécrire au cabinet une fois le
            // message « pièces lourdes » parti (essais à 0 = plafond horaire : il ne l'a pas encore reçu).
            if ((int)$etat['essais'] > 0 && !graph_configure()) {
                $aEnvoyer = array_values(array_filter($aEnvoyer, fn(string $x): bool => (int)@filesize($dossier . '/' . $x) <= PIECES_MAX_COURRIEL));
            }
        }
        if ($aEnvoyer === []) { continue; }
        if (!$comptee) { $traitees++; }
        $dem = pieces_demande($dossier);
        $nom = $dem['nom'] !== '' ? $dem['nom'] : 'client non identifié';
        $demande = $jamais ? trim((string)@file_get_contents($dossier . '/demande.txt')) : '';
        $corps = "Pièces de la consultation écrite — réf. $ref\n\n"
               . ($dem['libelle'] !== '' ? "Formule : $dem[libelle]\n" : '') . "Nom : $nom\n" . ($dem['email'] !== '' ? "Courriel : $dem[email]\n" : '')
               . ($demande !== ''
                   ? "\nAucun envoi de pièces n'était enregistré pour cette demande. Si le message « [SITE] Consultation écrite » de même référence ne vous est pas parvenu, la demande est reproduite ci-dessous.\n\n" . mb_substr($demande, 0, 14000) . "\n\n"
                   : "\nCes pièces n'avaient pas été jointes au message « [SITE] Consultation écrite » de même référence, où figure la question du client.\n")
               . "Dossier serveur : $dossier\n";
        $spam = pieces_suspecte($dossier);
        $r = pieces_envoyer_au_cabinet($dossier, $ref, $nom, ($spam ? '[SPAM ?] ' : '') . "[SITE] Consultation écrite — pièces — $nom ($ref)",
            ($spam ? AVERTISSEMENT_SUSPECT : '') . $corps, email_valide($dem['email']) ? $dem['email'] : null, $jamais ? null : $aEnvoyer);
        $points[] = "PIÈCES — consultation $ref : " . count($r['jointes']) . ' jointe(s) par courriel, ' . count($r['relayees']) . ' classée(s) dans SharePoint, '
                  . count($r['restantes']) . ' restée(s) sur le serveur';
    }
    if (is_resource($verrouDemande)) { fclose($verrouDemande); }
    return $points;
}
