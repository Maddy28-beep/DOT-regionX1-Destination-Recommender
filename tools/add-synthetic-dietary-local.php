<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Restaurant;use App\Models\RestaurantFoodPreference as Record;use Illuminate\Support\Facades\DB;use App\Services\Recommendation\RestaurantFoodEligibility;
if(!app()->environment('local')||DB::getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==realpath(base_path('database/database.sqlite')))throw new RuntimeException('Workspace local database only.');
$entries=json_decode(file_get_contents(base_path('database/data/listing-photos/restaurants-100-2026-12-12/manifest.json')),true,512,JSON_THROW_ON_ERROR);
$ids=Restaurant::withoutGlobalScopes()->whereIn('slug',array_column($entries,'slug'))->orderBy('id')->pluck('id')->all();if(count($ids)!==100)throw new RuntimeException('Expected 100 reviewed restaurants.');
$beforeRestaurants=DB::table('restaurants')->orderBy('id')->get()->toJson();
$beforeVerified=Record::whereIn('restaurant_id',$ids)->where('status','confirmed')->where('data_origin','verified')->orderBy('id')->get()->toJson();
$backup=storage_path('app/synthetic-dietary-before-'.date('Ymd-His').'.sqlite');DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));
$map=App\Support\DemoMealEvidence::CLAIMS;$allergies=array_keys(Record::ALLERGENS);
$profiles=[['vegetarian','vegan'],['vegetarian'],['halal_certified','pork_free'],array_merge(['vegetarian','vegan'],$allergies),array_merge(['halal_certified','pork_free','vegetarian','vegan'],$allergies),['pork_free','beef_free']];
$report=['restaurants'=>100,'synthetic_rows'=>0,'genuine_evidence_preserved'=>true,'demo_mode'=>false,'backup'=>$backup,'eligibility_checks'=>0,'allergy_checks'=>0,'halal_checks'=>0,'limitations'=>'Opening hours, travel feasibility and scheduling constraints still apply. Synthetic meals are not actual menu items.'];
DB::transaction(function()use($ids,$profiles,$map,$beforeVerified,$beforeRestaurants,&$report){
 foreach($ids as $index=>$id){
  $r=Restaurant::withoutGlobalScopes()->findOrFail($id);if($r->is_demonstration)throw new RuntimeException('Sample listing in real batch.');
  $attributes=$profiles[$index%count($profiles)];$claims=array_map(fn($k)=>$map[$k],$attributes);
  $allergens=array_map(fn($k)=>substr($k,8),array_values(array_filter($claims,fn($k)=>str_starts_with($k,'allergy_'))));
  $statement='SYNTHETIC DIETARY DATA: fictional accommodation for academic evaluation at a real place. Not a restaurant menu, real certificate, or verified allergy support.';
  $option=['name'=>'Synthetic meal fixture (not a real menu item)','supports'=>$claims,'contains'=>['rice','carrot'],'ingredients_reviewed'=>true,'preparation_notes'=>'SYNTHETIC assumption for algorithm testing; preparation has not been checked.','allergens_accommodated'=>$allergens,'cross_contact_notes'=>'SYNTHETIC assumption only; actual cross-contact controls are unknown.'];
  $evidence=json_encode(['version'=>1,'statement'=>$statement,'meal_options'=>[$option]],JSON_UNESCAPED_SLASHES);
  foreach(array_merge($attributes,['combined_meal'])as $key){
   $old=Record::where('restaurant_id',$id)->where('preference',$key)->first();
   if($old&&$old->data_origin!=='synthetic'&&$old->support!=='unknown')continue;
   $data=['status'=>'confirmed','support'=>'supported','data_origin'=>'synthetic','source_name'=>'Synthetic academic fixture - not a source or restaurant declaration','source_url'=>'https://synthetic.example/exploredvo/'.$r->slug,'checked_on'=>'2026-12-12','evidence'=>$key==='combined_meal'?$evidence:$statement,'certifier'=>null,'certificate_reference'=>null,'coverage'=>null,'valid_from'=>null,'expires_on'=>null];
   if($key==='halal_certified')$data=array_merge($data,['certifier'=>'SYNTHETIC - no real certifier','certificate_reference'=>'SYNTHETIC-'.$id,'coverage'=>'Fictional prototype scope; not certified','valid_from'=>'2026-12-12','expires_on'=>'2027-06-10']);
   Record::updateOrCreate(['restaurant_id'=>$id,'preference'=>$key],$data);$report['synthetic_rows']++;
  }
  config(['food_restrictions.demo_mode'=>false,'food_restrictions.synthetic_dietary'=>true]);$r->unsetRelation('foodPreferences');
  $proof=app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>$claims]);if(!$proof['eligible']||!$proof['synthetic'])throw new RuntimeException('Synthetic eligibility failed '.$r->slug);$report['eligibility_checks']++;
  if(in_array('halal_certified',$claims,true))$report['halal_checks']++;
  if($allergens!==[])$report['allergy_checks']++;
  config(['food_restrictions.synthetic_dietary'=>false]);$proof=app(RestaurantFoodEligibility::class)->assess($r,['requirements'=>$claims]);if($proof['eligible'])throw new RuntimeException('Synthetic fixture leaked with setting off '.$r->slug);
 }
 if(Record::whereIn('restaurant_id',$ids)->where('status','confirmed')->where('data_origin','verified')->orderBy('id')->get()->toJson()!==$beforeVerified)throw new RuntimeException('Genuine records changed.');
 if(DB::table('restaurants')->orderBy('id')->get()->toJson()!==$beforeRestaurants)throw new RuntimeException('Listing data changed.');
 App\Support\Features::set(App\Support\Features::GLOBAL_DEMO_MODE,false);config(['food_restrictions.demo_mode'=>false,'food_restrictions.synthetic_dietary'=>true]);
 $report['fictional_restaurants_visible']=Restaurant::where('is_demonstration',true)->count();$report['fictional_destinations_visible']=App\Models\Destination::where('is_demonstration',true)->count();
 if($report['fictional_restaurants_visible']||$report['fictional_destinations_visible'])throw new RuntimeException('Fictional listings leaked.');
});
file_put_contents(base_path('outputs/restaurant-100-2026-12-12/synthetic-dietary-audit.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report,JSON_UNESCAPED_SLASHES).PHP_EOL;
