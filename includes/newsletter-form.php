<?php
/**
 * Modulo "lascia la tua mail", uguale in home, nel footer e su newsletter.php.
 * Prima di includerlo si imposta $newsletterSource ('home' o 'footer') e, se
 * sta su un fondo scuro, $newsletterDark = true. Funziona anche senza
 * JavaScript: in quel caso la risposta arriva su newsletter.php.
 *
 * Il consenso è nel testo sotto il campo (chi preme "Iscriviti" lo accetta) e
 * diventa valido solo dopo il clic sulla mail di conferma.
 */
$newsletterFormSource = ($newsletterSource ?? '') === 'footer' ? 'footer' : 'home';
$newsletterFormId = 'newsletter-' . $newsletterFormSource;
$newsletterOnDark = !empty($newsletterDark);
?>
<div class="newsletter-signup<?= $newsletterOnDark ? ' newsletter-signup-dark' : '' ?>" data-newsletter>
  <form action="<?= h(url('newsletter-subscribe.php')) ?>" method="post" data-newsletter-form>
    <?= csrf_field() ?>
    <input type="hidden" name="source" value="<?= h($newsletterFormSource) ?>">
    <input type="hidden" name="consent" value="1">
    <label class="visually-hidden" for="<?= h($newsletterFormId) ?>-email">La tua email</label>
    <div class="newsletter-field">
      <input type="email" name="email" id="<?= h($newsletterFormId) ?>-email" placeholder="La tua email" autocomplete="email" inputmode="email" autocapitalize="none" spellcheck="false" maxlength="254" required aria-describedby="<?= h($newsletterFormId) ?>-error <?= h($newsletterFormId) ?>-terms">
      <button class="btn <?= $newsletterOnDark ? 'newsletter-submit-light' : 'btn-lilac' ?>" type="submit">Iscriviti</button>
    </div>
    <div class="newsletter-trap" aria-hidden="true">
      <label for="<?= h($newsletterFormId) ?>-website">Lascia vuoto questo campo</label>
      <input type="text" name="website" id="<?= h($newsletterFormId) ?>-website" tabindex="-1" autocomplete="off">
    </div>
    <p class="newsletter-error" id="<?= h($newsletterFormId) ?>-error" role="alert" data-newsletter-error></p>
    <p class="newsletter-terms" id="<?= h($newsletterFormId) ?>-terms">Iscrivendoti accetti di ricevere mail su offerte e novità. Ti disiscrivi quando vuoi. <a href="<?= h(url('privacy.php')) ?>">Privacy</a></p>
  </form>
  <div class="newsletter-done" role="status" tabindex="-1" data-newsletter-done hidden>
    <p class="newsletter-done-title" data-newsletter-title></p>
    <p data-newsletter-message></p>
    <button type="button" class="newsletter-again" data-newsletter-again>Usa un altro indirizzo</button>
  </div>
</div>
<?php unset($newsletterSource, $newsletterDark, $newsletterFormSource, $newsletterFormId, $newsletterOnDark); ?>
