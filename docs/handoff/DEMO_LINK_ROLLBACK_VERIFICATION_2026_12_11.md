# Demonstration link after the rollback: verification (Agent 1 → Agent 2), 11 Dec 2026

**Verdict: the restored production runtime behaves exactly like the 10:57 PM (PHT, 10 Dec) working build. No code, database, cache or session defect was found, so no correction is needed or included. Nothing in this branch changes code; do not deploy anything because of it.**

All checks were read-only. Trip replays ran on production inside transactions that were rolled back.

## 1. What production is running (checked 22:00–22:20 UTC, 10 Dec)
- The rollback at 21:51 UTC restored the code backup `combined-food-20261210T154650Z`. These files match 67093f2 by md5:
  - `ItineraryScheduleBuilder`
  - `FoodDemoSession`
  - `FoodDemoLinkController`
  - `DemoDietaryDataset`
- php-fpm was reloaded at 21:51:29. OPcache checks file timestamps (`validate_timestamps=On`, every 2 s), so no stale bytecode is being served.
- There is no queue worker; trips are generated during the request itself.
- The config, route and view caches were rebuilt at 21:51:28 from the restored code.
- `feature_flags.global_demo_mode` is `false`; the rollback script set it. The 67093f2 code never reads that flag.
- The two migrations from the combined deploy are still applied: `2026_12_14_100000` (itineraries.is_demonstration) and `2026_12_14_110000`. The old code ignores the extra column, and that is harmless.

## 2. The demonstration link
- `food_demo_links` id 3 was created at 21:58:57 UTC, has uses = 1 (last used 21:59:12 UTC) and expires at 21:58:57 UTC on 11 Dec. That is 05:58 AM PHT on 12 Dec, so the link is active for the defense.
- The nginx log shows the visit, from Chrome: `GET /demo/<token> → 302` to the planner. The "0 visits" in the screenshot was taken before the link was opened, or on an admin page that had not been refreshed.
- The session carried demo mode into generation. The user's own trip at 22:00:31 UTC (preference 1027) used the synthetic restaurant "Sample South Island …", which can only be chosen in demonstration mode.

## 3. The 319 retained structured evidence rows
- In 67093f2, `DietaryInformation::statesFor()` reads only the known attribute keys, so `combined_meal` is ignored.
- The 82 demonstration `halal_certified` rows sit on restaurants whose overlay profile is already halal.
- Measured: replaying 8 restriction sets with the 319 rows deleted inside a transaction gave identical results, meal for meal. **Leave the rows in place**; they are needed if `f16a0f8` is ever redeployed.

## 4. Replays on the restored production code (demo mode ON, as a link session has it)

**10:57 PM test inputs** (preference 1015: Ecoland terminal, taxi, 11–15 Dec)

| Restrictions | Restaurants / "Your Choice" (13 meals) |
|---|---|
| vegetarian + no pork (as originally entered) | 13 / 0, the same as the original 14:55 UTC plan (13 / 0) |
| vegan | 12 / 1 |
| vegan + no peanut | 12 / 1 |
| vegan + no pork | 12 / 1 |
| halal | 11 / 2 |
| halal + no pork | 11 / 2 |

**Tonight's inputs** (preference 1027: Ecoland, personal car, 12–16 Dec)

| Restrictions | Restaurants / "Your Choice" (12 meals) |
|---|---|
| vegan + no peanut (as entered) | 4 / 8 |
| vegan | 5 / 7 |
| vegan + no pork | 5 / 7 |
| halal | 8 / 4 |
| halal + no pork | 8 / 4 |
| vegetarian + no pork | 12 / 0 |

**Another base** (preference 1026: Port of Sasa, taxi; 11 meals): 10–11 restaurants for halal, vegan, halal + no pork, vegan + no pork, vegetarian, gluten-free and peanut allergy. With demo mode OFF, halal gets 0 / 11 (no real halal evidence), as designed.

## 5. Why preference 1027 still has "Your Choice"
This trip's route explains it:
- It stays in Davao del Norte (Madonna Hometel & Suites, New Pandan).
- Its evenings are in Samal and Davao de Oro (Toril / Golden Valley / Magupising parks).

The old matcher needs a restaurant within 15 km, in the same province, open for the meal and fully fitting every restriction. Counts near each gap (anchor = the last place visited; the real anchor is a point near it):

| Meal | ≤15 km | Same province | Open | Diet fit |
|---|---|---|---|---|
| Breakfast near the New Pandan hotel, 07:00 | 15 | 13 | 5 | **0** |
| Dinner in Davao de Oro, 18:30 | 4 | 4 | 3 | **0** |
| Samal and Davao del Norte dinners | 31–78 | 18–28 | 14–23 | **1–2** |

On Samal and Davao del Norte, the 1–2 that fit are taken by variety rules (the meal before, or already used) or by the actual mid-route meal point. The overlay gives a vegan profile to roughly 2 of every 13 restaurants, plus a 35 % add-on, so rural areas hold very few vegan restaurants. **This is the original dataset's intended coverage, not a regression.** It also happened at 10:57 PM; that test simply stayed around Davao City.

## 6. Decisions and recommendations
- No change was made. Raising coverage would mean changing the simulated profile mix: new data, a redesign of the dataset and more simulated claims. Those are outside what the user allowed tonight.
- For the defense:
  - Use the active link (id 3).
  - A Davao City–based trip shows full meal coverage for every restriction.
  - A trip based in rural provinces shows the honest "contact the establishment" fallback, which is itself a defensible feature.
- Post-defense, on record:
  - Agent 2's `f16a0f8` QA on production (21:47–21:49 UTC) produced vegan 8 / 0, halal 7 / 1, wizard vegan 17 / 0 and vegan + peanut 8 / 0. It addresses this route problem properly, but it depends on Global Demonstration Mode, which stays off for now.
  - Delete the production demo admin `demo.admin@exploredavao.example`.
