import fs from 'node:fs';
import path from 'node:path';
import AdmZip from 'adm-zip';
import { GENERATOR_ROOT, PATHS, ensureDir } from '../utils/paths.js';
import { escapeHtml as e } from '../utils/format.js';

/** Archivio con tutte le storie presenti nel manifest. */
export function writeArchive(manifest) {
  const zip = new AdmZip();
  let count = 0;
  for (const story of manifest.stories) {
    if (!story.file) continue;
    zip.addLocalFile(path.join(GENERATOR_ROOT, story.file), story.kind === 'offer' ? 'offerte' : 'marchi');
    count += 1;
  }
  fs.rmSync(PATHS.outputZip, { force: true });
  if (count > 0) zip.writeZip(PATHS.outputZip);
}

function storyCard(story) {
  const failures = story.checks.filter((check) => !check.pass);
  const status = story.passed ? '<span class="ok">Controlli superati</span>' : '<span class="ko">Controlli non superati</span>';
  const products = story.products
    .map((p) => `<li><span>${e(p.brand)} — ${e(p.display_name)}${p.is_substitute ? ' <em>(sostituto)</em>' : ''}</span><b>${e(p.price_label)}</b></li>`)
    .join('');
  const offerPrice = story.kind === 'offer'
    ? `<p class="offer-price">${story.original_total_label ? `<s>${e(story.original_total_label)}</s> ` : ''}<b>${e(story.offer_price_label)}</b>${story.discount_percent ? ` <span>-${story.discount_percent}%</span>` : ''}</p>`
    : '';
  const issues = [
    ...failures.map((f) => `<li class="ko">${e(f.name)}${f.detail ? `: ${e(f.detail)}` : ''}</li>`),
    ...(story.warnings ?? []).map((w) => `<li class="warn">${e(w)}</li>`),
  ].join('');
  const image = story.file ? `../${story.file}` : null;

  return `<article class="card" data-kind="${story.kind}">
    ${image ? `<a class="thumb" href="${image}" target="_blank" rel="noopener"><img src="${image}" alt="${e(story.campaign)}" loading="lazy"></a>` : '<div class="thumb empty">Non generata</div>'}
    <div class="info">
      <h3>${e(story.campaign)}</h3>
      ${status}
      ${offerPrice}
      <ul class="products">${products}</ul>
      ${issues ? `<ul class="issues">${issues}</ul>` : ''}
      ${image ? `<div class="actions"><a href="${image}" target="_blank" rel="noopener">Apri PNG</a><a href="${image}" download>Scarica PNG</a></div>` : ''}
    </div>
  </article>`;
}

function section(title, stories, empty) {
  return `<section><h2>${e(title)} <small>${stories.length}</small></h2>${stories.length ? `<div class="grid">${stories.map(storyCard).join('')}</div>` : `<p class="empty-note">${e(empty)}</p>`}</section>`;
}

export function writePreview(manifest) {
  ensureDir(PATHS.previews);
  const offers = manifest.stories.filter((s) => s.kind === 'offer');
  const brands = manifest.stories.filter((s) => s.kind === 'brand');
  const hasZip = manifest.stories.some((s) => s.file);
  const generated = new Date(manifest.generated_at).toLocaleString('it-IT');

  const notes = manifest.data_source.notes.map((n) => `<li>${e(n)}</li>`).join('');
  const excludedOffers = manifest.offers_excluded.map((x) => `<li>${e(x.name)}: ${e(x.reason)}</li>`).join('');
  const excludedBrands = manifest.brand_exclusions.map((x) => `<li>${e(x.campaign)} — ${e(x.wanted)}: ${e(x.reason)}</li>`).join('');
  const excluded = excludedOffers || excludedBrands ? `<div class="panel"><h2>Esclusi</h2><ul>${excludedOffers}${excludedBrands}</ul></div>` : '';

  const offersEmpty = manifest.offers_status === 'verificate'
    ? 'Nessuna offerta attiva nel database.'
    : 'Offerte non verificabili: esistono solo nel database, che non è raggiungibile da questo ambiente. Imposta DATABASE_URL e rilancia npm run generate:all.';

  const html = `<!doctype html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Beauty Drops · Storie Instagram</title>
<style>
:root{--bg:#fbf6f2;--card:#fff;--ink:#35262b;--soft:#7a6a6e;--gold:#a9873f;--line:#eaddd6;--ok:#2f7d55;--ko:#b3263f;--warn:#99660a}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,'Segoe UI',sans-serif}
header{padding:28px 24px 8px;max-width:1280px;margin:auto;display:flex;gap:18px;justify-content:space-between;align-items:flex-end;flex-wrap:wrap}
h1{font:600 30px/1.15 Georgia,serif;margin:0}header p{margin:4px 0 0;color:var(--soft)}
.zip{background:var(--ink);color:#fff;text-decoration:none;padding:12px 20px;border-radius:999px;font-weight:600}
main{max-width:1280px;margin:auto;padding:8px 24px 48px}
.panel{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px 20px;margin:14px 0}
.panel h2{font-size:15px;margin:0 0 6px}.panel ul{margin:0;padding-left:18px}.panel.alert{border-color:#e7b7bf;background:#fff4f6}
section h2{font:600 22px Georgia,serif;margin:28px 0 12px}section h2 small{color:var(--soft);font:14px system-ui}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:18px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden;display:flex;flex-direction:column}
.thumb{display:block;aspect-ratio:9/16;background:#efe6df}.thumb img{width:100%;height:100%;display:block;object-fit:cover}.thumb.empty{display:grid;place-items:center;color:var(--soft)}
.info{padding:14px 16px 16px}.info h3{margin:0 0 4px;font:600 17px/1.25 Georgia,serif}
.ok{color:var(--ok);font-size:13px;font-weight:600}.ko{color:var(--ko);font-size:13px;font-weight:600}
.products,.issues{list-style:none;margin:10px 0 0;padding:0;font-size:14px}.products li{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-top:1px solid var(--line)}
.products b{white-space:nowrap}.issues li{padding:3px 0;font-size:13px}.warn{color:var(--warn)}
.offer-price{margin:6px 0 0}.offer-price s{color:var(--soft)}
.actions{display:flex;gap:8px;margin-top:12px}.actions a{flex:1;text-align:center;border:1px solid var(--ink);border-radius:999px;padding:8px 0;color:var(--ink);text-decoration:none;font-weight:600;font-size:14px}
.empty-note{background:var(--card);border:1px dashed var(--line);border-radius:12px;padding:16px 18px;color:var(--soft)}
</style></head>
<body>
<header>
  <div><h1>Beauty Drops · Storie Instagram</h1><p>Strumento interno · generato il ${e(generated)}</p></div>
  ${hasZip ? '<a class="zip" href="../output/beautydrops-stories.zip" download>Scarica tutte (ZIP)</a>' : ''}
</header>
<main>
  <div class="panel ${manifest.offers_status === 'verificate' ? '' : 'alert'}"><h2>Sorgente dati: ${e(manifest.data_source.type)}</h2><ul>${notes}</ul></div>
  ${excluded}
  ${section('Offerte', offers, offersEmpty)}
  ${section('Marchi', brands, 'Nessuna storia di marchio generata.')}
</main>
</body></html>
`;
  fs.writeFileSync(path.join(PATHS.previews, 'index.html'), html);
}
