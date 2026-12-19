// Assistente virtuale: pulsante flottante e pannello di chat (markup in
// includes/chatbot-widget.php, risposte in JSON da chat.php, calcolate sul
// server a partire dal catalogo: nessun servizio esterno).
// La conversazione resta in sessionStorage, così sopravvive al cambio di
// pagina, ad esempio dopo aver aperto un prodotto suggerito dal bot.
(function () {
  'use strict';

  var root = document.getElementById('chatbot');
  if (!root || !window.fetch || !window.JSON) return;

  var STORAGE_KEY = 'bdChat';
  var MAX_STORED = 40;       // messaggi tenuti in memoria per la visualizzazione
  var MIN_TYPING_MS = 450;   // pausa minima con i puntini, perché la risposta non "scatti"

  var endpoint = root.getAttribute('data-endpoint');
  var csrfToken = root.getAttribute('data-csrf');
  var productId = parseInt(root.getAttribute('data-product-id') || '0', 10) || 0;

  var launcher = root.querySelector('[data-chatbot-launcher]');
  var panel = root.querySelector('[data-chatbot-panel]');
  var list = root.querySelector('[data-chatbot-messages]');
  var welcomeTemplate = root.querySelector('[data-chatbot-welcome]');
  var suggestions = root.querySelector('[data-chatbot-suggestions]');
  var form = root.querySelector('[data-chatbot-form]');
  var input = root.querySelector('[data-chatbot-input]');
  var sendButton = root.querySelector('[data-chatbot-send]');
  var announcer = root.querySelector('[data-chatbot-announcer]');
  var resetButton = root.querySelector('[data-chatbot-reset]');
  var closeButton = root.querySelector('[data-chatbot-close]');
  var desktop = window.matchMedia('(min-width: 721px)');

  var defaultSuggestions = Array.prototype.map.call(suggestions.querySelectorAll('.chatbot-suggestion'), function (button) {
    return button.textContent;
  });

  var state = loadState();
  var busy = false;
  var controller = null;
  var closeTimer = null;

  // ---- Stato salvato ----

  function loadState() {
    try {
      var saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null');
      if (saved && Array.isArray(saved.messages)) {
        return {
          messages: saved.messages.filter(function (m) {
            return m && (m.role === 'user' || m.role === 'assistant') && typeof m.content === 'string';
          }),
          open: !!saved.open
        };
      }
    } catch (e) { /* storage non disponibile o dati corrotti: si riparte */ }
    return { messages: [], open: false };
  }

  function saveState() {
    state.messages = state.messages.slice(-MAX_STORED);
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (e) { /* la chat funziona comunque, solo non sopravvive al cambio pagina */ }
  }

  function lastAssistantMessage() {
    for (var i = state.messages.length - 1; i >= 0; i--) {
      if (state.messages[i].role === 'assistant') return state.messages[i];
    }
    return null;
  }

  // Prodotti dell'ultima risposta, per le domande di seguito ("quanto
  // costano?"). Su una scheda prodotto valgono solo se la risposta è arrivata
  // su quella stessa scheda: altrimenti la domanda riguarda il prodotto aperto.
  function contextIds() {
    var last = lastAssistantMessage();
    if (!last || !Array.isArray(last.context)) return [];
    if (productId && last.page !== productId) return [];
    return last.context;
  }

  // ---- Testo delle risposte ----

  function escapeHtml(text) {
    return text.replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function formatInline(text) {
    return escapeHtml(text).replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  }

  // Formattazione minima: paragrafi, elenchi "- " e **grassetto**. Il testo
  // viene sempre prima trasformato in testo sicuro (escapeHtml).
  function renderRichText(element, text) {
    var html = '';
    var paragraph = [];
    var inList = false;

    function flushParagraph() {
      if (paragraph.length) html += '<p>' + paragraph.join('<br>') + '</p>';
      paragraph = [];
    }

    text.split('\n').forEach(function (line) {
      var bullet = line.match(/^\s*[-•]\s+(.*)$/);
      if (bullet) {
        flushParagraph();
        if (!inList) { html += '<ul>'; inList = true; }
        html += '<li>' + formatInline(bullet[1]) + '</li>';
        return;
      }
      if (inList) { html += '</ul>'; inList = false; }
      if (line.trim() === '') {
        flushParagraph();
      } else {
        paragraph.push(formatInline(line.trim()));
      }
    });
    flushParagraph();
    if (inList) html += '</ul>';
    element.innerHTML = html;
  }

  function plainText(text) {
    return text.replace(/\*\*/g, '');
  }

  // ---- Messaggi ----

  function scrollToBottom() {
    list.scrollTop = list.scrollHeight;
  }

  function createBubble(role) {
    var row = document.createElement('div');
    row.className = 'chatbot-message chatbot-message-' + role;
    var bubble = document.createElement('div');
    bubble.className = 'chatbot-bubble';
    row.appendChild(bubble);
    list.appendChild(row);
    return { row: row, bubble: bubble };
  }

  function renderProducts(row, products) {
    if (!products || !products.length) return;
    var strip = document.createElement('div');
    strip.className = 'chatbot-products';

    products.forEach(function (product) {
      if (!product || typeof product.url !== 'string' || product.url.charAt(0) !== '/') return;
      var card = document.createElement('a');
      card.className = 'chatbot-product';
      card.href = product.url;

      var thumb = document.createElement('span');
      thumb.className = 'chatbot-product-thumb';
      if (product.image) {
        var img = document.createElement('img');
        img.src = product.image;
        img.alt = '';
        img.loading = 'lazy';
        img.decoding = 'async';
        thumb.appendChild(img);
      } else {
        thumb.textContent = 'BD';
      }
      card.appendChild(thumb);

      var info = document.createElement('span');
      info.className = 'chatbot-product-info';
      [['chatbot-product-brand', product.brand], ['chatbot-product-name', product.name], ['chatbot-product-price', product.price]].forEach(function (part) {
        var span = document.createElement('span');
        span.className = part[0];
        span.textContent = part[1] || '';
        info.appendChild(span);
      });
      if (product.status && product.status.length) {
        var status = document.createElement('span');
        status.className = 'chatbot-product-status';
        product.status.forEach(function (label) {
          var badge = document.createElement('span');
          badge.className = 'chatbot-status chatbot-status-' + String(label).toLowerCase().replace(/[^a-z]+/g, '-');
          badge.textContent = label;
          status.appendChild(badge);
        });
        info.appendChild(status);
      }
      card.appendChild(info);
      strip.appendChild(card);
    });

    if (strip.children.length) row.appendChild(strip);
  }

  function renderMessage(message) {
    var parts = createBubble(message.role);
    if (message.role === 'assistant') {
      renderRichText(parts.bubble, message.content);
      renderProducts(parts.row, message.products);
    } else {
      parts.bubble.textContent = message.content;
    }
    return parts;
  }

  function renderError(text) {
    var parts = createBubble('assistant');
    parts.row.classList.add('chatbot-message-error');
    parts.bubble.textContent = text;
    scrollToBottom();
  }

  // Domande suggerite: all'inizio quelle della pagina, poi quelle proposte
  // dall'ultima risposta.
  function showSuggestions(items) {
    suggestions.innerHTML = '';
    (items || []).forEach(function (text) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'chatbot-suggestion';
      button.textContent = text;
      suggestions.appendChild(button);
    });
    suggestions.hidden = !suggestions.children.length;
  }

  function currentSuggestions() {
    var last = lastAssistantMessage();
    if (!state.messages.length) return defaultSuggestions;
    return last && Array.isArray(last.suggestions) ? last.suggestions : [];
  }

  function renderAll() {
    Array.prototype.slice.call(list.children).forEach(function (child) {
      if (child !== welcomeTemplate) list.removeChild(child);
    });
    var welcome = createBubble('assistant');
    welcome.row.classList.add('chatbot-message-welcome');
    welcome.bubble.innerHTML = welcomeTemplate.innerHTML;
    state.messages.forEach(renderMessage);
    showSuggestions(currentSuggestions());
    scrollToBottom();
  }

  function setBusy(isBusy) {
    busy = isBusy;
    sendButton.disabled = isBusy;
    root.classList.toggle('is-busy', isBusy);
    suggestions.classList.toggle('is-disabled', isBusy);
  }

  // ---- Domanda e risposta ----

  function ask(question) {
    question = question.trim();
    if (!question || busy) return;

    var context = contextIds();
    var userMessage = { role: 'user', content: question };
    state.messages.push(userMessage);
    saveState();
    renderMessage(userMessage);
    showSuggestions([]);
    input.value = '';
    autoGrow();

    var reply = createBubble('assistant');
    reply.row.classList.add('is-typing');
    reply.bubble.innerHTML = '<span class="chatbot-typing" aria-label="Sto scrivendo"><span></span><span></span><span></span></span>';
    scrollToBottom();
    setBusy(true);
    controller = window.AbortController ? new AbortController() : null;
    var startedAt = Date.now();

    function finish(data, errorMessage) {
      controller = null;
      setBusy(false);
      reply.row.classList.remove('is-typing');

      if (data && typeof data.reply === 'string' && data.reply.trim()) {
        var assistantMessage = {
          role: 'assistant',
          content: data.reply,
          products: Array.isArray(data.products) ? data.products : [],
          suggestions: Array.isArray(data.suggestions) ? data.suggestions : [],
          context: Array.isArray(data.context) ? data.context : [],
          page: productId
        };
        state.messages.push(assistantMessage);
        saveState();
        renderRichText(reply.bubble, assistantMessage.content);
        renderProducts(reply.row, assistantMessage.products);
        showSuggestions(assistantMessage.suggestions);
        announcer.textContent = plainText(assistantMessage.content);
        scrollToBottom();
        return;
      }

      // Risposta non riuscita: la domanda esce dalla cronologia e torna nel
      // campo, pronta per riprovare.
      if (state.messages[state.messages.length - 1] === userMessage) {
        state.messages.pop();
        saveState();
      }
      list.removeChild(reply.row);
      var message = errorMessage || 'Non sono riuscito a rispondere. Riprova tra qualche istante.';
      renderError(message);
      announcer.textContent = message;
      showSuggestions(currentSuggestions());
      if (!input.value) {
        input.value = question;
        autoGrow();
      }
    }

    function afterPause(callback) {
      var wait = Math.max(0, MIN_TYPING_MS - (Date.now() - startedAt));
      window.setTimeout(callback, wait);
    }

    fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ message: question, productId: productId, contextIds: context }),
      signal: controller ? controller.signal : undefined
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        afterPause(function () {
          finish(response.ok ? data : null, data && data.error);
        });
      });
    }, function (error) {
      if (error && error.name === 'AbortError') return;
      afterPause(function () { finish(null, null); });
    });
  }

  function resetConversation() {
    if (controller) controller.abort();
    controller = null;
    setBusy(false);
    state.messages = [];
    saveState();
    renderAll();
    input.value = '';
    autoGrow();
    if (desktop.matches) input.focus();
  }

  // ---- Apertura e chiusura ----

  function openPanel() {
    window.clearTimeout(closeTimer);
    panel.hidden = false;
    launcher.setAttribute('aria-expanded', 'true');
    if (!desktop.matches) document.body.classList.add('chatbot-locked');
    requestAnimationFrame(function () {
      requestAnimationFrame(function () { root.classList.add('is-open'); });
    });
    state.open = true;
    saveState();
    scrollToBottom();
    // Su telefono la tastiera si apre solo quando il cliente tocca il campo.
    if (desktop.matches) input.focus();
  }

  function closePanel(restoreFocus) {
    root.classList.remove('is-open');
    launcher.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('chatbot-locked');
    state.open = false;
    saveState();
    closeTimer = window.setTimeout(function () {
      if (!root.classList.contains('is-open')) panel.hidden = true;
    }, 240);
    if (restoreFocus) launcher.focus();
  }

  function autoGrow() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';
  }

  // Su telefono il pannello si adatta alla parte di schermo visibile: quando
  // si apre la tastiera si accorcia invece di finirci sotto.
  function fitToViewport() {
    var viewport = window.visualViewport;
    if (!viewport) return;
    root.style.setProperty('--chatbot-viewport-height', viewport.height + 'px');
    root.style.setProperty('--chatbot-viewport-top', viewport.offsetTop + 'px');
    if (root.classList.contains('is-open')) scrollToBottom();
  }

  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', fitToViewport);
    window.visualViewport.addEventListener('scroll', fitToViewport);
    fitToViewport();
  }

  launcher.addEventListener('click', function () {
    if (root.classList.contains('is-open')) closePanel(false);
    else openPanel();
  });
  closeButton.addEventListener('click', function () { closePanel(true); });
  resetButton.addEventListener('click', resetConversation);

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    ask(input.value);
  });

  input.addEventListener('input', autoGrow);
  input.addEventListener('keydown', function (e) {
    // Invio manda la domanda, Maiusc+Invio va a capo.
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
      e.preventDefault();
      ask(input.value);
    }
  });

  suggestions.addEventListener('click', function (e) {
    var button = e.target.closest('.chatbot-suggestion');
    if (button) ask(button.textContent);
  });

  // Aprendo un prodotto dalla chat su telefono, la pagina nuova non deve
  // ritrovarsi coperta dal pannello.
  list.addEventListener('click', function (e) {
    if (e.target.closest('.chatbot-product') && !desktop.matches) {
      state.open = false;
      saveState();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && root.classList.contains('is-open')) closePanel(true);
  });

  renderAll();
  // Su computer la chat rimasta aperta resta aperta anche sulla pagina nuova.
  if (state.open && desktop.matches) openPanel();
})();
