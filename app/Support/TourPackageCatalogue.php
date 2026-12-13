<?php

namespace App\Support;

/**
 * The sample tour packages of the thesis demonstration, as written by the ExploreDVO team. They are not offers of a real company:
 * every one belongs to a sample operator (see App\Console\Commands\FillTourPackages). The stops are places in the catalogue; a
 * restaurant or a stay named here is a suggested stop on the route, not a partner of the package.
 *
 * A stop is [kind, place, minutes, title, note, 'at' => not before this time]. A place is "d:slug" (destination), "r:slug"
 * (restaurant), "a:slug" (stay) or null for something with no listing, such as a campsite. The journeys are not written here:
 * the command works them out, so the times always leave room for the drive.
 */
final class TourPackageCatalogue
{
    private const PAY = 'Order and pay at the restaurant. Lunch is not in the price.';

    private const PACKED = 'A packed lunch is in the price.';

    private const ROOM = 'The room is in the price. Dinner is on your own.';

    private const PERSONAL = 'Personal expenses and tips';

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::existing() + self::additional();
    }

    private static function before(string $name, string $region, array $days = []): array
    {
        return ['description' => "{$name} is a curated tour package covering DOT-accredited stops in {$region}.", 'days' => $days];
    }

    private static function existing(): array
    {
        return [
            'samal-island-hopping-day-tour' => [
                'operator' => 'davao-island-explorers', 'region' => 'Island Garden City of Samal',
                'before' => self::before('Samal Island Hopping Day Tour', 'Island Garden City of Samal', [['Island hopping day', '[SAMPLE] Roundtrip ferry transfer to the Island Garden City of Samal, island hopping by boat, buffet lunch and snorkelling with a guide. Times and stops are illustrative, not a confirmed operator schedule.']]),
                'description' => 'A full day on the water around Samal. Snorkel near Big Ligid Island, swim at Wishing Island and have a buffet lunch by the beach in Kaputian. You start and end at Sta. Ana Wharf in Davao City.',
                'meet' => ['Sta. Ana Wharf, Davao City', 'sta-ana-wharf'], 'group' => [2, 15], 'difficulty' => 'easy',
                'not_included' => ['Beach and environmental fees', 'Drinks other than water', self::PERSONAL],
                'bring' => ['Swimwear and a towel', 'Sun protection', 'Dry bag for your phone', 'Extra clothes', 'Cash for entrance fees'],
                'days' => [
                    ['title' => 'Three stops by boat', 'description' => 'Snorkeling, swimming and a beach lunch.', 'start' => '07:00', 'stops' => [
                        ['activity', 'd:big-ligid-island', 90, 'Snorkeling with a guide', 'Snorkeling gear is in the price.'],
                        ['activity', 'd:wishing-island', 75, 'Swim and take photos', null],
                        ['meal', 'd:kaputian-beach', 60, 'Buffet lunch by the beach', 'Lunch is in the price.', 'at' => '11:30'],
                        ['activity', 'd:kaputian-beach', 90, 'Free time on the beach', null],
                    ]],
                ],
            ],
            'eden-nature-park-day-adventure' => [
                'operator' => 'highland-trails-davao', 'region' => 'Davao City',
                'before' => self::before('Eden Nature Park Day Adventure', 'Davao City'),
                'description' => 'A cool day in the hills of Toril. Spend the morning on the rides at Eden Nature Park, have a buffet lunch there, then stop for a mountain view on the way down.',
                'meet' => ['Osmeña Park, Davao City', 'osmena-park'], 'group' => [2, 12], 'difficulty' => 'easy',
                'not_included' => ['Extra rides and activities', 'Snacks', self::PERSONAL],
                'bring' => ['Light jacket', 'Closed shoes', 'Rain cover', 'Sun protection'],
                'days' => [
                    ['title' => 'A day in the highlands', 'description' => 'Rides, gardens and a mountain view.', 'start' => '07:45', 'stops' => [
                        ['activity', 'd:eden-nature-park', 150, 'Zipline, cable car and garden walk', 'One zipline session and one cable car ride are in the price.', 'at' => '09:00'],
                        ['meal', 'd:eden-nature-park', 60, 'Buffet lunch at the park', 'Lunch is in the price.', 'at' => '11:30'],
                        ['activity', 'd:eden-nature-park', 60, 'Easy nature walk', null],
                        ['activity', 'd:tiki-tagu', 60, 'Mountain view stop', null],
                    ]],
                ],
            ],
            'mount-apo-3-day-summit-trek' => [
                'operator' => 'apo-summit-guides', 'region' => 'Davao del Sur',
                'before' => self::before('Mount Apo 3-Day Summit Trek', 'Davao del Sur'),
                'description' => 'A guided three-day climb to the top of Mount Apo, the highest mountain in the Philippines. You walk up from the Kapatagan side, camp for two nights and rest at a hot spring on the last day.',
                'meet' => ['Digos City Ecopark, Davao del Sur', 'digos-city-ecopark-and-arboretum'], 'group' => [4, 10], 'difficulty' => 'hard',
                'not_included' => ['Medical certificate', 'Personal trekking gear', self::PERSONAL],
                'bring' => ['Medical certificate for the climb permit', 'Trekking shoes', 'Warm jacket', 'Headlamp', 'Rain cover', 'Personal medicine'],
                'days' => [
                    ['title' => 'Walk up to the first camp', 'description' => 'Registration, orientation and the first climb.', 'start' => '06:00', 'stops' => [
                        ['activity', 'd:mt-apo-kapatagan-trail', 60, 'Registration and safety orientation', 'The guide checks your permit and gear.'],
                        ['activity', null, 360, 'Guided climb to the first camp', 'Packed lunch on the trail. Your pace decides the arrival time.'],
                        ['overnight', null, 0, 'Night at the first camp', 'Tents, dinner and breakfast are in the price.'],
                    ]],
                    ['title' => 'Summit day', 'description' => 'An early start to reach the top, then down to the second camp.', 'start' => '05:00', 'from' => 'Start at the first camp', 'stops' => [
                        ['activity', 'd:mount-apo-natural-park', 330, 'Climb to the summit', 'The guide can turn the group back if the weather is bad.'],
                        ['activity', null, 240, 'Walk down to the second camp', 'Packed lunch on the trail.'],
                        ['overnight', null, 0, 'Night at the second camp', 'Dinner and breakfast are in the price.'],
                    ]],
                    ['title' => 'Back down and a hot spring', 'description' => 'A short walk down, a warm soak and lunch in Digos City.', 'start' => '06:30', 'from' => 'Start at the second camp', 'stops' => [
                        ['activity', 'd:mt-apo-kapatagan-trail', 180, 'Walk down to the trailhead', null],
                        ['activity', 'd:marawer-hot-spring', 75, 'Rest at the hot spring', null],
                        ['meal', 'r:kusina-kabacan', 60, 'Lunch in Digos City', 'Lunch is in the price.', 'at' => '11:30'],
                    ]],
                ],
            ],
            'davao-city-cultural-heritage-tour' => [
                'operator' => 'davao-heritage-walks', 'region' => 'Davao City',
                'before' => self::before('Davao City Cultural Heritage Tour', 'Davao City', [['Davao City heritage half day', "[SAMPLE] Guided half-day visit to People's Park and a museum, with air-conditioned van transfers. Times and stops are illustrative, not a confirmed operator schedule."]]),
                'description' => "An afternoon in the old centre of Davao City with a local guide: San Pedro Cathedral, Museo Dabawenyo, People's Park and Chinatown. The stops are close to each other, so the rides are short.",
                'meet' => ['Osmeña Park, Davao City', 'osmena-park'], 'group' => [2, 14], 'difficulty' => 'easy',
                'not_included' => ['Lunch and snacks', self::PERSONAL],
                'bring' => ['Comfortable shoes', 'Umbrella', 'Water bottle', 'Clothes that cover shoulders and knees for the church'],
                'days' => [
                    ['title' => 'An afternoon in the old city', 'description' => 'Church, museum, park and Chinatown.', 'start' => '12:30', 'stops' => [
                        ['activity', 'd:san-pedro-cathedral-sample', 30, 'See the cathedral', null],
                        ['activity', 'd:museo-dabawenyo-sample', 60, 'Guided museum visit', 'The museum entrance is in the price.'],
                        ['activity', 'd:peoples-park', 45, 'Walk in the park', null],
                        ['activity', 'd:davao-chinatown', 60, 'Walk and snack stop', 'Snacks are not in the price.'],
                    ]],
                ],
            ],
            'dahican-beach-surf-chill-package' => [
                'operator' => 'mati-surf-co', 'region' => 'Davao Oriental',
                'before' => self::before('Dahican Beach Surf & Chill Package', 'Davao Oriental'),
                'description' => 'Two easy days in Mati City. Take two surf lessons on Dahican Beach, walk through the Guang-guang mangroves and see the Sleeping Dinosaur from the viewpoint. One night in Mati City is in the price.',
                'meet' => ['Mati City Baywalk, Davao Oriental', 'mayor-francisco-g-rabat-park-and-baywalk'], 'group' => [2, 10], 'difficulty' => 'moderate',
                'not_included' => ['Travel to and from Mati City', 'Lunch and dinner', self::PERSONAL],
                'bring' => ['Swimwear and a towel', 'Rash guard', 'Sun protection', 'Extra clothes', 'Cash for meals'],
                'days' => [
                    ['title' => 'First waves and mangroves', 'description' => 'Your first lesson, then a calm afternoon.', 'start' => '08:00', 'stops' => [
                        ['activity', 'd:dahican-beach', 120, 'First surf lesson', 'The board and the lesson are in the price.'],
                        ['meal', 'r:bawud-dahican', 75, 'Lunch near the beach', self::PAY, 'at' => '11:30'],
                        ['activity', 'd:guang-guang-mangrove-forest-sample', 75, 'Mangrove walk', null],
                        ['overnight', 'a:dahican-beach-resort-and-spa', 0, 'Overnight stay', self::ROOM],
                    ]],
                    ['title' => 'Second lesson and the viewpoint', 'description' => 'One more surf, then the famous view.', 'start' => '07:00', 'from' => 'Start at your stay', 'stops' => [
                        ['meal', 'a:dahican-beach-resort-and-spa', 45, 'Breakfast', 'Breakfast is in the price.'],
                        ['activity', 'd:dahican-beach', 120, 'Second surf lesson', 'The board and the lesson are in the price.'],
                        ['meal', 'r:parola-baywalk-restaurant', 60, 'Lunch at the baywalk', self::PAY, 'at' => '11:00'],
                        ['activity', 'd:sleeping-dinosaur-island-viewpoint', 45, 'Photos at the viewpoint', null],
                    ]],
                ],
            ],
        ];
    }

    private static function additional(): array
    {
        $day = ['duration_label' => '1 Day', 'duration_days' => 1];
        $two = ['duration_label' => '2 Days, 1 Night', 'duration_days' => 2];
        $new = fn (string $name, string $type, int $price, string $tier, array $length) => ['name' => $name, 'type' => $type, 'price_per_pax' => $price, 'price_tier' => $tier] + $length;

        return [
            'samal-bat-cave-and-hagimit-falls-day-tour' => [
                'new' => $new('Samal Bat Cave and Hagimit Falls Day Tour', 'Nature & Adventure', 1350, 'Mid-range', $day),
                'operator' => 'davao-island-explorers', 'region' => 'Island Garden City of Samal',
                'description' => 'See the other side of Samal in one day: the bats of Monfort Bat Cave, a cool swim at Hagimit Falls, and an afternoon on the beach at Paradise Island.',
                'meet' => ['SM Lanang, Davao City', 'sm-lanang'], 'group' => [2, 12], 'difficulty' => 'easy',
                'inclusions' => ['Van and ferry transfers', 'Entrance fees', 'Tour guide', 'Drinking water'],
                'not_included' => ['Lunch', 'Cottage rental', self::PERSONAL],
                'bring' => ['Swimwear and a towel', 'Closed shoes or sandals with grip', 'Sun protection', 'Cash for lunch'],
                'days' => [
                    ['title' => 'Cave, falls and beach', 'description' => 'Three places across the island.', 'start' => '07:30', 'stops' => [
                        ['activity', 'd:monfort-bat-cave-sample', 45, 'Guided cave viewing', null, 'at' => '09:00'],
                        ['activity', 'd:hagimit-falls-sample', 90, 'Swim at the falls', null],
                        ['meal', 'd:paradise-island-park-beach-resort', 60, 'Lunch at the resort', 'Lunch is not in the price.', 'at' => '11:30'],
                        ['activity', 'd:paradise-island-park-beach-resort', 120, 'Free time on the beach', null],
                    ]],
                ],
            ],
            'philippine-eagle-and-malagos-garden-day-tour' => [
                'new' => $new('Philippine Eagle and Malagos Garden Day Tour', 'Wildlife', 1650, 'Mid-range', $day),
                'operator' => 'highland-trails-davao', 'region' => 'Davao City',
                'description' => 'Meet the Philippine Eagle, walk through the gardens of Malagos and end at a quiet bamboo park. A good choice for families with children.',
                'meet' => ['Osmeña Park, Davao City', 'osmena-park'], 'group' => [2, 14], 'difficulty' => 'easy',
                'inclusions' => ['Van transfers', 'Entrance fees', 'Tour guide', 'Drinking water'],
                'not_included' => ['Lunch', self::PERSONAL],
                'bring' => ['Comfortable shoes', 'Insect repellent', 'Umbrella', 'Cash for lunch'],
                'days' => [
                    ['title' => 'Eagles and gardens', 'description' => 'A relaxed day in the Calinan area.', 'start' => '07:30', 'stops' => [
                        ['activity', 'd:philippine-eagle-center', 105, 'Guided visit', null],
                        ['meal', 'd:malagos-garden-resort', 60, 'Lunch at the garden', 'Lunch is not in the price.', 'at' => '11:15'],
                        ['activity', 'd:malagos-garden-resort', 120, 'Garden walk', null],
                        ['activity', 'd:davao-bamboo-sanctuary-and-ecological-park', 45, 'Short walk among the bamboo', null],
                    ]],
                ],
            ],
            'panabo-and-tagum-city-day-tour' => [
                'new' => $new('Panabo and Tagum City Day Tour', 'Cultural Heritage', 1100, 'Budget-Friendly', $day),
                'operator' => 'davao-heritage-walks', 'region' => 'Davao del Norte',
                'description' => 'An easy day north of Davao City: mangroves in Panabo, a war memorial in Carmen, and the cathedral with the giant rosary in Tagum.',
                'meet' => ['SM Lanang, Davao City', 'sm-lanang'], 'group' => [2, 14], 'difficulty' => 'easy',
                'inclusions' => ['Van transfers', 'Local guide', 'Drinking water'],
                'not_included' => ['Lunch', 'Entrance fees, if any', self::PERSONAL],
                'bring' => ['Comfortable shoes', 'Insect repellent', 'Umbrella', 'Cash for lunch'],
                'days' => [
                    ['title' => 'From the mangroves to the cathedral', 'description' => 'Nature in the morning, the city after lunch.', 'start' => '07:30', 'stops' => [
                        ['activity', 'd:panabo-mangrove-park', 75, 'Mangrove walk', null],
                        ['activity', 'd:battle-of-ising-memorial', 45, 'Memorial and local history', null],
                        ['meal', 'r:bigfat-tummys-steak-and-seafood-restaurant', 75, 'Lunch in Tagum City', self::PAY, 'at' => '11:30'],
                        ['activity', 'd:christ-the-king-cathedral-giant-rosary-sample', 45, 'See the cathedral and the rosary', null],
                        ['activity', 'd:energy-park', 60, 'Walk in the park', null],
                    ]],
                ],
            ],
            'kapalong-cave-and-falls-adventure' => [
                'new' => $new('Kapalong Cave and Falls Adventure', 'Adventure & Hiking', 1900, 'Mid-range', $day),
                'operator' => 'highland-trails-davao', 'region' => 'Davao del Norte',
                'description' => 'For travellers who like to get muddy. Explore Alina Cave with a guide, have a packed lunch by the water and swim at Tagtugonan Falls.',
                'meet' => ['Freedom Park, Tagum City', 'freedom-park-tagum'], 'group' => [4, 10], 'difficulty' => 'hard',
                'inclusions' => ['Van transfers', 'Cave guide', 'Helmet and headlamp', 'Packed lunch', 'Drinking water'],
                'not_included' => ['Travel to Tagum City', 'Community and environmental fees', self::PERSONAL],
                'bring' => ['Shoes that can get wet', 'Extra clothes', 'Dry bag', 'Insect repellent', 'Personal medicine'],
                'days' => [
                    ['title' => 'Cave in the morning, falls after lunch', 'description' => 'Wear shoes that can get wet.', 'start' => '07:30', 'stops' => [
                        ['activity', 'd:alina-cave', 120, 'Guided caving', 'Helmet and headlamp are in the price.'],
                        ['meal', 'd:tagtugonan-falls', 60, 'Packed lunch by the falls', self::PACKED, 'at' => '11:30'],
                        ['activity', 'd:tagtugonan-falls', 120, 'Swim at the falls', null],
                    ]],
                ],
            ],
            'maragusan-falls-and-sea-of-clouds-getaway' => [
                'new' => $new('Maragusan Falls and Sea of Clouds Getaway', 'Nature & Adventure', 3400, 'Mid-range', $two),
                'operator' => 'highland-trails-davao', 'region' => 'Davao de Oro',
                'description' => 'Two cool days in the valley of Maragusan. Visit Tagbibinta Falls and a cold spring, wake up early for the sea of clouds, then warm up at a hot spring before going home.',
                'meet' => ['Freedom Park, Tagum City', 'freedom-park-tagum'], 'group' => [2, 12], 'difficulty' => 'moderate',
                'inclusions' => ['Van transfers', 'Overnight accommodation', 'Breakfast on day 2', 'Tour guide', 'Entrance fees'],
                'not_included' => ['Travel to Tagum City', 'Lunch and dinner', self::PERSONAL],
                'bring' => ['Warm jacket', 'Shoes with good grip', 'Swimwear and a towel', 'Rain cover', 'Cash for meals'],
                'days' => [
                    ['title' => 'Falls and a cold spring', 'description' => 'The drive up, then two places to swim.', 'start' => '08:00', 'stops' => [
                        ['meal', 'r:jenniel-s-caf', 60, 'Early lunch in Maragusan', self::PAY, 'at' => '11:00'],
                        ['activity', 'd:tagbibinta-falls-sample', 105, 'Walk and swim at the falls', null],
                        ['activity', 'd:aguacan-cold-spring', 60, 'Dip in the cold spring', null],
                        ['overnight', 'a:aguakan-resort', 0, 'Overnight stay', self::ROOM],
                    ]],
                    ['title' => 'Sea of clouds and a hot spring', 'description' => 'An early start, then an easy day.', 'start' => '04:45', 'from' => 'Start at your stay', 'stops' => [
                        ['activity', 'd:calamba-farm-sea-of-clouds-sample', 90, 'Sunrise viewing', 'The clouds depend on the weather.'],
                        ['meal', 'a:aguakan-resort', 75, 'Breakfast back at the resort', 'Breakfast is in the price.'],
                        ['activity', 'd:kanlawig-hot-spring-resort', 105, 'Soak in the hot spring', null],
                        ['meal', 'r:skyway21-nature-park', 75, 'Lunch with a view', self::PAY, 'at' => '11:00'],
                    ]],
                ],
            ],
            'nabunturan-hot-spring-and-grape-farm-day-tour' => [
                'new' => $new('Nabunturan Hot Spring and Grape Farm Day Tour', 'Nature & Adventure', 1250, 'Mid-range', $day),
                'operator' => 'highland-trails-davao', 'region' => 'Davao de Oro',
                'description' => 'A slow day in Nabunturan: grapes on the vine, lunch in town, and a warm soak at Mainit Hot Springs.',
                'meet' => ['Freedom Park, Tagum City', 'freedom-park-tagum'], 'group' => [2, 14], 'difficulty' => 'easy',
                'inclusions' => ['Van transfers', 'Entrance fees', 'Tour guide', 'Drinking water'],
                'not_included' => ['Travel to Tagum City', 'Lunch', 'Fruit you buy at the farm', self::PERSONAL],
                'bring' => ['Swimwear and a towel', 'Extra clothes', 'Sun protection', 'Cash for lunch'],
                'days' => [
                    ['title' => 'Farm, lunch and hot spring', 'description' => 'Three places close to each other.', 'start' => '08:30', 'stops' => [
                        ['activity', 'd:the-grape-valley', 75, 'Farm walk', 'Fruit depends on the season.'],
                        ['meal', 'r:arvies-cafe', 75, 'Lunch in Nabunturan', self::PAY, 'at' => '11:15'],
                        ['activity', 'd:mainit-hot-springs-protected-landscape-toyozu-mountain-resort-sample', 120, 'Soak in the hot springs', null],
                    ]],
                ],
            ],
            'malita-faith-and-coast-day-tour' => [
                'new' => $new('Malita Faith and Coast Day Tour', 'Cultural Heritage', 1800, 'Mid-range', $day),
                'operator' => 'apo-summit-guides', 'region' => 'Davao Occidental',
                'description' => 'A day trip to the youngest province in the region. Visit two shrines in Malita, see the provincial capitol, and end by the sea.',
                'meet' => ['Digos City Ecopark, Davao del Sur', 'digos-city-ecopark-and-arboretum'], 'group' => [4, 12], 'difficulty' => 'easy',
                'inclusions' => ['Van transfers', 'Packed lunch', 'Tour guide', 'Drinking water'],
                'not_included' => ['Travel to Digos City', 'Snorkeling gear', 'Donations at the shrines', self::PERSONAL],
                'bring' => ['Clothes that cover shoulders and knees', 'Sun protection', 'Swimwear and a towel', 'Umbrella'],
                'days' => [
                    ['title' => 'Shrines, capitol and the sea', 'description' => 'A calm morning and a seaside afternoon.', 'start' => '07:15', 'stops' => [
                        ['activity', 'd:divine-mercy-shrine', 60, 'Visit the shrine', null],
                        ['activity', 'd:sanctuario-de-santo-rosario', 45, 'Quiet time and photos', null],
                        ['meal', 'd:sanctuario-de-santo-rosario', 45, 'Packed lunch', self::PACKED, 'at' => '11:15'],
                        ['activity', 'd:davao-occidental-provincial-capitol-complex-sample', 30, 'Photo stop at the capitol', null],
                        ['activity', 'd:malita-dives-marine-sanctuary-sample', 90, 'Seaside time', 'Ask the guide first if you want to go in the water.'],
                    ]],
                ],
            ],
            'davao-occidental-falls-and-shrine-day-trip' => [
                'new' => $new('Davao Occidental Falls and Shrine Day Trip', 'Nature & Adventure', 2100, 'Mid-range', $day),
                'operator' => 'apo-summit-guides', 'region' => 'Davao Occidental',
                'description' => 'Go farther south than most visitors do. Swim at Kepiya Falls, have a packed lunch there, then see the Christ the Redeemer statue before the drive back to Malita.',
                'meet' => ['Provincial Capitol, Malita', 'davao-occidental-provincial-capitol-complex-sample'], 'group' => [4, 10], 'difficulty' => 'moderate',
                'inclusions' => ['Van transfers', 'Packed lunch', 'Local guide', 'Drinking water'],
                'not_included' => ['Travel to Malita', 'Entrance fees', self::PERSONAL],
                'bring' => ['Shoes with good grip', 'Swimwear and a towel', 'Extra clothes', 'Insect repellent', 'Rain cover'],
                'days' => [
                    ['title' => 'South along the coast', 'description' => 'One long drive and two places far from the crowds.', 'start' => '07:30', 'stops' => [
                        ['activity', 'd:kepiya-falls', 120, 'Walk and swim at the falls', null],
                        ['meal', 'd:kepiya-falls', 45, 'Packed lunch by the falls', self::PACKED, 'at' => '11:00'],
                        ['activity', 'd:christ-the-redeemer', 45, 'See the statue and the view', null],
                    ]],
                ],
            ],
            'caraga-church-and-aliwagwag-falls-2-day-tour' => [
                'new' => $new('Caraga Church and Aliwagwag Falls 2-Day Tour', 'Nature & Adventure', 3900, 'Premium', $two),
                'operator' => 'mati-surf-co', 'region' => 'Davao Oriental',
                'description' => 'A road trip up the east coast. Stop at the old church of Caraga, sleep by the sea in Baganga, and spend the second morning at Aliwagwag Falls in Cateel. The drives are long, so expect time in the van.',
                'meet' => ['Mati City Baywalk, Davao Oriental', 'mayor-francisco-g-rabat-park-and-baywalk'], 'group' => [4, 12], 'difficulty' => 'moderate',
                'inclusions' => ['Van transfers', 'Overnight accommodation', 'Breakfast on day 2', 'Tour guide', 'Entrance fees'],
                'not_included' => ['Travel to Mati City', 'Lunch and dinner', self::PERSONAL],
                'bring' => ['Swimwear and a towel', 'Shoes with good grip', 'Motion sickness medicine', 'Extra clothes', 'Cash for meals'],
                'days' => [
                    ['title' => 'Up the east coast', 'description' => 'An old church, a lake and a night by the sea.', 'start' => '06:30', 'stops' => [
                        ['activity', 'd:san-salvador-del-mundo-church-caraga-church-sample', 45, 'Visit the old church', null],
                        ['meal', 'r:sample-northern-coastal-kitchen-sample', 60, 'Lunch in Baganga', self::PAY, 'at' => '11:30'],
                        ['activity', 'd:carolina-lake-sample', 75, 'Walk by the lake', null],
                        ['activity', 'd:baganga-sunrise-boulevard', 45, 'Sea breeze at the boulevard', null],
                        ['overnight', 'a:moonlit-baganga-beach-resort', 0, 'Overnight stay', self::ROOM],
                    ]],
                    ['title' => 'Aliwagwag Falls', 'description' => 'The falls in the morning, then the long drive back.', 'start' => '06:30', 'from' => 'Start at your stay', 'stops' => [
                        ['meal', 'a:moonlit-baganga-beach-resort', 45, 'Breakfast', 'Breakfast is in the price.'],
                        ['activity', 'd:aliwagwag-falls-sample', 135, 'Swim and viewing deck', null],
                        ['meal', 'r:clarebites-cafe', 60, 'Lunch in Cateel', self::PAY, 'at' => '11:00'],
                    ]],
                ],
            ],
            'kapatagan-highlands-day-tour' => [
                'new' => $new('Kapatagan Highlands Day Tour', 'Nature & Adventure', 1300, 'Mid-range', $day),
                'operator' => 'apo-summit-guides', 'region' => 'Davao del Sur',
                'description' => 'See Mount Apo without climbing it. Visit a berry farm, have lunch with a mountain view, walk through the Kublai Art Garden and ride the zipline at Camp Sabros.',
                'meet' => ['Digos City Ecopark, Davao del Sur', 'digos-city-ecopark-and-arboretum'], 'group' => [2, 14], 'difficulty' => 'easy',
                'inclusions' => ['Van transfers', 'Entrance fees', 'Tour guide', 'Drinking water'],
                'not_included' => ['Travel to Digos City', 'Lunch', 'Zipline ticket', self::PERSONAL],
                'bring' => ['Light jacket', 'Closed shoes', 'Sun protection', 'Cash for lunch and the zipline'],
                'days' => [
                    ['title' => 'Farm, art and a mountain view', 'description' => 'A cool day at the foot of Mount Apo.', 'start' => '08:00', 'stops' => [
                        ['activity', 'd:the-berries-farm-cabin-restaurant', 75, 'Farm visit', null],
                        ['meal', 'd:montefrio-garden-resort-sample', 75, 'Lunch with a mountain view', 'Lunch is not in the price.', 'at' => '11:00'],
                        ['activity', 'd:kublai-art-garden-agong-house-sample', 60, 'Walk through the art garden', null],
                        ['activity', 'd:camp-sabros-sample', 75, 'Zipline or viewing deck', 'The zipline ticket is not in the price.'],
                    ]],
                ],
            ],
        ];
    }
}
