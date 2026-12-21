// Pannello newsletter (admin/newsletter.php): l'anteprima segue quello che si
// scrive e l'invio agli iscritti passa sempre da una finestra di conferma.
(function () {
  'use strict';

  var form = document.getElementById('newsComposer');
  var preview = document.getElementById('newsPreview');
  var emptyNotice = document.getElementById('newsEmpty');
  var refresh = document.getElementById('newsRefresh');
  var dialog = document.getElementById('newsDialog');
  var timer = null;
  var lastRequest = 0;

  var updatePreview = function () {
    clearTimeout(timer);
    var request = ++lastRequest;
    var body = new FormData(form);
    body.set('action', 'preview');
    preview.classList.add('is-loading');

    // Non form.action: i pulsanti del modulo si chiamano "action" e il
    // browser restituirebbe loro invece dell'indirizzo.
    return fetch(window.location.pathname, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body: body
    })
      .then(function (response) {
        if (!response.ok) throw new Error('preview');
        return response.json();
      })
      .then(function (data) {
        // Una risposta più vecchia non sostituisce quella dell'ultima modifica.
        if (request !== lastRequest) return false;
        preview.srcdoc = data.html;
        emptyNotice.hidden = !data.empty;
        refresh.hidden = true;
        return !data.empty;
      })
      .catch(function () {
        // Il pulsante "Aggiorna l'anteprima" torna visibile per riprovare.
        refresh.hidden = false;
        return false;
      })
      .finally(function () {
        if (request === lastRequest) preview.classList.remove('is-loading');
      });
  };

  refresh.hidden = true;

  form.addEventListener('input', function (event) {
    if (event.target.name === 'test_email') return;
    clearTimeout(timer);
    timer = setTimeout(updatePreview, 450);
  });

  // L'invio parte solo se l'anteprima mostra esattamente la mail da spedire.
  document.getElementById('newsSend').addEventListener('click', function () {
    if (!form.reportValidity()) return;
    updatePreview().then(function (ready) {
      if (ready) dialog.showModal();
    });
  });

  document.getElementById('newsCancel').addEventListener('click', function () { dialog.close(); });

  // Tasto Invio nel titolo: aggiorna l'anteprima, non spedisce.
  form.addEventListener('submit', function (event) {
    if (event.submitter && event.submitter.value === 'preview') {
      event.preventDefault();
      updatePreview();
    }
  });
})();
