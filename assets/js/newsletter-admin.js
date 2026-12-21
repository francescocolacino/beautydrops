// Pannello newsletter (admin/newsletter.php): l'anteprima segue quello che si
// scrive e l'invio agli iscritti passa sempre da una finestra di conferma.
(function () {
  'use strict';

  var form = document.getElementById('newsComposer');
  var preview = document.getElementById('newsPreview');
  var emptyNotice = document.getElementById('newsEmpty');
  var refresh = document.getElementById('newsRefresh');
  var dialog = document.getElementById('newsDialog');
  var search = document.getElementById('news-product-search');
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

  var schedulePreview = function () {
    clearTimeout(timer);
    timer = setTimeout(updatePreview, 450);
  };

  // Solo i campi che finiscono nella mail aggiornano l'anteprima: non la
  // ricerca e non l'indirizzo della prova.
  form.addEventListener('input', function (event) {
    if (event.target.name && event.target.name !== 'test_email') schedulePreview();
  });

  // ---- Scelta dei prodotti ----
  // Le caselle del catalogo non hanno nome: nel modulo contano i campi
  // nascosti dell'elenco dei scelti, che tiene anche l'ordine nella mail.
  var pick = document.getElementById('newsPick');
  var pickedList = document.getElementById('newsPicked');
  var clear = document.getElementById('newsClear');
  var count = document.getElementById('newsCount');
  var none = document.getElementById('newsNone');
  var max = Number(pick.dataset.max);
  var items = Array.prototype.slice.call(pick.querySelectorAll('.news-product'));

  var refreshPicked = function () {
    var total = pickedList.children.length;
    count.textContent = total + ' su ' + max;
    clear.hidden = total === 0;
    items.forEach(function (item) {
      var box = item.querySelector('input');
      box.disabled = !box.checked && total >= max;
    });
  };

  var iconButton = function (label, text, onClick) {
    var button = document.createElement('button');
    button.type = 'button';
    button.textContent = text;
    button.setAttribute('aria-label', label);
    button.title = label;
    button.addEventListener('click', onClick);
    return button;
  };

  var addProduct = function (item) {
    var box = item.querySelector('input');
    var name = item.querySelector('.news-product-name');
    var label = name.lastChild.textContent.trim();
    var row = document.createElement('li');
    var field = document.createElement('input');
    field.type = 'hidden';
    field.name = 'product_ids[]';
    field.value = box.value;
    box.checked = true;
    row.dataset.id = box.value;
    row.append(
      field,
      item.children[1].cloneNode(true),
      name.cloneNode(true),
      iconButton('Sposta su ' + label, '\u2191', function () {
        if (!row.previousElementSibling) return;
        pickedList.insertBefore(row, row.previousElementSibling);
        schedulePreview();
      }),
      iconButton('Togli ' + label, '\u00d7', function () {
        removeProduct(box);
        schedulePreview();
      })
    );
    pickedList.appendChild(row);
  };

  var removeProduct = function (box) {
    box.checked = false;
    var row = pickedList.querySelector('[data-id="' + box.value + '"]');
    if (row) row.remove();
    refreshPicked();
  };

  JSON.parse(pick.dataset.picked).forEach(function (id) {
    var box = pick.querySelector('.news-product input[value="' + id + '"]');
    if (box) addProduct(box.closest('.news-product'));
  });
  refreshPicked();

  document.getElementById('newsCatalog').addEventListener('change', function (event) {
    if (event.target.checked) addProduct(event.target.closest('.news-product'));
    else removeProduct(event.target);
    refreshPicked();
    schedulePreview();
  });

  clear.addEventListener('click', function () {
    items.forEach(function (item) { item.querySelector('input').checked = false; });
    pickedList.textContent = '';
    refreshPicked();
    schedulePreview();
  });

  // Ogni parola scritta deve comparire: "rhode lip" trova tutti i Rhode labbra.
  search.addEventListener('input', function () {
    var words = search.value.toLowerCase().split(/\s+/);
    var found = 0;
    items.forEach(function (item) {
      var match = words.every(function (word) { return item.dataset.search.indexOf(word) !== -1; });
      item.hidden = !match;
      if (match) found++;
    });
    none.hidden = found > 0;
  });

  search.addEventListener('keydown', function (event) {
    if (event.key === 'Enter') event.preventDefault();
  });

  // L'invio parte solo se l'anteprima mostra esattamente la mail da spedire.
  document.getElementById('newsSend').addEventListener('click', function () {
    if (!form.reportValidity()) return;
    updatePreview().then(function (ready) {
      if (!ready) {
        if (!emptyNotice.hidden) search.focus();
        return;
      }
      var products = pickedList.children.length;
      var offers = form.querySelectorAll('[name="offer_ids[]"]:checked').length;
      var parts = [];
      if (products) parts.push(products === 1 ? '1 prodotto' : products + ' prodotti');
      if (offers) parts.push(offers === 1 ? '1 offerta' : offers + ' offerte');
      document.getElementById('newsSummary').textContent = 'Contiene ' + parts.join(' e ') + '.';
      dialog.showModal();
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
