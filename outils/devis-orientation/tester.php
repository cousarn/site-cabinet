<?php
// Fait passer les cas de contrôle de l'arbre (cas.json) à orientation_devis() (public/api/_devis-orientation.php).
// Usage : php outils/devis-orientation/tester.php  (code de sortie 1 au moindre écart)
declare(strict_types=1);
require __DIR__ . '/../../public/api/_devis-orientation.php';
$cas = json_decode((string)file_get_contents(__DIR__ . '/cas.json'), true, 32, JSON_THROW_ON_ERROR);
$ecarts = 0;
foreach (array_merge($cas['controle'], $cas['complementaires']) as $c) {
    $o = orientation_devis($c['reponses']);
    $ok = $o['sortie'] === $c['attendu'];
    if (!$ok) $ecarts++;
    printf("%s %-3s %-21s règle %2d  %s%s\n", $ok ? 'OK ' : 'ÉCART', $c['n'], $o['sortie'], $o['regle'], $c['situation'], $ok ? '' : "  (attendu {$c['attendu']})");
    // Variantes de texte retenues (même ordre qu'en TS) : la sortie de diff entre les deux testeurs doit se limiter à la dernière ligne.
    $v = [];
    foreach ($o['conditions'] as $k => $x) { if (is_array($x) ? $x !== [] : $x) $v[] = is_array($x) ? "$k=" . implode(',', $x) : $k; }
    echo '      variantes : ' . ($v ? implode(' ', $v) : '—') . "\n";
}
echo $ecarts ? "$ecarts écart(s)\n" : "Tous les cas passent (PHP).\n";
exit($ecarts ? 1 : 0);
