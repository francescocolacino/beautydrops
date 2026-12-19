<?php
/**
 * Pulsante e pannello dell'assistente virtuale, incluso da footer.php solo
 * se chatbot_is_enabled(). Il comportamento è in assets/js/chatbot.js.
 *
 * Variabile facoltativa: $chatbotProductId, impostata da product.php per
 * far sapere al bot quale prodotto sta guardando il cliente.
 */
$chatbotProductId = isset($chatbotProductId) ? (int) $chatbotProductId : 0;
$chatbotSuggestions = $chatbotProductId > 0
    ? ['Che colori ha?', 'È disponibile subito?', 'Cosa ci abbino?', 'Come si ordina?']
    : ['Cosa è disponibile subito?', 'Ci sono offerte?', 'Consigliami un blush', 'Come si ordina?'];
?>
<div
  class="chatbot"
  id="chatbot"
  data-endpoint="<?= h(url('chat.php')) ?>"
  data-csrf="<?= h(csrf_token()) ?>"
  data-product-id="<?= $chatbotProductId ?>"
>
  <button type="button" class="chatbot-launcher" data-chatbot-launcher aria-expanded="false" aria-controls="chatbotPanel">
    <svg class="chatbot-launcher-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M20 11.5a7.5 7.5 0 0 1-11.2 6.5L4 19.5l1.4-4.2A7.5 7.5 0 1 1 20 11.5Z" stroke-linejoin="round"/><path d="M12.2 7.6l.7 1.9 1.9.7-1.9.7-.7 1.9-.7-1.9-1.9-.7 1.9-.7.7-1.9Z" fill="currentColor" stroke="none"/></svg>
    <svg class="chatbot-launcher-close" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" stroke-linecap="round"/></svg>
    <span class="chatbot-launcher-label">Hai domande?</span>
    <span class="visually-hidden">Apri l'assistente BeautyDrops</span>
  </button>

  <section class="chatbot-panel" id="chatbotPanel" data-chatbot-panel role="dialog" aria-modal="false" aria-labelledby="chatbotTitle" hidden>
    <header class="chatbot-header">
      <span class="chatbot-avatar" aria-hidden="true">B</span>
      <div class="chatbot-heading">
        <h2 id="chatbotTitle">Assistente BeautyDrops</h2>
        <p>Colori, disponibilità, prezzi e offerte</p>
      </div>
      <button type="button" class="chatbot-icon-btn" data-chatbot-reset title="Nuova conversazione" aria-label="Nuova conversazione">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.4-5.7" stroke-linecap="round"/><path d="M4 4v4.5h4.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </button>
      <button type="button" class="chatbot-icon-btn" data-chatbot-close aria-label="Chiudi l'assistente">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" stroke-linecap="round"/></svg>
      </button>
    </header>

    <div class="chatbot-messages" data-chatbot-messages>
      <template data-chatbot-welcome>
        <p>Ciao! Sono l'assistente di BeautyDrops.</p>
        <p>Chiedimi quali colori ha un prodotto, cosa è disponibile subito, i prezzi o un consiglio: ti rispondo in base al catalogo.</p>
      </template>
    </div>

    <div class="chatbot-suggestions" data-chatbot-suggestions>
      <?php foreach ($chatbotSuggestions as $suggestion): ?>
        <button type="button" class="chatbot-suggestion"><?= h($suggestion) ?></button>
      <?php endforeach; ?>
    </div>

    <form class="chatbot-form" data-chatbot-form>
      <label for="chatbotInput" class="visually-hidden">La tua domanda</label>
      <textarea id="chatbotInput" data-chatbot-input rows="1" maxlength="<?= CHATBOT_MAX_USER_CHARS ?>" placeholder="Scrivi una domanda…" enterkeyhint="send" autocomplete="off"></textarea>
      <button type="submit" class="chatbot-send" data-chatbot-send aria-label="Invia">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 19V5M6 11l6-6 6 6" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </button>
    </form>
    <p class="chatbot-disclaimer">Risposte automatiche basate sul catalogo: verifica sempre nella scheda del prodotto.</p>
    <div class="visually-hidden" aria-live="polite" data-chatbot-announcer></div>
  </section>
</div>
<script src="<?= url('assets/js/chatbot.js') ?>" defer></script>
