  </main>
  <footer class="site-footer">
    <?= christmas('footer') ?>
    <?php if (empty($hideFooterNewsletter)): ?>
    <div class="container footer-newsletter">
      <h2 class="footer-newsletter-title">Offerte e nuovi&nbsp;arrivi, nella&nbsp;tua&nbsp;mail</h2>
      <?php $newsletterSource = 'footer'; $newsletterDark = true; require __DIR__ . '/newsletter-form.php'; ?>
    </div>
    <?php endif; ?>
    <div class="container site-footer-grid">
      <div class="footer-brand">
        <img
          src="<?= url('assets/images/beautydrops-logo.png') ?>"
          class="brand-logo footer-logo"
          width="1942"
          height="809"
          alt="Beauty Drops"
          loading="lazy"
        >
        <?= christmas('scarf') ?>
        <p>Beauty, tech e accessori selezionati per te, organizzati per brand.</p>
      </div>
      <nav aria-label="Catalogo">
        <h2 class="footer-title">Catalogo</h2>
        <ul class="footer-links">
          <?php foreach (CATEGORIES as $footerSlug => $footerLabel): ?>
            <li><a href="<?= url('category.php?slug=' . $footerSlug) ?>"><?= h($footerLabel) ?></a></li>
          <?php endforeach; ?>
          <li><a href="<?= url('trova.php') ?>">Trova il tuo prodotto</a></li>
          <li><a href="<?= url('cart.php') ?>">Il tuo carrello</a></li>
        </ul>
      </nav>
      <div>
        <h2 class="footer-title">Come ordinare</h2>
        <ol class="footer-steps">
          <li>Scegli colore o variante e quantità, poi aggiungi al carrello.</li>
          <li>Nel carrello genera il preventivo in PDF.</li>
          <li>Invialo a chi ti ha condiviso il link: pagamento e consegna si concordano insieme.</li>
        </ol>
      </div>
    </div>
    <div class="container footer-bottom">
      <p>&copy; <?= date('Y') ?> BeautyDrops. Tutti i diritti riservati. <a href="<?= url('privacy.php') ?>">Privacy</a></p>
      <p>Sconto automatico sulla stessa referenza: 2 pezzi −5%, 3-4 pezzi −10%, 5 o più −15%.</p>
    </div>
  </footer>
  <?php
  require_once __DIR__ . '/chatbot.php';
  if (chatbot_is_enabled()) {
      require __DIR__ . '/chatbot-widget.php';
  }
  ?>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/aos/2.3.4/aos.js"></script>
  <script>window.BD_BASE_URL = <?= json_encode(url(''), JSON_UNESCAPED_SLASHES) ?>;</script>
  <script src="<?= url('assets/js/main.js') ?>"></script>
  <script src="<?= url('assets/js/cart.js') ?>"></script>
  <script src="<?= url('assets/js/newsletter.js') ?>"></script>
</body>
</html>
