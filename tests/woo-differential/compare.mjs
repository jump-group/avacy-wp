// Confronto del banco differenziale: per ogni negozio e scenario, righe della 1.5.2 contro righe della versione nuova.
// Garanzia: se la 1.5.2 registrava, la nuova registra almeno una riga, salvo le eccezioni dichiarate nello scenario.
// Uso: node compare.mjs <cartella con risultati-<wc>-old.json e risultati-<wc>-new.json>. Esce con 1 se qualcosa non regge.
import fs from 'fs';
import path from 'path';

const dir = process.argv[2] ?? 'out';
const files = fs.readdirSync(dir).filter((f) => /^risultati-.+-(old|new)\.json$/.test(f));
const shops = [...new Set(files.map((f) => f.replace(/^risultati-(.+)-(old|new)\.json$/, '$1')))].sort();
const problems = [];
const lines = ['# Banco differenziale: 1.5.2 contro versione nuova', ''];

const voices = (v) => (Array.isArray(v) ? v.join(', ') : v === '[]' ? '(nessuna)' : String(v ?? '—'));
const short = (rows) => rows.map((r) => `${r.kind}: ${voices(r.consent_features)}`).join('<br>') || '—';

for (const wc of shops) {
  const read = (v) => {
    const f = path.join(dir, `risultati-${wc}-${v}.json`);
    return fs.existsSync(f) ? JSON.parse(fs.readFileSync(f, 'utf8')).results : null;
  };
  const oldR = read('old');
  const newR = read('new');
  if (!oldR || !newR) {
    problems.push(`${wc}: manca il giro ${!oldR ? 'old' : 'new'}`);
    continue;
  }
  lines.push(`## WooCommerce ${wc}`, '', '| Scenario | canale (nuova) | 1.5.2 righe | nuova righe (attese) | garanzia | 1.5.2 voci | nuova voci |', '|---|---|---|---|---|---|---|');
  const ids = [...new Set([...oldR, ...newR].map((r) => r.id))];
  if (!ids.length) problems.push(`${wc}: nessuno scenario eseguito`);
  for (const id of ids) {
    const o = oldR.find((r) => r.id === id);
    const nw = newR.find((r) => r.id === id);
    if (o?.failed || nw?.failed) {
      problems.push(`${wc} ${id}: scenario fallito in ${[o?.failed && '1.5.2', nw?.failed && 'nuova'].filter(Boolean).join(' e ')}: ${(nw?.error || o?.error || '').split('\n')[0]}`);
      lines.push(`| ${id} ${(nw ?? o).title} | | ${o?.failed ? 'fallito' : o ? o.rows.length : 'non eseguito'} | ${nw?.failed ? 'fallito' : nw ? nw.rows.length : 'non eseguito'} | [NV] scenario fallito | | |`);
      continue;
    }
    if (!o || !nw) {
      problems.push(`${wc} ${id}: scenario non eseguito in ${!o ? '1.5.2' : 'nuova'}`);
      lines.push(`| ${id} | | ${o ? o.rows.length : 'non eseguito'} | ${nw ? nw.rows.length : 'non eseguito'} | [NV] | | |`);
      continue;
    }
    const on = o.rows.length;
    const nn = nw.rows.length;
    let verdict = '✔';
    if (on > 0 && nn === 0) {
      verdict = nw.exception ? `eccezione: ${nw.exception}` : '✘ PERSO';
      if (!nw.exception) problems.push(`${wc} ${id}: la 1.5.2 registrava (${on}), la nuova no`);
    } else if (on === 0 && nn === 0) {
      verdict = 'nessuna in entrambe';
    }
    if (nn !== nw.expectNew) {
      problems.push(`${wc} ${id}: righe della nuova ${nn}, attese ${nw.expectNew}`);
      verdict += ` ✘ attese ${nw.expectNew}`;
    }
    // contenuto della versione nuova
    const clickUuids = nw.rows.filter((r) => r.kind === 'clic').map((r) => r.uuid);
    // le righe della 1.5.2 negli scenari «in volo» non sono della versione nuova
    for (const r of nw.rows.filter((x) => x.kind !== '1.5.x')) {
      const bad = [];
      if (!r.uuid) bad.push('senza uuid');
      if (r.html_has_personal) bad.push('dati personali nella prova');
      if (r.kind === 'riserva') {
        if (r.features_shown !== null) bad.push('voci mostrate nella riserva');
        if (Array.isArray(r.consent_features) && r.consent_features.includes('terms_and_conditions')) bad.push('Termini nella riserva');
        if (r.optin !== 'accepted') bad.push('rifiuto nella riserva');
        // senza voci solo dove lo scenario lo prevede (privacy e cookie su una casella, nessuna spunta nota)
        const empty = r.consent_features === '[]' || (Array.isArray(r.consent_features) && r.consent_features.length === 0);
        if (empty && !nw.emptyFallback) bad.push('riserva senza voci inattesa');
        if (!empty && nw.emptyFallback) bad.push('attesa una riga senza voci');
        // data di creazione dell'ordine nella prova, uguale a quella dell'ordine
        const created = r.html_attrs.find((a) => a.startsWith('data-avacy-order-created='));
        const want = nw.orders?.[0]?.created_gmt;
        if (!created) bad.push('data di creazione dell\'ordine assente nella prova');
        else if (want && created !== `data-avacy-order-created="${want}"`) bad.push(`data di creazione diversa (${created}, ordine ${want})`);
        if (clickUuids.includes(r.uuid)) bad.push('uuid della riserva uguale a quello del clic');
        if (!r.html_attrs.some((a) => a.startsWith('data-avacy-plugin='))) bad.push('versione assente nella prova');
      }
      if (r.kind === 'clic' && !r.html_attrs.some((a) => a.startsWith('data-avacy-plugin='))) bad.push('versione assente nella prova del clic');
      if (bad.length) problems.push(`${wc} ${id}: ${bad.join(', ')}`);
    }
    // esclusioni intermedie: la pagina vista dal personale e quella del pagamento fallito non registrano
    for (const k of ['rowsAfterStaff', 'rowsAtFailedPage']) {
      if (k in nw && nw[k] !== 0) problems.push(`${wc} ${id}: ${k} = ${nw[k]} (atteso 0)`);
    }
    // voci: quelle accettate dalla 1.5.2 restano, salvo i Termini (mai in riserva) e le eccezioni dichiarate
    const acc = (rows) => new Set(rows.flatMap((r) => (Array.isArray(r.consent_features) ? r.consent_features : [])));
    if (!nw.exception && on > 0 && nn > 0) {
      const lost = [...acc(o.rows)].filter((v) => v !== 'terms_and_conditions' && !acc(nw.rows).has(v));
      if (lost.length) problems.push(`${wc} ${id}: voci accettate dalla 1.5.2 e perse: ${lost.join(', ')}`);
    }
    if ((nw.phpErrors ?? []).length) problems.push(`${wc} ${id}: avvisi PHP ${JSON.stringify(nw.phpErrors).slice(0, 200)}`);
    const via = (nw.orders ?? []).map((x) => (x.created_via === '' ? '(vuoto)' : x.created_via)).join(', ');
    lines.push(`| ${id} ${nw.title} | ${via} | ${on} | ${nn} (${nw.expectNew}) | ${verdict} | ${short(o.rows)} | ${short(nw.rows)} |`);
  }
  lines.push('');
}

lines.push('## Esito', '', problems.length ? problems.map((p) => `- ✘ ${p}`).join('\n') : '- ✔ garanzia rispettata in tutti gli scenari eseguiti; nessun doppione inatteso', '');
fs.writeFileSync(path.join(dir, 'tabella.md'), lines.join('\n'));
console.log(lines.join('\n'));
process.exit(problems.length ? 1 : 0);
