# BeautyDrops

Catalogo vetrina (non e-commerce) per lo shop BeautyDrops. Backend PHP 8 +
PostgreSQL, deploy come container Docker su [Koyeb](https://www.koyeb.com/)
con deploy automatico ad ogni push su `main`.

## Stack

- PHP 8.3 + Apache (immagine `php:8.3-apache`)
- PostgreSQL (PDO `pdo_pgsql`)
- JavaScript vanilla, CSS puro, AOS.js via CDN per lo scroll-reveal

## Deploy su Koyeb

### 1. Crea il database PostgreSQL

Su Koyeb: **Database Service → PostgreSQL** (oppure usa un Postgres esterno,
es. Neon/Supabase). Al termine, apri il servizio database e copia il
**connection string** (`DATABASE_URL`), del tipo:

```
postgresql://utente:password@host:5432/nome_database
```

### 2. Crea il Web Service dalla repository GitHub

1. **Koyeb → Create Service → GitHub**, seleziona questa repository.
2. Branch: **`main`**.
3. Builder: **Dockerfile** (Koyeb rileva automaticamente il `Dockerfile` nella
   root del progetto).
4. Porta: il container espone la **porta 80** (Apache) — imposta `80` come
   porta del servizio in Koyeb, protocollo HTTP.
5. Variabili d'ambiente (Environment secrets/variables):
   - `DATABASE_URL` → il connection string copiato al punto 1
   - `DB_SSLMODE` → `require` (default già usato se non impostata)
   - `ADMIN_EMAIL` → email del futuro account admin
   - `ADMIN_PASSWORD` → password del futuro account admin (solo per
     l'esecuzione una tantum dello script di creazione admin, vedi sotto —
     non resta salvata in chiaro da nessuna parte dopo l'esecuzione)
6. Deploy.

Ogni nuovo push sul branch `main` (compreso il primo) avvia automaticamente
un nuovo build e deploy dell'immagine Docker: non serve alcuna azione manuale
successiva su Koyeb.

### 3. Inizializza lo schema del database

Con un client `psql` (o l'editor SQL del provider Postgres), esegui una volta
il contenuto di [`schema.sql`](schema.sql) sul database creato al punto 1:

```bash
psql "$DATABASE_URL" -f schema.sql
```

Lo script è idempotente (usa `CREATE TABLE IF NOT EXISTS` / `CREATE INDEX IF
NOT EXISTS`): può essere rieseguito in sicurezza senza perdere dati già
presenti.

### 4. Crea l'account amministratore

Lo schema **non** crea più un admin di default. Dopo il primo deploy, esegui
una volta lo script `scripts/create-admin.php` con le stesse variabili
d'ambiente configurate su Koyeb (`DATABASE_URL`, `ADMIN_EMAIL`,
`ADMIN_PASSWORD`) — ad esempio da un one-off job/console Koyeb, oppure in
locale puntando allo stesso database:

```bash
DATABASE_URL="postgresql://..." ADMIN_EMAIL="admin@tuodominio.it" ADMIN_PASSWORD="una-password-robusta" \
  php scripts/create-admin.php
```

Lo script crea l'admin se non esiste, oppure aggiorna la password se
l'email esiste già (`ON CONFLICT (email) DO UPDATE`). Non stampa mai la
password, solo un messaggio di successo o un errore generico.

### 5. Verifica

1. Apri il dominio pubblico generato da Koyeb (**Koyeb → il servizio →
   Public domain**): la homepage del catalogo deve caricarsi correttamente.
2. Vai su `/admin/login.php` ed effettua l'accesso con le credenziali create
   al punto 4.

## Persistenza delle immagini caricate — limite importante

Koyeb esegue il servizio in un container **stateless**: il filesystem locale
non è garantito persistente tra un deploy e l'altro (un nuovo deploy può
ricreare il container da zero). Questo riguarda **solo** le immagini
caricate dal pannello admin (`admin/product-form.php`), salvate in
`assets/images/products/`:

- l'upload via form **continua a funzionare** normalmente all'interno dello
  stesso container in esecuzione;
- ma un nuovo deploy (ogni push su `main`) sovrascrive il filesystem del
  container con il contenuto della repository: le immagini caricate da
  admin **dopo** l'ultimo deploy andrebbero perse al deploy successivo.

Le immagini del **catalogo iniziale** (231 prodotti importati da
`data/catalog-products.json`) non sono invece a rischio: sono file versionati
nella repository sotto `assets/images/catalog/`, quindi vengono ricreate ad
ogni deploy insieme al codice. Verificato: tutti i 231 percorsi immagine nel
catalogo puntano a file effettivamente presenti nella repository (nessuna
immagine mancante).

Lo stesso limite vale per i PDF dei preventivi generati dal carrello,
salvati in `assets/orders/`.

**Soluzione attuale — da fare prima di ogni push su `main`**: lanciare

```sh
sh scripts/backup-live-uploads.sh
```

Lo script scarica dal sito live in `assets/images/uploads-backup/` le foto
caricate dall'admin che non sono ancora nel backup (esce con codice 1 se ne
ha salvate di nuove). Vanno committate insieme al resto: all'avvio del
container `scripts/restore-uploads.php` le ricopia in
`assets/images/products/` con lo stesso nome, così i percorsi salvati nel
database restano validi. Per non dimenticarlo si può installare l'hook
locale `.git/hooks/pre-push` che esegue lo script e blocca il push quando
trova foto nuove:

```sh
printf '#!/bin/sh\nexec sh "$(git rev-parse --show-toplevel)/scripts/backup-live-uploads.sh"\n' > .git/hooks/pre-push
chmod +x .git/hooks/pre-push
```

**Sviluppo successivo consigliato**: spostare gli upload (immagini prodotto
e PDF ordini) su un object storage esterno persistente — es. **Cloudinary**,
oppure S3/Backblaze B2/Koyeb volumes se disponibili — così da sopravvivere
ai redeploy. Non è stato implementato in questa fase (nessuna dipendenza
Cloudinary era già presente nel progetto).

## Sviluppo locale

Richiede PHP 8+ con estensione `pdo_pgsql` e un database PostgreSQL
raggiungibile (locale o remoto).

```bash
# Copia .env.example in .env e compila i valori, oppure esporta le variabili
# direttamente nella shell prima di avviare il server:
export DATABASE_URL="postgresql://utente:password@localhost:5432/beautydrops"

psql "$DATABASE_URL" -f schema.sql
ADMIN_EMAIL="admin@example.com" ADMIN_PASSWORD="cambia-questa-password" php scripts/create-admin.php

php -S localhost:8000 router.php
```

Assicurati che `assets/images/products/` e `assets/orders/` siano scrivibili
dal processo PHP locale.

## Aggiungere nuovi prodotti al catalogo live

Ogni file `data/product-additions/*.json` è un lotto di nuovi prodotti, con
le foto versionate sotto `assets/images/catalog/<brand>/`.
`scripts/seed-product-additions.php` gira all'avvio del container e applica
ogni lotto **una sola volta** (il nome del file viene registrato in
`data_migrations`): inserisce soltanto, non modifica né cancella prodotti
esistenti, quindi prezzi e modifiche fatte dall'admin non vengono toccati
dai deploy successivi. `price: null` mostra "Prezzo su richiesta" finché
l'admin non imposta un prezzo.

## Cambiare i prezzi di un brand intero

Un file in `data/price-changes/*.json`, per esempio
`{"brand": "Rhode", "increase": 1.00}`, aggiunge quella cifra al prezzo di
vendita di tutti i prodotti del brand (anche ai prezzi per variante) al primo
avvio dopo il deploy. Lo applica `scripts/seed-price-changes.php`, **una sola
volta** per file, partendo dai prezzi presenti nel database. Restano com'erano
i prodotti con prezzo su richiesta, i prezzi d'acquisto e i prezzi delle
offerte.

## Prezzi d'acquisto (solo admin)

La colonna `purchase_price` contiene il prezzo del fornitore alla MOQ più
bassa, come sui listini PDF, trattato nella stessa valuta del prezzo di
vendita (senza cambio). Nel pannello admin l'elenco prodotti mostra il costo
con la spedizione (`SHIPPING_COST`, 2,50 a pezzo, in `includes/functions.php`)
e il guadagno netto. Il valore si modifica dal form
prodotto, oppure in blocco da **Admin → Prodotti → Importa prezzi d'acquisto**
caricando un file JSON (elenco di `{id, purchase_price}`).

I prezzi d'acquisto **non vanno mai salvati nella repository**, che è
pubblica: restano solo nel database.

`"special_edition": true` su un prodotto del lotto gli assegna il bollino
dorato "Special Edition"; dopo l'import si attiva o si toglie dal pannello
admin con la checkbox «Mostra il bollino «Special Edition»».

`"new_arrival": true` su un prodotto del lotto lo inserisce (una sola volta)
nella sezione "Nuovi prodotti arrivati" della homepage. In seguito la
sezione si gestisce dal pannello admin, con la checkbox "Mostra in homepage
nella sezione «Nuovi prodotti arrivati»" del form prodotto.

## Rigenerare le descrizioni prodotto

`scripts/regenerate-descriptions.php` riscrive la colonna `description` di
**tutti** i prodotti nel formato breve (cos'è/a che serve/come si usa, con
elenco puntato delle varianti o composizione se è un set). Non gira
automaticamente ad ogni deploy — sovrascriverebbe anche descrizioni scritte
a mano dall'admin — va quindi eseguito manualmente quando serve:

```bash
php scripts/regenerate-descriptions.php
```

La stessa logica di generazione (`scripts/lib/description-generator.php`)
è usata anche da `scripts/enrich-descriptions.php`, che aggiorna invece
`data/catalog-products.json` (la fonte usata da un eventuale nuovo import a
catalogo vuoto): tenerli sincronizzati evita che un redeploy da zero
riporti indietro le vecchie descrizioni.

## Assistente virtuale (chat)

Sulle pagine pubbliche compare in basso a destra il pulsante "Hai domande?":
apre una chat che risponde su colori/varianti, prezzi, novità, offerte,
sconti quantità e su come si ordina. I prodotti citati nelle risposte
diventano card cliccabili verso la scheda prodotto; sulla scheda di un
prodotto l'assistente sa quale prodotto il cliente sta guardando ("che colori
ha?", "quanto costa?"). Come il resto del sito, la chat non dice se un
prodotto è disponibile o ordinabile: a chi lo chiede risponde che
disponibilità e tempi di consegna li conferma BeautyDrops con il preventivo.

Funziona **senza API esterne e senza chiavi**: le risposte le costruisce un
motore PHP locale (`includes/chatbot.php`) che legge il catalogo pubblico dal
database a ogni domanda. Riconosce brand (anche scritti male), tipi di
prodotto in italiano e inglese, famiglie di colore, fasce di prezzo ("sotto i
30 €"), novità e offerte; se una ricerca non trova nulla allarga i
filtri un passo alla volta. Non legge mai i prezzi d'acquisto. Non costa
nulla e risponde in pochi millisecondi; il limite è che capisce domande sul
catalogo, non conversazioni libere.

File: `chat.php` (endpoint JSON), `includes/chatbot.php` (motore),
`includes/chatbot-widget.php` (markup), `assets/js/chatbot.js`, stili in
fondo ad `assets/css/style.css`.

| Variabile | Default | A cosa serve |
|---|---|---|
| `CHATBOT_ENABLED` | attivo | `0` / `off` nasconde la chat |

Protezioni: token CSRF obbligatorio, massimo 120 domande l'ora per sessione,
domande lunghe al massimo 300 caratteri.

## Trova il tuo prodotto

`trova.php` fa da una a quattro domande (zona, che cosa, effetto, budget) e
propone i prodotti adatti. Come la chat funziona senza servizi esterni: le
regole stanno in `includes/finder.php`. Ogni risposta è un link, quindi va
anche senza JavaScript e il risultato si può condividere.

Zona, genere ed effetto si ricavano da tipo, nome e prima frase della
descrizione: un prodotto beauty aggiunto dal pannello entra da solo. Se non
compare o finisce nel posto sbagliato, di solito basta correggere il tipo di
prodotto nel form; i nomi che ingannano le regole sono elencati in
`FINDER_KNOWN`. Le domande mostrano solo risposte che portano ad almeno un
prodotto, e chi non ha un prezzo compare solo senza limite di spesa.

## Scadenza delle offerte

Nel form dell'offerta "Ultimo giorno dell'offerta" è facoltativo. Con una data
la homepage mostra quanto manca ("Ancora 3 giorni, fino al 24 dicembre") e a
mezzanotte, ora italiana, l'offerta sparisce da sola da sito, chat e
newsletter. Nel pannello resta segnata come "Scaduta": cambiando o togliendo
la data torna visibile.

Ogni lettura pubblica delle offerte deve usare la condizione `OFFER_ON_SQL`
di `includes/functions.php`, altrimenti le offerte scadute restano in vista.

## Anteprima dei link

Un link condiviso su WhatsApp, Instagram e simili mostra foto, nome e prezzo
del prodotto; le altre pagine mostrano il logo. I dati li scrive
`share_tags()` in `includes/functions.php`, le immagini 1200x630 le prepara
`email-image.php?share=1`. Serve l'indirizzo pubblico del sito: `SITE_URL`
oppure, su Railway, `RAILWAY_PUBLIC_DOMAIN` che c'è già. WhatsApp tiene in
memoria le anteprime: un link già condiviso può mostrare per un po' quella
vecchia.

## Statistiche

**Admin → Statistiche** mostra i prodotti più guardati e le ricerche rimaste
senza risultati negli ultimi 7, 30, 90 o 365 giorni. Si contano solo i numeri:
nel database c'è un totale per giorno (`product_views`, `missed_searches`),
mai chi ha guardato, il suo indirizzo o l'ora. Il titolare collegato e i
programmi automatici non si contano; le ricerche che sembrano una mail o un
numero di telefono si scartano. I totali più vecchi di 400 giorni si
cancellano da soli.

File: `includes/stats.php`, `conta.php` (riceve i conteggi da
`assets/js/main.js`), `admin/stats.php`.

## Newsletter

Chi visita il sito lascia la mail in homepage, sotto le categorie, o nel
footer di ogni pagina, e spunta il consenso al trattamento dei dati: è
iscritto subito, senza mail di conferma. Le mail partono **solo a mano** da
**Admin → Newsletter**: si cercano e si spuntano i prodotti (fino a 12) e le
offerte da mostrare, si guarda l'anteprima, si manda una prova a sé stessi e
poi a tutti. Modificare un prodotto o un'offerta non invia nulla.

### Collegare Brevo

Le mail le spedisce [Brevo](https://www.brevo.com/), che ha un piano gratuito
con un limite di invii al giorno.

1. Crea un account Brevo, aggiungi l'indirizzo da cui vuoi scrivere tra i
   mittenti e confermalo.
2. Crea una chiave API nella pagina "SMTP e API".
3. Su Brevo apri **Security → Authorized IPs** e spegni "Block unknown IP
   addresses": l'indirizzo IP di Railway può cambiare e verrebbe rifiutato.
4. Su Railway, nelle variabili del servizio, imposta le prime due voci della
   tabella. La chiave non va mai scritta nella repository, che è pubblica.
5. In **Admin → Newsletter** premi "Invia la prova" e controlla la mail
   ricevuta, compreso il link per disiscriversi.

| Variabile | Serve? | A cosa serve |
|---|---|---|
| `BREVO_API_KEY` | sì | Chiave API di Brevo |
| `NEWSLETTER_SENDER_EMAIL` | sì | Mittente confermato su Brevo |
| `NEWSLETTER_SENDER_NAME` | no | Nome del mittente, predefinito `BeautyDrops` |
| `SITE_URL` | no | Indirizzo pubblico del sito per i link nelle mail e le anteprime dei link; su Railway si usa da solo `RAILWAY_PUBLIC_DOMAIN` |
| `BREVO_LIST_ID` | no | Lista Brevo da usare; senza, il sito ne crea una. Deve contenere solo gli iscritti di questo sito |

Finché Brevo non è collegato le iscrizioni si raccolgono lo stesso: vengono
caricate su Brevo prima del primo invio.

### Disiscrizioni

Ci si disiscrive solo dal link in fondo a ogni mail, gestito da Brevo; sul
sito non c'è un'altra strada. Prima di ogni invio il sito toglie dal proprio
elenco chi si è disiscritto lì, e toglie da Brevo chi è stato rimosso dal
pannello; se non ci riesce, l'invio si ferma.
Se la lista su Brevo viene cancellata o svuotata per sbaglio, gli iscritti
restano sul sito e nel pannello compare "Ricrea la lista".

Se in "Mail inviate" un invio non risulta riuscito, guarda su Brevo se la
campagna è partita prima di riprovare. Nelle mail finiscono solo dati
pubblici: mai i prezzi d'acquisto. L'informativa è in `privacy.php`: il
contatto indicato lì deve essere una casella che qualcuno legge.

File: `includes/newsletter.php` (motore e testo delle mail),
`includes/newsletter-form.php` (modulo), `newsletter-subscribe.php`
(iscrizione), `newsletter.php` (pagina per chi non ha JavaScript),
`email-image.php` (foto per le mail e le anteprime dei link), `admin/newsletter.php` (pannello).

### Test

Usano un PostgreSQL locale chiamato `newsletter_test` e un finto Brevo: non
partono mail vere e il database del sito non viene toccato. Da PowerShell:

```powershell
docker run --detach --rm --name beautydrops-newsletter-test-db --publish 127.0.0.1:55439:5432 --env POSTGRES_DB=newsletter_test --env POSTGRES_USER=newsletter_test --env POSTGRES_PASSWORD=local-test-only postgres:16-alpine
$env:TEST_DATABASE_URL='postgresql://newsletter_test:local-test-only@127.0.0.1:55439/newsletter_test?sslmode=disable'
php scripts/tests/newsletter-integration.php
php scripts/tests/catalog-integration.php
docker stop beautydrops-newsletter-test-db
```

Il secondo controlla scadenza delle offerte, "Trova il tuo prodotto",
anteprime dei link e statistiche.

## Sicurezza

- `router.php` decide cosa è raggiungibile dal browser con il server PHP
  integrato (che ignora `.htaccess`): solo le pagine della radice, quelle di
  `admin/` e i file statici di `assets/`. `scripts/`, `includes/`, `data/`,
  i file nascosti, `schema.sql` e il `Dockerfile` rispondono 404. Gli script
  di `scripts/` girano comunque solo da riga di comando.
- I preventivi PDF non sono più file pubblici: si scaricano da
  `order-pdf.php` con il link personale mostrato nella pagina di conferma
  (o dal pannello admin).
- Login admin: dopo 5 tentativi falliti dallo stesso indirizzo (o 20 sullo
  stesso account) il login si blocca per 15 minuti. La sessione admin scade
  dopo 4 ore di inattività; "Esci" funziona solo dal pulsante del pannello.
- Preventivi: accettati solo dal carrello del sito, con limiti su righe,
  quantità e numero di invii (5 ogni 10 minuti per visitatore).
- I limiti di frequenza sono salvati nella tabella `rate_limit_events`
  (creata da `schema.sql` all'avvio), che contiene solo impronte anonime.
- Intestazioni di sicurezza su ogni pagina (CSP, X-Frame-Options, HSTS su
  HTTPS…), cookie di sessione `Secure` e `HttpOnly`, errori PHP non mostrati
  ai visitatori.

### Sviluppo locale con il router

```bash
php -S localhost:8000 router.php
```

Il container (`Dockerfile`) avvia il server allo stesso modo, con 4 worker
(`PHP_CLI_SERVER_WORKERS`).

## Configurazione del database (`includes/db.php`)

La connessione legge, in ordine di priorità:

1. `DATABASE_URL` (formato `postgresql://utente:password@host:porta/database`,
   con eventuale `?sslmode=...` in coda) — usata da Koyeb e dalla maggior
   parte dei provider Postgres gestiti;
2. in fallback, le variabili separate `DB_HOST`, `DB_PORT` (default `5432`),
   `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_SSLMODE` (default `require`).

Se nessuna delle due configurazioni è presente, l'app mostra un errore
generico (nessuna password o dettaglio di connessione viene mai esposto a
schermo o loggato lato client).

## Export statico

Nella storia della repository era presente uno script
`scripts/export-static.php` (per un export statico su Netlify) ed una
directory `dist/`: entrambi sono già stati rimossi in un commit precedente a
questa migrazione ("Remove static Netlify export") e non sono quindi presenti
nel branch corrente. Su Koyeb il progetto va servito **dinamico** (PHP +
Postgres) tramite il `Dockerfile` di questo repository, non come export
statico.

## Note sulla migrazione da MySQL a PostgreSQL

- `includes/db.php`: PDO ora usa il driver `pgsql` invece di `mysql`, con
  parsing di `DATABASE_URL` via `parse_url()`/`urldecode()` e fallback alle
  variabili separate. Rimossa l'opzione `PDO::ATTR_EMULATE_PREPARES => false`
  (non necessaria/rilevante con `pgsql`, che usa prepared statement nativi).
- `schema.sql`: sintassi convertita a PostgreSQL (`GENERATED BY DEFAULT AS
  IDENTITY`, `CHECK` al posto di `ENUM`, `JSONB`, `BOOLEAN`, `NUMERIC`,
  trigger `set_products_updated_at()` al posto di `ON UPDATE
  CURRENT_TIMESTAMP`). Rimosso l'admin di default: va creato con
  `scripts/create-admin.php`.
- Query applicative aggiornate: `ORDER BY RAND()` → `ORDER BY RANDOM()`
  (`product.php`), `active = 1` → `active = TRUE` (`index.php`,
  `includes/functions.php`), `PDO::lastInsertId()` → `INSERT ... RETURNING
  id` + `fetchColumn()` (`admin/offer-form.php`, `order-submit.php` — il
  driver `pgsql` non garantisce `lastInsertId()` senza indicare
  esplicitamente la sequence).
- Tutte le altre query erano già scritte con prepared statement compatibili
  con PostgreSQL (nessuna concatenazione di input utente nelle query).
