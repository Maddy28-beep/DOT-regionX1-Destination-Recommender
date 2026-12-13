<?php

namespace App\Support;

use App\Models\Restaurant;
use App\Models\RestaurantFoodPreference as Record;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A restaurant's dietary information: read for the planner, entered through the establishment's own form (declared) or by an
 * administrator (verified). One row per restaurant and attribute; no row means Unknown, which is where every new establishment starts.
 *
 * Who may do what:
 *   - An establishment owner declares support, evidence and certificate details for its own restaurant. The declaration waits in the
 *     listing draft for DOT's review like every other edit (ListingDraft) and goes live labelled "declared by the establishment". An
 *     attribute that DOT has verified is locked for the owner: they cannot silently overwrite a verification.
 *   - An administrator may also mark information verified, which requires a source, evidence and a check date (and a certificate for
 *     halal). Administrator actions are audited (AuditAdminActions).
 * Because the planner reads these rows live (statesFor), a change made here shows in the next recommendation and itinerary with no
 * change to the recommendation code.
 */
final class DietaryInformation
{
    /** The attributes shown on forms, in order, with section titles. */
    public static function sections(): array
    {
        return ['Dietary options' => Record::DIETS, 'Allergen information' => Record::ALLERGENS];
    }

    /**
     * What the planner knows, by restaurant: attribute => [support, origin]. Verified records always count; declared ones are listed
     * (whether they may confirm a match is food_restrictions.trust_declared); demonstration data exists only in demonstration mode.
     *
     * @param  list<int>|null  $ids  restaurants to read, or null for all
     * @return array<int, array<string, array{support: string, origin: string}>>
     */
    public static function statesFor(?array $ids = null): array
    {
        $states = [];
        $known = array_keys(Record::attributes());
        $read = function ($query) use (&$states, $ids, $known) {
            $query->whereIn('preference', $known)->when($ids !== null, fn ($q) => $q->whereIn('restaurant_id', $ids));
            foreach ($query->get(['restaurant_id', 'preference', 'support', 'data_origin']) as $row) {
                $states[(int) $row->restaurant_id][$row->preference] = ['support' => $row->support, 'origin' => $row->data_origin];
            }
        };

        // Lowest priority: the demonstration overlay (made-up answers for every restaurant, in memory only, demonstration mode only).
        if (self::overlayOn()) {
            foreach (DemoDietaryDataset::statesFor($ids) as $restaurantId => $overlay) {
                $states[$restaurantId] = $overlay;
            }
        }

        $read(Record::query()->where('data_origin', Record::DECLARED)->whereIn('support', [Record::SUPPORTED, Record::NOT_SUPPORTED]));

        if (config('food_restrictions.demo_mode')) {
            $read(Record::query()->where('data_origin', Record::DEMONSTRATION)->whereIn('support', [Record::SUPPORTED, Record::NOT_SUPPORTED]));
        }

        if (config('food_restrictions.synthetic_dietary')) {
            $read(Record::query()->where('data_origin', Record::SYNTHETIC)->whereIn('support', [Record::SUPPORTED, Record::NOT_SUPPORTED]));
        }

        // Last, so a verified record wins over any other of the same attribute.
        $read(Record::query()->verifiedRecords());

        return $states;
    }

    /**
     * Every attribute of a restaurant as a form shows it, Unknown where nothing is recorded.
     *
     * @return array<string, array{support: string, origin: ?string, row: ?Record}>
     */
    public static function current(Restaurant $restaurant): array
    {
        $rows = Record::query()->where('restaurant_id', $restaurant->id)->get()->keyBy('preference');
        $out = [];

        foreach (Record::attributes() as $attribute => $label) {
            $row = $rows->get($attribute);
            $verified = $row && $row->data_origin === Record::VERIFIED && $row->status === 'confirmed' && in_array($row->support, [Record::SUPPORTED, Record::NOT_SUPPORTED], true);
            $out[$attribute] = $row && $row->support !== Record::UNKNOWN && ($verified || ($row->data_origin !== Record::VERIFIED && ($row->data_origin !== Record::SYNTHETIC || config('food_restrictions.synthetic_dietary'))))
                ? ['support' => $row->support, 'origin' => $row->data_origin, 'row' => $row]
                : ['support' => Record::UNKNOWN, 'origin' => null, 'row' => $row];
        }

        // Demonstration mode only: where nothing is recorded, the made-up demonstration answer stands in, labelled as such.
        if (self::overlayOn()) {
            $overlay = DemoDietaryDataset::statesFor([(int) $restaurant->id])[(int) $restaurant->id] ?? [];
            foreach ($overlay as $attribute => $state) {
                if (isset($out[$attribute]) && $out[$attribute]['support'] === Record::UNKNOWN) {
                    $out[$attribute] = ['support' => $state['support'], 'origin' => Record::DEMONSTRATION, 'row' => $out[$attribute]['row']];
                }
            }
        }

        return $out;
    }

    /**
     * The same, as a form may show and save it: only what an establishment declared or DOT verified. A made-up demonstration answer
     * counts as Unknown here and its "evidence" is left out, so saving a form never turns it into a declaration or a verification.
     * What visitors are shown now stays in 'shown'.
     *
     * @return array<string, array{support: string, origin: ?string, row: ?Record, shown: array{support: string, origin: ?string}}>
     */
    public static function editable(Restaurant $restaurant): array
    {
        return array_map(function (array $now) {
            $real = $now['row'] && in_array($now['row']->data_origin, [Record::VERIFIED, Record::DECLARED], true)
                && ! in_array($now['origin'], [Record::DEMONSTRATION, Record::SYNTHETIC], true);

            return ($real ? $now : ['support' => Record::UNKNOWN, 'origin' => null, 'row' => null]) + ['shown' => ['support' => $now['support'], 'origin' => $now['origin']]];
        }, self::current($restaurant));
    }

    /** Whether the demonstration overlay is in play for this request. */
    public static function overlayOn(): bool
    {
        return (bool) config('food_restrictions.demo_mode') && (bool) config('food_restrictions.demo_overlay', true);
    }

    /** Validation rules for the dietary part of a form, for an owner or an administrator. */
    public static function rules(): array
    {
        return [
            'dietary' => ['nullable', 'array'],
            'dietary.*' => ['array'],
            'dietary.*.support' => ['nullable', Rule::in(array_keys(Record::SUPPORT_STATES))],
            'dietary.*.evidence' => ['nullable', 'string', 'max:500'],
            'dietary.*.source_name' => ['nullable', 'string', 'max:150'],
            'dietary.*.source_url' => ['nullable', 'url:https', 'max:500'],
            'dietary.*.checked_on' => ['nullable', 'date', 'before_or_equal:today'],
            'dietary.*.certifier' => ['nullable', 'string', 'max:150'],
            'dietary.*.certificate_reference' => ['nullable', 'string', 'max:150'],
            'dietary.*.coverage' => ['nullable', 'string', 'max:300'],
            'dietary.*.valid_from' => ['nullable', 'date'],
            'dietary.*.expires_on' => ['nullable', 'date'],
            'dietary_description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Validates and cleans the dietary part of a request.
     *
     * @param  bool  $verify  true for an administrator marking information verified (proof is then required)
     * @return array{attributes: array<string, array<string, mixed>>, description: ?string}
     */
    public static function validated(Request $request, bool $verify, array $current = []): array
    {
        // An administrator saving some other part of the listing must not have to re-prove every attribute: an answer left as it already
        // is (and, for a declared one, still without proof) is skipped. Only what is changed or newly proven is verified.
        $input = $request->all();
        $skip = [];
        if ($verify) {
            foreach ((array) ($input['dietary'] ?? []) as $attribute => $row) {
                $now = $current[$attribute] ?? ['support' => Record::UNKNOWN, 'origin' => null, 'row' => null];
                $support = $row['support'] ?? Record::UNKNOWN;
                $stored = $now['row'];
                $verified = $now['origin'] === Record::VERIFIED;
                // Compared with what the form was filled with: proof that was already there is not new proof. Emptying a box is a change
                // to a verification only; a declaration never had to have proof.
                $edited = false;
                foreach (['evidence', 'source_url', 'source_name', 'checked_on', 'certifier', 'certificate_reference', 'coverage', 'valid_from', 'expires_on'] as $field) {
                    // A field the form does not have (only halal has a certificate) is not a change.
                    if ($verified && ! array_key_exists($field, (array) $row)) {
                        continue;
                    }
                    $was = $stored?->{$field};
                    $was = $was instanceof \DateTimeInterface ? $was->format('Y-m-d') : str_replace("\r\n", "\n", (string) $was);
                    $is = str_replace("\r\n", "\n", (string) ($row[$field] ?? ''));
                    $edited = $edited || ($is !== $was && ($verified || $is !== ''));
                }
                if ($support === $now['support'] && ! $edited) {
                    $skip[$attribute] = true;
                }
            }
            $input['dietary'] = array_diff_key((array) ($input['dietary'] ?? []), $skip);
        }

        $validator = Validator::make($input, self::rules());
        $validator->after(function ($validator) use ($input, $verify) {
            $known = array_keys(Record::attributes());

            foreach (array_keys((array) ($input['dietary'] ?? [])) as $attribute) {
                if (! in_array($attribute, $known, true)) {
                    $validator->errors()->add('dietary', 'Unknown dietary attribute.');
                }
            }

            if (! $verify) {
                return;
            }

            // Marking something verified needs the proof: a source, what it says, and when it was checked.
            foreach ((array) ($input['dietary'] ?? []) as $attribute => $row) {
                $support = $row['support'] ?? Record::UNKNOWN;
                if (! in_array($support, [Record::SUPPORTED, Record::NOT_SUPPORTED], true)) {
                    continue;
                }
                foreach (['source_name' => 'a source name', 'source_url' => 'a source link (https)', 'evidence' => 'what the source says', 'checked_on' => 'the date it was checked'] as $field => $what) {
                    if (blank($row[$field] ?? null)) {
                        $validator->errors()->add("dietary.$attribute.$field", (Record::attributes()[$attribute] ?? $attribute).': verified information needs '.$what.'.');
                    }
                }
                if ($attribute === 'halal_certified' && $support === Record::SUPPORTED) {
                    foreach (['certifier', 'certificate_reference', 'coverage', 'valid_from', 'expires_on'] as $field) {
                        if (blank($row[$field] ?? null)) {
                            $validator->errors()->add("dietary.$attribute.$field", 'Halal: verified halal needs the certificate details ('.str_replace('_', ' ', $field).').');
                        }
                    }
                    if (filled($row['expires_on'] ?? null) && $row['expires_on'] < today()->toDateString()) {
                        $validator->errors()->add("dietary.$attribute.expires_on", 'Halal: that certificate has expired.');
                    }
                }
            }
        });

        $data = $validator->validate();
        $clean = [];

        foreach ((array) ($data['dietary'] ?? []) as $attribute => $row) {
            $support = $row['support'] ?? Record::UNKNOWN;
            $clean[$attribute] = ['support' => $support] + array_intersect_key(
                $row,
                array_flip(['evidence', 'source_name', 'source_url', 'checked_on', 'certifier', 'certificate_reference', 'coverage', 'valid_from', 'expires_on']),
            );
        }

        return ['attributes' => $clean, 'description' => filled($data['dietary_description'] ?? null) ? trim((string) $data['dietary_description']) : null];
    }

    /**
     * An owner's approved declaration goes live: each attribute becomes (or stays) a declared record. Verified attributes are skipped,
     * "unknown" removes the declaration, and the free-text description is replaced.
     */
    public static function applyDeclaration(Restaurant $restaurant, array $payload): void
    {
        DB::transaction(function () use ($restaurant, $payload) {
            foreach ((array) ($payload['attributes'] ?? []) as $attribute => $row) {
                if (! isset(Record::attributes()[$attribute])) {
                    continue;
                }

                $existing = Record::query()->where('restaurant_id', $restaurant->id)->where('preference', $attribute)->first();

                if ($existing && $existing->data_origin === Record::VERIFIED && in_array($existing->support, [Record::SUPPORTED, Record::NOT_SUPPORTED], true)) {
                    continue;
                }

                if (($row['support'] ?? Record::UNKNOWN) === Record::UNKNOWN) {
                    self::forget($existing);

                    continue;
                }

                Record::query()->updateOrCreate(['restaurant_id' => $restaurant->id, 'preference' => $attribute], [
                    'status' => 'declared', 'support' => $row['support'], 'data_origin' => Record::DECLARED,
                    'source_name' => 'Declared by the establishment', 'source_url' => null, 'evidence' => $row['evidence'] ?? null,
                    'checked_on' => today(), 'certifier' => $row['certifier'] ?? null, 'certificate_reference' => $row['certificate_reference'] ?? null,
                    'coverage' => null, 'valid_from' => null, 'expires_on' => $row['expires_on'] ?? null,
                ]);
            }

            if (array_key_exists('description', $payload)) {
                $restaurant->forceFill(['dietary_description' => $payload['description']])->save();
            }
        });
    }

    /** An administrator's verification: independent, evidenced, and replacing any declaration of the same attribute. "Unknown" clears it. */
    public static function applyVerification(Restaurant $restaurant, array $payload): void
    {
        DB::transaction(function () use ($restaurant, $payload) {
            foreach ((array) ($payload['attributes'] ?? []) as $attribute => $row) {
                if (! isset(Record::attributes()[$attribute])) {
                    continue;
                }

                $support = $row['support'] ?? Record::UNKNOWN;
                $existing = Record::query()->where('restaurant_id', $restaurant->id)->where('preference', $attribute)->first();

                if ($support === Record::UNKNOWN) {
                    self::forget($existing);

                    continue;
                }

                Record::query()->updateOrCreate(['restaurant_id' => $restaurant->id, 'preference' => $attribute], [
                    'status' => 'confirmed', 'support' => $support, 'data_origin' => Record::VERIFIED,
                    'source_name' => $row['source_name'] ?? null, 'source_url' => $row['source_url'] ?? null, 'evidence' => $row['evidence'] ?? null,
                    'checked_on' => $row['checked_on'] ?? today(), 'certifier' => $row['certifier'] ?? null,
                    'certificate_reference' => $row['certificate_reference'] ?? null, 'coverage' => $row['coverage'] ?? null,
                    'valid_from' => $row['valid_from'] ?? null, 'expires_on' => $row['expires_on'] ?? null,
                ]);
            }

            if (array_key_exists('description', $payload)) {
                $restaurant->forceFill(['dietary_description' => $payload['description']])->save();
            }
        });
    }

    /** "Unknown" clears what was declared or verified. A demonstration row belongs to demonstration mode and is left alone. */
    private static function forget(?Record $existing): void
    {
        if ($existing && ! in_array($existing->data_origin, [Record::DEMONSTRATION, Record::SYNTHETIC], true)) {
            $existing->delete();
        }
    }

    /** How a support state is worded. */
    public static function label(string $support): string
    {
        return Record::SUPPORT_STATES[$support] ?? 'Unknown';
    }

    /** Where information comes from, in words a visitor reads. */
    public static function originLabel(?string $origin): string
    {
        return match ($origin) {
            Record::VERIFIED => 'Verified by DOT',
            Record::DECLARED => 'Declared by the establishment, not independently verified',
            Record::DEMONSTRATION => DemoPresentation::hidesLabels() ? 'Please confirm with the restaurant before you order' : 'Demonstration data, not real',
            Record::SYNTHETIC => DemoPresentation::hidesLabels() ? 'Please confirm with the restaurant before you order' : 'Synthetic dietary data - not verified',
            default => 'No information yet',
        };
    }
}
