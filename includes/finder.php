<?php
/**
 * "Trova il tuo prodotto" (trova.php): dalle risposte a tre o quattro domande
 * ai prodotti del catalogo. Nessun servizio esterno.
 *
 * Zona, genere ed effetto di un prodotto si ricavano da tipo, nome e prima
 * frase della descrizione, quindi i prodotti aggiunti dall'admin entrano da
 * soli. Il nome conta più del tipo, che in catalogo a volte è sbagliato (un
 * rossetto registrato come illuminante). Chi non si riesce a classificare
 * resta fuori: meglio un prodotto in meno che un consiglio inventato.
 *
 * Ogni domanda mostra solo risposte che portano ad almeno un prodotto.
 */
require_once __DIR__ . '/chatbot.php';

/** Con così pochi prodotti rimasti le altre domande non servono più. */
const FINDER_ENOUGH = 4;
/** Prodotti mostrati nella risposta prima di "Vedi tutti". */
const FINDER_MAX_RESULTS = 8;
/** Risposta "non ho preferenze", uguale per tutte le domande. */
const FINDER_ANY = 'tutti';
const FINDER_BUDGETS = [10, 15, 20, 25];

const FINDER_ZONES = [
    'viso' => 'Viso',
    'labbra' => 'Labbra',
    'occhi' => 'Occhi',
    'capelli' => 'Capelli',
    'corpo' => 'Corpo',
];

const FINDER_KINDS = [
    'viso' => [
        'base' => 'Fondotinta, correttori e primer',
        'fissaggio' => 'Ciprie e spray fissanti',
        'guance' => 'Blush e bronzer',
        'luce' => 'Illuminanti',
        'cura' => 'Creme, sieri e maschere',
        'pulizia' => 'Detergenti e struccanti',
    ],
    'labbra' => [
        'gloss' => 'Gloss e oli',
        'colore' => 'Rossetti e tinte',
        'balsamo' => 'Balsami e maschere',
        'matita' => 'Matite e contorno',
    ],
    'occhi' => [
        'mascara' => 'Mascara',
        'ombretto' => 'Ombretti e palette',
        'eyeliner' => 'Eyeliner',
        'contorno' => 'Contorno occhi',
    ],
    'capelli' => [
        'capelli' => 'Cura dei capelli',
    ],
    'corpo' => [
        'crema' => 'Creme e cura del corpo',
        'profumo' => 'Profumi e acque profumate',
        'igiene' => 'Doccia e deodorante',
    ],
];

/**
 * Effetti per zona: etichetta e parole che lo indicano, cercate intere nel
 * nome e nel primo paragrafo della descrizione, in minuscolo e senza accenti.
 */
const FINDER_EFFECTS = [
    'viso' => [
        'luminoso' => ['Luminoso', 'glow\w*|afterglow|luminous|luminizer|lighters|light reflecting|radiant|dew\w*|glazing|eclat|belle mine|healthy light|rosy light|highlight\w*|flawless filter|brightening|luminos\w*|illumin\w*'],
        'opaco' => ['Opaco e levigato', 'matt?e?|invisimatte|blur\w*|blotting|opac\w*|refine'],
        'naturale' => ['Leggero e naturale', 'sheer|tint|naturel\w*|natural\w*|pelle nuda'],
        'idratante' => ['Idratante', 'hydra\w*|idrata\w*|moistur\w*|hyaluronic|water cream|nourrissant|nutri\w*|barrier|facial oil|emulsion'],
        'compatto' => ['Rassodante', 'collagen|firming|peptide|pdrn|revitalisant|exosome|rassoda\w*'],
        'uniforme' => ['Contro le macchie', 'pigment|spotless|vita|niacinamide|txa|glutathione|kojic|macchie|color corrector'],
        'pori' => ['Per pori e brufoletti', 'pores?|porefessional|blackhead|pimple|azelaic|pori|punti neri'],
        'delicato' => ['Per pelle sensibile', 'calming|\w*sensitive|repair|barrier|lenitiv\w*|sensibil\w*'],
        'sole' => ['Con protezione solare', 'spf\w*|sun cream|uv|protezione solare'],
    ],
    'labbra' => [
        'lucido' => ['Lucido', 'gloss\w*|shine|glow\w*|glaze\w*|jelly|lip oil|nectar oil|lucid\w*|specchi\w*'],
        'opaco' => ['Opaco', 'matte|opac\w*'],
        'morbido' => ['Morbido e idratante', 'oil|balm|balsamo|sleeping mask|lip care|nourrissant|nectar|idrata\w*|nutre\w*|ammorbid\w*'],
        'volume' => ['Volumizzante', 'filler|plump\w*|lip boost|collagen lip|volum\w*|rimpolp\w*'],
        'durata' => ['A lunga durata', 'stain|tint|non staining|liquid matte|lunga durata|lunga tenuta'],
    ],
];

/** Nomi che da soli dicono cosa sono, anche se il tipo in catalogo dice altro. */
const FINDER_KNOWN = [
    'gloss bomb ice|fenty beauty ice' => ['labbra' => 'gloss'],
    'airbrush flaw\w+ finish.*' => ['viso' => 'fissaggio'],
    'elf skin 10ml' => ['viso' => 'cura'],
    '.*multi stick' => ['viso' => 'guance', 'labbra' => 'colore'],
    'baume nourrissant universel.*' => ['labbra' => 'balsamo', 'viso' => 'cura'],
    'lip set 2 in one' => ['labbra' => 'balsamo'],
    'dior addict lip glow new version' => ['labbra' => 'balsamo'],
    'makeup remover.*' => ['viso' => 'pulizia'],
    'eye patches.*' => ['occhi' => 'contorno'],
];
/** Effetti che si leggono sulla confezione ma non nel nome in catalogo. */
const FINDER_KNOWN_EFFECTS = [
    'elf skin 10ml' => ['idratante', 'luminoso'],
    'fenty beauty ice' => ['lucido'],
];
/** Effetto tipico di un tipo, per chi non ne ha uno suo nel nome o nella descrizione. */
const FINDER_TYPE_EFFECTS = [
    'cipria' => 'opaco',
    'crema' => 'idratante',
];
/**
 * Una descrizione uguale per così tanti prodotti è una frase generica del tipo
 * ("Gloss per labbra lucide…") e non dice nulla su quel prodotto: si ignora.
 */
const FINDER_GENERIC_DESCRIPTION = 3;

function finder_has(string $text, string $words): bool
{
    return preg_match('/\b(?:' . $words . ')\b/', $text) === 1;
}

/**
 * Dove si usa un prodotto: zona => genere (anche due zone, per le tinte
 * labbra e guance). Vuoto se non è un cosmetico o non si capisce cos'è.
 *
 * @return array<string, string>
 */
function finder_places(array $product): array
{
    $type = (string) ($product['product_type'] ?? '');
    $name = chatbot_normalize($product['name']);

    if ($type === 'accessorio' || finder_has($name, 'card|paper|stickers?|bag|towel|hairband|mirror')) {
        return [];
    }
    foreach (FINDER_KNOWN as $words => $places) {
        if (preg_match('/^(?:' . $words . ')$/', $name) === 1) {
            return $places;
        }
    }
    // Uno stick YSL dalle tonalità di rossetto, in catalogo tra gli illuminanti.
    if ($name === 'highlighter stick' && $product['brand'] === 'YSL') {
        return ['labbra' => 'colore'];
    }

    // Capelli: per i set conta anche l'elenco di quello che contengono.
    $contents = $type === 'set' ? chatbot_normalize($product['description'] ?? '') : '';
    if (in_array($type, ['olio_capelli', 'profumo_capelli'], true) || finder_has($name . ' ' . $contents, 'hair|capelli')) {
        return ['capelli' => 'capelli'];
    }

    if ($type === 'profumo' || finder_has($name, 'perfume|parfum|eau de|cologne')) {
        return ['corpo' => 'profumo'];
    }
    if (finder_has($name, 'body|corpo|bum bum|hand|main|mani')) {
        return ['corpo' => 'crema'];
    }
    if (finder_has($name, 'doccia|shower|savon|sapone|deodorante?')) {
        return ['corpo' => 'igiene'];
    }
    if ($type === 'set' && $product['brand'] === 'Sol de Janeiro') {
        return ['corpo' => 'crema'];
    }

    if ($type === 'mascara' || finder_has($name, 'mascara')) {
        return ['occhi' => 'mascara'];
    }
    if (finder_has($name, 'eyeliner|kajal|eye pencil')) {
        return ['occhi' => 'eyeliner'];
    }
    if ($type === 'ombretto' || finder_has($name, 'eyeshadows?|ombrett\w+')) {
        return ['occhi' => 'ombretto'];
    }
    if (finder_has($name, 'eye cream|eye serum|contorno occhi')) {
        return ['occhi' => 'contorno'];
    }

    $places = [];
    if (in_array($type, ['gloss', 'rossetto', 'matita_labbra'], true)
        || finder_has($name, 'lips?|labbra|gloss|lipsticks?|rossett\w+|liquid matte')) {
        $places['labbra'] = match (true) {
            $type === 'matita_labbra', finder_has($name, 'liner|matita|lip pencil|lip contour') => 'matita',
            finder_has($name, 'sleeping mask|lip balm|glow balm|lip care|lip boost|lip butter') => 'balsamo',
            $type === 'gloss', finder_has($name, 'gloss|oil|jelly') && $type !== 'rossetto' => 'gloss',
            default => 'colore',
        };
    }

    $face = match (true) {
        finder_has($name, 'cheeks?|blush\w*') => 'guance',
        isset($places['labbra']) => null,
        in_array($type, ['blush', 'bronzer'], true) => 'guance',
        $type === 'illuminante', finder_has($name, 'highlighter|luminizer') => 'luce',
        in_array($type, ['fondotinta', 'correttore', 'primer'], true) => 'base',
        in_array($type, ['cipria', 'spray_fissante'], true) => 'fissaggio',
        $type === 'detergente' => 'pulizia',
        in_array($type, ['siero', 'crema', 'maschera'], true) => 'cura',
        finder_has($name, 'pimple patch\w*|facial oil') => 'cura',
        default => null,
    };
    return ($face !== null ? ['viso' => $face] : []) + $places;
}

/**
 * Catalogo beauty pronto per le domande: le colonne pubbliche (mai
 * purchase_price) più 'places' e 'effects' (zona => elenco di effetti).
 *
 * @return list<array>
 */
function finder_catalog(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, category, brand, name, product_type, variants, variant_prices, price, image_path,
                description, is_new_arrival, is_special_edition
         FROM products
         WHERE category = 'cosmetici'
         ORDER BY brand ASC, name ASC, id ASC"
    )->fetchAll();

    $descriptions = array_map(fn(array $p) => chatbot_normalize(first_paragraph($p['description'] ?? null, 400)), $rows);
    $repeated = array_count_values($descriptions);

    $catalog = [];
    foreach ($rows as $index => $product) {
        $places = finder_places($product);
        if ($places === [] || is_brand_unavailable($product['brand'])) {
            continue;
        }
        $name = chatbot_normalize($product['name']);
        $text = $name;
        if ($repeated[$descriptions[$index]] < FINDER_GENERIC_DESCRIPTION) {
            $text .= ' ' . $descriptions[$index];
        }
        $typical = FINDER_TYPE_EFFECTS[$product['product_type'] ?? ''] ?? null;
        $effects = [];
        foreach (array_keys($places) as $zone) {
            foreach (FINDER_EFFECTS[$zone] ?? [] as $effect => [, $words]) {
                if (finder_has($text, $words) || in_array($effect, FINDER_KNOWN_EFFECTS[$name] ?? [], true)) {
                    $effects[$zone][] = $effect;
                }
            }
            if (empty($effects[$zone]) && isset(FINDER_EFFECTS[$zone][$typical])) {
                $effects[$zone] = [$typical];
            }
        }
        $catalog[] = $product + [
            'places' => $places,
            'effects' => $effects,
            'min_price' => chatbot_effective_price($product),
        ];
    }
    return $catalog;
}

/**
 * Dai più adatti da mostrare per primi: in offerta, nuovi arrivi, brand in
 * evidenza; poi un prodotto per brand a turno, così un brand con tante
 * referenze non occupa tutta la risposta.
 *
 * @param list<array> $products
 * @param list<int> $offerIds
 * @return list<array>
 */
function finder_rank(array $products, array $offerIds): array
{
    $order = fn(array $p) => [
        !in_array((int) $p['id'], $offerIds, true),
        !$p['is_new_arrival'],
        chatbot_featured_rank($p['brand']),
        (int) $p['id'],
    ];
    usort($products, fn(array $a, array $b) => $order($a) <=> $order($b));

    $turns = [];
    $seen = [];
    foreach ($products as $product) {
        $turn = $seen[$product['brand']] ?? 0;
        $seen[$product['brand']] = $turn + 1;
        $turns[$turn][] = $product;
    }
    return $turns === [] ? [] : array_merge(...$turns);
}

/** @param list<array> $pool */
function finder_filter(array $pool, string $question, string $zone, string $answer): array
{
    if ($answer === FINDER_ANY) {
        return $pool;
    }
    return array_values(array_filter($pool, fn(array $p) => match ($question) {
        'zona' => isset($p['places'][$answer]),
        'cosa' => ($p['places'][$zone] ?? null) === $answer,
        'effetto' => in_array($answer, $p['effects'][$zone] ?? [], true),
        // Chi ha il prezzo su richiesta compare solo senza un limite di spesa.
        'budget' => $p['min_price'] !== null && $p['min_price'] <= (float) $answer,
    }));
}

/**
 * Risposte possibili a una domanda, con quanti prodotti lasciano.
 *
 * @param list<array> $pool
 * @return array<string, array{label: string, count: int}>
 */
function finder_options(array $pool, string $question, string $zone): array
{
    $labels = match ($question) {
        'zona' => FINDER_ZONES,
        'cosa' => FINDER_KINDS[$zone],
        'effetto' => array_map(fn(array $effect) => $effect[0], FINDER_EFFECTS[$zone] ?? []),
        'budget' => array_combine(FINDER_BUDGETS, array_map(fn(int $max) => 'Fino a ' . $max . ' €', FINDER_BUDGETS)),
    };
    $options = [];
    $lastCount = 0;
    foreach ($labels as $value => $label) {
        $count = count(finder_filter($pool, $question, $zone, (string) $value));
        // Un effetto o un limite di spesa che non cambia nulla non è una scelta.
        $useless = match ($question) {
            'effetto' => $count === count($pool),
            'budget' => $count === count($pool) || $count === $lastCount,
            default => false,
        };
        if ($count > 0 && !$useless) {
            $options[(string) $value] = ['label' => $label, 'count' => $count];
            $lastCount = $count;
        }
    }
    return $options;
}

/**
 * Segue le risposte già date e si ferma alla prima domanda che serve ancora.
 *
 * @param array<string, mixed> $input parametri dell'indirizzo (zona, cosa, effetto, budget)
 * @return array{question: ?string, options: array, answers: array<string, array{value: string, label: ?string}>, pool: list<array>, base: list<array>}
 *         question è null quando si passa ai risultati; pool sono i prodotti
 *         che rispettano tutto, base quelli della zona e del genere scelti.
 */
function finder_run(array $catalog, array $input): array
{
    $pool = $catalog;
    $base = $catalog;
    $answers = [];
    $zone = '';
    foreach (['zona', 'cosa', 'effetto', 'budget'] as $question) {
        if ($question !== 'zona' && count($pool) <= FINDER_ENOUGH) {
            break;
        }
        $options = finder_options($pool, $question, $zone);
        // Un solo genere o un solo effetto: niente da chiedere.
        if ($question !== 'zona' && count($options) < ($question === 'budget' ? 1 : 2)) {
            continue;
        }
        $value = is_string($input[$question] ?? null) ? $input[$question] : '';
        $isAny = $value === FINDER_ANY && $question !== 'zona';
        if (!$isAny && !isset($options[$value])) {
            return ['question' => $question, 'options' => $options, 'answers' => $answers, 'pool' => $pool, 'base' => $base];
        }
        $answers[$question] = ['value' => $value, 'label' => $isAny ? null : $options[$value]['label']];
        if ($question === 'zona') {
            $zone = $value;
        }
        $pool = finder_filter($pool, $question, $zone, $value);
        if ($question === 'zona' || $question === 'cosa') {
            $base = $pool;
        }
    }
    return ['question' => null, 'options' => [], 'answers' => $answers, 'pool' => $pool, 'base' => $base];
}

/**
 * Se i risultati sono pochi, altri prodotti della stessa zona e dello stesso
 * genere: prima con l'effetto scelto, poi dentro la spesa, poi tutti gli altri.
 *
 * @return list<array>
 */
function finder_near(array $run, array $offerIds, int $limit): array
{
    $zone = $run['answers']['zona']['value'] ?? '';
    $found = array_column($run['pool'], 'id', 'id');
    $near = [];
    foreach (['effetto', 'budget', null] as $kept) {
        if ($kept !== null && !isset($run['answers'][$kept]['label'])) {
            continue;
        }
        $candidates = $kept === null ? $run['base'] : finder_filter($run['base'], $kept, $zone, $run['answers'][$kept]['value']);
        foreach (finder_rank($candidates, $offerIds) as $product) {
            if (!isset($found[$product['id']])) {
                $near[$product['id']] = $near[$product['id']] ?? $product;
            }
        }
    }
    return array_slice(array_values($near), 0, $limit);
}

/** Indirizzo della pagina con le risposte date fin qui (e una in più). */
function finder_url(array $answers, array $extra = []): string
{
    $query = array_merge(array_map(fn(array $answer) => $answer['value'], $answers), $extra);
    return url('trova.php' . ($query === [] ? '' : '?' . http_build_query($query)));
}

/**
 * Una foto per ogni risposta, presa dal catalogo: il primo prodotto adatto
 * che non sia già usato da un'altra risposta.
 *
 * @param array<string, array> $options
 * @return array<string, string> risposta => percorso della foto
 */
function finder_photos(array $pool, string $question, string $zone, array $options, array $offerIds): array
{
    $photos = [];
    foreach (array_keys($options) as $value) {
        foreach (finder_rank(finder_filter($pool, $question, $zone, (string) $value), $offerIds) as $product) {
            if (!empty($product['image_path']) && !in_array($product['image_path'], $photos, true)) {
                $photos[$value] = $product['image_path'];
                break;
            }
        }
    }
    return $photos;
}
