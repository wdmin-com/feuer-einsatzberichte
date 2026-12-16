<?php
// Builds a synthetic legacy format-2 archive: php make-legacy.php out.zip
$out = $argv[1];
$img = imagecreatetruecolor(800, 600); imagefill($img,0,0,imagecolorallocate($img,200,40,40)); ob_start(); imagejpeg($img); $jpg = ob_get_clean();
$sections = ['reports','options','transients','comments','terms','keyword_terms','attachments','participants','stats','statistics_cache','organizations','logs'];
$data = array_fill_keys($sections, []);
$data['keyword_terms'][] = ['term_id'=>5,'name'=>'Brandeinsatz','slug'=>'brandeinsatz','parent'=>0,'description'=>''];
$data['keyword_terms'][] = ['term_id'=>6,'name'=>'Kleinbrand','slug'=>'kleinbrand','parent'=>5,'description'=>''];
$data['terms'][] = ['term_id'=>1,'name'=>'Uncategorized','slug'=>'uncategorized','parent'=>0,'taxonomy'=>'category'];
$data['terms'][] = ['term_id'=>9,'name'=>'Technische Hilfe','slug'=>'technische-hilfe','parent'=>0,'taxonomy'=>'category'];
$data['organizations'][] = ['id'=>3,'name'=>'Polizei','color'=>'#0000ff','post_link'=>'','is_archived'=>0,'sort_order'=>1];
$data['organizations'][] = ['id'=>4,'name'=>'RTW','color'=>'#ff0000','post_link'=>'','is_archived'=>0,'sort_order'=>2];
$data['participants'][] = ['id'=>11,'vorname'=>'Erika','nachname'=>'Muster','external_id'=>null,'external_provider'=>null];
$data['participants'][] = ['id'=>12,'vorname'=>'Max','nachname'=>'Beispiel','external_id'=>null,'external_provider'=>null];
$data['attachments'][] = ['id'=>70,'post_title'=>'Foto','post_mime_type'=>'image/jpeg','attached_file'=>'2024/05/brand.jpg','files'=>['2024/05/brand.jpg']];
$data['attachments'][] = ['id'=>71,'post_title'=>'Fehlt','post_mime_type'=>'image/jpeg','attached_file'=>'2024/05/missing.jpg','files'=>[]];
$data['reports'][] = ['id'=>100,'post'=>['post_type'=>'einsatzbericht','post_title'=>'Zimmerbrand Altbau','post_name'=>'zimmerbrand-altbau','post_content'=>'Text eins','post_status'=>'publish','post_date'=>'2024-05-03 14:22:00','post_date_gmt'=>'2024-05-03 12:22:00','author_login'=>'admin'],'categories'=>[9],'stichworte'=>[6],'meta'=>[['key'=>'_feu_einsatz_datum','value'=>'03.05.2024'],['key'=>'_feu_einsatz_uhrzeit','value'=>'14:05'],['key'=>'_feu_einsatz_strasse','value'=>'Lindenallee'],['key'=>'_feu_einsatz_organisationen','value'=>[3,4]],['key'=>'_thumbnail_id','value'=>70],['key'=>'_feu_einsatz_gallery','value'=>[70,71]]]];
$data['reports'][] = ['id'=>101,'post'=>['post_type'=>'einsatzbericht','post_title'=>'Ölspur','post_name'=>'oelspur','post_content'=>'Text zwei','post_status'=>'publish','post_date'=>'2024-06-10 08:00:00','author_login'=>'nobody'],'categories'=>[],'stichworte'=>[],'meta'=>[]];
$data['reports'][] = ['id'=>102,'post'=>['post_type'=>'einsatzbericht','post_title'=>'Gelöscht','post_name'=>'geloescht','post_content'=>'x','post_status'=>'trash'],'categories'=>[],'stichworte'=>[],'meta'=>[]];
$data['stats'][] = ['id'=>1,'post_id'=>100,'teilnehmer_id'=>11,'funktion'=>'Gruppenführer','created_at'=>'2024-05-03 15:00:00'];
$data['stats'][] = ['id'=>2,'post_id'=>100,'teilnehmer_id'=>12,'funktion'=>'Angriffstrupp','created_at'=>'2024-05-03 15:00:00'];
$data['stats'][] = ['id'=>3,'post_id'=>101,'teilnehmer_id'=>11,'funktion'=>'','created_at'=>'2024-06-10 09:00:00'];
$data['comments'][] = ['comment_ID'=>500,'comment_post_ID'=>100,'comment_author'=>'Leser','comment_content'=>'Danke!','comment_approved'=>'1','comment_date'=>'2024-05-04 10:00:00','comment_date_gmt'=>'2024-05-04 08:00:00','comment_parent'=>0];
$zip = new ZipArchive(); @unlink($out); $zip->open($out, ZipArchive::CREATE);
$records = [];
foreach ($sections as $s) {
  $c = ''; foreach ($data[$s] as $i=>$v) $c .= json_encode(['key'=>$i,'value'=>$v]) . "\n";
  $zip->addFromString("records/$s.ndjson", $c);
  $records[$s] = ['path'=>"records/$s.ndjson",'count'=>count($data[$s]),'sha256'=>hash('sha256',$c)];
}
$zip->addFromString('uploads/2024/05/brand.jpg', $jpg);
$zip->addFromString('manifest.json', json_encode(['manifest_version'=>2,'plugin'=>['version'=>'3.3.55'],'site'=>['home'=>'https://alte-wehr.example'],'records'=>$records]));
$zip->close(); echo "ok\n";
