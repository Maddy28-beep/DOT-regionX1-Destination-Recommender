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
 protected function setUp():void {parent::setUp();$this->travelTo(Carbon::parse('2026-12-12 12:00','Asia/Manila'));config(['food_restrictions.demo_mode'=>false,'food_restrictions.synthetic_dietary'=>true]);}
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
}
