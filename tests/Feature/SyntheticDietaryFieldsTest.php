<?php
namespace Tests\Feature;
use App\Models\{Region,Restaurant,RestaurantFoodPreference as Record};
use App\Services\Recommendation\RestaurantFoodEligibility;
use App\Support\DietaryInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
class SyntheticDietaryFieldsTest extends TestCase
{
 use RefreshDatabase;
 protected function setUp():void {parent::setUp();\Illuminate\Support\Facades\Http::fake();$this->travelTo(Carbon::parse('2026-12-12 12:00','Asia/Manila'));config(['food_restrictions.demo_mode'=>false,'food_restrictions.synthetic_dietary'=>true]);}
 private function fixture():Restaurant {
  $region=Region::firstOrCreate(['name'=>'Davao City']);
  $r=Restaurant::create(['name'=>'Real place test fixture','slug'=>'real-place-test','location'=>'Davao City','region_id'=>$region->id,'is_accredited'=>true,'is_demonstration'=>false,'latitude'=>7.07,'longitude'=>125.61,'opening_hours'=>'7:00 AM-9:00 PM']);
  $base=['status'=>'confirmed','support'=>'supported','data_origin'=>'synthetic','source_name'=>'Synthetic fixture, not real evidence','source_url'=>'https://synthetic.example/fixture','checked_on'=>'2026-12-12'];
  $r->foodPreferences()->create($base+['preference'=>'combined_meal','evidence'=>json_encode(['version'=>1,'statement'=>'SYNTHETIC dietary data only','meal_options'=>[['name'=>'Synthetic meal fixture','supports'=>['vegan','halal_certified','allergy_peanut'],'contains'=>['rice'],'ingredients_reviewed'=>true,'preparation_notes'=>'SYNTHETIC assumption only','cross_contact_notes'=>'SYNTHETIC assumption only','allergens_accommodated'=>['peanut']]]])]);
  $r->foodPreferences()->create($base+['preference'=>'halal_certified','evidence'=>'SYNTHETIC certificate only','certifier'=>'SYNTHETIC not real','certificate_reference'=>'SYNTHETIC-1','coverage'=>'Synthetic kitchen','valid_from'=>'2026-12-12','expires_on'=>'2027-01-12']);
  return $r;
 }
 public function test_synthetic_fields_qualify_without_enabling_sample_places():void {
  $r=$this->fixture();$proof=app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan','halal_certified','allergy_peanut']]);
  $this->assertTrue($proof['eligible']);$this->assertTrue($proof['synthetic']);$this->assertSame(0,$r->foodPreferences()->confirmed()->count());
  $sample=$r->replicate();$sample->slug='fictional-sample';$sample->is_demonstration=true;$sample->save();$this->assertNull(Restaurant::find($sample->id));
  $this->assertSame('synthetic',DietaryInformation::current($r)['halal_certified']['origin']);
 }
 public function test_two_synthetic_answers_to_one_restriction_are_compared_without_an_error():void {
  // "No milk" is met by dairy-free or vegan food; "vegetarian" by vegetarian or vegan. With both recorded, the better source is picked.
  $synthetic=['support'=>'supported','origin'=>'synthetic'];
  $states=['dairy_free'=>$synthetic,'vegan'=>$synthetic,'vegetarian'=>$synthetic,'pork_free'=>$synthetic,'halal_certified'=>['support'=>'supported','origin'=>'verified']];
  foreach(\App\Support\FoodRestrictions::combine(['vegetarian'],'no milk') as $restriction) $this->assertSame(['supported','synthetic'],\App\Support\FoodRestrictions::stateOf($restriction,$states));
  foreach(\App\Support\FoodRestrictions::combine([],'no pork') as $restriction) $this->assertSame(['supported','verified'],\App\Support\FoodRestrictions::stateOf($restriction,$states));
 }
 public function test_disabling_synthetic_fields_rechecks_already_loaded_evidence():void {
  $r=$this->fixture();$r->load('foodPreferences');config(['food_restrictions.synthetic_dietary'=>false]);
  $this->assertFalse(app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan','halal_certified','allergy_peanut']])['eligible']);
  $this->assertSame('unknown',DietaryInformation::current($r)['halal_certified']['support']);
  $this->assertArrayNotHasKey($r->id,DietaryInformation::statesFor([$r->id]));
 }
 public function test_replacing_a_synthetic_field_with_verified_information_restores_normal_use():void {
  $r=$this->fixture();$r->foodPreferences()->create(['preference'=>'vegan','status'=>'confirmed','support'=>'supported','data_origin'=>'verified','source_name'=>'Test official menu','source_url'=>'https://fixture.example/menu','checked_on'=>'2026-12-12','evidence'=>'Vegan meal offered.']);
  config(['food_restrictions.synthetic_dietary'=>false]);$proof=app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan']]);
  $this->assertTrue($proof['eligible']);$this->assertFalse($proof['synthetic']);$this->assertSame('verified',DietaryInformation::current($r)['vegan']['origin']);
 }
 public function test_global_on_includes_existing_synthetic_fields_without_a_second_server_flag():void {
  $r=$this->fixture();config(['food_restrictions.synthetic_dietary'=>false]);
  \App\Support\Features::set(\App\Support\Features::GLOBAL_DEMO_MODE,true);
  $this->get('/plan')->assertOk();
  $this->assertTrue(config('food_restrictions.synthetic_dietary'));
  $proof=app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan','halal_certified','allergy_peanut']]);
  $this->assertTrue($proof['eligible']);$this->assertTrue($proof['synthetic']);
  $this->assertSame('supported',DietaryInformation::current($r)['vegan']['support']);
 }
 public function test_global_off_excludes_cached_synthetic_fields_even_with_the_legacy_flag_on():void {
  $r=$this->fixture();$r->load('foodPreferences');
  \App\Support\Features::set(\App\Support\Features::GLOBAL_DEMO_MODE,false);
  $this->get('/plan')->assertOk();
  $this->assertFalse(config('food_restrictions.synthetic_dietary'));
  $this->assertFalse(app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan','halal_certified','allergy_peanut']])['eligible']);
  $this->assertSame('unknown',DietaryInformation::current($r)['vegan']['support']);
 }
 public function test_crawlers_cannot_receive_synthetic_fields_while_global_mode_is_on():void {
  $r=$this->fixture();\App\Support\Features::set(\App\Support\Features::GLOBAL_DEMO_MODE,true);
  $this->withHeader('User-Agent','Googlebot')->get('/plan')->assertOk();
  $this->assertFalse(config('food_restrictions.synthetic_dietary'));
  $this->assertFalse(app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>['vegan','halal_certified','allergy_peanut']])['eligible']);
 }
 public function test_actual_trip_generation_uses_distinct_existing_synthetic_venues_when_global_is_on():void {
  $a=$this->fixture();$b=$a->replicate();$b->slug='second-real-place-control';$b->name='Second real place control';$b->save();
  foreach($a->foodPreferences as $row){$copy=$row->replicate();$copy->restaurant_id=$b->id;$copy->save();}
  $c=$a->replicate();$c->slug='third-real-place-control';$c->name='Third real place control';$c->save();
  foreach($a->foodPreferences as $row){$copy=$row->replicate();$copy->restaurant_id=$c->id;$copy->save();}
  \App\Models\Accommodation::create(['name'=>'CONTROL stay','slug'=>'control-stay','location'=>'Davao City','region_id'=>$a->region_id,'is_accredited'=>true,'type'=>'Hotel','price_tier'=>'Mid-range','latitude'=>7.07,'longitude'=>125.61]);
  config(['food_restrictions.synthetic_dietary'=>false]);
  \App\Support\Features::set(\App\Support\Features::GLOBAL_DEMO_MODE,true);
  foreach(range(1,3) as $n) \App\Models\Destination::create(['name'=>'CONTROL park '.$n,'slug'=>'control-park-'.$n,'location'=>'Davao City','region_id'=>$a->region_id,'is_accredited'=>true,'type'=>'Nature & Adventure','latitude'=>7.07,'longitude'=>125.61]);
  \App\Support\Features::set(\App\Support\Features::TRIP_LOCATION_V2,true);
  $this->postJson('/plan',['visitor_origin_country'=>'PH','visitor_origin_province'=>'Davao del Sur','visitor_origin_city'=>'CONTROL ONLY','travel_type'=>'Couple','travel_purpose'=>'Leisure','visitor_type'=>'First-time Visitor','budget'=>'Mid-range','accommodation_pref'=>'Hotel','distance_pref'=>'moderate','transport_pref'=>'personal_car','start_at'=>'2026-12-15T07:00','end_at'=>'2026-12-16T20:00','origin_lat'=>7.07,'origin_lng'=>125.61,'origin_label'=>'CONTROL synthetic switch generation','activities'=>['Nature & Adventure'],'food_restrictions'=>['vegan']])->assertOk();
  $trip=\App\Models\Itinerary::withoutGlobalScopes()->latest('id')->firstOrFail();
  $meals=$trip->items()->where('kind','meal')->orderBy('sort_order')->get();
  $this->assertGreaterThanOrEqual(2,$meals->count());
  $this->assertNotContains(null,$meals->pluck('restaurant_id')->all());
  $this->assertSame(3,$meals->pluck('restaurant_id')->unique()->count());
  $firstDay=$meals->where('day_number',1);
  $breakfast=$firstDay->first(fn($m)=>str_starts_with($m->title,'Breakfast'));$dinner=$firstDay->first(fn($m)=>str_starts_with($m->title,'Dinner'));
  $this->assertNotNull($breakfast);$this->assertNotNull($dinner);
  $this->assertNotSame($breakfast->restaurant_id,$dinner->restaurant_id);
  $this->assertSame($firstDay->count(),$firstDay->pluck('restaurant_id')->unique()->count());
  foreach($meals as $meal){$this->assertTrue($meal->meal_match['food_evidence']['synthetic']);$this->assertStringContainsString('Demonstration data only',$meal->note);}
 }
}
