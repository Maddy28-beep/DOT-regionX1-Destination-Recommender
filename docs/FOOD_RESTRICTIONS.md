# Food restrictions and dietary-aware restaurant recommendations

Status: implementation for panel review. The numeric weights below are **proposed design values, subject to panel confirmation**; they are
configuration (`config/food_restrictions.php`), not code.

## What it does

1. The trip form asks for **Food restrictions** (Halal, Vegan, Vegetarian, None; several allowed, None excludes the others) right after
   **Food you would like**. Both are visible by default. An optional line accepts the traveller's own words (English, Tagalog, Bisaya).
2. Typed words are read by fixed rules on our own server (no outside AI service: they can describe an allergy or a religion). The reading is
   shown back; the plan is only built after the traveller confirms, and a conflict ("vegan" with "I eat pork") must be fixed first.
3. Meals are chosen from restaurants confirmed to meet **every** mandatory restriction. If none is, nothing unverified is assigned. The meal is
   left to the traveller with the approved message and a separate, warned list of nearby unconfirmed restaurants.
4. Establishments manage their own dietary information; DOT reviews it and may verify it.

## Data model

* `restaurant_food_preferences` (one row per restaurant and attribute): `support` = `supported` | `not_supported` | `unknown` (no row is Unknown),
  `data_origin` = `verified` | `declared` | `demonstration`, plus source, evidence, check date and halal certificate fields.
* Attributes: halal, vegan, vegetarian, gluten-free, dairy-free, pork-free; allergen handling for peanut, tree nut, shellfish, fish, egg, soy, sesame.
* `restaurants.dietary_description` (free text), `restaurants.is_demonstration`.
* `tourist_preferences.food_restrictions`, `food_restrictions_note`, `food_restrictions_confirmed` (purged with the 30-day anonymous-data purge).
* `itinerary_items.diet_alternatives` (the warned list shown beside a meal with no confirmed restaurant).

Origins: **verified** (DOT, with source, evidence and date; halal also needs a valid certificate), **declared** (the establishment's own word,
reviewed by DOT before it shows), **demonstration** (made-up, exists only in demonstration mode). Declared information is shown, labelled, but only
confirms a match when `FOOD_TRUST_DECLARED=true` (off by default).

## Weights and Dietary Fit

| Kind of restriction | Weight (config) |
|---|---|
| Allergy | 4 |
| Religious / medical / lifestyle (halal, vegan, vegetarian, no pork...) | 3 |
| Flexible preference (taste, liked cuisine) | 1 |

**Hard filter.** A restaurant whose record says *not supported* for a mandatory restriction, or whose own cuisine plainly contradicts one that no
record vouches for (a seafood kitchen for a shellfish allergy), is excluded and never listed, not even as an alternative.

**Dietary Fit** `D = Σ(wᵢ·mᵢ) / Σ(wᵢ)` over the mandatory restrictions and, when named, the liked cuisine (weight 1). `mᵢ` is 1 when the restaurant
is a confirmed match for item i, else 0. A restaurant is a **full match** when every mandatory restriction is matched; only a full match is assigned.

Examples:
* halal (3) met, peanut allergy (4) not met: D = 3 / 7 = 0.43, not a full match, not assigned.
* halal met, liked cuisine missed: D = 3 / (3 + 1) = 0.75, still a full match (a missed taste never blocks it).
* halal and peanut both met, liked cuisine met: D = (3 + 4 + 1) / 8 = 1.00.

Among full matches the order is: a learned Apriori pairing, then not yet used, then higher D, then nearer. The destination **Preference Match** (sum 100) and
**Recommendation Score** weights are unchanged; restaurants are only meal stops.

## Fallbacks never relax a restriction

Budget, distance and the "closest alternatives" ladder do not touch food restrictions: the dietary filter is not a step that can be dropped, and the
meal search radius is the one every meal has. A restaurant farther than that is never brought in to satisfy a restriction.

## Demonstration mode

`FOOD_DEMO_MODE` (default false). Off: demonstration restaurants are invisible to every query (a global scope) and demonstration records are not read, so
nothing demonstrative can reach a real tourist. On: they take part, and every use is labelled "Demonstration data, not verified".
`php artisan restaurants:dietary-demo` shows the plan (dry run), `--apply` writes it (refuses production), `--remove --apply` deletes it.

## Establishment and administrator forms

* Restaurants only: **My Listing > Dietary information**. Three states per attribute, evidence/certificate details, a free description. Defaults to Unknown.
* Saves to the listing draft, goes to DOT with the other changes, and goes live as *declared*. An owner cannot mark anything verified and cannot overwrite a
  verified attribute (the change is ignored and flagged to the reviewer).
* Administrators (audited like every admin action) record verified information in the listing form; it needs source, link, what it says and the date.
* The planner reads these rows live, so a change shows in the next recommendation without any code change.

## Limits

* Allergy safety is never guaranteed; the pages say so wherever a restaurant is named.
* Rule-based reading covers common words and phrases in English, Tagalog and Bisaya, not every phrasing; what is not understood is kept and shown as written, never ignored.
* Restaurants are only meal stops; dietary needs do not change which destinations are recommended.
