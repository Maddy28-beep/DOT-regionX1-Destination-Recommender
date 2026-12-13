# Food restrictions and dietary-aware restaurant recommendations

Status: live. **Final weighting decision (research team, 2026-12): Food Restrictions carry 5% of the Preference Match, and each selected
restriction is a binary match (1 or 0) with equal importance.** This replaces the earlier 4-3-1 Dietary Fit weights.

## What it does

### Combined strict eligibility implementation

The assignment authority is `RestaurantFoodEligibility`, called by the scheduler, listing filters and final
`RestaurantMealGuard`. The older attribute helpers described below remain useful for displaying records; they
cannot establish an automatic meal recommendation on their own. A declared or stale claim is unknown for
assignment even when the legacy `FOOD_TRUST_DECLARED` display option is enabled.

Every allergy and every combination requires one structured, reviewed meal option meeting all requirements
together. Separate dietary flags cannot be combined into an invented meal. The versioned contract is
`docs/restaurant-food-evidence.schema.json`. Evidence must be current within 180 days, have a named HTTPS
source, and include reviewed ingredients and preparation; allergies also require explicit accommodation and
cross-contact notes. Halal additionally needs a complete certificate valid on the meal date. Missing evidence
is unknown, while a documented conflict is incompatible; neither may be assigned.

`FoodRestrictionNormalizer` interprets the original text again on each generation or revalidation. It uses local
English, Filipino and Cebuano aliases, selected spelling corrections and explicit custom ingredient names.
Unresolved wording requires clarification. Nomic embeddings, cosine similarity and Ollama do not interpret
allergies. They cannot supply missing food evidence or prove allergy safety.

The administrator's persistent global switch is resolved by `FoodDemoSession`; all food paths read
`config('food_restrictions.demo_mode')`. Synthetic evidence qualifies only while that mode is on, with visible
demonstration labels. A final response veto uses `FoodDemoSession::currentlyOn()` when the setting changes
during generation. Existing saved, shared and calendar paths revalidate against current restrictions and mode.
Keeping a private plan clears sensitive food answers and requires reconfirmation before automatic meals.

Fallback retains the existing geographic search limits but also checks the current route anchor, slow-end
return travel time, at least 30 minutes for dining, full opening hours and the daily driving allowance. Nearby
unconfirmed directory alternatives are labelled as unconfirmed and are never assigned meals. No adequate
option means a manual meal arrangement. The existing 5% food weight and all recommendation weights remain
unchanged; a score can never override eligibility.

Synthetic evidence maintenance: `php artisan demo:meal-evidence --apply` refreshes simulated recipes only.
Review before 180 days elapse; this command must never be used as proof that a real restaurant is compatible.

1. The trip form asks for **Food restrictions** (Halal, Vegan, Vegetarian, None; several allowed, None excludes the others) right after
   **Food you would like**. Both are visible by default. An optional line accepts the traveller's own words (English, Tagalog, Bisaya).
2. Typed words are read by fixed rules on our own server (no outside AI service: they can describe an allergy or a religion). The reading is
   shown back; the plan is only built after the traveller confirms, and a conflict ("vegan" with "I eat pork") must be fixed first.
3. Meals are chosen from restaurants confirmed to meet **every** mandatory restriction. If none is, nothing unverified is assigned. The meal is
   left to the traveller with the approved message and a separate, warned list of nearby unconfirmed restaurants.
4. Establishments manage their own dietary information; DOT reviews it and may verify it.
5. On a restaurant's public page there is one **Dietary information** section (the main options with their evidence, then the other attributes), and the
   owner's checklist suggests adding it (optional, never required).

## Data model

* `restaurant_food_preferences` (one row per restaurant and attribute): `support` = `supported` | `not_supported` | `unknown` (no row is Unknown),
  `data_origin` = `verified` | `declared` | `demonstration`, plus source, evidence, check date and halal certificate fields.
* Attributes: halal, vegan, vegetarian, gluten-free, dairy-free, pork-free; allergen handling for peanut, tree nut, shellfish, fish, egg, soy, sesame.
* `restaurants.dietary_description` (free text), `restaurants.is_demonstration`.
* `tourist_preferences.food_restrictions`, `food_restrictions_note`, `food_restrictions_confirmed` (purged with the 30-day anonymous-data purge).
* `itinerary_items.diet_alternatives` (the warned list shown beside a meal with no confirmed restaurant).
* `itinerary_items.meal_match` (json: the restaurant score, threshold stage and what is not matched; the only schema change of the 5% revision, additive and nullable).

Origins: **verified** (DOT, with source, evidence and date; halal also needs a valid certificate), **declared** (the establishment's own word,
reviewed by DOT before it shows), **demonstration** (made-up, exists only in demonstration mode). Declared information is shown, labelled, but only
confirms a match when `FOOD_TRUST_DECLARED=true` (off by default).

## Weighting: 5% of the Preference Match, binary matching

### Preference Match weight distribution (sum = 100)

| Category | Before | Now |
|---|---|---|
| Travel purpose | 15 | 14 |
| Visitor type | 8 | 8 |
| Budget | 15 | 14 |
| Accommodation type | 7 | 7 |
| Duration of stay | 8 | 8 |
| Distance | 15 | 14 |
| Health and accessibility | 10 | 10 |
| Interest | 22 | 20 |
| Demographic | 0 | 0 |
| **Food restrictions** | 0 | **5** |
| **Total** | 100 | **100** |

Rationale: the 5 points were taken from the four largest categories (1 each from travel purpose, budget and distance, 2 from interest), roughly 7-9% of
each, so the order of importance is unchanged (interest still leads) and the small categories, which already carry little, are not squeezed. The weights
are a constant in `ContentBasedRecommendationService::PM_WEIGHTS`, checked by a test to add up to exactly 100. The Recommendation Score factor weights
(PM 0.30, RS 0.20, PS 0.20, DS 0.15, AS 0.15) are unchanged.

### Two different binaries

* **The tourist's selection** is binary per restriction: selected (1) or not (0). Only selected restrictions are ever counted. A restriction the
  traveller did not select never lowers a score. Typed words are read into the same list (confirmed by the traveller first).
* **The restaurant's match** is binary per selected restriction: the restaurant is a *confirmed* match for it (1) or not (0). A selected restriction does
  not mean a restaurant satisfies it. Supported + verified counts; declared counts only when `FOOD_TRUST_DECLARED`; demonstration data only in
  demonstration mode; Unknown and Not supported are 0.

All selected restrictions count the same (an allergy is not worth more than halal): they are all rules, and a restaurant either meets a rule or does not.

### How restrictions relate to each other

Restrictions are not independent words. The engine knows what one already means for another, so a traveller is never penalised for saying the same
thing twice, and an allergy is never mistaken for a preference.

| The traveller chooses | A restaurant meets it when | Not enough |
| --- | --- | --- |
| Vegan | it records vegan as supported | vegetarian alone |
| Vegetarian | it records vegetarian **or vegan** as supported (vegan food is vegetarian) | |
| Halal | it records halal as supported | pork-free alone: **no pork never means halal** |
| No pork | pork-free or halal | |
| No milk, no dairy, lactose intolerance (ingredient **avoidance**) | dairy-free **or vegan** | vegetarian (vegetarian food can contain milk) |
| No eggs (avoidance) | egg-free accommodation **or vegan** | |
| Milk allergy, egg allergy, peanut allergy... (an **allergy**) | the restaurant's own allergy accommodation for that allergen | vegan or dairy-free: they say what is in the food, not how the kitchen handles cross-contact |

**Redundant choices are counted once.** Vegan already means no milk, dairy, egg, meat or seafood; vegetarian already means no meat or fish; halal already
means no pork. If the traveller also types one of those, the reading says it is covered ("No milk is already covered by vegan, so it is not counted
twice") and it is left out of the list of selected restrictions, so the binary match is not distorted (vegan plus "no milk" is one restriction, not two).
Allergies are never covered this way: vegan plus a milk allergy is two restrictions, and the second needs a restaurant that confirms milk-allergy care.

**A group is met by any supported alternative.** Where one need can be met by more than one record (vegetarian by vegetarian or vegan), a
*not supported* answer on one of them does not undo a *supported* answer on the other: a vegan-only restaurant that records no separate vegetarian
answer is still vegetarian. A restriction is ruled out only when nothing supports it and the broadest record says *not supported*.

### Formula

    Food Restriction Match (FRM) = matched restrictions / selected restrictions          0 <= FRM <= 1
    Weighted contribution        = FRM x 5   (points out of the 100 of the Preference Match)

### Where it applies (destinations are not restaurants)

A destination has no dietary record. What the restrictions mean for it is whether a meal near it can meet them: **FRM of a destination is the best FRM
among the restaurants within `FOOD_NEARBY_KM` (default 5 km), ignoring restaurants a record rules out.** The category is **not applicable**, and is left
out rather than scored zero, when:

* the traveller selected **None** or nothing (no restriction to match), or
* no restaurant near the destination has any dietary information on file (nothing to judge by: not knowing is not a failing).

When it is not applicable, the 5 points are removed and the other categories are scaled to fill 100 (`PM = sum(w.s) / sum(w)` over the applicable
categories), so no place is penalised for what we cannot say, and none is given a dietary score it did not earn. Destinations that serve no food
simply have no restaurant with information near them and are unaffected. (Code: `Recommendation\ContentBased\FoodRestrictionMatch`.)

### Sample calculations

Traveller selects halal and vegan (2 restrictions).
* The best restaurant near a destination is verified halal, nothing about vegan: FRM = 1 / 2 = 0.5, contribution 0.5 x 5 = **2.5** of 100 points.
* Another destination has a restaurant verified halal and vegan: FRM = 2 / 2 = 1, contribution **5.0**.
* A third has only restaurants with nothing on file: not applicable. Its Preference Match uses the other 95 points scaled to 100.
* A restaurant verified halal but a record says *not supported* for vegan: excluded (hard filter), not counted at all.

Traveller selects halal, vegan and a peanut allergy: a restaurant meeting halal only has FRM 1 / 3 = 0.33 (contribution 1.67); meeting all three, FRM 1 (5.0).

### The score never overrides a restriction

* **Hard filter.** A restaurant whose record says *not supported* for a selected restriction, or whose own cuisine plainly contradicts one that no record
  vouches for (a seafood kitchen for a shellfish allergy), is excluded and never listed, not even as an alternative.
* **Meal assignment is a yes/no, not a score.** A restaurant is a *full match* only when FRM = 1 (every selected restriction matched). Only a full match is
  assigned as a meal stop, whatever any destination's or restaurant's score is. With none, nothing unverified is assigned (the approved message and the
  warned list appear). The 5% therefore only helps rank destinations; it cannot pay for an unmet restriction.
* Fallbacks (below) cannot relax it either.

## Restaurant recommendation score and adaptive threshold

Restaurants used to be picked by a separate rule (nearest first, with tie-breaks), not by a score, so a threshold had nothing to apply to. A meaningful
score is therefore defined first (`Itinerary\RestaurantScore`), and the threshold is applied to that.

**Step 1, eligibility (a gate, not a score).** A restaurant is eligible only if no record rules it out and **FRM = 1**: every selected mandatory
restriction is confirmed for it. Mandatory restrictions are never a weight, so nothing below can buy one back.

**Step 2, score of an eligible restaurant, from the flexible preferences only:**

    R = sum(w_k * s_k) / sum(w_k)      over the components that apply, 0 <= R <= 1

| Component | s | Weight (config) | Applies when |
|---|---|---|---|
| Proximity (distance) | 1 - km / 10 (the meal search radius), clamped to 0..1 | 50 | always |
| Preferred cuisine | 1 if it serves it, else 0 | 25 | the traveller named a cuisine |
| Budget | 1 same price tier, 0.5 one tier off, 0 two or more | 25 | the restaurant's price tier is recorded |

A component that does not apply is left out and the others scale to fill (so no cuisine named, or no price recorded, is not a penalty).

**Step 3, adaptive threshold (configurable: `food_restrictions.restaurant.thresholds`).**

| Stage | Threshold | Meaning |
|---|---|---|
| 0 | R >= 0.75 | full match of the traveller's preferences. No notice. |
| 1 | R >= 0.60 | first relaxation |
| 2 | R >= 0.45 | second relaxation |
| 3 | none reached | closest eligible restaurant (still meets every restriction) |

The best stage any eligible restaurant reaches is used; within that stage the existing order applies (learned pairing, not yet used, liked cuisine, nearer).
Below stage 0 the traveller is told, on the plan and on the meal: *"We couldn't find restaurants that fully match your preferences. Here are the closest
available alternatives that you may consider."*, with what is not matched (not among the nearest, not the cuisine asked for, prices off budget).

Rationale for the values: with the 10 km search radius, proximity alone reaches 0.75 within 2.5 km, 0.60 within 4 km and 0.45 within 5.5 km, so the stages
read as "close", "reasonable" and "far but still the best there is"; the 0.15 steps leave room for cuisine and budget to lift a farther restaurant into a stricter
stage. They are example-style values chosen from this scoring scale and the dataset (restaurants are within 10 km by construction), and are configuration, not code.

**What is and is not relaxed.** Only distance, preferred cuisine and budget (and other non-mandatory preferences) are relaxed. A mandatory restriction or
allergy is never relaxed: a restaurant that does not confirm it is not scored, not assigned, and appears at most in the separate, labelled list of
*unconfirmed* nearby restaurants. When nothing eligible exists even after relaxation the meal stays the traveller's own choice, with the approved message and that list.
The same threshold logic applies to meals planned for travellers with a mandatory restriction. For travellers who selected None (or nothing) there is no restriction to
fail, the usual nearest-first choice already always yields a restaurant when one is open in range, and nothing is scored or flagged.

### Sample calculations

Traveller: halal, wants Japanese, budget Mid-range. All restaurants below are verified halal (eligible).

| Restaurant | km | Proximity | Cuisine | Budget | R |
|---|---|---|---|---|---|
| A, Cafe, Mid-range | 0.5 | 0.95 | 0 | 1 | (47.5 + 0 + 25) / 100 = 0.725 |
| B, Japanese, Mid-range | 3.0 | 0.70 | 1 | 1 | (35 + 25 + 25) / 100 = 0.85 |

B reaches stage 0 (0.85 >= 0.75), A only stage 1, so B is chosen although A is nearer, with no notice.
If only A existed: R = 0.725 is stage 1 (>= 0.60) and the notice appears, A still being a confirmed halal restaurant.
Only one restaurant at 7.5 km (R = 0.25): stage 3, assigned as the closest eligible, with the notice.
A restaurant 0.1 km away with nothing on file for halal: not eligible, never assigned, whatever its R would be.

Among eligible restaurants the order within a stage is: a learned Apriori pairing, then not yet used, then the cuisine the traveller likes, then nearer.

## Fallbacks never relax a restriction

Budget, distance and the "closest alternatives" ladder do not touch food restrictions: the dietary filter is not a step that can be dropped, and the
meal search radius is the one every meal has. A restaurant farther than that is never brought in to satisfy a restriction.

## Variety in meals (no restaurant on repeat)

**Why it was needed.** The meal planner chose the best restaurant and looked only 1 km past the nearest one for an unused alternative, and it only
remembered *whether* a restaurant had been used. On trips with few qualifying restaurants the same one or two came back for breakfast, lunch and dinner
on every day (before the change, 40 trips: 40% of the restaurant meals were repeats, 38 meals in a row were the same restaurant as the one before).

**What it does now.** Variety only ever *orders* restaurants that already qualify: mandatory restrictions met, open at that time, inside the 10 km meal
radius and, on a dietary trip, inside the threshold stage reached (75, 60, 45 or closest). The Preference Match formula, the 5% weight and the thresholds
are untouched. Among the qualifying restaurants within `food_restrictions.variety_km` (3 km, env `FOOD_VARIETY_KM`) of the nearest one, the planner takes
the one with the lowest rank, compared in this priority order (a priority list, not weights):

1. not the restaurant of the meal just before;
2. not already used earlier the same day;
3. used the fewest times on the whole trip;
4. serves the cuisine the traveller asked for;
5. nearest.

A learned restaurant pairing is kept unless it would repeat the meal just before or one already eaten that day. Repetition is allowed whenever nothing
else qualifies, so variety never creates a fallback meal and never brings in a restaurant that does not meet a restriction.

**Why 3 km, and what it does and does not change.** The look-ahead only widens *which already-qualifying restaurants are compared*. It does not touch
the Preference Match, the 5% weight, the 14/8/14/7/8/14/10/20/0/5 distribution, the restaurant score (proximity 50, cuisine 25, budget 25) or the
75/60/45/closest thresholds, and it cannot admit a restaurant the gate has refused: the gate (mandatory restrictions, hours, region, 10 km radius) and the
threshold stage are decided first, and the variety ranking only orders what is left. The old window was 1 km, meant as "about as close" for breaking
cuisine ties; in a region with a handful of qualifying restaurants spaced a few km apart it left exactly one candidate, so that one was chosen at every
meal. 3 km is about a 5 to 10 minute drive, small next to the 10 km radius every meal already accepts, so a few more restaurants compete without a long
detour. Measured on 26 trips (3, 5 and 7 days, six origins): 1 km gave 43.6% repeated restaurant meals, 3 km 32.6% and 5 km 32.2%, with the same number
of fallback meals. The gain past 3 km is under half a point while the detour keeps growing, so 3 km is used. It is one setting (`FOOD_VARIETY_KM`).

## Allergies, ingredients and everyday words

Allergies and ingredient needs are recognised from English, Filipino and Bisaya wording, for example "Allergic to peanuts", "Allergy sa mani",
"Bawal ang mani", "Dili ko pwede og mani", "No milk", "Bawal ang gatas", "Dili ko pwede og seafood", "Bawal ang baka", "May alerhiya ako sa itlog".
"Allergy" wording is read as an allergy (needs the restaurant's allergy accommodation); "no", "bawal" or "dili" wording is read as ingredient avoidance.
Both are mandatory and are shown for the traveller's confirmation, so an ambiguous phrase is checked rather than guessed. Words that cannot be read
("kosher", "low sodium") are never dropped: they are listed as "cannot be verified" and no restaurant is ever confirmed for them.
Beef has its own "Beef-free" record; beef avoidance is also met by vegetarian or vegan food.

The demonstration dataset gives every restaurant, on top of its profile, a few more of: peanut, tree nut, shellfish, fish, milk, egg, soy, sesame allergy
accommodations, gluten-free, dairy-free and beef-free, each to about 35% of the restaurants by a fixed hash of (restaurant, attribute). It never overrides
a profile's own answer and leaves the "unknown" and "partial" fixtures and the meat house alone. They exist only inside the demonstration overlay.

### Measured with identical routes (before vs after the variety ranking)

To keep route generation out of the comparison, the same 40 trips (1, 3, 5 and 7 days; none, halal, vegan, vegetarian, halal+vegan, typed allergies; Davao City,
Marfori, Tagum, Mati, Samal and Digos origins; Dec 14 start, same preferences, same demonstration dataset) were planned twice by the same server, once with
the previous meal-selection code and once with the new, swapped in between runs. A second run of the new code gave the same route in 40 of 40 trips, and the
before and after runs gave the same route (same destinations, stays and travel, in the same order) in 40 of 40 trips, so only the restaurant choice differs.

| Over the 40 trips | Before | After |
| --- | --- | --- |
| Meals | 496 | 496 |
| Meals with a restaurant assigned | 381 | 381 |
| Fallback meals ("(your choice)") | 103 | 103 |
| Unique restaurants (summed per trip) | 227 | 268 |
| Repeated restaurant meals | 154 (40.4%) | 113 (29.7%) |
| Same restaurant at two meals in a row | 38 | 1 |
| Same restaurant twice on one day | 30 | 0 |

The assigned and fallback counts are identical: variety changes *which* qualifying restaurant is used, never whether one is used. What remains is
mostly data: Digos, Mati and Tagum have 3 to 6 qualifying restaurants within reach, so a 5-day trip must reuse them.

### Reproducible five-day trips (halal + vegan with typed allergies)

Demonstration mode on (admin session). Common answers: Family, Leisure, first-time visitor, Mid-range, Hotel, Moderate distance, interests Food Tourism and
Nature & Adventure; start Mon 14 Dec 2026 7:30 AM, end Fri 18 Dec 2026 6:00 PM. Tick Halal and Vegan, type the words below, press Continue and confirm.

| Starting from | Typed | Restaurant meals | Different restaurants | Fallback meals |
| --- | --- | --- | --- | --- |
| Ma-a, Talomo, Davao City | `milk allergy` | 12 of 14 | 7 | 2 |
| Ma-a, Talomo, Davao City | `allergic to peanuts` | 11 of 14 | 4 | 3 |
| Marfori Heights, Davao City | `Allergy sa mani` (Filipino) | 10 of 14 | 2 | 4 |
| Marfori Heights, Davao City | `peanut allergy, shellfish allergy` | 5 of 14 | 1 | 9 |

The first row is the best demonstration. The last two show a legitimate limit: only 8 of the 121 demonstration restaurants are halal, vegan and
peanut-allergy accommodating, and only 2 of them are within reach of Marfori, so the planner repeats them and leaves the rest as "(your choice)" instead of
bending a mandatory restriction.

### Demonstration dataset distribution (121 restaurants)

| Attribute | Supported | Not supported | Unknown |
| --- | --- | --- | --- |
| Halal | 43 (35.5%) | 21 | 57 |
| Vegan | 27 (22.3%) | 80 | 14 |
| Vegetarian | 78 (64.5%) | 33 | 10 |
| Gluten-free | 46 (38.0%) | 0 | 75 |
| Dairy-free | 65 (53.7%) | 0 | 56 |
| Pork-free | 97 (80.2%) | 6 | 18 |
| Beef-free | 44 (36.4%) | 0 | 77 |
| Peanut allergy | 52 (43.0%) | 0 | 69 |
| Tree nut allergy | 48 (39.7%) | 0 | 73 |
| Shellfish allergy | 34 (28.1%) | 19 | 68 |
| Fish allergy | 36 (29.8%) | 19 | 66 |
| Milk allergy | 54 (44.6%) | 0 | 67 |
| Egg allergy | 63 (52.1%) | 0 | 58 |
| Soy allergy | 50 (41.3%) | 0 | 71 |
| Sesame allergy | 41 (33.9%) | 0 | 80 |

Profiles: seafood house 19, halal+vegan+vegetarian 18, vegetarian 14, halal+vegetarian 11, allergy-friendly 10, vegan 9, halal only 8, no pork 6, halal with
allergy accommodations 6, gluten- and dairy-free 6, meat house 6, partial information 4, unknown 4.

Restaurants supporting every one of: halal + vegan 18; halal + vegetarian 35; vegan + dairy-free 27; halal + peanut 21; vegan + peanut 12;
halal + vegan + peanut 8; halal + shellfish 16; vegetarian + egg 55; vegan + milk 23; gluten-free + dairy-free 24; pork-free + beef-free 43;
peanut + tree nut 27; peanut + shellfish + milk 20.

By region (restaurants / halal / vegan / vegetarian / peanut / shellfish / milk): Davao City 67/20/12/41/29/20/24; Davao de Oro 20/8/4/14/10/7/10;
Davao Oriental 13/6/3/9/3/3/8; Davao del Sur 6/3/2/5/3/2/3; Davao del Norte 5/2/2/3/1/0/2; Davao Occidental 5/2/2/3/4/2/4; Samal 5/2/2/3/2/0/3.
By meal period (open at 7:30 / 12:00 / 18:30): 55 / 119 / 118 restaurants; halal 17 / 43 / 41, vegan 10 / 27 / 27, peanut 22 / 52 / 50.
Only 55 restaurants open for breakfast, which is why breakfast has the fewest choices.

## Shareable demonstration link (for a panel, on any device)

A DOT administrator can hand out a temporary link so that anyone, on any phone, laptop or browser, can use the trip planner with the demonstration
dietary data. No account is needed and the link gives no administrative rights.

**Generate and share it**
1. Sign in at `/portal/login` as a DOT administrator and open **Food demo mode** in the left menu (`/portal/admin/food-demo`).
2. Under **Shareable demonstration link** choose **Access expiration** (1 hour, 4 hours, 24 hours, 3 days or 7 days; pick one that covers the defense), optionally
   add a label such as "Capstone panel", and press **Generate Demo Link**.
3. The new link appears in the list marked **Active**. Press **Copy Demo Link** and send it (chat, email), or open **Show QR code** and let a phone scan it.
4. Anyone who opens it lands on the trip planner with a yellow banner at the top: "Demonstration mode: dietary information is made-up sample data, not real
   (simulated, not verified)." Itinerary meals show "Demonstration data" labels. **Exit demonstration** in the banner ends it for that browser.
5. When the defense is over press **Revoke Demo Access**. Every device loses demonstration mode on its next page, and the link opens a "no longer valid" page.

**How it works and what it cannot do**
- Opening the link stores only the link's id in that browser's own server-side session. On every request the server checks that the link is still active, so
  expiry and revocation take effect at once. The secret is in the address only once (the page redirects away from it), is stored hashed for lookup and
  encrypted for the administrator's copy button, and a wrong, expired or revoked link all give the same "no longer valid" page.
- It switches on the same in-memory demonstration dataset and the same recommendation engine as the administrator's own switch: the 5% binary food-restriction
  weight, the 75/60/45% thresholds then closest eligible, mandatory restrictions never relaxed, variety, typed allergies. Nothing is copied or re-implemented.
- It carries no sign-in: the visitor is not an administrator, cannot reach any `/portal/admin` page, and cannot create or revoke links. Creating and revoking
  links are recorded in the audit log.
- Nothing simulated is written as a restaurant record. Ordinary tourists, other devices without the link, and background jobs are unaffected.
- Each device has its own session, so any number of devices can use one link at the same time. A session ends when the link expires or is revoked, when the
  visitor presses **Exit demonstration**, or when the browser's session lapses (2 hours without activity).

## Demonstration mode and the demonstration dataset

**Why it exists.** On the live site only four restaurants have verified dietary answers (vegetarian and vegan, none halal), so almost every real halal
meal correctly falls back to "no confirmed restaurant". To show the whole feature at the defense, every existing restaurant is given **made-up** dietary
answers by `App\Support\DemoDietaryDataset`.

**How it is kept safe.**

* It is an overlay computed in memory: nothing is written to the database, no restaurant is added or changed (names, places, cuisines, prices, hours stay), so
  there is nothing to clean up, nothing to duplicate and nothing that can leak into the live data. (Dietary rows are unique per restaurant and attribute, so
  storing the overlay would have meant overwriting real "unknown" records.)
* It exists only while demonstration mode is on for the request. Two things switch it on: the server setting `FOOD_DEMO_MODE` (for a local copy; **off
  everywhere else**), or **DOT Admin > Food demo mode**, which switches it on for the signed-in administrator's own session only. A tourist, an
  establishment owner, a crawler or a queued job never has it, whatever they send (the flag lives in the server-side session and is dropped unless an
  administrator is signed in). Each switch is recorded in the audit log, and signing out ends it.
* Every answer is origin "demonstration": shown as "Demonstration data, not real", never counted as verified or declared. A genuine record of the same
  attribute always wins over the overlay.
* While it is on, every page carries a banner ("Demonstration mode: dietary information is made-up sample data, not real") and every meal that used it says
  "Demonstration data, not verified".
* It runs the same recommendation algorithm as production: the overlay only supplies the dietary answers.

**What it holds.** Deterministic: restaurants are grouped by region and by whether they open for breakfast, and each group is dealt the same sequence of
13 profiles in order of id, so every region sees every kind of restaurant (instead of one place holding all the halal ones) and adding a restaurant never
changes the others. A restaurant whose own cuisine says so (vegan, plant-based, halal, vegetarian, seafood, steak, bar and grill) gets a matching profile. Profiles:
halal+vegan+vegetarian, halal+vegetarian, halal only, vegan, vegetarian, allergy-friendly (peanut, tree nut, egg, soy, sesame, shellfish, fish, gluten-free),
halal with several allergy accommodations, gluten- and dairy-free, no pork only, meat house (supports none of halal, vegan, vegetarian), seafood house
(cannot accommodate shellfish or fish allergies), partial information, and **unknown** (kept deliberately, so the fallback can always be shown). It is
internally consistent: vegan implies vegetarian, halal implies pork-free, but no pork alone never implies halal. Allergy answers mean "the kitchen can
accommodate", for demonstration only, never a safety guarantee.

**Commands and switches.**

```
php artisan restaurants:dietary-demo            coverage report: restaurants, profiles, support per attribute, per region, meal-period openings (read-only)
php artisan restaurants:dietary-demo --json     the same as JSON
php artisan restaurants:dietary-demo --remove [--apply]   clears rows and [DEMO] restaurants an earlier stored version wrote into a local database
```

**Using it at the defense.** Sign in to the DOT admin console, open **Food demo mode**, press *Turn demonstration mode on*, open the trip planner in the same
browser and enter the scenarios listed on that page (they are also in `App\Support\FoodDemoScenarios`). Press *Turn off* when done. To prove isolation, open
the planner in a private window: no banner, and a halal request correctly shows "no confirmed restaurant".

**Scenario inputs.** Every scenario uses: from Ma-a, Talomo, Davao City; 14 Dec 7:30 AM to 16 Dec 6:00 PM; Family; Mid-range; Hotel; Moderate distance;
interests Food Tourism and Nature & Adventure. Reference results on the December 2026 production restaurant list (the restaurants named can shift if the data
changes; the kind of outcome is what each scenario is chosen to show):

| Enter | Result |
|---|---|
| nothing, or None | all restaurants eligible, no food notice, Food Restrictions not applicable |
| Halal | day 1 breakfast and dinner at the 75% stage; day 1 lunch at the 60% stage ("closest available option") |
| Vegan | day 2 lunch at the closest-eligible stage (below 45%) |
| Halal + Vegetarian / Halal + Vegan | day 1 breakfast at the 45% stage |
| Vegan + typed "no milk" (confirm) | the reading says no milk is covered by vegan; same plan as Vegan only (one restriction, not two) |
| typed "no milk" (confirm) | dairy-free or vegan restaurants; vegetarian-only restaurants do not qualify |
| Vegan + typed "milk allergy" (confirm) | two restrictions; only restaurants that also confirm milk-allergy care; a smaller set, with some 60% and 45% stages |
| typed "peanut allergy" (confirm) | meals only at peanut-accommodating restaurants |
| Vegan + typed "peanut allergy" | no restaurant supports both: every meal stays "(your choice)" with the labelled list of unconfirmed restaurants |
| the same Halal request from Tagum, Mati, Digos or Samal | mostly 60% and 45% stages; a few "(your choice)" meals where nothing is open within 10 km |

**Interface.** The trip form's food step: "Food you would like" (flexible preference, unchanged options) is separated by a rule from "Food restrictions
(Optional)" (description under the heading), the optional labelled box "Additional food restrictions or allergies (Optional)" with the placeholder
"e.g., peanut allergy, no pork, lactose intolerance", and the safety line "For your safety, please confirm dietary and allergy information directly with the
restaurant." Choosing None clears the other three; choosing another clears None; typing a restriction while None is ticked shows a notice and the typed words are
still read and confirmed, never silently dropped.

## Establishment and administrator forms

* Restaurants only: **My Listing > Dietary information**. Three states per attribute, evidence/certificate details, a free description. Defaults to Unknown.
* Saves to the listing draft, goes to DOT with the other changes, and goes live as *declared*. An owner cannot mark anything verified and cannot overwrite a
  verified attribute (the change is ignored and flagged to the reviewer).
* Administrators (audited like every admin action) record verified information in the listing form; it needs source, link, what it says and the date.
* The planner reads these rows live, so a change shows in the next recommendation without any code change.

## Limits

* Allergy safety is never guaranteed; the pages say so wherever a restaurant is named.
* Rule-based reading covers common words and phrases in English, Tagalog and Bisaya, not every phrasing; what is not understood is kept and shown as written, never ignored.
* Restaurants are meal stops. Dietary needs reach destination ranking only through the 5% Food Restrictions category, which never applies where nothing is known.

## Restaurant fallback regression correction (December 2026)

Expanded sightseeing coverage is not proof of nearby meal coverage. For a known mandatory food requirement, the scheduling pool now screens sightseeing neighbourhoods and eligible overnight stays for a documented restaurant that fits the existing meal window and return-travel allowance. This is a feasibility screen; destination ranking, Table 8 scores, PM/DRS weights and the 5% food category are unchanged. If no neighbourhood has evidence, sightseeing remains available with explicit manual meal arrangements.

Restaurant variety is a preference, not a mandatory exclusion: the only compatible restaurant may repeat. Breakfast may wait for opening within its allowed window, with the actual departure clock advanced. Daily driving checks reserve documented meal detours before committing additional sightseeing. A final recovery pass checks remaining meal gaps against the completed route, current global mode, evidence, opening hours, return travel and remaining driving budget. It can use existing breakfast idle time without moving fixed visits or deadlines. All assigned restricted meals pass the existing final guard again.

The global server setting remains authoritative. No synthetic meal evidence is eligible while it is OFF. Unrecognized allergies and missing combined-meal proof remain unresolved/manual; neither separate dietary flags nor an unrelated compatible dish establish compatibility for combined requirements. Remaining fallback records retain per-stage candidate counts and a specific evidence, opening-hours, meal-travel or driving-budget reason.

## When no restaurant meets the restriction (December 2026)

A meal is filled in this order (`FallbackMealPlanner`, `MealSuggestion`):

1. A restaurant that meets every restriction, open and near.
2. The same, farther: on the way to the next place, or with a longer meal taken from free time already in the day.
3. Vegan only: a restaurant listed with vegetarian dishes, "ask first".
4. The restaurant of the hotel or sight the traveller is at, then the closest open restaurant, "ask first".
5. "Your choice".

Steps 3 and 4 apply only when every restriction is vegan or vegetarian. An allergy, halal, gluten-free or "avoid" answer stops at step 2. A place
named in steps 3 and 4 is never a match: the meal has no `restaurant_id`, it is not counted as matched, and `RestaurantMealGuard` takes it back when
it is no longer allowed. A real "not supported" record always rules a place out; a made-up one only means the dish is not listed.
