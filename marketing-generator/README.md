# Beauty Drops — Generatore di Instagram Stories

Strumento interno che crea le storie (PNG 1080 × 1920) dai dati e dalle foto
originali dello shop. È separato dal sito: non viene incluso nel funzionamento
del negozio e non scrive mai nel database.

## Comandi

Da eseguire dentro `marketing-generator/`:

```sh
npm install              # solo la prima volta
npm run generate:offers  # una storia per ogni offerta attiva
npm run generate:brands  # le quattro storie di marca
npm run generate:all     # rigenera tutta la campagna
npm run preview          # apre l'anteprima su http://localhost:4177/
```

Per il rendering serve un browser: Chrome o Edge già installati vanno bene.

## Da dove arrivano i dati

In ordine di priorità:

1. **Database dello shop**, in sola lettura, tramite `src/catalog/export-db.php`
   e la stessa connessione del sito (`includes/db.php`). Serve la variabile
   `DATABASE_URL`, oppure `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASS`. Su
   Railway va usato l'URL **pubblico** del database (quello interno
   `*.railway.internal` non è raggiungibile dal PC). In PowerShell:

   ```powershell
   $env:DATABASE_URL = "<connection string pubblica>"
   npm run generate:all
   ```

2. **Export locali** se il database non è raggiungibile:
   `data/backups/live-catalog-2026-10-19.json`, `data/product-additions/*` e
   `data/photo-updates/*`.

   Limiti di questa modalità, indicati anche nell'anteprima: **le offerte
   esistono solo nel database**, quindi non vengono generate; i prezzi possono
   non includere modifiche fatte dall'admin dopo quelle date; le giacenze non
   sono disponibili.

Ogni esecuzione scrive i dati usati in `catalog-snapshot.json`. Non contiene
mai prezzi d'acquisto, ordini o account: l'esportazione elenca le colonne una
per una e non legge quelle tabelle.

## Regole applicate

- **Offerte**: stesse regole della homepage. Solo quelle attive; sconto
  calcolato come `calculate_offer_savings()`. Prezzo barrato e percentuale
  compaiono solo se il totale originale è davvero più alto. Nei pacchetti il
  barrato è dichiarato come prezzo dei prodotti comprati separatamente.
- **Esclusioni**: offerte disattivate, senza prodotti, con foto mancanti, con
  prodotti esauriti o di marchi non ordinabili (`UNAVAILABLE_BRANDS` nel sito).
  Finiscono nel manifest e nell'anteprima con il motivo.
- **Storie di marca**: prodotti e foto in `src/catalog/brand-campaigns.js`. Se
  un prodotto manca, ha il prezzo vuoto o è esaurito, subentra il primo
  sostituto disponibile dello stesso marchio.
- **Foto**: sempre i file originali del catalogo. Lo scontorno genera solo una
  maschera di trasparenza, i pixel del prodotto restano quelli della foto.
  Nessuna immagine viene generata con l'IA. Le foto lifestyle non scontornabili
  sono inserite intere in una cornice.

## Controllo qualità automatico

Ogni storia viene misurata nel browser e sul PNG esportato: dimensioni e
integrità, foto originali (impronta SHA-256), logo, proporzioni, testi tagliati,
area sicura (250 px sopra, 320 px sotto), dimensione minima dei testi, contrasto
reale sullo sfondo, prezzi non sovrapposti ai prodotti, prezzi confrontati con
la sorgente. L'esito è in `manifest.json` e nell'anteprima; se un controllo non
passa, il comando termina con errore.

Lo scontorno automatico di foto nuove va comunque guardato a occhio: l'anteprima
lo segnala sulle storie interessate.

## Struttura

```text
src/catalog/     lettura dati, regole offerte, selezione prodotti
src/templates/   layout HTML/CSS delle storie e sfondi
src/rendering/   scontorno, rendering Playwright, QA, anteprima e ZIP
assets/processed/ cache degli scontorni (rigenerabile, fuori da Git)
assets/backgrounds/ texture generate
output/          PNG finali e ZIP
previews/        pagina di anteprima
manifest.json    prodotti, prezzi, foto e controlli di ogni storia
```

## Prova dei layout offerte

Per controllare il template senza dati reali:

```sh
node src/cli.js offers --fixture percorso/prova.json --out cartella-di-prova
```

Il file contiene `products` e `offers` nel formato di `catalog-snapshot.json`.
Con `--fixture` non vengono toccati `output/`, `manifest.json` e lo snapshot.
