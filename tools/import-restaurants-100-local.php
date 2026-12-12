<?php
// Idempotent, local-only DATA import. No search, routing, recommendation or scheduler edits.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Restaurant;use App\Models\RestaurantFoodPreference;use App\Models\Accommodation;use App\Models\Destination;use App\Models\SouvenirCenter;
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Storage;use Illuminate\Support\Str;
if(!app()->environment(['local','testing'])||DB::getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==realpath(base_path('database/database.sqlite')))throw new RuntimeException('This importer is restricted to this workspace local SQLite database.');
$apply=in_array('--apply',$argv,true);$dir=base_path('database/data/listing-photos/restaurants-100-2026-12-12');$entries=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
if(count($entries)!==100)throw new RuntimeException('The reviewed batch must contain exactly 100 entries.');
function identity100($s){$s=Str::ascii(strtolower($s));$s=preg_replace('/\b(restaurant|restaurants|incorporated|corporation|corp|inc|branch|and|the|cafe|bar|grill|davao|city)\b/',' ',$s);return preg_replace('/[^a-z0-9]/','',$s);}
function distance100($a,$b,$x,$y){$p=M_PI/180;$v=sin(($x-$a)*$p/2)**2+cos($a*$p)*cos($x*$p)*sin(($y-$b)*$p/2)**2;return 12742000*asin(min(1,sqrt($v)));}
function related100($a,$b){return $a===$b||(min(strlen($a),strlen($b))>=5&&(str_starts_with($a,$b)||str_starts_with($b,$a)));}
$existing=Restaurant::withoutGlobalScopes()->get();$other=[...Accommodation::all(),...Destination::withoutGlobalScopes()->get(),...SouvenirCenter::all()];$plan=[];$slugs=[];$hashes=[];
foreach($entries as $e){
 if(isset($slugs[$e['slug']])||isset($hashes[$e['sha256']]))throw new RuntimeException('Duplicate slug/photo in manifest');$slugs[$e['slug']]=true;$hashes[$e['sha256']]=true;
 $image=@getimagesize($dir.'/'.$e['file']);if(basename($e['file'])!==$e['file']||!$image||min($image[0],$image[1])<150||hash_file('sha256',$dir.'/'.$e['file'])!==$e['sha256'])throw new RuntimeException('Invalid photo: '.$e['name']);
 if($e['latitude']<6.9||$e['latitude']>7.7||$e['longitude']<125.1||$e['longitude']>125.7||!str_starts_with($e['coordinate_source'],'https://')||!str_starts_with($e['source_url'],'https://')||$e['dot_accreditation']!=='not_confirmed')throw new RuntimeException('Invalid sourced local record: '.$e['name']);
 $key=identity100($e['base_name']);$same=$existing->firstWhere('slug',$e['slug']);
 if($same&&($same->archived_at||distance100($e['latitude'],$e['longitude'],$same->latitude,$same->longitude)>30))throw new RuntimeException('Existing slug has different location/status: '.$e['name']);
 if(!$same){foreach([...$existing,...$other]as $old){if($old->latitude===null||$old->longitude===null)continue;if(related100($key,identity100($old->name))&&distance100($e['latitude'],$e['longitude'],(float)$old->latitude,(float)$old->longitude)<400)throw new RuntimeException('Possible existing alias/branch: '.$e['name'].' / '.$old->name);}}
 foreach($plan as $prior){$p=$prior['entry'];if(related100($key,identity100($p['base_name']))&&distance100($e['latitude'],$e['longitude'],$p['latitude'],$p['longitude'])<250)throw new RuntimeException('Same nearby restaurant selected twice: '.$e['name']);}
 foreach($e['dietary_evidence']as $proof){if(!in_array($proof['preference'],['vegetarian','vegan'],true)||!str_starts_with($proof['source_url'],'https://')||empty($proof['evidence']))throw new RuntimeException('Unsupported dietary evidence');}
 $target='listings/restaurants-100-local-2026-12-12/'.$e['file'];if(Storage::disk('public')->exists($target)&&hash('sha256',Storage::disk('public')->get($target))!==$e['sha256'])throw new RuntimeException('Public photo conflict');
 $plan[]=['entry'=>$e,'existing'=>$same,'target'=>$target];
}
$new=count(array_filter($plan,fn($p)=>!$p['existing']));echo json_encode(['reviewed'=>100,'new'=>$new,'existing_skipped'=>100-$new,'apply'=>$apply]).PHP_EOL;
if(!$apply||$new===0)exit(0);if($new!==100)throw new RuntimeException('Existing entries changed; review replacements before applying a smaller batch.');
$before=DB::table('restaurants')->orderBy('id')->get();$beforeIds=$before->pluck('id')->all();$beforeHash=hash('sha256',$before->toJson());
$backup=storage_path('app/restaurants-100-before-'.date('Ymd-His').'.sqlite');DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));$changes=[];
DB::transaction(function()use($plan,$dir,$beforeIds,$beforeHash,&$changes){
 foreach($plan as $p){if($p['existing'])continue;$e=$p['entry'];$r=Restaurant::create([...array_intersect_key($e,array_flip(['name','slug','location','cuisine_type','description','dietary_description','opening_hours','contact_number','latitude','longitude','website_url'])),'region_id'=>1,'price_tier'=>null,'is_accredited'=>true,'is_demonstration'=>false]);
 // is_accredited is the legacy publication flag; no DOT accreditation provenance is added.
 if(!Storage::disk('public')->put($p['target'],file_get_contents($dir.'/'.$e['file'])))throw new RuntimeException('Could not store photo');
 $photo=$r->photos()->create(['path'=>$p['target'],'category'=>'General','sort_order'=>-1,'is_primary'=>true,...array_intersect_key($e,array_flip(['source_url','source_name','source_type','permission_basis','permission_ref','permission_date','licence','credit_text','show_credit','verification_status','verified_by','verified_at']))]);
 foreach(RestaurantFoodPreference::attributes()as $key=>$label){$proof=collect($e['dietary_evidence'])->firstWhere('preference',$key);RestaurantFoodPreference::create(['restaurant_id'=>$r->id,'preference'=>$key,'status'=>$proof?'confirmed':'not_confirmed','support'=>$proof?'supported':'unknown','data_origin'=>'verified','source_url'=>$proof['source_url']??null,'source_name'=>$proof['source_name']??null,'evidence'=>$proof['evidence']??null,'checked_on'=>'2026-12-12']);}
 $changes[]=['restaurant_id'=>$r->id,'slug'=>$r->slug,'photo_id'=>$photo->id,'photo_path'=>$p['target'],'coordinate_source'=>$e['coordinate_source']];
 }
 if(hash('sha256',DB::table('restaurants')->whereIn('id',$beforeIds)->orderBy('id')->get()->toJson())!==$beforeHash)throw new RuntimeException('Existing restaurant data unexpectedly changed.');
});
$report=['created'=>count($changes),'before_count'=>count($before),'after_count'=>DB::table('restaurants')->count(),'backup'=>$backup,'existing_records_preserved'=>true,'existing_restaurant_data_sha256'=>$beforeHash,'planner_code_changed'=>false,'changes'=>$changes];file_put_contents(storage_path('app/restaurants-100-import-2026-12-12.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode(['created'=>count($changes),'before_count'=>count($before),'after_count'=>$report['after_count'],'backup'=>$backup,'existing_records_preserved'=>true],JSON_UNESCAPED_SLASHES).PHP_EOL;
