<?php
/**
 * Assistente virtuale del catalogo, interamente locale: nessun servizio
 * esterno e nessuna chiave API. Capisce la domanda con parole chiave
 * (intenzioni, brand, tipi di prodotto, colori, budget) e con una ricerca nel
 * catalogo che tollera gli errori di battitura, poi compone la risposta con i
 * dati pubblici del database: colori e varianti, prezzi, disponibilità,
 * offerte attive e sconto quantità. Il prezzo d'acquisto non viene mai letto.
 *
 * Endpoint: chat.php. Interfaccia: includes/chatbot-widget.php e
 * assets/js/chatbot.js. La variabile d'ambiente CHATBOT_ENABLED=0 lo spegne.
 */
require_once __DIR__ . '/functions.php';

/** Domande consentite a una stessa sessione del browser nell'arco di un'ora. */
const CHATBOT_SESSION_HOURLY_LIMIT = 120;
const CHATBOT_MAX_USER_CHARS = 300;
/** Schede prodotto mostrate al massimo sotto una risposta. */
const CHATBOT_MAX_PRODUCT_CARDS = 6;
/**
 * Prodotti dell'ultima risposta che il browser rimanda con la domanda
 * successiva, per capire "quanto costano?" o "solo quelli disponibili".
 */
const CHATBOT_MAX_CONTEXT_IDS = 60;
const CHATBOT_MAX_LISTED_VARIANTS = 30;

const CHATBOT_ACCENTS = [
    'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
    'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
    'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
    'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
    'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
    'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
];

/** Parole che non dicono nulla sul prodotto cercato. */
const CHATBOT_STOPWORDS = [
    'il', 'lo', 'la', 'le', 'gli', 'un', 'uno', 'una', 'di', 'da', 'in', 'con', 'su', 'per', 'tra', 'fra',
    'ed', 'od', 'ma', 'pero', 'che', 'chi', 'cosa', 'cose', 'come', 'dove', 'quando', 'quanto', 'quanta',
    'quanti', 'quante', 'quale', 'quali', 'perche', 'mi', 'ti', 'ci', 'vi', 'si', 'me', 'te', 'se', 'lui',
    'lei', 'noi', 'voi', 'loro', 'mio', 'mia', 'miei', 'mie', 'tuo', 'tua', 'tuoi', 'tue', 'suo', 'sua',
    'suoi', 'sue', 'del', 'dello', 'della', 'dei', 'degli', 'delle', 'al', 'allo', 'alla', 'ai', 'agli',
    'alle', 'dal', 'dallo', 'dalla', 'dai', 'dagli', 'dalle', 'nel', 'nello', 'nella', 'nei', 'negli',
    'nelle', 'sul', 'sullo', 'sulla', 'sui', 'sugli', 'sulle', 'col', 'coi', 'sono', 'sei', 'siamo',
    'siete', 'era', 'hai', 'ha', 'abbiamo', 'avete', 'hanno', 'ho', 'ce', 'ne', 'non', 'piu', 'meno',
    'molto', 'molta', 'molti', 'molte', 'poco', 'anche', 'ancora', 'gia', 'solo', 'soltanto', 'tutto',
    'tutti', 'tutte', 'tutta', 'qualche', 'qualcosa', 'qualcuno', 'niente', 'nulla', 'vorrei', 'voglio',
    'volevo', 'vorremmo', 'cerco', 'cercavo', 'cerchiamo', 'cercando', 'mostrami', 'mostra', 'fammi',
    'fai', 'vedere', 'vedo', 'dimmi', 'dire', 'sapere', 'sai', 'puoi', 'potresti', 'posso', 'potrei',
    'possiamo', 'favore', 'perfavore', 'prego', 'okay', 'allora', 'quindi', 'invece', 'tipo', 'magari',
    'forse', 'davvero', 'tanto', 'troppo', 'proprio', 'bene', 'bello', 'bella', 'belli', 'belle', 'carino',
    'carina', 'prodotto', 'prodotti', 'articolo', 'articoli', 'roba', 'avere', 'essere', 'esiste',
    'esistono', 'vendete', 'vende', 'trovo', 'trovare', 'trova', 'prendere', 'serve', 'servono',
    'servirebbe', 'piace', 'piacerebbe', 'adoro', 'amo', 'chiedere', 'domanda', 'domande', 'aiuto',
    'aiutami', 'mille', 'sito', 'shop', 'negozio', 'beautydrops', 'beauty', 'drops', 'altri', 'altre',
    'altro', 'altra', 'questo', 'questa', 'questi', 'queste', 'quello', 'quella', 'quelli', 'quelle',
    'stesso', 'stessa', 'euro', 'eur', 'the', 'and', 'for', 'with', 'you', 'have', 'any', 'what', 'which',
    'how', 'much', 'per', 'ecco', 'anzi', 'ok', 'eh', 'ah', 'oh', 'boh', 'ehm', 'mmm', 'pure', 'sempre',
    'mai', 'oggi', 'ora', 'adesso', 'subito', 'nuovo', 'nuova', 'genere', 'qualunque', 'qualsiasi', 'ml',
    'gr', 'pezzi', 'pezzo', 'uguale', 'simile', 'simili', 'tra', 'fino', 'sotto', 'sopra', 'oltre', 'entro',
    'massimo', 'minimo', 'almeno', 'circa', 'intorno', 'costare', 'spendere', 'budget', 'quei', 'quel',
    'quegli', 'cui', 'uno', 'due', 'tre', 'mettere', 'usare', 'uso', 'usa',
];

/**
 * Intenzioni riconosciute, con le parole (già normalizzate: minuscole, senza
 * accenti né punteggiatura) che le indicano.
 */
const CHATBOT_INTENT_WORDS = [
    'greeting' => ['ciao', 'salve', 'buongiorno', 'buonasera', 'buon pomeriggio', 'hey', 'ehi', 'hello', 'hi'],
    'thanks' => ['grazie', 'gentilissimo', 'gentilissima', 'gentilissimi', 'ti ringrazio', 'thanks', 'thank you'],
    'bye' => ['arrivederci', 'a presto', 'buona giornata', 'buona serata', 'alla prossima'],
    'colors' => [
        'colore', 'colori', 'colorazione', 'colorazioni', 'tonalita', 'tinta', 'tinte', 'nuance', 'shade',
        'shades', 'sfumatura', 'sfumature', 'gradazione', 'gradazioni', 'variante', 'varianti', 'versione',
        'versioni', 'fragranze', 'profumazioni', 'gusti', 'gusto', 'modelli', 'modello', 'opzioni', 'scelte',
    ],
    'availability' => [
        'disponibile', 'disponibili', 'disponibilita', 'pronta consegna', 'pronto', 'pronti', 'pronta',
        'in stock', 'magazzino', 'ordinabile', 'ordinabili', 'esaurito', 'esauriti', 'finito', 'finiti',
        'quando arriva', 'arrivano', 'subito',
    ],
    'price' => ['prezzo', 'prezzi', 'costa', 'costano', 'costo', 'costi', 'quanto viene', 'quanto vengono', 'listino'],
    'cheap' => ['economico', 'economici', 'economica', 'economiche', 'meno caro', 'meno cari', 'low cost', 'piu economico'],
    'offers' => ['offerta', 'offerte', 'promo', 'promozione', 'promozioni', 'saldi', 'bundle', 'super offerte', 'super offerta'],
    'discount' => ['sconto', 'sconti', 'scontato', 'scontati', 'risparmio', 'risparmiare', 'codice sconto'],
    'order' => [
        'ordinare', 'ordino', 'ordina', 'ordine', 'ordini', 'ordinarlo', 'ordinarla', 'ordinarli', 'comprare',
        'compro', 'compra', 'acquistare', 'acquista', 'acquisto', 'acquisti', 'carrello', 'preventivo',
        'come funziona', 'prenotare', 'prenoto', 'come faccio', 'come si fa',
    ],
    'payment' => ['pagamento', 'pagamenti', 'pagare', 'pago', 'paypal', 'bonifico', 'contanti', 'carta di credito', 'satispay'],
    'shipping' => [
        'spedizione', 'spedizioni', 'spedite', 'spedisci', 'spedire', 'consegna', 'consegne', 'corriere',
        'domicilio', 'ritiro', 'ritirare', 'tempi', 'tempistiche', 'quanto ci mette', 'quanto tempo',
    ],
    'returns' => ['reso', 'resi', 'rimborso', 'cambio', 'sostituzione', 'garanzia', 'originale', 'originali', 'autentico', 'autentici', 'falso', 'falsi'],
    'contact' => [
        'contatto', 'contatti', 'contattare', 'contattarvi', 'whatsapp', 'instagram', 'telefono', 'numero di telefono',
        'email', 'mail', 'scrivervi', 'chi siete', 'chi sei', 'parlare con',
    ],
    'brands' => ['brand', 'marche', 'marca', 'marchi', 'marchio'],
    'categories' => ['categorie', 'categoria', 'reparti', 'cosa vendete', 'cosa avete', 'che prodotti', 'catalogo'],
    'recommend' => [
        'consiglio', 'consigli', 'consigliami', 'consigliate', 'consigliare', 'consigliate', 'consigli tu',
        'suggerisci', 'suggerimento', 'suggerimenti', 'suggeriscimi', 'migliore', 'migliori', 'regalo',
        'regalare', 'idea', 'idee', 'cosa mi', 'preferito', 'preferiti', 'top', 'best seller', 'piu venduto',
        'piu venduti',
    ],
    'pair' => ['abbino', 'abbinare', 'abbinarci', 'abbinamento', 'abbinamenti', 'abbinato', 'completare', 'insieme a', 'con cosa'],
    'details' => [
        'info', 'informazioni', 'dettagli', 'descrizione', 'ingredienti', 'formato', 'misura', 'grammi',
        'durata', 'texture', 'finish', 'come si usa', 'come si applica', 'a cosa serve', 'com e', 'parlami',
        'raccontami', 'differenza',
    ],
    'new' => ['novita', 'nuovi arrivi', 'nuovo arrivo', 'nuovi prodotti', 'appena arrivati', 'ultimi arrivi', 'nuovi'],
    'special' => ['special edition', 'edizione speciale', 'edizione limitata', 'limited edition', 'limited'],
    'clothing' => [
        'abbigliamento', 'vestiti', 'vestito', 'borse', 'borsa', 'scarpe', 'scarpa', 'felpa', 'felpe', 'maglia',
        'maglietta', 'magliette', 'giacca', 'giubbotto', 'piumino', 'sneakers', 'jeans', 'pantaloni', 'cappotto',
        'abiti', 'moda',
    ],
    'audio' => ['cuffie', 'auricolari', 'audio', 'casse', 'cassa', 'speaker', 'headphones', 'airpods', 'microfono', 'tech', 'elettronica'],
    'skin' => [
        'allergia', 'allergie', 'allergica', 'allergico', 'irritazione', 'irritata', 'acne', 'dermatite',
        'reazione', 'gravidanza', 'incinta', 'allattamento', 'brufoli', 'eczema', 'rosacea',
    ],
];

/** Tipi di prodotto (chiavi di PRODUCT_TYPES) e parole con cui i clienti li cercano. */
const CHATBOT_TYPE_WORDS = [
    'fondotinta' => ['fondotinta', 'foundation', 'fondo tinta', 'skin tint', 'bb cream', 'cc cream'],
    'correttore' => ['correttore', 'correttori', 'concealer', 'correttivo', 'occhiaie'],
    'cipria' => ['cipria', 'ciprie', 'powder', 'setting powder', 'polvere'],
    'blush' => ['blush', 'fard', 'guance', 'guancia', 'cheek'],
    'bronzer' => ['bronzer', 'terra', 'terre', 'terra abbronzante', 'contouring', 'contour', 'abbronzante'],
    'illuminante' => ['illuminante', 'illuminanti', 'highlighter', 'highlight', 'luminosita', 'punto luce'],
    'primer' => ['primer', 'base trucco', 'pre base', 'prebase'],
    'spray_fissante' => ['spray fissante', 'fissante', 'setting spray', 'fissare il trucco'],
    'mascara' => ['mascara', 'ciglia'],
    'ombretto' => ['ombretto', 'ombretti', 'eyeshadow', 'palette', 'palette occhi', 'palette ombretti'],
    'rossetto' => ['rossetto', 'rossetti', 'lipstick', 'rossetto liquido', 'tinta labbra'],
    'gloss' => [
        'gloss', 'lucidalabbra', 'lip gloss', 'olio labbra', 'olio per labbra', 'oli labbra', 'lip oil', 'balsamo labbra',
        'lip balm', 'burrocacao', 'burro cacao', 'lip treatment',
    ],
    'matita_labbra' => ['matita labbra', 'matite labbra', 'matita per labbra', 'lip liner', 'contorno labbra'],
    'detergente' => ['detergente', 'detergenti', 'cleanser', 'struccante', 'struccanti', 'struccare', 'pulizia viso', 'lavare il viso'],
    'maschera' => ['maschera', 'maschere', 'patch', 'patches', 'maschera viso'],
    'siero' => ['siero', 'sieri', 'serum', 'trattamento', 'trattamenti', 'booster', 'fiale'],
    'crema' => [
        'crema', 'creme', 'crema viso', 'creme viso', 'idratante', 'idratanti', 'moisturizer', 'spf', 'solare',
        'protezione solare', 'crema mani', 'crema solare', 'crema corpo',
    ],
    'olio_capelli' => ['olio capelli', 'olio per capelli', 'oli capelli', 'hair oil'],
    'profumo_capelli' => ['profumo capelli', 'profumo per capelli', 'profumi capelli', 'hair perfume', 'hair mist'],
    'profumo' => [
        'profumo', 'profumi', 'fragranza', 'perfume', 'parfum', 'eau de parfum', 'body mist', 'bruma', 'brume',
        'profumo corpo', 'acqua profumata',
    ],
    'set' => ['set', 'kit', 'cofanetto', 'cofanetti', 'confezione regalo'],
    'accessorio' => [
        'accessorio', 'accessori', 'pennello', 'pennelli', 'pochette', 'beauty case', 'trousse', 'custodia',
        'portachiavi', 'spugnetta', 'cover', 'astuccio', 'specchietto',
    ],
];

/** Parole che indicano un'intera famiglia di tipi. */
const CHATBOT_TYPE_GROUPS = [
    'labbra' => ['rossetto', 'gloss', 'matita_labbra'],
    'bocca' => ['rossetto', 'gloss', 'matita_labbra'],
    'occhi' => ['mascara', 'ombretto'],
    'skincare' => ['detergente', 'maschera', 'siero', 'crema'],
    'skin care' => ['detergente', 'maschera', 'siero', 'crema'],
    'cura della pelle' => ['detergente', 'maschera', 'siero', 'crema'],
    'pelle' => ['detergente', 'maschera', 'siero', 'crema'],
    'capelli' => ['olio_capelli', 'profumo_capelli'],
    'hair' => ['olio_capelli', 'profumo_capelli'],
    'base viso' => ['fondotinta', 'correttore', 'cipria', 'primer'],
    'trucco viso' => ['fondotinta', 'correttore', 'cipria', 'primer', 'blush', 'bronzer', 'illuminante'],
    'trucco' => [
        'fondotinta', 'correttore', 'cipria', 'blush', 'bronzer', 'illuminante', 'primer', 'spray_fissante',
        'mascara', 'ombretto', 'rossetto', 'gloss', 'matita_labbra',
    ],
    'make up' => [
        'fondotinta', 'correttore', 'cipria', 'blush', 'bronzer', 'illuminante', 'primer', 'spray_fissante',
        'mascara', 'ombretto', 'rossetto', 'gloss', 'matita_labbra',
    ],
    'makeup' => [
        'fondotinta', 'correttore', 'cipria', 'blush', 'bronzer', 'illuminante', 'primer', 'spray_fissante',
        'mascara', 'ombretto', 'rossetto', 'gloss', 'matita_labbra',
    ],
];

/** Plurali usati nelle frasi ("Ecco i rossetti…"). */
const CHATBOT_TYPE_PLURALS = [
    'fondotinta' => 'fondotinta', 'correttore' => 'correttori', 'cipria' => 'ciprie', 'blush' => 'blush',
    'bronzer' => 'bronzer', 'illuminante' => 'illuminanti', 'primer' => 'primer',
    'spray_fissante' => 'spray fissanti', 'mascara' => 'mascara', 'ombretto' => 'ombretti e palette',
    'rossetto' => 'rossetti', 'gloss' => 'gloss e oli labbra', 'matita_labbra' => 'matite labbra',
    'detergente' => 'detergenti', 'maschera' => 'maschere e patch', 'siero' => 'sieri',
    'crema' => 'creme', 'olio_capelli' => 'oli per capelli', 'profumo_capelli' => 'profumi per capelli',
    'profumo' => 'profumi', 'set' => 'set e kit', 'accessorio' => 'accessori',
];

/** Tipi che si abbinano bene a un prodotto ("Cosa ci abbino?"). */
const CHATBOT_TYPE_COMPLEMENTS = [
    'fondotinta' => ['correttore', 'cipria', 'primer', 'spray_fissante'],
    'correttore' => ['fondotinta', 'cipria', 'spray_fissante'],
    'cipria' => ['fondotinta', 'correttore', 'spray_fissante'],
    'blush' => ['bronzer', 'illuminante', 'gloss'],
    'bronzer' => ['blush', 'illuminante'],
    'illuminante' => ['blush', 'bronzer'],
    'primer' => ['fondotinta', 'spray_fissante'],
    'spray_fissante' => ['fondotinta', 'cipria'],
    'mascara' => ['ombretto'],
    'ombretto' => ['mascara', 'primer'],
    'rossetto' => ['matita_labbra', 'gloss'],
    'gloss' => ['matita_labbra', 'rossetto'],
    'matita_labbra' => ['rossetto', 'gloss'],
    'detergente' => ['siero', 'crema', 'maschera'],
    'maschera' => ['siero', 'crema'],
    'siero' => ['crema', 'detergente'],
    'crema' => ['siero', 'detergente'],
    'olio_capelli' => ['profumo_capelli'],
    'profumo_capelli' => ['olio_capelli', 'profumo'],
    'profumo' => ['profumo_capelli'],
    'set' => ['gloss', 'blush'],
    'accessorio' => ['fondotinta', 'blush'],
];

/**
 * Famiglie di colore: "ask" sono le parole del cliente, "match" quelle che
 * si cercano nei nomi delle tonalità (spesso in inglese). È un'indicazione
 * basata sul nome: la risposta invita sempre a guardare le foto.
 */
const CHATBOT_COLORS = [
    'rosso' => [
        'label' => 'rosse',
        'ask' => ['rosso', 'rossi', 'rossa', 'rosse', 'red', 'bordeaux', 'ciliegia', 'vinaccia'],
        'match' => ['red', 'rouge', 'rosso', 'cherry', 'ciliegia', 'scarlet', 'crimson', 'ruby', 'wine', 'vino', 'bordeaux', 'burgundy', 'fire'],
    ],
    'rosa' => [
        'label' => 'rosa',
        'ask' => ['rosa', 'rosati', 'rosato', 'rosata', 'rosate', 'pink', 'fucsia', 'rosa antico'],
        'match' => ['pink', 'rose', 'rosy', 'rosa', 'petal', 'peony', 'bubble', 'cotton candy', 'flamingo', 'fuchsia', 'magenta', 'blossom', 'strawberry'],
    ],
    'nude' => [
        'label' => 'nude e naturali',
        'ask' => ['nude', 'naturale', 'naturali', 'neutro', 'neutri', 'neutra', 'neutre', 'beige', 'color carne'],
        'match' => ['nude', 'neutral', 'beige', 'natural', 'naturale', 'sand', 'buff', 'bare', 'pillow talk', 'pillowtalk', 'latte', 'vanilla', 'biscuit'],
    ],
    'marrone' => [
        'label' => 'marroni',
        'ask' => ['marrone', 'marroni', 'brown', 'cioccolato', 'caffe', 'cacao', 'caramello', 'mocha'],
        'match' => ['brown', 'cocoa', 'chocolate', 'cioccolato', 'mocha', 'moka', 'coffee', 'espresso', 'toffee', 'caramel', 'brownie', 'cinnamon', 'chestnut', 'hazelnut', 'truffle', 'cacao'],
    ],
    'pesca' => [
        'label' => 'pesca, corallo e arancio',
        'ask' => ['pesca', 'corallo', 'arancio', 'arancione', 'albicocca', 'peach', 'coral', 'orange'],
        'match' => ['peach', 'pesca', 'apricot', 'coral', 'corallo', 'orange', 'arancio', 'mango', 'papaya', 'sunset', 'tangerine', 'melon', 'guava'],
    ],
    'viola' => [
        'label' => 'viola, prugna e malva',
        'ask' => ['viola', 'lilla', 'malva', 'prugna', 'lavanda', 'purple', 'mauve', 'plum'],
        'match' => ['purple', 'viola', 'plum', 'prugna', 'mauve', 'malva', 'lilac', 'lilla', 'lavender', 'ube', 'grape', 'violet', 'berry', 'berries'],
    ],
    'oro' => [
        'label' => 'oro e champagne',
        'ask' => ['oro', 'dorato', 'dorata', 'dorati', 'dorate', 'gold', 'champagne'],
        'match' => ['gold', 'golden', 'oro', 'champagne', 'honey', 'miele'],
    ],
    'bronzo' => [
        'label' => 'bronzo e ambrate',
        'ask' => ['bronzo', 'bronzato', 'bronzata', 'ambrato', 'ambrata', 'abbronzato'],
        'match' => ['bronze', 'bronzo', 'bronzed', 'tan', 'sun', 'amber'],
    ],
    'argento' => [
        'label' => 'argento e perla',
        'ask' => ['argento', 'argentato', 'perla', 'perlato', 'perlata', 'silver'],
        'match' => ['silver', 'argento', 'pearl', 'perla', 'moon', 'opal'],
    ],
    'bianco' => [
        'label' => 'bianche',
        'ask' => ['bianco', 'bianca', 'bianchi', 'bianche', 'white', 'avorio'],
        'match' => ['white', 'bianco', 'bianca', 'ivory', 'avorio', 'porcelain', 'snow', 'milk'],
    ],
    'nero' => [
        'label' => 'nere',
        'ask' => ['nero', 'nera', 'neri', 'nere', 'black'],
        'match' => ['black', 'nero', 'nera', 'noir', 'onyx', 'carbon'],
    ],
    'trasparente' => [
        'label' => 'trasparenti',
        'ask' => ['trasparente', 'trasparenti', 'incolore', 'clear'],
        'match' => ['clear', 'transparent', 'trasparente', 'glass', 'crystal'],
    ],
    'chiaro' => [
        'label' => 'per carnagioni chiare',
        'ask' => ['chiaro', 'chiara', 'chiare', 'chiari', 'carnagione chiara', 'pelle chiara', 'fair', 'light'],
        'match' => ['fair', 'light', 'chiaro', 'chiara', 'porcelain', 'ivory', 'pale'],
    ],
    'medio' => [
        'label' => 'per carnagioni medie',
        'ask' => ['carnagione media', 'pelle media', 'medium', 'olivastra', 'olivastro'],
        'match' => ['medium', 'medio', 'media', 'olive'],
    ],
    'scuro' => [
        'label' => 'per carnagioni scure',
        'ask' => ['scuro', 'scura', 'scuri', 'scure', 'carnagione scura', 'pelle scura', 'deep', 'dark'],
        'match' => ['deep', 'dark', 'scuro', 'scura', 'rich', 'espresso'],
    ],
    'blu' => [
        'label' => 'blu e azzurre',
        'ask' => ['blu', 'azzurro', 'azzurra', 'celeste', 'blue'],
        'match' => ['blue', 'blu', 'azzurro', 'navy', 'ocean', 'sky'],
    ],
    'verde' => [
        'label' => 'verdi',
        'ask' => ['verde', 'verdi', 'green', 'menta'],
        'match' => ['green', 'verde', 'mint', 'menta', 'matcha', 'olive'],
    ],
    'giallo' => [
        'label' => 'gialle',
        'ask' => ['giallo', 'gialla', 'gialli', 'gialle', 'yellow', 'limone'],
        'match' => ['yellow', 'giallo', 'lemon', 'limone', 'banana', 'sunshine'],
    ],
];

/** Nomi alternativi dei brand, oltre al nome esatto e alla versione senza spazi. */
const CHATBOT_BRAND_ALIASES = [
    'charlotte' => 'Charlotte Tilbury', 'tilbury' => 'Charlotte Tilbury', 'huda' => 'Huda Beauty',
    'fenty' => 'Fenty Beauty', 'rare' => 'Rare Beauty', 'sdj' => 'Sol de Janeiro',
    'summer friday' => 'Summer Fridays', 'yves saint laurent' => 'YSL', 'saint laurent' => 'YSL',
    'christian dior' => 'Dior', 'kiko' => 'Kiko Milano', 'patrick' => 'Patrick Ta', 'she glam' => 'Sheglam',
    'medi cube' => 'Medicube', 'ninja' => 'Ninja Labs', 'rode' => 'Rhode', 'elf' => 'E.L.F.',
    'e l f' => 'E.L.F.', 'one size' => 'One/Size', 'onesize' => 'One/Size', 'too faced' => 'Too Faced',
    'tower' => 'Tower 28',
];

/** Parole che rendono la domanda generale ("cosa avete…") invece che sul prodotto aperto. */
const CHATBOT_GENERIC_WORDS = ['cosa', 'quali', 'quale', 'ci sono', 'qualcosa', 'che prodotti', 'avete', 'vendete', 'altri', 'altre', 'tutti', 'tutte'];
const CHATBOT_DEICTIC_SINGULAR = ['questo', 'questa', 'quello', 'quella', 'lo stesso', 'la stessa'];
const CHATBOT_DEICTIC_PLURAL = ['questi', 'queste', 'quelli', 'quelle', 'tra questi', 'di questi'];

function chatbot_is_enabled(): bool
{
    $flag = getenv('CHATBOT_ENABLED');
    return $flag === false || !in_array(strtolower(trim($flag)), ['0', 'false', 'off', 'no'], true);
}

// ---------------------------------------------------------------------------
// Testo
// ---------------------------------------------------------------------------

/** Minuscolo, senza accenti e punteggiatura, spazi singoli. */
function chatbot_normalize(?string $text): string
{
    $text = mb_strtolower((string) $text, 'UTF-8');
    $text = str_replace(['€', '’', '`'], [' euro ', "'", "'"], $text);
    $text = strtr($text, CHATBOT_ACCENTS);
    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
}

/** @return list<string> */
function chatbot_tokens(string $normalized): array
{
    return $normalized === '' ? [] : explode(' ', $normalized);
}

function chatbot_contains_phrase(string $normalized, string $phrase): bool
{
    return str_contains(' ' . $normalized . ' ', ' ' . $phrase . ' ');
}

/**
 * Distanza di battitura tra due parole (Damerau-Levenshtein ristretta):
 * conta anche lo scambio di due lettere vicine come un solo errore.
 */
function chatbot_distance(string $a, string $b): int
{
    $lenA = strlen($a);
    $lenB = strlen($b);
    if ($lenA === 0 || $lenB === 0) {
        return max($lenA, $lenB);
    }
    $d = [];
    for ($i = 0; $i <= $lenA; $i++) {
        $d[$i][0] = $i;
    }
    for ($j = 0; $j <= $lenB; $j++) {
        $d[0][$j] = $j;
    }
    for ($i = 1; $i <= $lenA; $i++) {
        for ($j = 1; $j <= $lenB; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
            if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }
        }
    }
    return $d[$lenA][$lenB];
}

/** Errori di battitura tollerati: nessuno sotto le 5 lettere, 1 fino a 7, 2 oltre. */
function chatbot_max_typos(string $word): int
{
    $length = strlen($word);
    return $length < 5 ? 0 : ($length <= 7 ? 1 : 2);
}

/**
 * Parola più vicina tra i candidati, entro gli errori tollerati.
 *
 * @param iterable<string> $candidates
 */
function chatbot_closest_word(string $word, iterable $candidates): ?string
{
    $maxTypos = chatbot_max_typos($word);
    if ($maxTypos === 0) {
        return null;
    }
    $best = null;
    $bestDistance = $maxTypos + 1;
    foreach ($candidates as $candidate) {
        $candidate = (string) $candidate;
        if (abs(strlen($candidate) - strlen($word)) > $maxTypos || $candidate[0] !== $word[0]) {
            continue;
        }
        $distance = chatbot_distance($word, $candidate);
        if ($distance < $bestDistance) {
            $best = $candidate;
            $bestDistance = $distance;
        }
    }
    return $best;
}

/** "a, b e c" */
function chatbot_join(array $items, string $last = ' e '): string
{
    $items = array_values($items);
    if (count($items) <= 1) {
        return (string) ($items[0] ?? '');
    }
    return implode(', ', array_slice($items, 0, -1)) . $last . end($items);
}

function chatbot_first_sentence(?string $text, int $maxChars = 240): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
    if ($text === '') {
        return '';
    }
    if (preg_match('/^(.{40,}?[.!?])(\s|$)/u', $text, $matches)) {
        $text = $matches[1];
    }
    if (mb_strlen($text) > $maxChars) {
        $text = rtrim(mb_substr($text, 0, $maxChars - 1), " ,;:") . '…';
    }
    return $text;
}

/**
 * Fasce dello sconto quantità ricavate da quantity_discount_percent(), così
 * il testo resta allineato a quello che applica davvero il carrello.
 * Esempio: "2 pezzi -5%, 3-4 pezzi -10%, 5 o più pezzi -15%".
 */
function chatbot_quantity_discount_text(): string
{
    $tiers = [];
    for ($quantity = 1; $quantity <= 30; $quantity++) {
        $percent = quantity_discount_percent($quantity);
        $last = count($tiers) - 1;
        if ($last >= 0 && $tiers[$last]['percent'] === $percent) {
            $tiers[$last]['to'] = $quantity;
        } else {
            $tiers[] = ['from' => $quantity, 'to' => $quantity, 'percent' => $percent];
        }
    }

    $parts = [];
    foreach ($tiers as $index => $tier) {
        if ($tier['percent'] === 0) {
            continue;
        }
        if ($index === count($tiers) - 1) {
            $range = $tier['from'] . ' o più pezzi';
        } elseif ($tier['from'] === $tier['to']) {
            $range = $tier['from'] . ' pezzi';
        } else {
            $range = $tier['from'] . '-' . $tier['to'] . ' pezzi';
        }
        $parts[] = $range . ' -' . $tier['percent'] . '%';
    }
    return implode(', ', $parts);
}

// ---------------------------------------------------------------------------
// Catalogo
// ---------------------------------------------------------------------------

/**
 * Varianti di un prodotto come gruppi "etichetta => opzioni"; le varianti
 * semplici finiscono in un unico gruppo con etichetta vuota.
 *
 * @return array<string, list<string>>
 */
function chatbot_variant_groups(array $variants): array
{
    $clean = static function (array $options): array {
        $result = [];
        foreach ($options as $option) {
            if (is_scalar($option) && trim((string) $option) !== '') {
                $result[] = trim((string) $option);
            }
        }
        return $result;
    };

    if (is_variant_groups($variants)) {
        $groups = [];
        foreach ($variants as $label => $options) {
            $options = $clean((array) $options);
            if (!empty($options)) {
                $groups[(string) $label] = $options;
            }
        }
        return $groups;
    }
    $options = $clean($variants);
    return empty($options) ? [] : ['' => $options];
}

/**
 * Prodotti che un cliente può trovare sfogliando il sito, con le sole colonne
 * pubbliche (mai purchase_price) e i dati già pronti per la ricerca.
 *
 * @return array{products: array<int, array>, vocabulary: array<string, true>, description_vocabulary: array<string, true>, offer_ids: array<int, true>, brands: list<string>}
 */
function chatbot_load_catalog(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, category, brand, name, product_type, variants, variant_prices, price, image_path,
                stock_quantity, orderable_quantity, description, is_new_arrival, is_special_edition
         FROM products
         ORDER BY brand ASC, name ASC, id ASC'
    )->fetchAll();

    $products = [];
    $vocabulary = [];
    $descriptionVocabulary = [];
    $brands = [];
    foreach ($rows as $row) {
        if (!isset(CATEGORIES[$row['category']]) || isset(COMING_SOON_CATEGORIES[$row['category']])) {
            continue;
        }
        $variants = decode_variants($row['variants']);
        $groups = chatbot_variant_groups($variants);
        $flat = empty($groups) ? [] : array_merge(...array_values($groups));

        $product = $row;
        $product['id'] = (int) $row['id'];
        $product['display_name'] = display_product_name($row['name'], $variants);
        // "Dior Addict…" e "e.l.f. Halo Glow…" contengono già il brand nel nome.
        $product['title'] = str_starts_with(chatbot_normalize($row['name']), chatbot_normalize($row['brand']))
            ? $product['display_name']
            : $row['brand'] . ' ' . $product['display_name'];
        $product['variant_groups'] = $groups;
        $product['variant_list'] = $flat;
        $product['variant_norms'] = array_map('chatbot_normalize', $flat);
        $product['norm_name'] = chatbot_normalize($row['name']);
        $product['name_tokens'] = array_fill_keys(chatbot_tokens($product['norm_name']), true);
        $product['brand_tokens'] = array_fill_keys(chatbot_tokens(chatbot_normalize($row['brand'])), true);
        $product['type_tokens'] = array_fill_keys(chatbot_tokens(chatbot_normalize(product_type_label($row['product_type'] ?? null))), true);
        $product['desc_tokens'] = array_fill_keys(chatbot_tokens(chatbot_normalize($row['description'] ?? '')), true);
        $variantTokens = [];
        foreach ($product['variant_norms'] as $variantNorm) {
            foreach (chatbot_tokens($variantNorm) as $token) {
                $variantTokens[$token] = true;
            }
        }
        $product['variant_tokens'] = $variantTokens;

        foreach ([$product['name_tokens'], $product['brand_tokens'], $variantTokens] as $tokens) {
            foreach ($tokens as $token => $_) {
                if (strlen((string) $token) >= 3) {
                    $vocabulary[(string) $token] = true;
                }
            }
        }
        foreach ($product['desc_tokens'] as $token => $_) {
            if (strlen((string) $token) >= 5) {
                $descriptionVocabulary[(string) $token] = true;
            }
        }
        $brands[$row['brand']] = true;
        $products[$product['id']] = $product;
    }

    return [
        'products' => $products,
        'vocabulary' => $vocabulary,
        'description_vocabulary' => $descriptionVocabulary,
        'offer_ids' => array_fill_keys(get_active_offer_product_ids($pdo), true),
        'brands' => array_keys($brands),
    ];
}

/**
 * Alias normalizzati => brand, dal più lungo al più corto (così "huda
 * beauty" viene riconosciuto prima di "beauty").
 *
 * @param list<string> $brands
 * @return array<string, string>
 */
function chatbot_brand_alias_map(array $brands): array
{
    $aliases = [];
    foreach ($brands as $brand) {
        $normalized = chatbot_normalize($brand);
        if ($normalized === '') {
            continue;
        }
        $aliases[$normalized] = $brand;
        $compact = str_replace(' ', '', $normalized);
        if (strlen($compact) >= 3) {
            $aliases[$compact] = $brand;
        }
    }
    foreach (CHATBOT_BRAND_ALIASES as $alias => $brand) {
        if (in_array($brand, $brands, true)) {
            $aliases[$alias] = $brand;
        }
    }
    uksort($aliases, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    return $aliases;
}

/**
 * Brand annunciati ma non ancora in catalogo (abbigliamento in allestimento,
 * audio in espansione): alias normalizzato => [brand, categoria].
 *
 * @param list<string> $catalogBrands
 * @return array<string, array{0:string,1:string}>
 */
function chatbot_upcoming_brand_map(array $catalogBrands): array
{
    $map = [];
    foreach ([COMING_SOON_CATEGORIES, EXPANDING_CATEGORIES] as $sections) {
        foreach ($sections as $slug => $section) {
            foreach ($section['brands'] as $brand) {
                if (!in_array($brand, $catalogBrands, true)) {
                    $map[chatbot_normalize($brand)] = [$brand, $slug];
                }
            }
        }
    }
    uksort($map, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    return $map;
}

// ---------------------------------------------------------------------------
// Comprensione della domanda
// ---------------------------------------------------------------------------

/**
 * Scompone la domanda: intenzioni, brand, tipi, colori, budget, filtri e le
 * parole rimaste da cercare nei nomi dei prodotti.
 */
function chatbot_parse(string $message, array $catalog): array
{
    $normalized = chatbot_normalize($message);
    $rest = ' ' . $normalized . ' ';
    $consume = static function (string $phrase) use (&$rest): bool {
        $needle = ' ' . $phrase . ' ';
        if (!str_contains($rest, $needle)) {
            return false;
        }
        while (str_contains($rest, $needle)) {
            $rest = str_replace($needle, ' ', $rest);
        }
        return true;
    };

    $query = [
        'normalized' => $normalized,
        'intents' => [],
        'brands' => [],
        'upcoming' => [],
        'types' => [],
        'colors' => [],
        'max_price' => null,
        'min_price' => null,
        'search' => [],
        'description_words' => [],
        'unknown' => [],
        'generic' => false,
        'deictic_singular' => false,
        'deictic_plural' => false,
    ];

    $brandAliases = chatbot_brand_alias_map($catalog['brands']);
    foreach ($brandAliases as $alias => $brand) {
        if ($consume((string) $alias)) {
            $query['brands'][$brand] = true;
        }
    }
    foreach (chatbot_upcoming_brand_map($catalog['brands']) as $alias => $info) {
        if ($consume((string) $alias)) {
            $query['upcoming'][$info[0]] = $info[1];
        }
    }

    // Prima le frasi più lunghe: "profumo per capelli" non deve diventare "profumo".
    $typePhrases = [];
    foreach (CHATBOT_TYPE_WORDS as $type => $phrases) {
        foreach ($phrases as $phrase) {
            $typePhrases[$phrase] = [$type];
        }
    }
    foreach (CHATBOT_TYPE_GROUPS as $phrase => $types) {
        $typePhrases[$phrase] = $types;
    }
    uksort($typePhrases, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    foreach ($typePhrases as $phrase => $types) {
        if ($consume((string) $phrase)) {
            foreach ($types as $type) {
                $query['types'][$type] = true;
            }
        }
    }

    foreach (CHATBOT_COLORS as $color => $definition) {
        $asks = $definition['ask'];
        usort($asks, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($asks as $phrase) {
            if ($consume($phrase)) {
                $query['colors'][$color] = true;
            }
        }
    }

    $intentPhrases = [];
    foreach (CHATBOT_INTENT_WORDS as $intent => $phrases) {
        foreach ($phrases as $phrase) {
            $intentPhrases[$phrase][] = $intent;
        }
    }
    uksort($intentPhrases, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    foreach ($intentPhrases as $phrase => $intents) {
        if (chatbot_contains_phrase($normalized, (string) $phrase)) {
            $consume((string) $phrase);
            foreach ($intents as $intent) {
                $query['intents'][$intent] = true;
            }
        }
    }

    foreach (CHATBOT_GENERIC_WORDS as $phrase) {
        $query['generic'] = $query['generic'] || chatbot_contains_phrase($normalized, $phrase);
    }
    foreach (CHATBOT_DEICTIC_SINGULAR as $phrase) {
        $query['deictic_singular'] = $query['deictic_singular'] || chatbot_contains_phrase($normalized, $phrase);
    }
    foreach (CHATBOT_DEICTIC_PLURAL as $phrase) {
        $query['deictic_plural'] = $query['deictic_plural'] || chatbot_contains_phrase($normalized, $phrase);
    }

    [$query['max_price'], $query['min_price'], $priceNumbers] = chatbot_price_limits($message);
    if ($query['max_price'] !== null || $query['min_price'] !== null) {
        $query['intents']['price_filter'] = true;
    }

    // Parole rimaste: errori di battitura su intenzioni, tipi e brand, poi
    // ricerca nei nomi e nelle tonalità dei prodotti.
    $stopwords = array_fill_keys(CHATBOT_STOPWORDS, true);
    $singleWordIntents = [];
    foreach ($intentPhrases as $phrase => $intents) {
        if (!str_contains((string) $phrase, ' ') && strlen((string) $phrase) >= 5) {
            $singleWordIntents[(string) $phrase] = $intents;
        }
    }
    $singleWordTypes = [];
    foreach ($typePhrases as $phrase => $types) {
        if (!str_contains((string) $phrase, ' ') && strlen((string) $phrase) >= 5) {
            $singleWordTypes[(string) $phrase] = $types;
        }
    }
    $singleWordBrands = [];
    foreach ($brandAliases as $alias => $brand) {
        if (!str_contains((string) $alias, ' ') && strlen((string) $alias) >= 5) {
            $singleWordBrands[(string) $alias] = $brand;
        }
    }

    foreach (chatbot_tokens(trim($rest)) as $token) {
        if (isset($stopwords[$token]) || in_array($token, $priceNumbers, true)) {
            continue;
        }
        if (strlen($token) < 3) {
            continue;
        }
        if (isset($catalog['vocabulary'][$token])) {
            $query['search'][] = $token;
            continue;
        }
        if (strlen($token) >= 5 && isset($catalog['description_vocabulary'][$token])) {
            $query['description_words'][] = $token;
            continue;
        }
        if (($match = chatbot_closest_word($token, array_keys($singleWordTypes))) !== null) {
            foreach ($singleWordTypes[$match] as $type) {
                $query['types'][$type] = true;
            }
            continue;
        }
        if (($match = chatbot_closest_word($token, array_keys($singleWordBrands))) !== null) {
            $query['brands'][$singleWordBrands[$match]] = true;
            continue;
        }
        if (($match = chatbot_closest_word($token, array_keys($singleWordIntents))) !== null) {
            foreach ($singleWordIntents[$match] as $intent) {
                $query['intents'][$intent] = true;
            }
            continue;
        }
        if (($match = chatbot_closest_word($token, array_keys($catalog['vocabulary']))) !== null) {
            $query['search'][] = $match;
            continue;
        }
        $query['unknown'][] = $token;
    }
    $query['search'] = array_values(array_unique($query['search']));
    $query['unknown'] = array_values(array_unique($query['unknown']));
    $query['description_words'] = array_values(array_unique($query['description_words']));

    return $query;
}

/**
 * Budget scritto nella domanda: "sotto i 30 €", "massimo 25", "più di 40".
 *
 * @return array{0:?float,1:?float,2:list<string>} massimo, minimo, numeri usati
 */
function chatbot_price_limits(string $message): array
{
    $text = strtr(mb_strtolower($message, 'UTF-8'), CHATBOT_ACCENTS);
    $number = '(\d{1,4}(?:[.,]\d{1,2})?)';
    $max = null;
    $min = null;
    $used = [];
    if (preg_match('/(?:sotto|meno di|massimo|max|entro|fino a|non oltre|non piu di|inferiore a|budget(?: di)?|spendere)\s*(?:i |gli |ai |a |le |di |€ ?)*' . $number . '/u', $text, $m)) {
        $max = (float) str_replace(',', '.', $m[1]);
        $used[] = $m[1];
    }
    if (preg_match('/(?:sopra|(?<!non )piu di|oltre|almeno|minimo|superiore a)\s*(?:i |gli |ai |a |le |€ ?)*' . $number . '/u', $text, $m)) {
        $min = (float) str_replace(',', '.', $m[1]);
        $used[] = $m[1];
    }
    if ($max === null && $min === null && preg_match('/(?:sui|intorno ai|circa|attorno ai|da)\s*' . $number . '\s*(?:€|euro)/u', $text, $m)) {
        $value = (float) str_replace(',', '.', $m[1]);
        $max = round($value * 1.2, 2);
        $used[] = $m[1];
    }

    $numbers = [];
    foreach ($used as $value) {
        foreach (chatbot_tokens(chatbot_normalize($value)) as $token) {
            $numbers[] = $token;
        }
    }
    return [$max, $min, $numbers];
}

// ---------------------------------------------------------------------------
// Ricerca
// ---------------------------------------------------------------------------

function chatbot_type_matches(array $product, array $types): bool
{
    $type = $product['product_type'] ?? null;
    if ($type !== null && $type !== '') {
        return isset($types[$type]);
    }
    // Prodotto non ancora classificato: si guarda il nome.
    foreach (array_keys($types) as $wanted) {
        foreach (CHATBOT_TYPE_WORDS[$wanted] ?? [] as $phrase) {
            if (chatbot_contains_phrase($product['norm_name'], $phrase)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Tonalità del prodotto che dal nome sembrano dei colori richiesti.
 *
 * @return list<string>
 */
function chatbot_color_variants(array $product, array $colors): array
{
    $words = [];
    foreach (array_keys($colors) as $color) {
        foreach (CHATBOT_COLORS[$color]['match'] as $word) {
            $words[] = strlen($word) <= 3 ? preg_quote($word, '/') . '\b' : preg_quote($word, '/');
        }
    }
    if (empty($words)) {
        return [];
    }
    $pattern = '/\b(?:' . implode('|', $words) . ')/';

    $found = [];
    foreach ($product['variant_norms'] as $index => $variantNorm) {
        if (preg_match($pattern, $variantNorm)) {
            $found[] = $product['variant_list'][$index];
        }
    }
    if (empty($found) && count($product['variant_list']) <= 1 && preg_match($pattern, $product['norm_name'] . ' ' . ($product['variant_norms'][0] ?? ''))) {
        $found[] = $product['variant_list'][0] ?? $product['display_name'];
    }
    return $found;
}

/** Prezzo più basso a cui si può comprare il prodotto (anche per variante). */
function chatbot_effective_price(array $product): ?float
{
    $prices = [];
    if ($product['price'] !== null) {
        $prices[] = (float) $product['price'];
    }
    foreach (decode_variant_prices($product['variant_prices'] ?? null) as $price) {
        if (is_numeric($price)) {
            $prices[] = (float) $price;
        }
    }
    return empty($prices) ? null : min($prices);
}

/**
 * Punteggio di somiglianza tra le parole cercate e un prodotto.
 *
 * @return array{0: float, 1: list<string>} punteggio e tonalità che contengono le parole
 */
function chatbot_text_score(array $product, array $search, array $descriptionWords): array
{
    $score = 0.0;
    $variants = [];
    foreach ($search as $token) {
        if (isset($product['name_tokens'][$token])) {
            $score += strlen($token) <= 3 ? 1.5 : 3;
            continue;
        }
        $prefix = false;
        if (strlen($token) >= 4) {
            foreach ($product['name_tokens'] as $nameToken => $_) {
                if (str_starts_with((string) $nameToken, $token)) {
                    $prefix = true;
                    break;
                }
            }
        }
        if ($prefix) {
            $score += 2;
        } elseif (isset($product['brand_tokens'][$token])) {
            $score += 2;
        } elseif (isset($product['variant_tokens'][$token])) {
            $score += 1.5;
            foreach ($product['variant_norms'] as $index => $variantNorm) {
                if (chatbot_contains_phrase($variantNorm, $token)) {
                    $variants[] = $product['variant_list'][$index];
                }
            }
        } elseif (isset($product['type_tokens'][$token])) {
            $score += 1;
        } elseif (isset($product['desc_tokens'][$token])) {
            $score += 0.6;
        }
    }
    foreach ($descriptionWords as $token) {
        if (isset($product['desc_tokens'][$token]) || isset($product['name_tokens'][$token])) {
            $score += 0.6;
        }
    }
    if (count($search) >= 2 && chatbot_contains_phrase($product['norm_name'], implode(' ', $search))) {
        $score += 3;
    }
    return [$score, array_values(array_unique($variants))];
}

function chatbot_featured_rank(string $brand): int
{
    $rank = array_search($brand, FEATURED_BRANDS, true);
    return $rank === false ? count(FEATURED_BRANDS) : (int) $rank;
}

/**
 * Prodotti del gruppo che rispettano tutti i filtri della domanda, dal più
 * pertinente. Ogni risultato porta con sé le tonalità che hanno dato match.
 *
 * @param array<int, array> $pool
 * @param array<string, bool> $options in_stock, orderable, in_offer, new, special, sort_price, recommend
 * @return list<array{product: array, score: float, variants: list<string>}>
 */
function chatbot_rank(array $pool, array $query, array $catalog, array $options = []): array
{
    $textSearch = !empty($query['search']) || !empty($query['description_words']);
    $results = [];
    foreach ($pool as $product) {
        if (!empty($query['brands']) && !isset($query['brands'][$product['brand']])) {
            continue;
        }
        if (!empty($query['types']) && !chatbot_type_matches($product, $query['types'])) {
            continue;
        }
        $colorVariants = [];
        if (!empty($query['colors'])) {
            $colorVariants = chatbot_color_variants($product, $query['colors']);
            if (empty($colorVariants)) {
                continue;
            }
        }
        $price = chatbot_effective_price($product);
        if ($query['max_price'] !== null && ($price === null || $price > $query['max_price'] + 0.001)) {
            continue;
        }
        if ($query['min_price'] !== null && ($price === null || $price < $query['min_price'] - 0.001)) {
            continue;
        }
        if (!empty($options['in_stock']) && (int) $product['stock_quantity'] < 1) {
            continue;
        }
        if (!empty($options['orderable']) && (int) $product['orderable_quantity'] < 1) {
            continue;
        }
        if (!empty($options['in_offer']) && !isset($catalog['offer_ids'][$product['id']])) {
            continue;
        }
        if (!empty($options['new']) && empty($product['is_new_arrival'])) {
            continue;
        }
        if (!empty($options['special']) && empty($product['is_special_edition'])) {
            continue;
        }

        [$score, $matchedVariants] = chatbot_text_score($product, $query['search'], $query['description_words']);
        if ($textSearch && $score <= 0) {
            continue;
        }
        $results[] = [
            'product' => $product,
            'score' => $score,
            'variants' => array_values(array_unique(array_merge($colorVariants, $matchedVariants))),
        ];
    }

    if ($textSearch && !empty($results)) {
        $top = max(array_column($results, 'score'));
        $results = array_values(array_filter($results, fn($result) => $result['score'] >= $top * 0.5));
    }

    $sortByPrice = !empty($options['sort_price']);
    $recommend = !empty($options['recommend']);
    usort($results, function (array $a, array $b) use ($sortByPrice, $recommend, $catalog): int {
        $pa = $a['product'];
        $pb = $b['product'];
        if ($sortByPrice) {
            $priceA = chatbot_effective_price($pa) ?? PHP_FLOAT_MAX;
            $priceB = chatbot_effective_price($pb) ?? PHP_FLOAT_MAX;
            if ($priceA !== $priceB) {
                return $priceA <=> $priceB;
            }
        }
        if (!$recommend && $a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        $keysA = [
            (int) $pa['stock_quantity'] >= 1 ? 0 : 1,
            (int) $pa['orderable_quantity'] >= 1 ? 0 : 1,
            isset($catalog['offer_ids'][$pa['id']]) || !empty($pa['is_special_edition']) || !empty($pa['is_new_arrival']) ? 0 : 1,
            chatbot_featured_rank($pa['brand']),
            -$a['score'],
        ];
        $keysB = [
            (int) $pb['stock_quantity'] >= 1 ? 0 : 1,
            (int) $pb['orderable_quantity'] >= 1 ? 0 : 1,
            isset($catalog['offer_ids'][$pb['id']]) || !empty($pb['is_special_edition']) || !empty($pb['is_new_arrival']) ? 0 : 1,
            chatbot_featured_rank($pb['brand']),
            -$b['score'],
        ];
        return [$keysA, $pa['title']] <=> [$keysB, $pb['title']];
    });

    return $results;
}

// ---------------------------------------------------------------------------
// Pezzi di risposta
// ---------------------------------------------------------------------------

/** @return list<string> */
function chatbot_status_labels(array $product, array $catalog): array
{
    $labels = [];
    if (is_brand_unavailable($product['brand'])) {
        $labels[] = 'Non ordinabile ora';
    } else {
        if ((int) $product['stock_quantity'] >= 1) {
            $labels[] = 'Disponibile';
        }
        if ((int) $product['orderable_quantity'] >= 1) {
            $labels[] = 'Ordinabile';
        }
    }
    if (isset($catalog['offer_ids'][$product['id']])) {
        $labels[] = 'In offerta';
    }
    return $labels;
}

/** Frase sulla disponibilità, senza soggetto: "è disponibile subito, …". */
function chatbot_availability_phrase(array $product): string
{
    if (is_brand_unavailable($product['brand'])) {
        return 'al momento non è ordinabile, perché non riceviamo forniture del brand: tornerà disponibile a breve';
    }
    $inStock = (int) $product['stock_quantity'] >= 1;
    $orderable = (int) $product['orderable_quantity'] >= 1;
    if ($inStock && $orderable) {
        return 'è disponibile subito, con consegna rapida (e si può anche ordinare, se te ne servono di più)';
    }
    if ($inStock) {
        return 'è disponibile subito, con consegna rapida';
    }
    if ($orderable) {
        return 'è ordinabile: va ordinato apposta, quindi i tempi di consegna sono un po\' più lunghi';
    }
    return 'al momento non risulta né disponibile né ordinabile: chiedi a BeautyDrops se può procurarlo';
}

function chatbot_price_text(array $product): string
{
    $prices = [];
    if ($product['price'] !== null) {
        $prices[] = (float) $product['price'];
    }
    foreach (decode_variant_prices($product['variant_prices'] ?? null) as $variantPrice) {
        if (is_numeric($variantPrice)) {
            $prices[] = (float) $variantPrice;
        }
    }
    if (empty($prices)) {
        return 'prezzo su richiesta';
    }
    $min = min($prices);
    $max = max($prices);
    if ($max - $min > 0.009) {
        return 'da ' . format_price($min) . ' a ' . format_price($max) . ', a seconda della variante';
    }
    return format_price($min);
}

/** Righe che elencano le varianti, già pronte per la risposta. */
function chatbot_variant_lines(array $product, array $highlight = []): array
{
    $groups = $product['variant_groups'];
    $total = count($product['variant_list']);
    if ($total <= 1) {
        return [];
    }
    $lines = [];
    foreach ($groups as $label => $options) {
        $shown = array_slice($options, 0, CHATBOT_MAX_LISTED_VARIANTS);
        $shown = array_map(fn($option) => in_array($option, $highlight, true) ? '**' . $option . '**' : $option, $shown);
        $text = implode(', ', $shown);
        if (count($options) > CHATBOT_MAX_LISTED_VARIANTS) {
            $text .= ' e altre ' . (count($options) - CHATBOT_MAX_LISTED_VARIANTS);
        }
        if ($label !== '') {
            $lines[] = '- ' . $label . ': ' . $text;
        } elseif (count($options) <= 8) {
            foreach ($shown as $option) {
                $lines[] = '- ' . $option;
            }
        } else {
            $lines[] = $text;
        }
    }
    return $lines;
}

function chatbot_card(array $product, array $catalog): array
{
    return [
        'id' => $product['id'],
        'url' => url('product.php?id=' . $product['id']),
        'brand' => $product['brand'],
        'name' => $product['display_name'],
        'image' => !empty($product['image_path']) ? url($product['image_path']) : null,
        'price' => $product['price'] !== null ? format_price((float) $product['price']) : 'Prezzo su richiesta',
        'status' => chatbot_status_labels($product, $catalog),
    ];
}

/** @param list<array> $products */
function chatbot_cards(array $products, array $catalog): array
{
    return array_map(fn($product) => chatbot_card($product, $catalog), array_slice(array_values($products), 0, CHATBOT_MAX_PRODUCT_CARDS));
}

function chatbot_types_label(array $types): string
{
    $labels = [];
    foreach (array_keys($types) as $type) {
        $labels[] = CHATBOT_TYPE_PLURALS[$type] ?? $type;
    }
    if (count($labels) > 3) {
        return 'prodotti';
    }
    return chatbot_join($labels);
}

function chatbot_colors_label(array $colors): string
{
    return chatbot_join(array_map(fn($color) => CHATBOT_COLORS[$color]['label'], array_keys($colors)), ' o ');
}

/** Descrizione breve della ricerca: "blush rosa di Rare Beauty sotto i € 30,00". */
function chatbot_query_label(array $query): string
{
    $parts = [];
    $parts[] = !empty($query['types']) ? chatbot_types_label($query['types']) : 'prodotti';
    if (!empty($query['search'])) {
        $parts[] = '«' . implode(' ', $query['search']) . '»';
    }
    if (!empty($query['description_words'])) {
        $parts[] = 'per «' . implode(' ', $query['description_words']) . '»';
    }
    if (!empty($query['colors'])) {
        $parts[] = 'in tonalità ' . chatbot_colors_label($query['colors']);
    }
    if (!empty($query['brands'])) {
        $parts[] = 'di ' . chatbot_join(array_keys($query['brands']));
    }
    if ($query['max_price'] !== null) {
        $parts[] = 'fino a ' . format_price($query['max_price']);
    }
    if ($query['min_price'] !== null) {
        $parts[] = 'da ' . format_price($query['min_price']) . ' in su';
    }
    return implode(' ', $parts);
}

function chatbot_response(string $reply, array $products = [], array $suggestions = [], array $context = [], array $catalog = []): array
{
    $contextIds = [];
    foreach ($context as $product) {
        $contextIds[] = (int) $product['id'];
        if (count($contextIds) >= CHATBOT_MAX_CONTEXT_IDS) {
            break;
        }
    }
    return [
        'reply' => trim($reply),
        'products' => empty($catalog) ? [] : chatbot_cards($products, $catalog),
        'suggestions' => array_values(array_slice(array_unique($suggestions), 0, 4)),
        'context' => $contextIds,
    ];
}

const CHATBOT_DEFAULT_SUGGESTIONS = ['Cosa è disponibile subito?', 'Ci sono offerte?', 'Consigliami un blush', 'Come si ordina?'];

function chatbot_product_suggestions(array $product, array $answered): array
{
    $suggestions = [];
    if (count($product['variant_list']) >= 2 && !isset($answered['colors'])) {
        $suggestions[] = 'Che colori ha?';
    }
    if (!isset($answered['availability'])) {
        $suggestions[] = 'È disponibile subito?';
    }
    if (!isset($answered['price'])) {
        $suggestions[] = 'Quanto costa?';
    }
    if (!isset($answered['pair'])) {
        $suggestions[] = 'Cosa ci abbino?';
    }
    $suggestions[] = 'Come si ordina?';
    return $suggestions;
}

// ---------------------------------------------------------------------------
// Risposte
// ---------------------------------------------------------------------------

function chatbot_reply_info(array $topics): string
{
    $paragraphs = [];
    if (isset($topics['order'])) {
        $paragraphs[] = "Ordinare è semplice:\n"
            . "- apri la scheda del prodotto, scegli colore o variante e quantità e tocca «Aggiungi al carrello»;\n"
            . "- nel carrello inserisci nome, cognome ed email e genera il preventivo in PDF;\n"
            . "- invia il preventivo a BeautyDrops, cioè a chi ti ha condiviso il link del catalogo, per confermare l'ordine.";
        $paragraphs[] = 'Sul sito non si paga nulla: pagamento e consegna si concordano direttamente con BeautyDrops. '
            . 'Lo sconto quantità si applica da solo nel carrello: ' . chatbot_quantity_discount_text() . '.';
    }
    if (isset($topics['payment']) && !isset($topics['order'])) {
        $paragraphs[] = 'Sul sito non si paga nulla: il carrello genera solo un preventivo. Il metodo di pagamento si concorda direttamente con BeautyDrops quando confermi l\'ordine.';
    }
    if (isset($topics['shipping'])) {
        $paragraphs[] = 'Spedizione, costi e tempi di consegna si concordano direttamente con BeautyDrops quando confermi l\'ordine. '
            . 'In generale i prodotti con il bollino **Disponibile** sono pronti e arrivano prima; quelli **Ordinabile** vanno ordinati apposta e richiedono più tempo.';
    }
    if (isset($topics['returns'])) {
        $paragraphs[] = 'Per resi, cambi, garanzie o domande sulla provenienza dei prodotti scrivi direttamente a BeautyDrops: ogni richiesta viene gestita in privato.';
    }
    if (isset($topics['contact'])) {
        $paragraphs[] = 'Puoi scrivere direttamente a BeautyDrops, cioè alla persona che ti ha condiviso il link del catalogo: è lo stesso contatto a cui mandi il preventivo per confermare un ordine.';
    }
    return implode("\n\n", $paragraphs);
}

function chatbot_offer_rows(PDO $pdo): array
{
    return $pdo->query('SELECT id, name, offer_price FROM offers WHERE active = TRUE ORDER BY id ASC')->fetchAll();
}

function chatbot_reply_offers(PDO $pdo, array $catalog): array
{
    $lines = [];
    $products = [];
    foreach (chatbot_offer_rows($pdo) as $offer) {
        $offerProducts = get_offer_products($pdo, (int) $offer['id']);
        $savings = calculate_offer_savings((float) $offer['offer_price'], $offerProducts);
        $price = format_price((float) $offer['offer_price']);
        if ($savings['sum'] !== null && $savings['sum'] > (float) $offer['offer_price']) {
            $price .= ' invece di ' . format_price($savings['sum']) . ' (-' . $savings['discount_percent'] . '%)';
        }
        $names = [];
        foreach ($offerProducts as $offerProduct) {
            $id = (int) $offerProduct['id'];
            if (isset($catalog['products'][$id])) {
                $products[$id] = $catalog['products'][$id];
                $names[] = $catalog['products'][$id]['title'];
            }
        }
        $lines[] = '- **' . trim((string) $offer['name']) . '**: ' . $price . (empty($names) ? '' : ' · include ' . chatbot_join($names));
    }

    $discount = 'In più lo sconto quantità vale sempre, senza codici: ' . chatbot_quantity_discount_text() . ' sulla stessa referenza, anche in colori diversi.';
    if (empty($lines)) {
        return chatbot_response(
            "Al momento non ci sono Super Offerte attive.\n\n" . $discount,
            [],
            ['Cosa è disponibile subito?', 'Consigliami un rossetto', 'Come si ordina?']
        );
    }
    return chatbot_response(
        "Ecco le Super Offerte attive:\n" . implode("\n", $lines) . "\n\n" . $discount . "\nLe trovi anche nella homepage.",
        array_values($products),
        ['Come si ordina?', 'Cosa è disponibile subito?', 'Consigliami un blush'],
        array_values($products),
        $catalog
    );
}

function chatbot_reply_product_offer(PDO $pdo, array $product, array $catalog): array
{
    $stmt = $pdo->prepare(
        'SELECT o.name, o.offer_price FROM offers o
         INNER JOIN offer_products op ON op.offer_id = o.id
         WHERE o.active = TRUE AND op.product_id = :id
         ORDER BY o.id ASC'
    );
    $stmt->execute(['id' => $product['id']]);
    $offers = $stmt->fetchAll();
    if (empty($offers)) {
        $reply = '**' . $product['title'] . '** al momento non fa parte di una Super Offerta. '
            . 'Vale però lo sconto quantità automatico nel carrello: ' . chatbot_quantity_discount_text() . '.';
    } else {
        $parts = array_map(fn($offer) => '«' . trim((string) $offer['name']) . '» (' . format_price((float) $offer['offer_price']) . ' per tutto il pacchetto)', $offers);
        $reply = 'Sì: **' . $product['title'] . '** fa parte ' . (count($parts) > 1 ? 'delle Super Offerte ' : 'della Super Offerta ') . chatbot_join($parts) . '. Trovi i dettagli nella homepage, nella sezione Super Offerte.';
    }
    return chatbot_response($reply, [$product], chatbot_product_suggestions($product, ['offers' => true]), [$product], $catalog);
}

/**
 * Risposta su un singolo prodotto: colori, prezzo, disponibilità, dettagli
 * o un riepilogo se la domanda non chiede nulla di specifico.
 */
function chatbot_reply_product(array $product, array $query, array $catalog, array $highlight = []): array
{
    $intents = $query['intents'];
    $title = '**' . $product['title'] . '**';
    $paragraphs = [];
    $answered = [];

    $wantsColors = isset($intents['colors']) || !empty($query['colors']);
    $wantsPrice = isset($intents['price']) || isset($intents['cheap']) || isset($intents['discount']) || isset($intents['price_filter']);
    $wantsAvailability = isset($intents['availability']);
    $wantsDetails = isset($intents['details']);
    $specific = $wantsColors || $wantsPrice || $wantsAvailability || $wantsDetails;

    if ($wantsColors) {
        $answered['colors'] = true;
        $count = count($product['variant_list']);
        if (!empty($query['colors'])) {
            $matching = chatbot_color_variants($product, $query['colors']);
            $label = chatbot_colors_label($query['colors']);
            if (!empty($matching)) {
                $paragraphs[] = 'Dal nome, queste tonalità di ' . $title . ' sembrano ' . $label . ': ' . implode(', ', array_map(fn($v) => '**' . $v . '**', $matching)) . '.';
                $highlight = array_merge($highlight, $matching);
                if ($count > count($matching)) {
                    $paragraphs[] = "Tutte le varianti:\n" . implode("\n", chatbot_variant_lines($product, $highlight));
                }
            } elseif ($count >= 2) {
                $paragraphs[] = 'Dal nome non vedo tonalità ' . $label . ' per ' . $title . '. Ecco tutte quelle disponibili:' . "\n" . implode("\n", chatbot_variant_lines($product, $highlight));
            } else {
                $paragraphs[] = $title . ' c\'è in un\'unica versione' . ($count === 1 ? ' (' . $product['variant_list'][0] . ')' : '') . ', quindi non ci sono altre tonalità da scegliere.';
            }
        } elseif ($count >= 2) {
            $groups = count($product['variant_groups']);
            $intro = $groups > 1
                ? $title . ' si sceglie per ' . chatbot_join(array_map('mb_strtolower', array_keys($product['variant_groups']))) . ':'
                : $title . ' è disponibile in ' . $count . ' varianti:';
            $paragraphs[] = $intro . "\n" . implode("\n", chatbot_variant_lines($product, $highlight));
        } elseif ($count === 1) {
            $paragraphs[] = $title . ' c\'è in un\'unica versione: ' . $product['variant_list'][0] . '.';
        } else {
            $paragraphs[] = $title . ' non ha colori o varianti da scegliere: c\'è in un\'unica versione.';
        }
        if ($count >= 2) {
            $paragraphs[] = 'Le foto delle tonalità sono nella scheda del prodotto: conviene guardarle prima di scegliere.';
        }
    }

    if ($wantsPrice) {
        $answered['price'] = true;
        $priceText = chatbot_price_text($product);
        $paragraphs[] = $priceText === 'prezzo su richiesta'
            ? 'Il prezzo di ' . $title . ' è su richiesta: chiedilo direttamente a BeautyDrops.'
            : $title . ' costa ' . $priceText . '. Prendendone più pezzi lo sconto quantità si applica da solo nel carrello: ' . chatbot_quantity_discount_text() . '.';
    }

    if ($wantsAvailability) {
        $answered['availability'] = true;
        $paragraphs[] = ($paragraphs ? 'Quanto alla disponibilità, ' : $title . ' ') . chatbot_availability_phrase($product) . '.';
    }

    if ($wantsDetails || !$specific) {
        $answered['details'] = true;
        $type = product_type_label($product['product_type'] ?? null);
        $summary = [$title . ($type !== '' ? ' · ' . $type : '')];
        $summary[] = 'Prezzo: ' . chatbot_price_text($product) . '.';
        $summary[] = mb_strtoupper(mb_substr(chatbot_availability_phrase($product), 0, 1)) . mb_substr(chatbot_availability_phrase($product), 1) . '.';
        $count = count($product['variant_list']);
        if ($count >= 2) {
            $preview = array_slice($product['variant_list'], 0, 6);
            $summary[] = 'Varianti (' . $count . '): ' . implode(', ', $preview) . ($count > 6 ? '…' : '') . '.';
        }
        $paragraphs[] = implode("\n", $summary);
        $description = chatbot_first_sentence($product['description'] ?? '', $wantsDetails ? 420 : 220);
        if ($description !== '') {
            $paragraphs[] = $description;
        }
    }

    return chatbot_response(
        implode("\n\n", $paragraphs),
        [$product],
        chatbot_product_suggestions($product, $answered),
        [$product],
        $catalog
    );
}

function chatbot_reply_pairing(array $product, array $catalog): array
{
    $type = $product['product_type'] ?? null;
    $complements = CHATBOT_TYPE_COMPLEMENTS[$type] ?? [];
    $lipTypes = ['rossetto', 'gloss', 'matita_labbra'];
    $candidates = [];
    foreach ($catalog['products'] as $other) {
        if ($other['id'] === $product['id']) {
            continue;
        }
        // Alcuni prodotti labbra risultano classificati come viso ("Lip
        // Contour", "Lip Glow"): come abbinamento viso sarebbero fuorvianti.
        $isLipByName = isset($other['name_tokens']['lip']) || isset($other['name_tokens']['lips']) || isset($other['name_tokens']['labbra']);
        if ($isLipByName && !in_array($other['product_type'] ?? null, $lipTypes, true)) {
            continue;
        }
        if (!empty($complements) ? in_array($other['product_type'] ?? null, $complements, true) : $other['brand'] === $product['brand']) {
            $candidates[] = $other;
        }
    }
    usort($candidates, function (array $a, array $b) use ($product, $complements): int {
        return [
            $a['brand'] === $product['brand'] ? 0 : 1,
            (int) $a['stock_quantity'] >= 1 ? 0 : 1,
            array_search($a['product_type'] ?? null, $complements, true),
            chatbot_featured_rank($a['brand']),
            $a['title'],
        ] <=> [
            $b['brand'] === $product['brand'] ? 0 : 1,
            (int) $b['stock_quantity'] >= 1 ? 0 : 1,
            array_search($b['product_type'] ?? null, $complements, true),
            chatbot_featured_rank($b['brand']),
            $b['title'],
        ];
    });

    // Al massimo due proposte per tipo, così i suggerimenti restano vari.
    $picked = [];
    $perType = [];
    foreach ($candidates as $candidate) {
        $candidateType = $candidate['product_type'] ?? '';
        if (($perType[$candidateType] ?? 0) >= 2) {
            continue;
        }
        $perType[$candidateType] = ($perType[$candidateType] ?? 0) + 1;
        $picked[] = $candidate;
        if (count($picked) >= 4) {
            break;
        }
    }

    if (empty($picked)) {
        return chatbot_response(
            'Per **' . $product['title'] . '** non ho abbinamenti da proporti nel catalogo in questo momento. Vuoi che ti mostri altri prodotti di ' . $product['brand'] . '?',
            [$product],
            ['Mostrami i prodotti ' . $product['brand'], 'Come si ordina?'],
            [$product],
            $catalog
        );
    }

    $lines = [];
    foreach ($picked as $pick) {
        $typeLabel = product_type_label($pick['product_type'] ?? null);
        $lines[] = '- **' . $pick['title'] . '**' . ($typeLabel !== '' ? ' (' . mb_strtolower($typeLabel) . ')' : '') . ' · ' . chatbot_price_text($pick);
    }
    $reply = 'Con **' . $product['title'] . '** starebbero bene:' . "\n" . implode("\n", $lines);
    if (count(array_unique(array_column($picked, 'brand'))) === 1 && $picked[0]['brand'] === $product['brand']) {
        $reply .= "\n\nSono tutti di " . $product['brand'] . ': stesso stile, e insieme vale anche lo sconto quantità se prendi più pezzi della stessa referenza.';
    }
    return chatbot_response($reply, $picked, ['È disponibile subito?', 'Ci sono offerte?', 'Come si ordina?'], $picked, $catalog);
}

/**
 * Risposta con più prodotti: frase d'apertura, eventuali righe con le
 * tonalità trovate e schede (le prime CHATBOT_MAX_PRODUCT_CARDS).
 *
 * @param list<array{product: array, score: float, variants: list<string>}> $results
 */
function chatbot_reply_list(array $results, array $query, array $catalog, array $flags = []): array
{
    $count = count($results);
    $products = array_map(fn($result) => $result['product'], $results);
    $label = chatbot_query_label($query);
    $intents = $query['intents'];

    $shownCount = min($count, CHATBOT_MAX_PRODUCT_CARDS);
    $below = $count > CHATBOT_MAX_PRODUCT_CARDS ? ': ecco i primi ' . $shownCount . '.' : '.';
    if (!empty($flags['in_stock'])) {
        $intro = $count === 1
            ? 'Disponibile subito, con consegna rapida, c\'è un prodotto.'
            : 'Ci sono ' . $count . ' ' . $label . ' disponibili subito, con consegna rapida' . $below;
    } elseif (!empty($flags['recommend'])) {
        $intro = $label === 'prodotti'
            ? 'Ecco qualche proposta, a partire da quelle disponibili subito.'
            : 'Ecco i ' . $label . ' che ti consiglio, a partire da quelli disponibili subito.';
    } elseif (!empty($flags['sort_price'])) {
        $intro = 'Ecco i ' . $label . ($count > CHATBOT_MAX_PRODUCT_CARDS ? ' più convenienti' : '') . ', dal prezzo più basso.';
    } elseif ($count === 1) {
        $intro = 'Ho trovato un prodotto.';
    } else {
        $intro = 'Ho trovato ' . $count . ' ' . $label . $below;
    }
    $paragraphs = [$intro];

    $shown = array_slice($results, 0, CHATBOT_MAX_PRODUCT_CARDS);
    $wantsColors = isset($intents['colors']) || !empty($query['colors']);
    $wantsPrice = isset($intents['price']) || isset($intents['cheap']);
    $lines = [];
    foreach ($shown as $result) {
        $product = $result['product'];
        $line = '- **' . $product['title'] . '**';
        if ($wantsPrice) {
            $line .= ' · ' . chatbot_price_text($product);
        }
        if (!empty($result['variants'])) {
            $line .= ': ' . implode(', ', array_slice($result['variants'], 0, 6)) . (count($result['variants']) > 6 ? '…' : '');
        } elseif ($wantsColors && count($product['variant_list']) >= 2 && $count <= 3) {
            $line .= ': ' . implode(', ', array_slice($product['variant_list'], 0, 12)) . (count($product['variant_list']) > 12 ? '…' : '');
        }
        $lines[] = $line;
    }
    $addsInformation = $wantsPrice || $wantsColors || !empty(array_filter(array_column($shown, 'variants')));
    if ($addsInformation) {
        $paragraphs[] = implode("\n", $lines);
    }
    if (!empty($query['colors'])) {
        $paragraphs[] = 'È un\'indicazione basata sui nomi delle tonalità: guarda le foto nella scheda prima di scegliere.';
    }
    if ($count > CHATBOT_MAX_PRODUCT_CARDS) {
        // Si propone solo quello che la domanda non dice già.
        $refinements = [];
        if (empty($query['brands'])) {
            $refinements[] = 'un brand';
        }
        if (empty($query['types'])) {
            $refinements[] = 'un tipo di prodotto';
        }
        if (empty($query['colors'])) {
            $refinements[] = 'un colore';
        }
        if ($query['max_price'] === null && $query['min_price'] === null) {
            $refinements[] = 'un budget, per esempio «sotto i 30 €»';
        }
        if (!empty($refinements)) {
            $paragraphs[] = 'Per restringere la ricerca dimmi ' . chatbot_join($refinements, ' o ') . '.';
        }
    }

    $suggestions = [];
    if (empty($flags['in_stock']) && $count > 1) {
        $suggestions[] = 'Solo quelli disponibili subito';
    }
    if ($query['max_price'] === null && $count > 1) {
        $suggestions[] = 'Quelli sotto i 30 €';
    }
    if ($count === 1) {
        $suggestions = chatbot_product_suggestions($products[0], []);
    }
    $suggestions[] = 'Ci sono offerte?';
    $suggestions[] = 'Come si ordina?';

    return chatbot_response(implode("\n\n", $paragraphs), $products, $suggestions, $products, $catalog);
}

function chatbot_reply_brands(array $query, array $catalog): array
{
    if (!empty($query['types'])) {
        $counts = [];
        foreach ($catalog['products'] as $product) {
            if (chatbot_type_matches($product, $query['types'])) {
                $counts[$product['brand']] = ($counts[$product['brand']] ?? 0) + 1;
            }
        }
        if (empty($counts)) {
            return chatbot_response('Al momento non abbiamo ' . chatbot_types_label($query['types']) . ' in catalogo.', [], CHATBOT_DEFAULT_SUGGESTIONS);
        }
        uksort($counts, fn($a, $b) => [chatbot_featured_rank($a), $a] <=> [chatbot_featured_rank($b), $b]);
        $parts = [];
        foreach ($counts as $brand => $n) {
            $parts[] = $brand . ' (' . $n . ')';
        }
        $first = array_key_first($counts);
        return chatbot_response(
            'Abbiamo ' . chatbot_types_label($query['types']) . ' di ' . count($counts) . ' brand: ' . implode(', ', $parts) . '.' . "\n\nScrivimi il brand che ti interessa e ti mostro i prodotti.",
            [],
            [chatbot_types_label($query['types']) . ' ' . $first, 'Solo quelli disponibili subito', 'Come si ordina?']
        );
    }

    $byCategory = [];
    foreach ($catalog['products'] as $product) {
        $byCategory[$product['category']][$product['brand']] = true;
    }
    $lines = [];
    foreach (CATEGORIES as $slug => $label) {
        if (isset(COMING_SOON_CATEGORIES[$slug])) {
            $lines[] = '- **' . $label . '**: in allestimento (' . implode(', ', COMING_SOON_CATEGORIES[$slug]['brands']) . ' e altri)';
            continue;
        }
        if (empty($byCategory[$slug])) {
            continue;
        }
        $brands = array_keys($byCategory[$slug]);
        sort($brands, SORT_NATURAL | SORT_FLAG_CASE);
        $line = '- **' . $label . '**: ' . implode(', ', $brands);
        if (isset(EXPANDING_CATEGORIES[$slug])) {
            $line .= ' (in arrivo anche ' . implode(' e ', EXPANDING_CATEGORIES[$slug]['brands']) . ')';
        }
        $lines[] = $line;
    }
    return chatbot_response(
        "Ecco i brand del catalogo:\n" . implode("\n", $lines) . "\n\nScrivimi il nome di un brand per vedere i suoi prodotti.",
        [],
        ['Prodotti Rare Beauty', 'Prodotti Charlotte Tilbury', 'Ci sono offerte?']
    );
}

function chatbot_reply_categories(array $catalog): array
{
    $counts = [];
    foreach ($catalog['products'] as $product) {
        $counts[$product['category']] = ($counts[$product['category']] ?? 0) + 1;
    }
    $lines = [];
    foreach (CATEGORIES as $slug => $label) {
        if (isset(COMING_SOON_CATEGORIES[$slug])) {
            $lines[] = '- **' . $label . '**: in allestimento';
        } elseif (!empty($counts[$slug])) {
            $lines[] = '- **' . $label . '**: ' . $counts[$slug] . ' prodotti';
        }
    }
    return chatbot_response(
        "Nel catalogo trovi:\n" . implode("\n", $lines) . "\n\nNel beauty ci sono trucco (viso, occhi, labbra), skincare, profumi e prodotti per capelli. Dimmi cosa cerchi e ti mostro i prodotti.",
        [],
        ['Consigliami un rossetto', 'Skincare disponibile subito', 'Ci sono offerte?']
    );
}

function chatbot_reply_coming_soon(array $query, array $catalog): array
{
    $paragraphs = [];
    $slugs = array_unique(array_values($query['upcoming']));
    if (empty($slugs)) {
        $slugs = isset($query['intents']['clothing']) ? array_keys(COMING_SOON_CATEGORIES) : array_keys(EXPANDING_CATEGORIES);
    }
    $products = [];
    foreach ($slugs as $slug) {
        if (isset(COMING_SOON_CATEGORIES[$slug])) {
            $paragraphs[] = 'La sezione **' . category_label($slug) . '** è in allestimento. ' . COMING_SOON_CATEGORIES[$slug]['description'];
        } elseif (isset(EXPANDING_CATEGORIES[$slug])) {
            $paragraphs[] = EXPANDING_CATEGORIES[$slug]['description'] . ' Brand in arrivo: ' . chatbot_join(EXPANDING_CATEGORIES[$slug]['brands']) . '.';
            foreach ($catalog['products'] as $product) {
                if ($product['category'] === $slug) {
                    $products[] = $product;
                }
            }
            if (!empty($products)) {
                $paragraphs[] = 'Intanto in ' . category_label($slug) . ' trovi già questi prodotti:';
            }
        }
    }
    if (!empty($query['upcoming'])) {
        array_unshift($paragraphs, chatbot_join(array_keys($query['upcoming'])) . ' non è ancora in catalogo.');
    }
    $paragraphs[] = 'Per richieste particolari puoi scrivere direttamente a BeautyDrops.';
    return chatbot_response(implode("\n\n", $paragraphs), $products, ['Cosa è disponibile subito?', 'Ci sono offerte?', 'Che brand avete?'], $products, $catalog);
}

function chatbot_reply_fallback(array $query, ?array $focus, array $catalog): array
{
    $words = array_merge($query['search'], $query['unknown']);
    $intro = !empty($words)
        ? 'Non ho trovato nulla nel catalogo per «' . implode(' ', $words) . '».'
        : 'Non sono sicuro di aver capito.';
    $reply = $intro . " Puoi chiedermi, per esempio:\n"
        . "- «che colori ha il Soft Pinch Blush?»\n"
        . "- «rossetti sotto i 25 €»\n"
        . "- «cosa è disponibile subito?»\n"
        . "- «ci sono offerte?»";
    if ($focus !== null) {
        return chatbot_response($reply, [], chatbot_product_suggestions($focus, []), [$focus], $catalog);
    }
    return chatbot_response($reply, [], CHATBOT_DEFAULT_SUGGESTIONS);
}

/**
 * Nessun prodotto rispetta tutti i filtri: si allenta un filtro alla volta
 * (colore, budget, disponibilità, brand) e si spiega cosa è cambiato.
 */
function chatbot_reply_relaxed(array $pool, array $query, array $catalog, array $flags): array
{
    $label = chatbot_query_label($query);
    $attempts = [];
    if (!empty($query['colors'])) {
        $attempts[] = [['colors' => []], [], 'Non vedo ' . $label . '. Senza il filtro sul colore ho trovato questi:'];
    }
    if ($query['max_price'] !== null || $query['min_price'] !== null) {
        $attempts[] = [['max_price' => null, 'min_price' => null], ['sort_price' => true], 'Nessun risultato per ' . $label . '. Ecco i più convenienti senza il limite di prezzo:'];
    }
    if (!empty($flags['in_stock'])) {
        $attempts[] = [[], ['in_stock' => false], 'In questo momento non ci sono ' . $label . ' disponibili subito, ma questi si possono ordinare:'];
    }
    if (!empty($query['brands']) && (!empty($query['types']) || !empty($query['search']))) {
        $attempts[] = [['brands' => []], [], 'Di ' . chatbot_join(array_keys($query['brands'])) . ' non ho trovato quello che cerchi. Ecco cosa c\'è di simile di altri brand:'];
    }
    foreach ($attempts as [$queryChanges, $flagChanges, $message]) {
        $relaxedQuery = array_merge($query, $queryChanges);
        $relaxedFlags = array_merge($flags, $flagChanges);
        $results = chatbot_rank($pool, $relaxedQuery, $catalog, $relaxedFlags);
        if (!empty($results)) {
            $reply = chatbot_reply_list($results, $relaxedQuery, $catalog, $relaxedFlags);
            $reply['reply'] = $message . "\n\n" . preg_replace('/^[^\n]*(\n\n|$)/', '', $reply['reply'], 1);
            return $reply;
        }
    }
    return chatbot_reply_fallback($query, null, $catalog);
}

function chatbot_reply_skin(?array $focus, array $catalog): array
{
    $reply = 'Per allergie, irritazioni, pelle molto sensibile, gravidanza o allattamento il consiglio migliore è sentire un dermatologo o un farmacista prima di provare un prodotto nuovo.';
    if ($focus !== null) {
        $description = chatbot_first_sentence($focus['description'] ?? '', 420);
        if ($description !== '') {
            $reply .= "\n\nEcco cosa dice la scheda di **" . $focus['title'] . "**:\n" . $description;
        }
        $reply .= "\n\nNella scheda del prodotto trovi tutti i dettagli da mostrare al tuo specialista.";
        return chatbot_response($reply, [$focus], chatbot_product_suggestions($focus, []), [$focus], $catalog);
    }
    return chatbot_response($reply . ' Se mi dici quale prodotto ti interessa, ti mostro cosa riporta la scheda.', [], CHATBOT_DEFAULT_SUGGESTIONS);
}

// ---------------------------------------------------------------------------
// Punto d'ingresso
// ---------------------------------------------------------------------------

/**
 * Risposta dell'assistente a una domanda.
 *
 * @param int $pageProductId prodotto della pagina da cui scrive il cliente (0 se nessuno)
 * @param list<int> $contextIds prodotti dell'ultima risposta, per le domande di seguito
 * @return array{reply: string, products: list<array>, suggestions: list<string>, context: list<int>}
 */
function chatbot_answer(PDO $pdo, string $message, int $pageProductId = 0, array $contextIds = []): array
{
    $catalog = chatbot_load_catalog($pdo);
    $products = $catalog['products'];
    $query = chatbot_parse($message, $catalog);
    $intents = $query['intents'];

    $page = $products[$pageProductId] ?? null;
    $context = [];
    foreach ($contextIds as $id) {
        if (isset($products[$id])) {
            $context[$id] = $products[$id];
        }
    }

    $hasEntities = !empty($query['brands']) || !empty($query['types']) || !empty($query['search']) || !empty($query['description_words']);
    $hasFilters = !empty($query['colors']) || $query['max_price'] !== null || $query['min_price'] !== null;
    $smallTalk = array_intersect_key($intents, ['greeting' => 1, 'thanks' => 1, 'bye' => 1]);
    $onlySmallTalk = !empty($smallTalk) && !$hasEntities && !$hasFilters && empty($query['unknown'])
        && empty($query['upcoming']) && count($smallTalk) === count($intents);

    // Prodotto o gruppo di prodotti a cui si riferisce una domanda senza nomi.
    $focus = null;
    $focusList = [];
    if (!$hasEntities) {
        if ($query['deictic_singular'] && $page !== null) {
            $focus = $page;
        } elseif ($query['deictic_plural'] && count($context) > 1) {
            $focusList = $context;
        } elseif (count($context) === 1) {
            $focus = reset($context);
        } elseif (count($context) > 1) {
            $focusList = $context;
        } elseif ($page !== null && !$query['generic']) {
            $focus = $page;
        }
    }
    // Su una scheda prodotto, le domande su colori, prezzo, abbinamenti e
    // dettagli si riferiscono a quel prodotto anche se scritte in modo generico
    // ("quali colori ci sono?", "cosa ci abbino?").
    $productQuestion = isset($intents['colors']) || !empty($query['colors']) || isset($intents['pair'])
        || isset($intents['price']) || isset($intents['details']) || isset($intents['skin']);
    if ($focus === null && empty($focusList) && $page !== null && !$hasEntities && $productQuestion) {
        $focus = $page;
    }

    if (isset($intents['skin'])) {
        return chatbot_reply_skin($focus, $catalog);
    }
    if ($onlySmallTalk) {
        if (isset($intents['thanks'])) {
            $reply = 'Figurati! Se ti serve altro, sono qui.';
        } elseif (isset($intents['bye'])) {
            $reply = 'A presto e buono shopping su BeautyDrops!';
        } else {
            $reply = 'Ciao! Sono l\'assistente di BeautyDrops: posso dirti che colori ha un prodotto, cosa è disponibile subito, i prezzi e le offerte. Cosa stai cercando?';
        }
        $suggestions = $focus !== null ? chatbot_product_suggestions($focus, []) : CHATBOT_DEFAULT_SUGGESTIONS;
        return chatbot_response($reply, [], $suggestions, $focus !== null ? [$focus] : [], $catalog);
    }
    if (!empty($query['upcoming']) || ((isset($intents['clothing']) || isset($intents['audio'])) && !$hasEntities)) {
        return chatbot_reply_coming_soon($query, $catalog);
    }

    $infoTopics = array_intersect_key($intents, ['order' => 1, 'payment' => 1, 'shipping' => 1, 'returns' => 1, 'contact' => 1]);
    if (!empty($infoTopics) && !$hasEntities && !isset($intents['colors']) && !isset($intents['price']) && !isset($intents['availability'])) {
        return chatbot_response(
            chatbot_reply_info($infoTopics),
            [],
            $focus !== null ? chatbot_product_suggestions($focus, []) : ['Ci sono offerte?', 'Cosa è disponibile subito?', 'Consigliami un blush'],
            $focus !== null ? [$focus] : [],
            $catalog
        );
    }

    if (isset($intents['brands']) && !$hasEntities) {
        return chatbot_reply_brands($query, $catalog);
    }
    if (isset($intents['brands']) && !empty($query['types']) && empty($query['brands']) && empty($query['search'])) {
        return chatbot_reply_brands($query, $catalog);
    }

    $flags = [
        'in_stock' => isset($intents['availability']) && (chatbot_contains_phrase($query['normalized'], 'subito')
            || preg_match('/\b(disponibil\w*|pronta consegna|pronti|in stock)\b/', $query['normalized']) === 1)
            && !chatbot_contains_phrase($query['normalized'], 'ordinabile') && !chatbot_contains_phrase($query['normalized'], 'ordinabili'),
        'orderable' => chatbot_contains_phrase($query['normalized'], 'ordinabile') || chatbot_contains_phrase($query['normalized'], 'ordinabili'),
        'in_offer' => isset($intents['offers']) && ($hasEntities || !empty($focusList)),
        'new' => isset($intents['new']),
        'special' => isset($intents['special']),
        'sort_price' => isset($intents['cheap']) || (isset($intents['price']) && !isset($intents['price_filter']) && ($hasEntities || !empty($focusList))),
        'recommend' => isset($intents['recommend']),
    ];

    // Domanda su un prodotto preciso (la scheda aperta o l'ultimo nominato).
    if ($focus !== null && !$hasEntities) {
        if (isset($intents['pair'])) {
            return chatbot_reply_pairing($focus, $catalog);
        }
        if (isset($intents['offers']) || isset($intents['discount'])) {
            return chatbot_reply_product_offer($pdo, $focus, $catalog);
        }
        $asksAboutProduct = isset($intents['colors']) || isset($intents['price']) || isset($intents['availability'])
            || isset($intents['details']) || isset($intents['cheap']) || !empty($query['colors']) || isset($intents['recommend']);
        if ($asksAboutProduct) {
            return chatbot_reply_product($focus, $query, $catalog);
        }
        if (!empty($infoTopics)) {
            return chatbot_response(chatbot_reply_info($infoTopics), [], chatbot_product_suggestions($focus, []), [$focus], $catalog);
        }
    }

    // Domande generali senza prodotti nominati.
    if (!$hasEntities && empty($focusList)) {
        if (isset($intents['offers'])) {
            return chatbot_reply_offers($pdo, $catalog);
        }
        if (isset($intents['discount'])) {
            return chatbot_response(
                'Lo sconto quantità si applica da solo nel carrello, senza codici: ' . chatbot_quantity_discount_text()
                    . ' sulla stessa referenza, anche scegliendo colori o varianti diversi. In più ci sono le Super Offerte in homepage.',
                [],
                ['Ci sono offerte?', 'Come si ordina?', 'Cosa è disponibile subito?']
            );
        }
        if (isset($intents['categories']) && !$hasFilters) {
            return chatbot_reply_categories($catalog);
        }
        if (isset($intents['pair'])) {
            return chatbot_response('Dimmi con quale prodotto vuoi abbinarlo, per esempio «cosa abbino al Soft Pinch Blush?», oppure apri la sua scheda e chiedimelo da lì.', [], CHATBOT_DEFAULT_SUGGESTIONS);
        }
        if ((isset($intents['colors']) || isset($intents['price']) || isset($intents['details'])) && !$hasFilters
            && !isset($intents['cheap']) && !$flags['in_stock'] && !$flags['new'] && !$flags['special']) {
            return chatbot_response('Di quale prodotto? Scrivimi il nome o il brand, per esempio «che colori ha il Pillow Talk?».', [], CHATBOT_DEFAULT_SUGGESTIONS);
        }
        $catalogWide = $hasFilters || $flags['in_stock'] || $flags['orderable'] || $flags['new'] || $flags['special']
            || isset($intents['cheap']) || isset($intents['recommend']);
        if (!$catalogWide) {
            return chatbot_reply_fallback($query, $focus, $catalog);
        }
    }

    // Ricerca: tra i prodotti dell'ultima risposta se la domanda li riprende,
    // altrimenti in tutto il catalogo.
    $pool = !$hasEntities && !empty($focusList) ? $focusList : $products;
    if (!$hasEntities && empty($focusList) && isset($intents['recommend']) && !$hasFilters && !$flags['in_stock']) {
        $results = chatbot_rank($products, $query, $catalog, ['recommend' => true, 'in_stock' => true]);
        $reply = chatbot_reply_list($results, $query, $catalog, ['recommend' => true]);
        $reply['reply'] = "Volentieri! Per consigliarti meglio dimmi cosa cerchi: labbra, viso, occhi, skincare, profumi o capelli. Intanto ecco qualche proposta disponibile subito:";
        $reply['suggestions'] = ['Consigliami un rossetto', 'Consigliami un siero', 'Consigliami un profumo', 'Ci sono offerte?'];
        return $reply;
    }

    $results = chatbot_rank($pool, $query, $catalog, $flags);
    if (empty($results)) {
        if (!empty($focusList) && !$hasEntities) {
            $what = $flags['in_stock'] ? 'disponibile subito' : ($flags['in_offer'] ? 'in offerta' : 'che corrisponda');
            return chatbot_response(
                'Tra i prodotti che ti ho mostrato non ce n\'è nessuno ' . $what . '. Prova a cercare in tutto il catalogo, per esempio con il tipo di prodotto o il brand.',
                [],
                CHATBOT_DEFAULT_SUGGESTIONS,
                $focusList,
                $catalog
            );
        }
        if (empty($query['search']) && !empty($query['unknown']) && !$hasFilters && empty($query['brands']) && empty($query['types'])) {
            return chatbot_reply_fallback($query, $focus, $catalog);
        }
        return chatbot_reply_relaxed($pool, $query, $catalog, $flags);
    }

    // Un solo prodotto, o uno nettamente più vicino alla ricerca: risposta su quello.
    $top = $results[0];
    $second = $results[1] ?? null;
    $clearWinner = !empty($query['search']) && $top['score'] >= 4.5
        && ($second === null || $top['score'] >= $second['score'] + 2.5);
    if (count($results) === 1 || $clearWinner) {
        if (isset($intents['pair'])) {
            return chatbot_reply_pairing($top['product'], $catalog);
        }
        if (isset($intents['offers'])) {
            return chatbot_reply_product_offer($pdo, $top['product'], $catalog);
        }
        return chatbot_reply_product($top['product'], $query, $catalog, $top['variants']);
    }

    return chatbot_reply_list($results, $query, $catalog, $flags);
}

/**
 * Limite per sessione del browser (CHATBOT_SESSION_HOURLY_LIMIT domande
 * all'ora). Va chiamata con la sessione ancora aperta.
 */
function chatbot_session_allows_question(): bool
{
    $now = time();
    $recent = array_values(array_filter(
        (array) ($_SESSION['chatbot_requests'] ?? []),
        fn($time) => is_int($time) && $time > $now - 3600
    ));
    if (count($recent) >= CHATBOT_SESSION_HOURLY_LIMIT) {
        $_SESSION['chatbot_requests'] = $recent;
        return false;
    }
    $recent[] = $now;
    $_SESSION['chatbot_requests'] = $recent;
    return true;
}
