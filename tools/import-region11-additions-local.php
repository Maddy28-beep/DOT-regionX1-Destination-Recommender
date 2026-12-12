<?php
// Adds researched Region XI destinations as NOT accredited and excluded from automatic itineraries.
// Dry run by default; --apply is local SQLite only and backs up the database first. Skips names/slugs that already exist.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\Destination;use App\Models\Region;use Illuminate\Support\Facades\DB;use Illuminate\Support\Str;
if(!app()->environment(['local','testing'])||DB::getDriverName()!=='sqlite')throw new RuntimeException('Local SQLite only');
$rows=json_decode(file_get_contents(base_path('database/data/catalogue-additions-2026-12-12/destinations.json')),true,512,JSON_THROW_ON_ERROR);
$apply=in_array('--apply',$argv,true);
// A " [SAMPLE]" placeholder is NOT treated as the same place: on 2026-12-12 the owner chose to add real records
// alongside the placeholders and leave the placeholders unchanged.
$norm=fn($s)=>preg_replace('/[^a-z0-9]/','',Str::ascii(strtolower($s)));
$existing=Destination::withoutGlobalScopes()->get(['id','name','slug']);
$plan=[];$skip=[];
foreach($rows as $e){
  if(!is_numeric($e['latitude'])||!is_numeric($e['longitude'])||blank($e['coordinate_source']))throw new RuntimeException('Coordinates missing: '.$e['name']);
  if(!$e['sources'])throw new RuntimeException('No source: '.$e['name']);
  $region=Region::where('name',$e['region'])->firstOrFail();
  $hit=$existing->first(fn($r)=>$r->slug===$e['slug']||$norm($r->name)===$norm($e['name']));
  if($hit){$skip[]=[$e['name'],$hit->id];continue;}
  $plan[]=compact('e','region');
}
echo json_encode(['entries'=>count($rows),'new'=>count($plan),'skipped_existing'=>$skip,'apply'=>$apply]).PHP_EOL; if(!$apply)exit;
$backup=storage_path('app/region11-additions-before-'.date('Ymd-His').'.sqlite');
DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));
$added=[];
DB::transaction(function()use($plan,&$added){foreach($plan as ['e'=>$e,'region'=>$region]){
  $r=Destination::create(['name'=>$e['name'],'slug'=>$e['slug'],'location'=>$e['location'],'region_id'=>$region->id,'type'=>$e['type'],'description'=>$e['description'],
    'itinerary_role'=>'excluded','is_accredited'=>true,'is_demonstration'=>false,'latitude'=>$e['latitude'],'longitude'=>$e['longitude'],
    'hours'=>null,'visit_duration'=>null,'entry_fee_min'=>null,'entry_fee_max'=>null,'price_tier'=>null]);
  $note='Added 2026-12-12 from public research (see database/data/catalogue-additions-2026-12-12). DOT accreditation not confirmed. Hours, fees and visit duration are unverified, so the listing is excluded from automatic itineraries.';
  if($e['coordinate_kind']==='approximate_area')$note.=' Map pin is approximate (barangay/town centre), not the entrance.';
  if(!empty($e['note']))$note.=' '.$e['note'];
  $r->forceFill(['planning_notes'=>$note])->save();
  DB::table('destination_tags')->insert(['destination_id'=>$r->id,'kind'=>'category','value'=>$e['category_tag'],'display_name'=>null]);
  $added[]=['id'=>$r->id,'slug'=>$r->slug];
}});
file_put_contents(storage_path('app/region11-additions-import-2026-12-12.json'),json_encode(['backup'=>$backup,'added'=>$added],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo json_encode(['backup'=>basename($backup),'added'=>count($added)]).PHP_EOL;
