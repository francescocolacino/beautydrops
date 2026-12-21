<?php
require_once __DIR__ . '/includes/functions.php';
$pageTitle = 'Privacy della newsletter · BeautyDrops';
$contactLink = '<a href="mailto:' . h(SHOP_CONTACT_EMAIL) . '">' . h(SHOP_CONTACT_EMAIL) . '</a>';
require __DIR__ . '/includes/header.php';
?>
<article class="container legal-page">
  <h1>Privacy della newsletter</h1>
  <p class="legal-lead">Usiamo la tua email solo per mandarti offerte e nuovi arrivi di BeautyDrops. Puoi disiscriverti quando vuoi, dal link in fondo a ogni mail.</p>

  <h2>Chi tratta i tuoi dati</h2>
  <p>Il titolare del trattamento è BeautyDrops. Per qualsiasi richiesta scrivi a <?= $contactLink ?>.</p>

  <h2>Quali dati conserviamo</h2>
  <ul>
    <li>il tuo indirizzo email;</li>
    <li>la data dell'iscrizione e quella della conferma;</li>
    <li>il punto del sito da cui arriva l'iscrizione e la versione del testo che hai accettato.</li>
  </ul>
  <p>Per bloccare gli abusi del modulo contiamo i tentativi recenti con un codice ricavato dall'indirizzo di rete e dall'email. I conteggi vengono cancellati periodicamente.</p>

  <h2>Perché possiamo scriverti</h2>
  <p>Perché ci hai dato il consenso: lo dai quando ti iscrivi e lo confermi dal link che ricevi per mail. Senza conferma non ti mandiamo offerte. L'iscrizione è facoltativa e non serve per guardare il catalogo o chiedere un preventivo.</p>

  <h2>Chi altro li vede</h2>
  <p>Le mail partono con Brevo, un servizio di invio che tratta gli indirizzi per nostro conto. Non vendiamo né cediamo il tuo indirizzo ad altri.</p>

  <h2>Per quanto tempo</h2>
  <p>Finché l'iscrizione resta attiva. Se ti disiscrivi togliamo il tuo indirizzo dal nostro elenco; Brevo può tenerlo tra quelli a cui non scrivere più. Se non confermi l'iscrizione, la richiesta scade dopo 30 giorni.</p>

  <h2>I tuoi diritti</h2>
  <p>Puoi chiederci di vedere, correggere, trasferire o cancellare i tuoi dati, e puoi ritirare il consenso in ogni momento: scrivi a <?= $contactLink ?>. Se pensi che i tuoi dati non siano trattati correttamente puoi rivolgerti al <a href="https://www.garanteprivacy.it" rel="noopener">Garante per la protezione dei dati personali</a>.</p>
</article>
<?php require __DIR__ . '/includes/footer.php'; ?>
