<?php

namespace App\Http\Controllers\Establishment;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Establishment\Concerns\ReturnsToPage;
use App\Models\EstablishmentAccount;
use App\Models\ListingPhoto;
use App\Services\Amenities\AmenityStore;
use App\Services\Establishment\ListingReadiness;
use App\Support\Amenities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use App\Services\Listings\ListingDraft;
use App\Support\Toast;

class EstablishmentPhotoController extends Controller
{
    use ReturnsToPage;

    public const CATEGORIES = ['General', 'Exterior', 'Interior', 'Amenities', 'Accessibility', 'Food', 'Views'];

    /** The categories whose photos say which amenity they show; the system never reads the picture, the uploader says. */
    public const AMENITY_CATEGORIES = ['Amenities' => Amenities::FACILITY, 'Accessibility' => Amenities::ACCESS];

    /** @return array<string, array<string, string>> category => [key => label], what each amenity category may be about, for this kind */
    public static function amenityChoices(string $kind): array
    {
        $out = [];
        foreach (self::AMENITY_CATEGORIES as $category => $group) {
            $out[$category] = collect(Amenities::keysFor($kind, $group))->mapWithKeys(fn ($k) => [$k => Amenities::label($k)])->all();
        }

        return array_filter($out);
    }

    public function index(Request $request): View|RedirectResponse
    {
        $establishment = $request->user('establishment');
        $listing = $establishment->matchedListing;

        if (! $listing) {
            return redirect()->route('establishment.overview')
                ->with(Toast::success('No listing linked yet', 'A DOT Admin will link one once your accreditation is verified.'));
        }

        // Photos still waiting for DOT are shown too, marked as waiting.
        $photos = $listing->photosWithDrafts;

        return view('establishment.photos', [
            'establishment' => $establishment,
            'listing' => $listing,
            'photos' => $photos,
            'categories' => self::CATEGORIES,
        ]);
    }

    public function create(Request $request): View|Response|RedirectResponse
    {
        $establishment = $request->user('establishment');
        $listing = $establishment->matchedListing;

        if (! $listing) {
            return redirect()->route('establishment.overview')
                ->with(Toast::success('No listing linked yet', 'A DOT Admin will link one once your accreditation is verified.'));
        }

        return $this->modalView($request, 'establishment.form-page', 'establishment.forms.photos-upload', [
            'establishment' => $establishment, 'listing' => $listing, 'categories' => self::CATEGORIES,
            'amenityChoices' => self::amenityChoices($establishment->listing_kind),
            'section' => 'photos-upload', 'title' => 'Upload photos', 'sub' => 'JPG, PNG or WebP, up to 2 MB each',
        ]);
    }

    /** The credit form: for one photo, or (no photo) for every photo that still has none. */
    public function creditForm(Request $request, ?ListingPhoto $photo = null): View|Response|RedirectResponse
    {
        $establishment = $request->user('establishment');
        $listing = $establishment->matchedListing;

        abort_if(! $listing, 404);

        if ($photo) {
            $this->authorizePhoto($establishment, $photo);
            $photos = collect([$photo]);
        } else {
            $readiness = app(ListingReadiness::class);
            $photos = $readiness->realPhotos($listing)->reject(fn (ListingPhoto $p) => $readiness->credited($p))->values();
        }

        return $this->modalView($request, 'establishment.form-page', 'establishment.forms.photo-credit', [
            'establishment' => $establishment, 'listing' => $listing, 'photos' => $photos, 'single' => (bool) $photo,
            'action' => $photo ? route('establishment.photos.credit', $photo) : route('establishment.photos.credit.bulk'),
            'section' => 'photo-credit', 'title' => 'Photo credit', 'sub' => 'Travellers see who took each photo',
        ]);
    }

    public function saveCredit(Request $request, ?ListingPhoto $photo = null): RedirectResponse|JsonResponse
    {
        $establishment = $request->user('establishment');
        $listing = $establishment->matchedListing;

        abort_if(! $listing, 404);

        $data = $request->validate([
            'credit_text' => ['nullable', 'required_without:own', 'string', 'max:120'],
            'own' => ['nullable', 'boolean'],
        ], ['credit_text.required_without' => 'Say who took the photo, or tick that it is your own.']);

        $credit = $request->boolean('own') ? $establishment->business_name : trim((string) $data['credit_text']);

        if ($photo) {
            $this->authorizePhoto($establishment, $photo);
            $targets = collect([$photo]);
        } else {
            $readiness = app(ListingReadiness::class);
            $targets = $readiness->realPhotos($listing)->reject(fn (ListingPhoto $p) => $readiness->credited($p));
        }

        // credit_text is what travellers read under the photo; source_name is what DOT's completeness check reads.
        $targets->each(fn (ListingPhoto $p) => $p->update(['credit_text' => $credit, 'source_name' => $credit]));

        return $this->savedTo($request, route('establishment.photos'), Toast::success('Credit saved', 'It shows under the photo on your public page.'));
    }

    /** Drag-and-drop order: the ids of the listing's photos, first to last. */
    public function reorderAll(Request $request): JsonResponse
    {
        $establishment = $request->user('establishment');
        abort_if(! $establishment->matchedListing, 404);

        $ids = $request->validate(['order' => ['required', 'array'], 'order.*' => ['integer']])['order'];

        $own = ListingPhoto::withoutGlobalScopes()->where('listing_kind', $establishment->listing_kind)
            ->where('listing_id', $establishment->matched_listing_id)->pluck('id')->all();

        $this->number(array_intersect($ids, $own));

        return response()->json(['ok' => true]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $establishment = $request->user('establishment');
        $listing = $establishment->matchedListing;

        abort_if(! $listing, 404);

        $data = $request->validate([
            'photos' => ['required', 'array', 'max:10'],
            'photos.*' => ['image', 'max:2048'],
            'category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'credit_text' => ['nullable', 'required_without:own', 'string', 'max:120'],
            'own' => ['nullable', 'boolean'],
            'amenity' => ['nullable', 'string'],
        ], ['credit_text.required_without' => 'Say who took the photos, or tick that they are your own.']);

        // An Amenities or Accessibility photo has to say which one it shows, from the same list the listing ticks.
        $choices = self::amenityChoices($establishment->listing_kind)[$data['category']] ?? null;
        $amenity = null;
        if ($choices !== null) {
            if (empty($data['amenity']) || ! array_key_exists($data['amenity'], $choices)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['amenity' => 'Say which amenity the photo shows, so it is not just "'.$data['category'].'".']);
            }
            $amenity = $data['amenity'];
        }

        $credit = $request->boolean('own') ? $establishment->business_name : trim((string) ($data['credit_text'] ?? ''));

        $nextSort = (int) $listing->photosWithDrafts()->max('sort_order') + 1;
        $hasPhotos = $listing->photosWithDrafts()->coverEligible()->exists();
        $drafts = app(ListingDraft::class);

        foreach ($data['photos'] as $i => $file) {
            $path = $file->store("listings/{$establishment->listing_kind}/{$listing->id}", 'public');

            $photo = ListingPhoto::create([
                // Hidden from travelers until DOT approves the draft it goes into.
                'review_status' => 'draft',
                'listing_kind' => $establishment->listing_kind,
                'listing_id' => $listing->id,
                'path' => $path,
                'category' => $data['category'],
                'amenity' => $amenity,
                'sort_order' => $nextSort + $i,
                'is_primary' => ! $hasPhotos && $i === 0 && !$amenity && !in_array($data['category'], ['Amenities', 'Accessibility'], true),
                'credit_text' => $credit,
                'source_name' => $credit,
            ]);
            // The photo says the amenity is there; it is ticked on the listing when DOT approves the photo.
            $drafts->stageItem($establishment, 'photo', ['id' => $photo->id, 'amenity' => $amenity]);
        }

        $n = count($data['photos']);

        return $this->savedTo($request, route('establishment.photos'), Toast::success('Photos saved to your draft', "{$n} photo".($n === 1 ? '' : 's').' will show on your listing once DOT approves them. Send your draft to DOT when you are ready.'));
    }

    public function setPrimary(Request $request, ListingPhoto $photo): RedirectResponse
    {
        $this->authorizePhoto($request->user('establishment'), $photo);

        if ($photo->isAmenityPhoto()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['photo' => 'Amenity and accessibility photos appear with their features. Choose a general, exterior or other listing photo for the cover.']);
        }

        // A cover travellers cannot see yet would leave the public page without one.
        if ($photo->review_status !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['photo' => 'This photo is still waiting for DOT. You can make it the cover once DOT approves it.']);
        }

        ListingPhoto::where('listing_kind', $photo->listing_kind)
            ->where('listing_id', $photo->listing_id)
            ->update(['is_primary' => false]);

        $photo->update(['is_primary' => true]);

        return back()->with(Toast::success('Cover photo updated', 'This image now leads your listing in search results.'));
    }

    public function destroy(Request $request, ListingPhoto $photo): RedirectResponse
    {
        $establishment = $request->user('establishment');
        $this->authorizePhoto($establishment, $photo);

        $wasPrimary = $photo->is_primary;
        $listingKind = $photo->listing_kind;
        $listingId = $photo->listing_id;

        // A photo still waiting leaves its draft or submission too, so DOT never reviews a picture that is gone.
        app(ListingDraft::class)->forgetItem('photo', $photo->id);
        $photo->deleteWithFile();

        if ($wasPrimary) {
            ListingPhoto::where('listing_kind', $listingKind)
                ->where('listing_id', $listingId)
                ->coverEligible()
                ->orderBy('sort_order')
                ->first()?->update(['is_primary' => true]);
        }

        return back()->with(Toast::success('Photo removed', 'It no longer appears on your listing.'));
    }

    public function moveUp(Request $request, ListingPhoto $photo): RedirectResponse
    {
        $this->reorder($request, $photo, -1);

        return back();
    }

    public function moveDown(Request $request, ListingPhoto $photo): RedirectResponse
    {
        $this->reorder($request, $photo, 1);

        return back();
    }

    private function reorder(Request $request, ListingPhoto $photo, int $direction): void
    {
        $this->authorizePhoto($request->user('establishment'), $photo);

        // The same photos, in the same order, as the Photos page shows them, waiting ones included. Numbered afresh, because
        // photos added together can share a number and swapping two equal numbers moves nothing.
        $siblings = $request->user('establishment')->matchedListing->photosWithDrafts()->get()->values();
        $index = $siblings->search(fn ($p) => $p->id === $photo->id);
        $swap = $index === false ? -1 : $index + $direction;

        if (! isset($siblings[$swap])) {
            return;
        }

        $order = $siblings->pluck('id')->all();
        [$order[$index], $order[$swap]] = [$order[$swap], $order[$index]];
        $this->number($order);
    }

    /** @param  list<int>  $ids  first to last */
    private function number(array $ids): void
    {
        foreach (array_values($ids) as $position => $id) {
            ListingPhoto::withoutGlobalScopes()->whereKey($id)->update(['sort_order' => $position]);
        }
    }

    private function authorizePhoto(EstablishmentAccount $establishment, ListingPhoto $photo): void
    {
        abort_unless(
            $photo->listing_kind === $establishment->listing_kind
                && $photo->listing_id === $establishment->matched_listing_id,
            403
        );
    }
}
