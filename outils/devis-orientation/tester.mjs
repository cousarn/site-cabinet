// Fait passer les cas de contrôle de l'arbre (cas.json) à orienter() (src/scripts/devis-orientation.ts).
// Usage : node --experimental-strip-types outils/devis-orientation/tester.mjs  (code de sortie 1 au moindre écart)
import { readFileSync } from 'node:fs';
import { orienter } from '../../src/scripts/devis-orientation.ts';
const cas = JSON.parse(readFileSync(new URL('./cas.json', import.meta.url), 'utf8'));
let ecarts = 0;
for (const c of [...cas.controle, ...cas.complementaires]) {
  const o = orienter(c.reponses);
  const ok = o.sortie === c.attendu;
  if (!ok) ecarts++;
  console.log(`${ok ? 'OK ' : 'ÉCART'} ${String(c.n).padEnd(3)} ${o.sortie.padEnd(21)} règle ${String(o.regle).padStart(2)}  ${c.situation}${ok ? '' : `  (attendu ${c.attendu})`}`);
  // Variantes de texte retenues (même ordre qu'en PHP) : la sortie de diff entre les deux testeurs doit se limiter à la dernière ligne.
  console.log(`      variantes : ${Object.entries(o.conditions).filter(([, v]) => (Array.isArray(v) ? v.length > 0 : v)).map(([k, v]) => (Array.isArray(v) ? `${k}=${v.join(',')}` : k)).join(' ') || '—'}`);
}
console.log(ecarts ? `${ecarts} écart(s)` : 'Tous les cas passent (TS).');
process.exit(ecarts ? 1 : 0);
