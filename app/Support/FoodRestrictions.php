<?php

namespace App\Support;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use App\Models\TouristPreference;

/**
 * A traveller's food restrictions, and how well a restaurant meets them. Explained with worked examples in docs/FOOD_RESTRICTIONS.md.
 *
 * Input: the options ticked on the form (halal, vegan, vegetarian) and one optional line of the traveller's own words ("allergic to
 * peanuts", "no pork", "walang hipon"). The words are read by fixed rules, never by an outside service: they can describe an allergy or
 * a religion, so they stay on the server, and the same words always give the same reading. The reading is shown back to the
 * traveller, who confirms or corrects it before a plan is built (interpret()). Nothing is silently dropped: what is not read as a
 * restriction is listed as such, and what cannot be read is kept as written.
 *
 * Mandatory versus flexible. A restriction is mandatory unless it is plainly a taste: "no spicy food", "I don't like mushrooms". A
 * mandatory restriction is a rule, never traded away for a preference.
 *
 * Restaurants are compared in two steps (binary matching, see fit()):
 *   1. Hard filter. A restaurant whose record says "not supported" for a mandatory restriction, or whose own cuisine plainly
 *      contradicts one that no record vouches for, is excluded. It is never offered, not even as an alternative.
 *   2. Food Restriction Match  FRM = matched / selected. Every selected mandatory restriction counts the same (equal importance) and is
 *      binary: m_i = 1 when the restaurant is a confirmed match for restriction i, else 0. Restrictions the traveller did not select never
 *      count. A restaurant is a full match (FRM = 1) when every selected restriction is matched. Only a full match is ever assigned as a
 *      meal stop: the score ranks, it never overrides a mandatory restriction. In the Preference Match the restrictions carry 5 of the 100
 *      points, applied to a destination only where it can be judged (see Recommendation\ContentBased\FoodRestrictionMatch).
 * What counts as a match is a basis question: a verified record always counts; a declared one (the establishment's own word) only
 * when config food_restrictions.trust_declared is on; demonstration data only in demonstration mode, always labelled. "Unknown" never matches.
 *
 * The Recommendation Score factors are not touched; the Preference Match gives food restrictions 5 of its 100 points (see docs/FOOD_RESTRICTIONS.md).
 */
final class FoodRestrictions
{
    public const OPTIONS = ['halal' => 'Halal', 'vegan' => 'Vegan', 'vegetarian' => 'Vegetarian', 'none' => 'None'];

    public const NOTE_MAX = 200;

    /** Trust order of where a restaurant's information comes from; a match is only as good as its weakest source. */
    private const BASIS_RANK = [Record::VERIFIED => 3, Record::DECLARED => 2, Record::DEMONSTRATION => 1, Record::SYNTHETIC => 1];

    /** A vegan or vegetarian traveller is not served by these kinds of kitchen, unless a record says otherwise. */
    private const MEAT_KITCHENS = ['steak', 'lechon', 'bbq', 'barbecue', 'seafood'];

    /**
     * What a typed word means: [label, words that name it, cuisines that plainly contradict it, groups of records that speak to it,
     * and optionally the groups for plainly AVOIDING it when they differ from the allergy's].
     *
     * An allergy needs the kitchen's own allergy accommodation (allergen_*): a vegan or dairy-free dish is not a promise about cross-contact,
     * so neither implies a milk or egg allergy accommodation. Avoiding milk or egg (no milk, lactose intolerance, no eggs) is met by dairy-free
     * (or egg-free) food, or by vegan food, which by definition has neither.
     * A restriction is met when every group has a supported record (any one of the alternatives in a group); a "not supported" record
     * in any group rules the restaurant out. No groups: no record can speak to it, so it can never be confirmed.
     */
    private const TERMS = [
        'peanut' => ['peanuts', ['peanut', 'peanuts', 'mani', 'groundnut', 'groundnuts'], [], [['allergen_peanut']]],
        'nuts' => ['tree nuts', ['tree nut', 'tree nuts', 'nut', 'nuts', 'almond', 'almonds', 'cashew', 'cashews', 'walnut', 'walnuts', 'pili'], [], [['allergen_nuts']]],
        'shellfish' => ['shellfish', ['shellfish', 'shrimp', 'shrimps', 'prawn', 'prawns', 'crab', 'crabs', 'lobster', 'oyster', 'oysters', 'clam', 'clams', 'mussel', 'mussels', 'squid', 'hipon', 'alimango', 'talaba', 'tahong', 'pusit'], ['seafood', 'crab', 'shrimp', 'prawn'], [['allergen_shellfish']]],
        'fish' => ['fish', ['fish', 'tuna', 'tilapia', 'bangus', 'isda'], ['seafood', 'fish', 'tuna'], [['allergen_fish']]],
        'seafood' => ['seafood', ['seafood', 'sea food'], ['seafood', 'fish', 'tuna', 'crab', 'shrimp', 'prawn'], [['allergen_fish'], ['allergen_shellfish']]],
        'egg' => ['eggs', ['egg', 'eggs', 'itlog'], [], [['allergen_egg']], [['allergen_egg', 'vegan']]],
        'dairy' => ['dairy', ['dairy', 'milk', 'lactose', 'cheese', 'gatas'], [], [['allergen_milk']], [['dairy_free', 'vegan']]],
        'gluten' => ['gluten', ['gluten', 'wheat', 'celiac', 'coeliac', 'trigo'], [], [['gluten_free']]],
        'soy' => ['soy', ['soy', 'soya'], [], [['allergen_soy']]],
        'sesame' => ['sesame', ['sesame', 'linga'], [], [['allergen_sesame']]],
        'pork' => ['pork', ['pork', 'baboy', 'lechon', 'liempo', 'bacon', 'ham', 'sisig'], ['lechon', 'pork', 'liempo', 'sisig'], [['pork_free', 'halal_certified']]],
        'beef' => ['beef', ['beef', 'baka'], ['steak'], [['beef_free']], [['beef_free', 'vegetarian', 'vegan']]],
        'chicken' => ['chicken', ['chicken', 'manok'], [], []],
        'meat' => ['meat', ['meat', 'karne'], self::MEAT_KITCHENS, [['vegetarian', 'vegan']]],
        'alcohol' => ['alcohol', ['alcohol', 'liquor', 'beer', 'wine', 'alak'], [], []],
        'msg' => ['MSG', ['msg', 'vetsin'], [], []],
        'spicy' => ['spicy food', ['spicy', 'maanghang', 'chili', 'chilli'], [], []],
    ];

    /** Words of a native language that need the English label, not themselves, in the reading shown back. */
    private const NATIVE = ['hipon', 'alimango', 'talaba', 'tahong', 'pusit', 'baboy', 'isda', 'gatas', 'itlog', 'mani', 'karne', 'alak', 'manok', 'linga', 'trigo', 'sisig', 'liempo', 'vetsin'];

    // ---------------------------------------------------------------------------------------------------------------- input

    /** The ticked options, cleaned: only known ones, "none" only on its own (anything else ticked wins over it). */
    public static function normalise(mixed $selected): array
    {
        $kept = array_values(array_unique(array_filter(
            (array) $selected,
            fn ($key) => is_string($key) && isset(self::OPTIONS[$key]),
        )));
        $real = array_values(array_diff($kept, ['none']));

        if ($real !== []) {
            return $real;
        }

        return $kept === [] ? [] : ['none'];
    }

    /** The typed line, cleaned for storage: no markup or control characters, single spaces, at most NOTE_MAX characters. */
    public static function cleanNote(mixed $text): ?string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', strip_tags((string) $text));
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, self::NOTE_MAX);
    }

    /**
     * The restrictions this trip has: what the traveller confirmed, or, for a plan saved without a confirmation step, everything read.
     *
     * @return list<array<string, mixed>>
     */
    public static function for(TouristPreference $preference): array
    {
        $items = self::combine((array) ($preference->food_restrictions ?? []), $preference->food_restrictions_note);
        $confirmed = $preference->food_restrictions_confirmed;

        if (is_array($confirmed)) {
            $items = array_values(array_filter($items, fn ($r) => in_array($r['key'], $confirmed, true) || ! $r['typed']));
        }

        return $items;
    }

    /**
     * What a choice already covers, so that an overlapping one is not asked (and counted) a second time: a vegan restaurant has no meat, fish,
     * dairy or egg, a vegetarian one none of the meats, a halal one no pork. Only plain avoidance is ever covered: an allergy is never
     * dropped, because avoiding an ingredient is not the same promise as accommodating an allergy to it.
     */
    private const COVERS = [
        'vegan' => ['vegetarian', 'avoid:meat', 'avoid:pork', 'avoid:beef', 'avoid:chicken', 'avoid:fish', 'avoid:shellfish', 'avoid:seafood', 'avoid:dairy', 'avoid:egg'],
        'vegetarian' => ['avoid:meat', 'avoid:pork', 'avoid:beef', 'avoid:chicken', 'avoid:fish', 'avoid:shellfish', 'avoid:seafood'],
        'halal' => ['avoid:pork'],
    ];

    /**
     * Ticked and typed, each once, and a choice the traveller made that another already covers is left out (it would count twice in the binary
     * match). Pass $collapse = false to see everything that was read.
     *
     * @return list<array<string, mixed>>
     */
    public static function combine(array $selected, ?string $note, bool $collapse = true): array
    {
        $found = [];

        foreach (self::normalise($selected) as $key) {
            if ($key !== 'none') {
                $found[$key] = self::option($key, false);
            }
        }

        foreach (self::read($note)['restrictions'] as $restriction) {
            $found[$restriction['key']] ??= $restriction;
        }

        if ($collapse) {
            foreach (self::COVERS as $by => $covered) {
                if (isset($found[$by])) {
                    $found = array_diff_key($found, array_flip($covered));
                }
            }
        }

        return array_values($found);
    }

    /** What was read but is already covered by another choice, as [covered restriction, the choice that covers it]. */
    public static function coveredBy(array $selected, ?string $note): array
    {
        $all = array_column(self::combine($selected, $note, false), null, 'key');
        $kept = array_column(self::combine($selected, $note), 'key');
        $out = [];

        foreach (array_diff(array_keys($all), $kept) as $key) {
            foreach (self::COVERS as $by => $covered) {
                if (isset($all[$by]) && in_array($key, $covered, true)) {
                    $out[] = [$all[$key], $all[$by]];
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function parse(?string $text): array
    {
        return self::read($text)['restrictions'];
    }

    /** The restrictions that are rules, not tastes. */
    public static function mandatory(array $restrictions): array
    {
        return array_values(array_filter($restrictions, fn ($r) => $r['mandatory']));
    }

    /**
     * How the traveller's input is read, to show back before a plan is built.
     *
     * @param  array  $rawSelected  the options exactly as ticked (so "None" together with another can be noticed)
     * @return array{items: list<array<string, mixed>>, ignored: list<string>, conflicts: list<string>, notes: list<string>, hash: string}
     */
    public static function interpret(array $rawSelected, ?string $note): array
    {
        $selected = self::normalise($rawSelected);
        $read = self::read($note);
        $items = self::combine($selected, $note);
        $conflicts = [];
        $notes = [];

        if (in_array('none', $rawSelected, true) && ($selected !== ['none'] || $read['restrictions'] !== [])) {
            $notes[] = 'You ticked None as well as a restriction. We keep the restriction: leaving one out could put you at risk.';
        }

        $keys = array_column($items, 'key');
        foreach (self::coveredBy($selected, $note) as [$covered, $by]) {
            $notes[] = ucfirst($covered['label']).' is already covered by '.$by['label'].', so it is not counted twice. (Allergies are never covered this way.)';
        }

        foreach ($read['permits'] as $term => $words) {
            $against = match (true) {
                in_array('vegan', $keys, true) && in_array($term, ['pork', 'beef', 'chicken', 'meat', 'fish', 'shellfish', 'seafood', 'egg', 'dairy'], true) => 'vegan',
                in_array('vegetarian', $keys, true) && in_array($term, ['pork', 'beef', 'chicken', 'meat', 'fish', 'shellfish', 'seafood'], true) => 'vegetarian',
                in_array('halal', $keys, true) && $term === 'pork' => 'halal',
                in_array('avoid:'.$term, $keys, true) || in_array('allergy:'.$term, $keys, true) => 'no '.$term,
                default => null,
            };
            if ($against !== null) {
                $conflicts[] = 'You wrote that you eat '.$words.', but you also chose '.$against.'. Please change one of them.';
            }
        }

        return [
            'items' => $items,
            'ignored' => $read['ignored'],
            'conflicts' => $conflicts,
            'notes' => $notes,
            'hash' => sha1(json_encode([array_values($rawSelected), $note])),
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------- reading words

    /**
     * Reads the traveller's own words. A clause is a piece between commas, "and", "or", "/" and similar; a clause with no wording of its
     * own ("no pork, seafood") takes the wording of the one before it.
     *
     * @return array{restrictions: list<array<string, mixed>>, ignored: list<string>, permits: array<string, string>}
     */
    private static function read(?string $text): array
    {
        $text = mb_strtolower(trim((string) $text));
        $out = ['restrictions' => [], 'ignored' => [], 'permits' => []];

        if ($text === '' || preg_match('/^(none|n\/a|na|no|nope|wala|wala po|nothing|none po)[.!]*$/u', $text)) {
            return $out;
        }

        $clauses = preg_split('/\s*(?:[,;\n\r\/&+]|\band\b|\bor\b|\bbut\b|\bsaka\b|\bpero\b|\bat\b(?!\s+all))\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $found = [];
        $previous = null;

        foreach ($clauses as $clause) {
            $clause = trim($clause, " \t.!?");

            if ($clause === '' || preg_match('/^(everything|anything|any|ok|okay|all|none|nothing|i eat everything)$/u', $clause)) {
                continue;
            }

            if (preg_match('/\bnon-?(?:vegan|vegetarian|halal)\b/u', $clause)) {
                $out['ignored'][] = '"'.$clause.'": not a restriction.';

                continue;
            }

            $cue = self::cue($clause);
            $terms = self::termsIn($clause);

            if ($cue === 'permit') {
                foreach ($terms as $key => $word) {
                    $out['permits'][$key] = $word;
                }
                $out['ignored'][] = '"'.$clause.'": read as something you eat, not a restriction.';
                $previous = null;

                continue;
            }

            if ($cue === 'not_allergic') {
                $out['ignored'][] = '"'.$clause.'": read as no restriction, because you are not allergic.';
                $previous = null;

                continue;
            }

            if ($cue === 'like') {
                $out['ignored'][] = '"'.$clause.'": a wish, not a restriction.';
                $previous = null;

                continue;
            }

            $typedOptions = self::optionsIn($clause);

            // "no pork, seafood": the second piece is a thing to avoid too.
            if ($cue === null && $terms !== [] && $previous !== null) {
                $cue = $previous;
            }
            $previous = $cue;

            foreach ($typedOptions as $key) {
                $found[$key] ??= self::option($key, true);
            }

            foreach ($terms as $key => $word) {
                $restriction = self::fromTerm($key, $word, $cue);
                if ($restriction !== null) {
                    $found[$restriction['key']] ??= $restriction;
                } else {
                    $out['ignored'][] = '"'.$clause.'": not read as a restriction.';
                }
            }

            if ($terms === [] && $typedOptions === []) {
                $found['text:'.md5($clause)] ??= [
                    'key' => 'text:'.md5($clause), 'label' => mb_substr($clause, 0, 60), 'kind' => 'other', 'mandatory' => true,
                    'groups' => [], 'conflicts' => [], 'typed' => true,
                ];
            }
        }

        $out['restrictions'] = array_values($found);

        return $out;
    }

    /** 'allergy', 'intolerance', 'avoid', 'dislike', 'permit', 'not_allergic', 'like' or null. */
    private static function cue(string $clause): ?string
    {
        if (preg_match('/not allergic|no allerg|walang allerg|hindi allergic|wala koy allerg/u', $clause)) {
            return 'not_allergic';
        }

        if (preg_match('/allerg|alerg|anaphyla|alerhi|alerji|alerdi|alerdyi/u', $clause)) {
            return 'allergy';
        }

        if (preg_match('/intoleran|celiac|coeliac/u', $clause)) {
            return 'intolerance';
        }

        // A dislike is a taste, unless the reason is faith or health ("I don't like pork, it is against my religion").
        if (preg_match('/don\'?t like|do not like|dislike|\bhate|not a fan|\bayaw\b|dili ganahan/u', $clause)) {
            return preg_match('/religio|faith|muslim|islam|doctor|medical|health|diabet|sick|ill\b/u', $clause) ? 'avoid' : 'dislike';
        }

        if (preg_match('/\b(?:i eat|i can eat|i do eat|i also eat|i like eating|can eat|kumakain ako ng|mokaon ko og)\b/u', $clause)
            && ! preg_match('/(?:^|[\s-])(?:no|not|cannot|can\'t|cant|don\'t|dont|doesn\'t|never)\b/u', $clause)) {
            return 'permit';
        }

        if (preg_match('/(?:^|[\s-])(?:no|not|without|avoid|avoiding|never|bawal|walang|wala|dili|hindi|di|cannot|can\'t|cant|don\'t|dont|doesn\'t|doesnt|free)(?=$|[\s.,!-])/u', $clause)) {
            return 'avoid';
        }

        if (preg_match('/\b(?:like|likes|love|loves|prefer|prefers|enjoy|enjoys|favorite|favourite|gusto|mahilig|paborito)\b/u', $clause)) {
            return 'like';
        }

        return null;
    }

    /** @return array<string, string> term key => the words as the traveller wrote them */
    private static function termsIn(string $clause): array
    {
        $hits = [];

        foreach (self::TERMS as $key => [, $words]) {
            foreach ($words as $word) {
                if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').'(?![\p{L}])/u', $clause)) {
                    $hits[$key] ??= $word;
                }
            }
        }

        return $hits;
    }

    /** @return list<string> the form options typed as words ("I am vegan", "halal only") */
    private static function optionsIn(string $clause): array
    {
        $keys = [];

        foreach (['halal', 'vegan', 'vegetarian'] as $key) {
            if (preg_match('/(?<![\p{L}-])'.$key.'(?![\p{L}])/u', $clause)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function fromTerm(string $key, string $word, ?string $cue): ?array
    {
        [$label, , $conflicts, $groups] = self::TERMS[$key];
        // Only an allergy needs the allergy accommodation; plainly avoiding the ingredient has its own, wider groups where there are any.
        $groups = $cue === 'allergy' ? $groups : (self::TERMS[$key][4] ?? $groups);

        if ($key === 'spicy') {
            // Only "no spicy food" and the like. A bare "spicy" is a taste or a wish, not a restriction.
            return in_array($cue, ['avoid', 'dislike'], true) ? [
                'key' => 'avoid:spicy', 'label' => 'no spicy food', 'kind' => 'flexible', 'mandatory' => false,
                'groups' => [], 'conflicts' => [], 'typed' => true,
            ] : null;
        }

        $name = in_array($word, self::NATIVE, true) ? $label : $word;

        if ($cue === 'dislike') {
            return [
                'key' => 'dislike:'.$key, 'label' => 'dislikes '.$name, 'kind' => 'flexible', 'mandatory' => false,
                'groups' => [], 'conflicts' => [], 'typed' => true,
            ];
        }

        $text = match ($cue) {
            'allergy' => $name.' allergy',
            'intolerance' => $name.' intolerance',
            default => 'no '.$name,
        };

        if ($key === 'gluten' && $cue !== 'allergy' && $cue !== 'intolerance') {
            $text = 'gluten-free';
        }

        return [
            'key' => ($cue === 'allergy' ? 'allergy:' : 'avoid:').$key,
            'label' => $text,
            'kind' => $cue === 'allergy' ? 'allergen' : 'avoid',
            'mandatory' => true,
            'groups' => $groups,
            'conflicts' => $conflicts,
            'typed' => true,
        ];
    }

    private static function option(string $key, bool $typed): array
    {
        $base = ['mandatory' => true, 'typed' => $typed];

        return match ($key) {
            'halal' => $base + ['key' => 'halal', 'label' => 'halal', 'kind' => 'halal', 'groups' => [['halal_certified']], 'conflicts' => self::TERMS['pork'][2]],
            'vegan' => $base + ['key' => 'vegan', 'label' => 'vegan', 'kind' => 'vegan', 'groups' => [['vegan']], 'conflicts' => self::MEAT_KITCHENS],
            default => $base + ['key' => 'vegetarian', 'label' => 'vegetarian', 'kind' => 'vegetarian', 'groups' => [['vegetarian', 'vegan']], 'conflicts' => self::MEAT_KITCHENS],
        };
    }

    // ---------------------------------------------------------------------------------------------------------------- restaurants

    /**
     * How a restaurant stands against the restrictions, by binary matching.
     *
     * Each selected mandatory restriction is one yes/no question: is this restaurant a confirmed match for it (1) or not (0)?
     * "Selected" and "satisfied" are different things: a restriction the traveller chose is always counted, whether or not the
     * restaurant satisfies it. Only what the traveller selected counts: restrictions they did not select never lower a score.
     *
     *     Food Restriction Match = matched restrictions / selected restrictions
     *
     * @param  list<array<string, mixed>>  $restrictions
     * @param  array<string, array{support: string, origin: string}>  $states  the restaurant's records by attribute (DietaryInformation::statesFor)
     * @return array{conflict: bool, items: list<array<string, mixed>>, matched: list<array>, unmatched: list<array>, fit: float, full: bool, basis: list<string>, matched_count: int, selected_count: int}
     */
    public static function fit(?Restaurant $restaurant, array $restrictions, array $states): array
    {
        $cuisine = mb_strtolower((string) $restaurant?->cuisine_type);
        $items = $matched = $unmatched = [];
        $conflict = false;
        $basis = [];
        $mandatory = self::mandatory($restrictions);

        foreach ($mandatory as $restriction) {
            [$state, $origin] = self::stateOf($restriction, $states);
            $isMatch = $state === Record::SUPPORTED && self::counts($origin);
            $item = ['restriction' => $restriction, 'state' => $state, 'basis' => $origin, 'matched' => $isMatch];
            $items[] = $item;

            if ($state === Record::NOT_SUPPORTED) {
                $conflict = true;
            } elseif ($state !== Record::SUPPORTED && $cuisine !== '') {
                foreach ($restriction['conflicts'] as $word) {
                    if (str_contains($cuisine, $word)) {
                        $conflict = true;
                    }
                }
            }

            if ($isMatch) {
                $matched[] = $item;
                $basis[] = $origin;
            } else {
                $unmatched[] = $item;
            }
        }

        $selected = count($mandatory);

        return [
            'conflict' => $conflict, 'items' => $items, 'matched' => $matched, 'unmatched' => $unmatched,
            'matched_count' => count($matched), 'selected_count' => $selected,
            'fit' => $selected > 0 ? round(count($matched) / $selected, 4) : 1.0, 'full' => $unmatched === [], 'basis' => array_values(array_unique($basis)),
        ];
    }

    /**
     * The state of one restriction at one restaurant, and where it comes from (the weakest source among the records it rests on).
     *
     * @return array{0: string, 1: ?string}
     */
    public static function stateOf(array $restriction, array $states): array
    {
        if ($restriction['groups'] === []) {
            return [Record::UNKNOWN, null];
        }

        $origin = null;
        $allSupported = true;

        foreach ($restriction['groups'] as $group) {
            $supportedHere = null;
            $firstRow = null;

            foreach ($group as $i => $attribute) {
                $row = $states[$attribute] ?? null;

                if ($i === 0) {
                    $firstRow = $row;
                }
                if ($row === null || $row['support'] !== Record::SUPPORTED) {
                    continue;
                }

                $supportedHere = $supportedHere === null || self::BASIS_RANK[$row['origin']] > self::BASIS_RANK[$supportedHere] ? $row['origin'] : $supportedHere;
            }

            // Any supported alternative meets the group: a vegan restaurant is not ruled out of "vegetarian" because it has no separate
            // vegetarian answer. It is ruled out only when nothing supports it and its first (broadest) alternative is recorded as not supported.
            if ($supportedHere === null && $firstRow !== null && $firstRow['support'] === Record::NOT_SUPPORTED) {
                return [Record::NOT_SUPPORTED, $firstRow['origin']];
            }

            if ($supportedHere === null) {
                $allSupported = false;

                continue;
            }

            $origin = $origin === null || self::BASIS_RANK[$supportedHere] < self::BASIS_RANK[$origin] ? $supportedHere : $origin;
        }

        return $allSupported ? [Record::SUPPORTED, $origin] : [Record::UNKNOWN, null];
    }

    /** Whether information from this source may make a restaurant a confirmed match. */
    private static function counts(?string $origin): bool
    {
        return match ($origin) {
            Record::VERIFIED => true,
            Record::DECLARED => (bool) config('food_restrictions.trust_declared'),
            Record::DEMONSTRATION => (bool) config('food_restrictions.demo_mode'),
            default => false,
        };
    }

    // ---------------------------------------------------------------------------------------------------------------- wording

    /** "halal, no pork and peanuts allergy" */
    public static function list(array $restrictions): string
    {
        $labels = array_values(array_unique(array_column($restrictions, 'label')));

        return count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).' and '.end($labels) : ($labels[0] ?? '');
    }

    /** What a meal row at a confirmed match says about the restrictions. */
    public static function matchNote(array $fit, string $name): ?string
    {
        if ($fit['matched'] === []) {
            return null;
        }

        $restrictions = array_column($fit['matched'], 'restriction');
        $demo = in_array(Record::DEMONSTRATION, $fit['basis'], true);
        // Short: the restaurant's name is already the meal's title. "Meets vegetarian (synthetic data)."
        $text = 'Meets '.self::list($restrictions)
            .($demo ? (DemoPresentation::hidesLabels() ? '. Please confirm with the restaurant.' : ' (synthetic data).') : (in_array(Record::DECLARED, $fit['basis'], true) ? ' (declared by the establishment).' : ' (confirmed).'));

        if (array_filter($restrictions, fn ($r) => $r['kind'] === 'allergen') !== []) {
            $text .= ' Tell them about your allergy.';
        }

        return $text;
    }

    /** The message when no restaurant is confirmed for the restrictions. */
    public static function noMatchMessage(): string
    {
        return 'No restaurants are currently confirmed to accommodate your food restrictions, and open within reach of this meal. Please contact the establishment directly to verify its dietary options before visiting.';
    }
}
