(function () {
  'use strict';

  // La busta della home: la lettera sale una volta sola, quando la tessera è
  // comparsa ed è nello schermo, e rientra (con il sigillo) dopo l'iscrizione.
  // Senza JavaScript la busta resta aperta con la lettera già fuori.
  var envelope = document.querySelector('[data-envelope]');
  if (envelope && 'IntersectionObserver' in window) {
    envelope.classList.add('is-waiting');
    var observer = new IntersectionObserver(function (entries) {
      if (!entries[0].isIntersecting) return;
      observer.disconnect();
      var card = envelope.parentNode;
      var entrance = card.getAnimations ? card.getAnimations() : [];
      Promise.all(entrance.map(function (animation) { return animation.finished; }))
        .catch(function () {})
        .then(function () { envelope.classList.remove('is-waiting'); });
    }, { threshold: 0.45 });
    observer.observe(envelope);
  }

  // Conferma da newsletter.php: chi apre il link della mail non deve cliccare
  // una seconda volta. I controlli automatici delle caselle di posta aprono i
  // link di solito senza JavaScript, quindi non confermano al posto suo.
  var autoForm = document.querySelector('[data-newsletter-autosubmit]');
  if (autoForm) autoForm.submit();

  // Senza fetch il modulo usa il normale invio della pagina.
  if (!window.fetch || !window.FormData) return;

  document.querySelectorAll('[data-newsletter]').forEach(function (box) {
    var form = box.querySelector('[data-newsletter-form]');
    var email = form.querySelector('input[type="email"]');
    var submit = form.querySelector('button[type="submit"]');
    var error = form.querySelector('[data-newsletter-error]');
    var done = box.querySelector('[data-newsletter-done]');
    var title = box.querySelector('[data-newsletter-title]');
    var message = box.querySelector('[data-newsletter-message]');
    var submitLabel = submit.textContent;
    var isSubmitting = false;
    var ownEnvelope = envelope && envelope.parentNode.contains(box) ? envelope : null;

    var showError = function (text) {
      error.textContent = text;
      if (text) email.setAttribute('aria-invalid', 'true');
      else email.removeAttribute('aria-invalid');
    };

    email.addEventListener('input', function () {
      if (error.textContent) showError('');
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (isSubmitting) return;

      isSubmitting = true;
      submit.disabled = true;
      submit.textContent = 'Un attimo…';
      showError('');

      fetch(form.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: new FormData(form)
      })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (!data.ok) {
            showError(data.message);
            email.focus();
            return;
          }
          title.textContent = data.title;
          message.textContent = data.message;
          form.hidden = true;
          done.hidden = false;
          done.focus({ preventScroll: true });
          if (ownEnvelope) ownEnvelope.classList.add('is-sealed');
        })
        .catch(function () {
          showError('Non riusciamo a completare l\'iscrizione. Controlla la connessione e riprova.');
        })
        .finally(function () {
          isSubmitting = false;
          submit.disabled = false;
          submit.textContent = submitLabel;
        });
    });

    box.querySelector('[data-newsletter-again]').addEventListener('click', function () {
      form.reset();
      done.hidden = true;
      form.hidden = false;
      if (ownEnvelope) ownEnvelope.classList.remove('is-sealed');
      email.focus();
    });
  });
})();
