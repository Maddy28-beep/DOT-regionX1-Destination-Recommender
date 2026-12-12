<?php
require __DIR__.'/../vendor/autoload.php';$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Storage;use App\Models\Restaurant;
if(!app()->environment('local')||DB::getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==realpath(base_path('database/database.sqlite')))throw new RuntimeException('Local workspace database only.');
$dir=base_path('database/data/listing-photos/older-restaurants-2026-12-12');$entries=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);if(count($entries)!==10)throw new RuntimeException('Expected reviewed batch of 10.');
$before=DB::table('restaurants')->orderBy('id')->get()->toJson();$diet=DB::table('restaurant_food_preferences')->orderBy('id')->get()->toJson();$photoBefore=DB::table('listing_photos')->orderBy('id')->get();
$backup=storage_path('app/older-restaurant-photos-before-'.date('Ymd-His').'.sqlite');DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($backup));$changed=[];$removed=[];
DB::transaction(function()use($entries,$dir,$before,$diet,$photoBefore,&$changed,&$removed){
 foreach($entries as $e){
  $r=Restaurant::withoutGlobalScopes()->findOrFail($e['id']);if($r->slug!==$e['slug']||$r->is_demonstration)throw new RuntimeException('Identity mismatch.');
  $target='listings/older-restaurants-local-2026-12-12/'.$e['file'];
  if($r->photos()->where('path',$target)->exists())continue;
  if($r->photos()->where('category','!=','Sample image')->where('path','not like','%.svg')->exists())throw new RuntimeException('An existing real photo must not be replaced: '.$r->name);
  if(hash_file('sha256',$dir.'/'.$e['file'])!==$e['sha256']||!getimagesize($dir.'/'.$e['file']))throw new RuntimeException('Photo validation failed.');
  Storage::disk('public')->put($target,file_get_contents($dir.'/'.$e['file']));
  $p=$r->photos()->create(['path'=>$target,'category'=>'General','is_primary'=>true,'sort_order'=>-10,'show_credit'=>true,...array_intersect_key($e,array_flip(['source_url','source_name','source_type','permission_basis','permission_ref','permission_date','licence','credit_text','verification_status','verified_by','verified_at']))]);
  $sample=$r->photos()->where(fn($q)=>$q->where('category','Sample image')->orWhere('path','like','%.svg'))->get();
  foreach($sample as $old){$removed[]=$old->id;$old->delete();}
  $changed[]=['restaurant_id'=>$r->id,'slug'=>$r->slug,'name'=>$r->name,'photo_id'=>$p->id,'path'=>$target];
 }
 if(DB::table('restaurants')->orderBy('id')->get()->toJson()!==$before||DB::table('restaurant_food_preferences')->orderBy('id')->get()->toJson()!==$diet)throw new RuntimeException('Non-photo data changed.');
 foreach($photoBefore as $old){if(in_array($old->id,$removed,true))continue;if(json_encode(DB::table('listing_photos')->find($old->id))!==json_encode($old))throw new RuntimeException('Existing photo changed.');}
});
$report=['replaced'=>count($changed),'removed_sample_rows'=>count($removed),'existing_real_photos_preserved'=>true,'listing_and_dietary_data_unchanged'=>true,'backup'=>$backup,'changes'=>$changed];file_put_contents(base_path('outputs/older-restaurant-photos-2026-12-12/applied.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));echo json_encode($report,JSON_UNESCAPED_SLASHES).PHP_EOL;
