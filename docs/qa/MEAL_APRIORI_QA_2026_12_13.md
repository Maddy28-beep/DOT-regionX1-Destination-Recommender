# Meal variety and Apriori investigation — 13 December 2026

Status: review candidate only. Production was not deployed, rolled back, reconfigured, or reseeded by this investigation. The earlier user instruction to suspend production deployments is preserved. Teammate changes arrived on main during testing and were retained.

## Source and scope

Base: `9c0b67f` (catalogue live sync). Runtime fixes: `10480df` and `e4675f6` on `codex/meal-variety-20261213`. The separate strict-interest experiment remains on `codex/interest-itinerary-qa-20261213` at `8c936aa`; it is not included here.

Production planner file hashes checked during this work match the corresponding main-branch versions. The live directory has no Git metadata or release marker, so those checks do not establish a complete deployed commit identity.

No changes to recommendation weights, dietary eligibility, custom-allergy normalization, synthetic evidence policy, meal travel limits, opening-hour predicates, or the destination ranking algorithm are included. No production records were modified. The private QA catalogue was refreshed from public business/catalogue tables only, retaining its separate database and sessions. Real visitor health information was not inspected.

## Findings and corrections

1. Restaurant tie-breaks ended with nearest distance and did not use the trip's existing variation. Three identical new unrestricted trips produced exactly the same eight meal venues. `MealVariety` now gives already-qualified comparable restaurants a deterministic order derived from the preference ID, variation and day. Rebuilding a fixed plan stays stable; another visitor cannot change its seed.
2. Once all nearby eligible venues had been used, a flexible budget/cuisine threshold could repeatedly favor one restaurant. Repetition is now compared within the existing nearby variety window and minimum-travel band before flexible thresholds are applied. Scoring weights are unchanged. A sole feasible venue can still repeat.
3. A breakfast-only comparable restaurant is used while open, retaining all-day options for later meals. This preserves the existing end-to-end Apriori lunch-credit regression test; unrestricted random variation otherwise consumed the learned lunch venue at breakfast.
4. The restaurant Apriori lookup previously inspected only the first of its resolved rules. It now checks up to five in confidence order, skipping repeated, closed, geographically infeasible or diet-ineligible options. A real-mining fixture confirms that a closed strongest rule no longer hides the second open rule. An invalid rule never gets credit.
5. Fallback ranking also respects the previous meal, today's uses, total trip uses and stable variation. Its evidence, minimum-travel, score and daily-driving gates are unchanged.

## Apriori production audit (read-only)

- 1,003 counted transactions: 997 simulated and 6 real. These are not 1,003 genuine tourists.
- Precomputed rule feature enabled; `all` build contains 1,174 directional rules, including 91 destination-to-restaurant rules. Build timestamp: 2026-12-12 02:30:02 UTC.
- Web demonstration catalogue: 3,966 publicly visible destinations, including 3,600 demonstration destinations.
- Only 135 visible destinations have any counted transaction; 130 have any precomputed outgoing rule.
- **None of the 3,600 demonstration destinations appears in the counted transaction history.** More catalogue records do not automatically create co-visitation history.
- All twelve sampled destination lookups agreed between the active precomputed path and an equivalent live-source calculation. Five positive samples resolved restaurant rules successfully.
- Thirteen rule-bearing rows existed in this investigation's production QA itineraries, including meals, souvenir stops and stays. Apriori is functioning; its coverage is sparse across the expanded catalogue.
- Additional operational mismatch: the production CLI starts with `food_restrictions.demo_mode=false` and sees 366 destinations, while web middleware applies the persistent ON setting and sees 3,966. The existing sample-survey command calls `publiclyVisible()` without applying that web context. A future explicitly controlled demonstration seed job must account for this. No seed batch was applied here.
- Apriori currently supports complementary restaurants, accommodations and souvenir stops; destination ranking and routing still have their own logic. Not every mined destination-to-destination rule is automatically a scheduling instruction.

Next data task, requiring a separate controlled change: prepare a labelled simulated transaction batch covering eligible expanded destinations and feasible complementary venues, audit its support/confidence and geographic distribution, then rebuild the derived tables. Do not describe that simulated coverage as observed tourist behavior or bypass dietary evidence.

## Browser validation

Production, normal tourist endpoints, fresh independent browser contexts:

- All eight interests generated successfully one by one in fresh one-day trips: Beach & Island; Nature & Adventure; Cultural Heritage; Wildlife; Food Tourism; Shopping & Souvenirs; Hiking & Trekking; Relaxation & Wellness.
- Every assigned sightseeing stop in those eight runs matched its selected category in the database audit (nine stops total). This does not establish that every constrained multi-day itinerary is exclusively on-interest. Earlier narrow-range/real-only cases demonstrated shortages; the strict-interest experiment was deliberately excluded from this meal release.

Private server copy, final code plus current public catalogue snapshot (3,978 total destinations, 538 total restaurants, 2,402 dietary rows; totals include non-public records):

| Scenario | Meal slots | Recommended | Manual |
|---|---:|---:|---:|
| No restrictions | 8 | 8 | 0 |
| Vegan | 8 | 8 | 0 |
| Vegetarian | 8 | 8 | 0 |
| Halal | 8 | 7 | 1 |
| Manually entered peanut allergy | 8 | 8 | 0 |
| Vegan + peanut and milk allergies | 8 | 7 | 1 |
| Manually entered gluten-free | 8 | 6 | 2 |
| Manually entered papaya allergy | 8 | 7 | 1 |
| Total | 64 | 59 | 5 |

The first five rows used simultaneous generation from five independent browser contexts. Each context rendered its own origin and itinerary. This is browser-session isolation testing, not five physical-device production acceptance.

The strict assigned meals were re-audited independently against current evidence, full meal opening hours, reconstructed travel anchors, meal travel allowances and daily-driving limits. Zero violations were found in the final eight-case sample. Unrestricted meals retain the pre-existing less-strict unknown-hours behavior; they must not be described as having verified opening hours when those are missing.

Two additional fresh browser runs with demonstration mode OFF on the private database completed successfully: unrestricted 6/8 recommendations, vegan 5/8. No assigned dietary evidence was synthetic in those runs. Existing legacy sample records are distinct from the newer `is_demonstration` catalogue; this patch does not reclassify them. The private setting was restored ON afterward. Production mode was never toggled.

A six-day vegan trip was completed through the actual step-by-step form and inspected across all six day tabs: 17 meal slots, 17 recommendations, no manual meal slots. This was repeated after the current catalogue snapshot was imported.

Earlier controlled before/after tests: three unrestricted baseline trips had one identical venue sequence; three corrected new trips had three different sequences. A vegan three-day sequence reduced the most-used venue from four uses to three. Some repeats persisted because only one compatible open venue was within the meal allowance, or because alternatives differed in flexible fit. Do not promise a different venue for every meal.

Performance: final simultaneous generation responses ranged from 8.9 to 84.7 seconds on the private PHP development server, including queue time. An earlier run timed out a food-interpretation request queued behind generation; retrying with preferences prepared first and explicit 180-second QA client timeouts completed all five generations. Sequential custom/combined cases took 8.0–15.6 seconds. This is a capacity limitation, not proof of acceptable five-panelist production latency. The deployment owner must validate production queueing/timeouts before release. No infrastructure upgrade was made.

## Automated validation

- Focused recommendation/food/Apriori acceptance: **134 tests, 527 assertions, passed**.
- Complete regression run on final source: **2,469 tests, 22,692 assertions; four failures and ten skips**.
- The four failures were reproduced using unchanged main planner classes: three `ClosestAlternativesTest` expectations for notice text removed by the teammate's catalogue UI change, and `GlobalDemoModeTest::test_homepage_counts_follow_the_mode_and_are_counted_not_typed` expecting the removed restaurant-count card. Those unrelated UI tests were not weakened to make this release look green.
- The ten skipped `DeployEmbeddingsOptionTest` cases require a working bash/tar/md5sum deployment harness unavailable in this Windows test setup. They are not dietary-validation skips. GD was enabled for image tests.
- Existing tests that required identical restaurant identities across *different new trips* were updated to assert the intended eligibility, nearby variety and no-overlay-interference invariants. Same-plan stability and cross-visitor independence have separate tests. The existing cuisine-priority, sole-compatible-venue repeat, allergy, mode-isolation and Apriori credit tests pass.

## Release boundary

Do not describe this branch as live. No merge or deployment has been performed. Production's global demonstration setting was read but not changed. Existing backups and production data remain intact. Remaining release work includes review of the four inherited UI-test failures and a production-representative performance benchmark. Expanded Apriori simulation coverage is a separate data task, not a fabricated compatibility fix.
