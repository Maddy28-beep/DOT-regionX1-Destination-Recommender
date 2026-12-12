<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\Destination;
if(!app()->environment('local')||DB::getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==realpath(base_path('database/database.sqlite')))throw new RuntimeException('Local SQLite database only.');
config(['services.embeddings.auto'=>false]); // This data-only import does not request model work for excluded records.
$dir=base_path('database/data/listing-photos/usable-destinations-2026-12-13');
$entries=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
if(count($entries)!==7)throw new RuntimeException('Unexpected manifest size.');
$norm=fn($v)=>preg_replace('/[^a-z0-9]/','',strtolower(Str::ascii(str_replace('&','and',str_replace('[SAMPLE]','',$v)))));
$tables=['destinations','destination_tags','listing_photos','restaurants','restaurant_food_preferences','accommodations','souvenir_centers','accreditation_records'];
$before=[];foreach($tables as $t)$before[$t]=DB::table($t)->orderBy('id')->get();
$seen=[];$hashes=[];$plan=[];
foreach($entries as $e){
 if(isset($seen[$e['slug']])||isset($hashes[$e['sha256']]))throw new RuntimeException('Duplicate identity/photo in batch.');$seen[$e['slug']]=true;$hashes[$e['sha256']]=true;
 foreach(['destinations','restaurants','accommodations','souvenir_centers']as $t)foreach($before[$t]as $old)foreach([$e['name'],...$e['aliases']]as $alias)if($norm($old->name)===$norm($alias))throw new RuntimeException('Existing identity; not overwriting: '.$alias.' / '.$t.':'.$old->id);
 $p=$dir.'/'.$e['file'];$size=getimagesize($p);if(basename($e['file'])!==$e['file']||!$size||min($size[0],$size[1])<150||hash_file('sha256',$p)!==$e['sha256'])throw new RuntimeException('Invalid photo '.$e['name']);
 if($e['latitude']<6||$e['latitude']>8||$e['longitude']<125||$e['longitude']>127||!str_starts_with($e['coordinate_source'],'https://')||!str_starts_with($e['source_url'],'https://'))throw new RuntimeException('Invalid coordinate/source.');
 $region=DB::table('regions')->where('id',$e['region_id'])->value('name');if(($e['region_id']===1&&$region!=='Davao City')||($e['region_id']===7&&$region!=='Davao del Sur'))throw new RuntimeException('Unexpected province.');
 foreach($before['listing_photos']as $photo){if($photo->path&&Storage::disk('public')->exists($photo->path)&&hash('sha256',Storage::disk('public')->get($photo->path))===$e['sha256'])throw new RuntimeException('Photo already used by listing '.$photo->listing_id);}
 $plan[]=$e;
}
echo json_encode(['selected'=>count($plan),'duplicates_found'=>0,'apply'=>in_array('--apply',$argv,true)]).PHP_EOL;
if(!in_array('--apply',$argv,true))exit(0);
$backup=storage_path('app/usable-destinations-before-'.date('Ymd-His').'.sqlite');DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));$changes=[];
DB::transaction(function()use($plan,$dir,$before,&$changes){
 foreach($plan as $e){
  $path='listings/usable-destinations-2026-12-13/'.$e['file'];
  if(Storage::disk('public')->exists($path))throw new RuntimeException('Existing photo target; do not overwrite.');
  if(!Storage::disk('public')->put($path,file_get_contents($dir.'/'.$e['file'])))throw new RuntimeException('Photo storage failed.');
  $d=Destination::create([...array_intersect_key($e,array_flip(['name','slug','location','latitude','longitude','region_id','type','description','website_url','hours','entry_fee_min','entry_fee_max'])),'image_path'=>$path,'is_accredited'=>true,'is_demonstration'=>false,'itinerary_role'=>'excluded','visit_duration'=>null,'price_tier'=>null,'best_time'=>null,'featured'=>false]);
  // Legacy is_accredited controls publication. No DOT accreditation record is asserted or created.
  $d->forceFill(['planning_notes'=>'Visit duration and any unpublished hours, fees or access details: Not confirmed. DOT accreditation: Not confirmed. Excluded from automatic scheduling until planning and access details are verified. '.$e['coordinate_note'].' Coordinate source: '.$e['coordinate_source'].' Details sources: '.implode(' ; ',$e['details_sources'])])->save();
  $d->tags()->create(['kind'=>'category','value'=>$e['tag']]);
  foreach($e['amenities']as $a)$d->tags()->create(['kind'=>'amenity','value'=>$a]);
  $d->photos()->create(['path'=>$path,'category'=>'General','sort_order'=>-1,'is_primary'=>true,'source_url'=>$e['source_url'],'source_name'=>$e['credit_text'],'source_type'=>$e['permission_basis']==='creative_commons'?'wikimedia_commons':'website','permission_basis'=>$e['permission_basis'],'permission_ref'=>$e['permission_ref'],'permission_date'=>'2026-12-13','licence'=>$e['licence'],'credit_text'=>$e['credit_text'],'show_credit'=>true,'verification_status'=>'verified','verified_at'=>now(),'review_status'=>null]);
  if(app(App\Support\SampleData::class)->status($d)!=='unverified')throw new RuntimeException('Unsupported accreditation claim.');
  $changes[]=['id'=>$d->id,'name'=>$d->name,'slug'=>$d->slug,'path'=>$path,'region_id'=>$d->region_id,'itinerary_role'=>$d->itinerary_role];
 }
 foreach($before as $table=>$rows)foreach($rows as $r)if(json_encode(DB::table($table)->find($r->id))!==json_encode($r))throw new RuntimeException('Pre-existing row changed: '.$table.':'.$r->id);
});
$report=['added'=>count($changes),'backup'=>$backup,'existing_rows_preserved'=>true,'no_dot_accreditation_records_added'=>true,'planner_logic_changed'=>false,'unverified_planning_records_excluded'=>true,'changes'=>$changes];
file_put_contents(base_path('outputs/usable-destinations-2026-12-12/applied.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report).PHP_EOL;
