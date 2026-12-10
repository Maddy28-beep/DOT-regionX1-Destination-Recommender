# Filling idle itinerary time with alternative destinations

This is the destination counterpart of the restaurant fallback in `docs/FOOD_RESTRICTIONS.md`. The two are separate mechanisms: the restaurant one picks
a restaurant for a meal; this one picks a sightseeing destination for an idle morning or afternoon.

## What existed before

| Capability | Before |
| --- | --- |
| Ranking | Every eligible destination is scored (Preference Match, rating, popularity, distance, amenities) and ranked. The ranking is relative: there is no absolute 75/60/45% destination threshold, so some destination always ranks first. |
| Distance flexibility | The range widens tier by tier (Near, Commutable, Far) until enough places are found; places beyond the chosen distance are marked "Beyond your distance". |
| Interest flexibility | A traveller's interests come first; when nothing covers one, the closest places are used and the page says so. |
| Opening hours, travel, driving limit, meals, cutoffs | Enforced by the schedule builder for every stop. |
| Reserve places | 8 next-ranked places, **used only for a day with no stop at all** (`fillEmptyDays`). |
| Idle time on a day that has some stops | **Not filled.** The builder only tries the trip's own stops; one that cannot be placed (closed, too far) leaves a "Free time" block, and nothing replaces it. |

So the first stage (alternatives when the best match is unavailable) existed for whole empty days only; a morning or afternoon gap inside a day that
already had a stop stayed empty. This is the deficiency the panel pointed at: for example a day that begins at 8:00 AM, has no place that fits the
morning, and runs straight to lunch.

## What changed

`ItineraryGenerationService::fillOpenSlots()` runs after the existing empty-day step. Nothing else in the recommendation is changed: no score, weight,
threshold or formula is touched, and the restaurant selection is not involved.

1. **Open slot.** A day that holds fewer stops than it has room for and has an hour or more of "Free time" (`OPEN_SLOT_MINUTES = 60`).
2. **Candidates.** The next 24 ranked places that are not already in the trip (`SLOT_POOL`). Never offered: a place without coordinates, a place that is
   too strenuous for the traveller (health rule), a place above the traveller's budget band, a place already in the trip.
3. **Stages by Preference Match**, using the plan page's own scale (Preference Match 1 to 5, share = pm / 5): at least 75%, then at least 60%, then at
   least 45%, then the best of what remains. Within a stage the place nearest the day's other stops is tried first. At most 3 places per stage and 14
   rebuilds per plan.
4. **Real feasibility.** Each candidate is put into the day and the whole schedule is rebuilt by the normal builder, which enforces opening hours on
   that date, the journey time, the visit length, the daily driving limit, meals, the sightseeing cutoff, the return to the stay, and the trip's start
   and end. The place is kept only if it was actually placed, the plan has more stops, no stop was lost and idle time went down. Otherwise the plan is put
   back exactly as it was.
5. **Variety.** A place already in the trip is never offered again, and each accepted place is removed from the candidates, so no destination repeats.
6. **Transparency.** Every added place is stored as a `suggested_alternative` notice (stage, threshold, real match %), shown on its card:
   - at 75% or more: "Added to use your free time, NN% preference match";
   - below 75%: "Suggested alternative, NN% preference match (partial)" with the sentence "No destination fully matches your preferences within this time slot. This
     nearby place is suggested to make better use of your available travel time. It is open, within reach and fits your schedule, but it is a NN% match,
     not a full one."
   Idle time that could not be filled is stored as an `open_time` notice and shown as "Some free time could not be filled", with the minutes, how many
   places were within reach and how many were tried.

Configuration (`ItineraryGenerationService`): `ALTERNATIVE_STAGES = [0.75, 0.60, 0.45]`, `OPEN_SLOT_MINUTES = 60`, `SLOT_POOL = 24`,
`OPEN_DAYS_TRIED = 4` (two passes), `OPEN_REBUILDS = 14`, `OPEN_PER_STAGE = 3`.

Formula (unchanged): `DRS = 0.30 PM + 0.20 rating + 0.20 popularity + 0.15 distance + 0.15 amenities`. The new step only reads `pm`:
`match % = round(pm / 5 * 100)`; stage = first threshold in (75, 60, 45) with `pm / 5` at or above it, otherwise the final stage.

## What is never relaxed

Opening hours and closed days, the journey time and driving limit, the visit duration, the sightseeing cutoff and return-home limit, meals and fixed
activities, the trip's start and end, accreditation and availability on the travel dates, the traveller's health restrictions (strenuous places), and the
budget band. Only the flexible Preference Match is staged.

## Measured on identical inputs

The same 21 trips (1, 2 and 3 days; start 8:00 AM Monday 14 Dec 2026; origins Davao City (Ma-a and Marfori), Digos, Samal, Tagum and Mati; Food Tourism +
Nature & Adventure, and Shopping + Culture & Heritage) were planned by the same server with the previous code and with the new code. A trip changes only
where a stop was added.

| Over 21 trips | Before | After |
| --- | --- | --- |
| Destinations scheduled | 58 | 62 (4 added as alternatives) |
| Free-time minutes | 1755 | 915 (-840 min, 14 h, -48%) |
| Days with 60+ minutes idle | 11 of 45 | 8 of 45 |

The panel's scenario, a 3-day trip from Mati starting 8:00 AM (Day 2 sits in a remote area):

| Time | Before | After |
| --- | --- | --- |
| 8:30 AM | Free time until dinner (10 hours, no stop) | Breakfast, then travel |
| 10:15 AM | idle | Pintatagan Coastal Overlook, 80% match (added to use free time) |
| 12:45 PM | idle | Lunch |
| 3:00 PM | idle | Magnaga Waters Beach Resort, 73% match (suggested alternative, partial) |

Remaining idle time is legitimate and explained on the page: for instance on a Remote day with the 5-hour driving limit already used, or when every other
place within reach is closed at that hour, too far to visit and return, or would end after the 6:00 PM cutoff.

## Tests

`tests/Feature/OpenSlotFillTest.php` pins the staging order (75 before 60 before 45 before the rest, even when a lower-match place is nearer), the recorded
stage and real match, that strenuous, over-budget and position-less places are never offered, that a place the builder cannot place leaves the plan
exactly as it was (and the gap is explained), that a trip without idle time is untouched, that no place is offered twice, and the notice wording.
