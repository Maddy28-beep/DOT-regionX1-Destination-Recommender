# Global Demonstration Mode (integration handoff)

For the thesis defense, five panelists use their own devices. Before this change, demonstration mode was per browser: an
administrator's session switch, or a temporary demonstration link. It is now **one server-side switch for every visitor**.

Branch `feature/global-demo-mode`, based on `main` at 67093f2 (PR #322).

## 1. The one authoritative value

The rest of the application reads exactly one thing, as before:

```php
config('food_restrictions.demo_mode')   // per request, set by App\Http\Middleware\FoodDemoSession
```

Nothing else changed for readers. The `Destination`, `Restaurant` and (new) `Itinerary` global scopes read this value, as do
`DietaryInformation`, `DemoDietaryDataset`, `FoodRestrictions` and the planner's memory headroom. **Agent 2: keep reading this
config value. Do not read the database flag, the session or a cookie yourself.**

## 2. Where the global setting lives

- A row `global_demo_mode` in the existing `feature_flags` table (`App\Support\Features::GLOBAL_DEMO_MODE`). The default is off
  (`config/features.php`).
- It is written only by `POST /portal/admin/food-demo` (`Admin\AdminFoodDemoController@toggle`). That route is behind
  `auth:admin` and the audit log.
- It can also be changed on the server: `php artisan features:set global_demo_mode on|off`.
- Because it is in the database, it survives restarts, deploys and sign-outs, and every PHP-FPM worker sees the same value.
- Status is shown on the admin page (Global demonstration mode), on a dashboard tile (ON/OFF), and as "ON" in the sidebar.

## 3. How the middleware populates `food_restrictions.demo_mode`

`FoodDemoSession` is in the web group and runs before route model binding (`prependToPriorityList(SubstituteBindings)`), so a
`{destination}` or `{restaurant}` page is looked up with the right mode on the first request. On every request it:

1. **Clears the retired session keys** `food_demo_mode` and `food_demo_link`. An old session or old link can never turn demonstration
   mode on or keep it on.
2. Reads `FoodDemoSession::currentlyOn()`, fresh from the database with no cache:
   - the stored switch when a row exists, so **an explicit OFF wins over everything**, including the server's `FOOD_DEMO_MODE`;
   - otherwise `FOOD_DEMO_MODE` (false on the live site);
   - if the database cannot be read, the same `FOOD_DEMO_MODE` fallback, so the live site fails closed in ordinary mode.
3. Turns demonstration mode on only if that is true and the visitor is not a search-engine or link-preview robot.
4. Sets `config(['food_restrictions.demo_mode' => $on])` and flushes `DemoDietaryDataset`.
5. Adds `X-Robots-Tag: noindex, nofollow` to any demonstration destination or restaurant page.

Demonstration links (`/demo/{token}`) are retired. An old link or QR code just redirects to the home page and grants nothing. The
`food_demo_links` table and rows are kept (nothing deleted).

Queued jobs and artisan commands never pass through the middleware, so they stay in ordinary mode unless `FOOD_DEMO_MODE` is set.

### Mode-refresh API (for final response validation)

The request's `config('food_restrictions.demo_mode')` is a snapshot taken once at the start of the request and never changed
afterwards. To find out whether the administrator changed the switch while a long plan was being generated, call
`\App\Http\Middleware\FoodDemoSession::currentlyOn()` before saving or responding. It reads the database afresh and takes no
cache. If it returns false while the snapshot is true, treat the result as stale demonstration output. Ordinary output is unaffected.

## 4. Demonstration itineraries

- New column `itineraries.is_demonstration` (boolean, default false, indexed), added by migration `2026_12_14_100000`.
- `Itinerary::creating` sets it to true whenever `config('food_restrictions.demo_mode')` is on. **Agent 2:** any itinerary you create
  through Eloquent inside a demo-mode request is marked automatically; nothing to add.
- **Plans made before the marker existed:** the migration marks any plan that ranked or scheduled a demonstration destination or
  restaurant, or has a "Demonstration data" dietary note. On a copy of production this marks 5 of the 91 plans. Plans that used only
  the old in-memory dietary overlay without such a note cannot be told apart. This is a known limit.
- `Itinerary` has a global scope `demonstration`: outside demonstration mode, demonstration plans are invisible to every query
  (planner page, kept/shared link, swap). They are hidden, never deleted, and never shown or counted as real recommendations.
- `ListingInsights` (establishment "trip plans" counts) ignores demonstration plans.
- Raw `DB::table('itineraries')` queries are not scoped. Add `->where('is_demonstration', false)` if you need real plans only.

## 5. When the switch goes OFF

- The next request from every device is in ordinary mode, because the flag is read on every request with no caching.
- Simulated destinations and restaurants become 404 and disappear from lists, counts, search, the API and recommendations. The
  dietary overlay is gone (`DietaryInformation::statesFor()` is empty).
- A visitor whose session still points at a demonstration plan gets the "no plan yet" page, because the plan is out of scope. They
  plan again with real records. Saved (`/plan/saved/{secret}`) and shared (`/plan/shared/{secret}`) links to a demonstration plan return
  404, and the calendar export redirects to the planner. All three are covered by tests.
- The sitemap (cached for an hour) is always built in ordinary mode, so it never held demonstration records.
- Application caches are untouched (none depend on the mode). Nothing is deleted.

## 6. Disclosure

- Banner on every page while on: "the extra destinations and restaurants and all dietary and allergy information are simulated
  records for academic demonstration and testing, not verified real-world travel or allergy recommendations."
- The homepage statistics are counted live. A note under them gives the simulated vs real split. A Restaurants count was added.
- Search-engine robots always get the ordinary site, and demonstration record pages say noindex.

## 6a. Simulated structured meal evidence (dataset contract gap)

The strict validator needs one documented meal option that meets every selected restriction together. The 300 demonstration
restaurants previously had only in-memory attribute profiles (`DemoDietaryDataset`). `php artisan demo:meal-evidence` (class
`App\Support\DemoMealEvidence`) now stores evidence that follows `docs/restaurant-food-evidence.schema.json`:

- **Rows written per restaurant:**
  - one `restaurant_food_preferences` row with `preference=combined_meal`;
  - for halal profiles, also a `halal_certified` row with a simulated certificate. It has a certifier, a reference
    `DEMO-R11-…`, coverage, and is valid from the review date −30 days to +365 days.
- **Fields on every row:** `data_origin=demonstration`, `status=confirmed`, `support=supported`, a source on the reserved
  `https://demonstration.example/` domain, and a statement beginning "DEMONSTRATION DATA". Every option name ends "(simulated)".
- **Derived from the profile:** each restaurant's evidence comes from its existing demonstration profile, so the planner's attribute
  states and the meal evidence never disagree.
  - The first option meets every claim of the profile together.
  - A second, simpler option exists, so mixing options can never establish a combined match.
  - Simulated custom allergies (`allergy_<ingredient>` from a list of 12 uncommon ingredients) are added only where the dish does
    not contain that ingredient.
- **Restaurants left without evidence:** "unknown" profiles and meat houses (63 restaurants) get none. Unknown stays unknown.
- **Validation gate:** `DemoMealEvidence::validate()` checks schema fields and the claim pattern. It checks that no listed ingredient
  conflicts with a claim, that allergy accommodation and cross-contact notes are present, that a halal claim has a certificate, and
  that claims stay within the profile. Any problem stops the load.
- **Scope:** only demonstration restaurants are touched. The count of real restaurants' rows is checked to be unchanged.
- **Running it:** a dry run is the default; `--apply` is idempotent and `--rollback` removes the rows. `--checked-on` sets the review
  date (default today).
- **Freshness limit:** the strict validator accepts evidence up to 180 days old, so re-run `--apply` before 180 days pass after the
  load date.

## 7. Changed files

| File | Change |
|---|---|
| `app/Support/Features.php`, `config/features.php` | `GLOBAL_DEMO_MODE` flag, `set()`, `changedAt()` |
| `app/Http/Middleware/FoodDemoSession.php` | global flag, retired session/link keys cleared, crawler exclusion, noindex |
| `bootstrap/app.php` | middleware runs before route model binding |
| `app/Http/Controllers/Admin/AdminFoodDemoController.php`, `resources/views/admin/food-demo.blade.php` | global ON/OFF switch with live counts; link UI removed |
| `resources/views/admin/overview.blade.php`, `resources/views/layouts/admin.blade.php` | dashboard tile and sidebar ON badge |
| `app/Http/Controllers/FoodDemoLinkController.php`, `routes/web.php` | links retired (redirect home); link admin routes removed |
| `resources/views/partials/food-demo-banner.blade.php` | banner wording |
| `app/Http/Controllers/HomeController.php`, `resources/views/partials/home-stats.blade.php` | restaurant count, simulated/real split note |
| `app/Http/Controllers/SitemapController.php` | always built from real records |
| `app/Models/Itinerary.php`, migration `2026_12_14_100000_add_is_demonstration_to_itineraries.php` | demonstration plans marked and scoped |
| `app/Services/Establishment/ListingInsights.php` | ignores demonstration plans |
| `app/Support/DemoMealEvidence.php`, `app/Console/Commands/DemoMealEvidenceCommand.php`, `tests/Feature/DemoMealEvidenceTest.php` | simulated structured meal evidence |
| `tests/Feature/GlobalDemoModeTest.php` (replaces `FoodDemoLinkTest.php`), `tests/Feature/FoodDemoDatasetTest.php` | tests |

None of these files are touched by `codex/strict-food-restrictions` (173c83b). No recommendation, scoring, food-eligibility,
fallback or schedule-builder code was changed.

## 8. Integration requirements for Agent 2

1. Keep `config('food_restrictions.demo_mode')` as the only mode check.
2. If your tests turned demonstration mode on through the admin session switch (`FoodDemoSession::KEY`) or a demo link, switch them
   to the global flag: `Features::set(Features::GLOBAL_DEMO_MODE, true)` or `POST /portal/admin/food-demo enable=1` as an admin.
   Alternatively set `config(['food_restrictions.demo_mode' => true])` directly. The session key no longer does anything.
3. If you test assertions on banner text, the wording changed (see section 6).
4. Running both changes:
   - run migrations (the new `itineraries.is_demonstration` column and its backfill);
   - then `php artisan demo:meal-evidence --apply`.
5. Your validator reads the evidence as-is: it filters `data_origin=demonstration` rows by the request mode and labels the result
   synthetic. Nothing in `RestaurantFoodEligibility` needs to change for it.
6. Mode switched during generation: see "Mode-refresh API" above.
