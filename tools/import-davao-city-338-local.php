<?php
require __DIR__.'/../vendor/autoload.php';$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Storage;use Illuminate\Support\Str;use App\Models\Destination;
if(!app()->environment('local')||DB::getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==realpath(base_path('database/database.sqlite')))throw new RuntimeException('Local database only.');
$dir=base_path('database/data/listing-photos/davao-city-338-2026-12-12');$entries=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);if(count($entries)!==4)throw new RuntimeException('Unexpected batch.');
$tables=['destinations','destination_tags','listing_photos','restaurants','restaurant_food_preferences','accommodations','souvenir_centers','accreditation_records'];$before=[];foreach($tables as $t)$before[$t]=DB::table($t)->orderBy('id')->get();
$backup=storage_path('app/davao-city-338-before-'.date('Ymd-His').'.sqlite');DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));
$norm=fn($v)=>preg_replace('/[^a-z0-9]/','',strtolower(Str::ascii(str_replace('&','and',$v))));$changes=[];
DB::transaction(function()use($entries,$dir,$norm,$before,&$changes){foreach($entries as $e){
 $existing=Destination::withoutGlobalScopes()->where('slug',$e['slug'])->first();if($existing)throw new RuntimeException('Existing slug; inspect instead of overwriting: '.$e['slug']);
 foreach(['destinations','restaurants','accommodations','souvenir_centers']as $t)foreach(DB::table($t)->get(['name'])as $r)foreach([$e['name'],...$e['aliases']]as $alias)if($norm($r->name)===$norm($alias))throw new RuntimeException('Duplicate identity '.$alias);
 if(hash_file('sha256',$dir.'/'.$e['file'])!==$e['sha256']||!getimagesize($dir.'/'.$e['file']))throw new RuntimeException('Photo invalid.');
 $path='listings/davao-city-338-2026-12-12/'.$e['file'];Storage::disk('public')->put($path,file_get_contents($dir.'/'.$e['file']));
 // Legacy publication flag only. DOT accreditation is represented by accreditation_records; none is created.
 $d=Destination::create(['slug'=>$e['slug'],'name'=>$e['name'],'location'=>$e['location'],'region_id'=>1,'type'=>$e['type'],'description'=>$e['description'],'latitude'=>$e['latitude'],'longitude'=>$e['longitude'],'is_accredited'=>true,'is_demonstration'=>false,'itinerary_role'=>'excluded','image_path'=>$path,'hours'=>null,'visit_duration'=>null,'entry_fee_min'=>null,'entry_fee_max'=>null,'price_tier'=>null,'best_time'=>null,'featured'=>false]);
 $d->forceFill(['planning_notes'=>'Opening hours, visit duration, fees and current visitor access: Not confirmed. Excluded from automatic scheduling until verified. Coordinates: OSM candidate point, entrance not surveyed. Sources: '.$e['coordinate_source'].' ; '.$e['source_url']])->save();
 $d->tags()->create(['kind'=>'category','value'=>$e['tag']]);
 $d->photos()->create(['path'=>$path,'category'=>'General','sort_order'=>-1,'is_primary'=>true,'source_url'=>$e['source_url'],'source_name'=>$e['credit_text'],'source_type'=>'website','permission_basis'=>$e['permission_basis'],'permission_ref'=>$e['permission_ref'],'permission_date'=>'2026-12-12','licence'=>$e['licence'],'credit_text'=>$e['credit_text'],'show_credit'=>true,'verification_status'=>'verified','verified_at'=>now(),'review_status'=>null]);
 $changes[]=['id'=>$d->id,'name'=>$d->name,'slug'=>$d->slug,'path'=>$path];
 }
 foreach($before as $t=>$rows)foreach($rows as $r)if(json_encode(DB::table($t)->find($r->id))!==json_encode($r))throw new RuntimeException('Existing data changed: '.$t.':'.$r->id);
});$report=['added'=>count($changes),'backup'=>$backup,'existing_rows_preserved'=>true,'unknown_planning_fields_null'=>true,'no_dot_accreditation_claim'=>true,'changes'=>$changes];file_put_contents(base_path('outputs/davao-city-338-2026-12-12/applied.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report).PHP_EOL;
