<?php
// Mocked Microsoft Graph / Google Calendar test for OneDrive, Outlook and Google Calendar sync.
wp_set_current_user(1);
define('FEUER_EINSATZ_MICROSOFT_CLIENT_ID','ms-id'); define('FEUER_EINSATZ_MICROSOFT_CLIENT_SECRET','ms-secret');
define('FEUER_EINSATZ_GOOGLE_CLIENT_ID','g-id.apps.googleusercontent.com'); define('FEUER_EINSATZ_GOOGLE_CLIENT_SECRET','g-secret');
use FeuerEinsatz\Remote\{Remote_Settings, Remote_Sync, OneDrive_Target, Calendar_Sync, Secret_Box, Oauth_Client};
$GLOBALS['calls'] = []; $GLOBALS['drive'] = []; $GLOBALS['session'] = null; $GLOBALS['gevents'] = []; $GLOBALS['oevents'] = []; $GLOBALS['fail_chunk_once'] = 3;
function resp($code, $body, $headers = []) { return ['headers'=>$headers,'body'=>is_string($body)?$body:json_encode($body),'response'=>['code'=>$code,'message'=>''],'cookies'=>[],'filename'=>null]; }
add_filter('pre_http_request', function($pre, $args, $url) {
  $m = $args['method'] ?? 'GET'; $GLOBALS['calls'][] = "$m $url";
  if (str_contains($url, '/oauth2/v2.0/token') || str_contains($url, 'oauth2.googleapis.com/token')) {
    if (($args['body']['grant_type'] ?? '') === 'refresh_token') return resp(200, ['access_token'=>'AT-'.uniqid(),'refresh_token'=>'RT-rotated','expires_in'=>3600]);
    return resp(200, ['access_token'=>'AT1','refresh_token'=>'RT1']);
  }
  if (str_contains($url, 'graph.microsoft.com/v1.0/me?')) return resp(200, ['mail'=>'wehr@example.org']);
  if (preg_match('#approot:/(.+):/content$#', $url, $mm)) { $GLOBALS['drive'][rawurldecode($mm[1])] = strlen($args['body']); return resp(201, ['size'=>strlen($args['body'])]); }
  if (preg_match('#approot:/(.+):/createUploadSession$#', $url, $mm)) { $GLOBALS['session'] = ['path'=>rawurldecode($mm[1]),'got'=>0]; return resp(200, ['uploadUrl'=>'https://upload.example/sess1','expirationDateTime'=>gmdate('c', time()+3600)]); }
  if ($url === 'https://upload.example/sess1') {
    if ($m === 'GET') return resp(200, ['nextExpectedRanges'=>[$GLOBALS['session']['got'].'-']]);
    if (isset($args['headers']['Authorization'])) return resp(400, ['error'=>['message'=>'auth header not allowed']]);
    preg_match('#bytes (\d+)-(\d+)/(\d+)#', $args['headers']['Content-Range'], $r);
    if ((int)$r[1] !== $GLOBALS['session']['got']) return resp(416, []);
    if ($GLOBALS['fail_chunk_once'] > 0 && (int)$r[1] > 0) { $GLOBALS['fail_chunk_once']--; return new WP_Error('http_request_failed', 'connection reset'); }
    $GLOBALS['session']['got'] = (int)$r[2] + 1;
    if ($GLOBALS['session']['got'] == $r[3]) { $GLOBALS['drive'][$GLOBALS['session']['path']] = (int)$r[3]; return resp(201, ['size'=>(int)$r[3]]); }
    return resp(202, ['nextExpectedRanges'=>[$GLOBALS['session']['got'].'-']]);
  }
  if (preg_match('#approot:/(.+):/children#', $url, $mm)) { $dir = rawurldecode($mm[1]); $v=[]; foreach ($GLOBALS['drive'] as $p=>$s) if (dirname($p)===$dir) $v[]=['name'=>basename($p)]; return resp(200, ['value'=>$v]); }
  if ($m === 'DELETE' && preg_match('#approot:/(.+)$#', $url, $mm)) { unset($GLOBALS['drive'][rawurldecode($mm[1])]); return resp(204, ''); }
  // Google Calendar
  if (preg_match('#calendar/v3/calendars/[^/]+/events/([^/?]+)$#', $url, $mm)) {
    $id = $mm[1];
    if ($m === 'PUT') { if (!isset($GLOBALS['gevents'][$id])) return resp(404, ['error'=>['message'=>'Not Found']]); $GLOBALS['gevents'][$id] = json_decode($args['body'], true); return resp(200, ['id'=>$id]); }
    if ($m === 'DELETE') { unset($GLOBALS['gevents'][$id]); return resp(204, ''); }
  }
  if (preg_match('#calendar/v3/calendars/[^/]+/events$#', $url) && $m === 'POST') { $e = json_decode($args['body'], true); $GLOBALS['gevents'][$e['id']] = $e; return resp(200, ['id'=>$e['id']]); }
  // Outlook
  if ($url === 'https://graph.microsoft.com/v1.0/me/events' && $m === 'POST') { $e = json_decode($args['body'], true); $id = 'OUT-'.count($GLOBALS['oevents']); $GLOBALS['oevents'][$id] = $e; return resp(201, ['id'=>$id]); }
  if (preg_match('#/me/events/([^/?]+)$#', $url, $mm)) { $id = rawurldecode($mm[1]); if ($m==='PATCH') { $GLOBALS['oevents'][$id] = json_decode($args['body'], true); return resp(200, ['id'=>$id]); } if ($m==='DELETE') { unset($GLOBALS['oevents'][$id]); return resp(204,''); } }
  return resp(500, ['error'=>['message'=>"unmocked $m $url"]]);
}, 10, 3);

$s = Remote_Settings::all(); $s['ftp_enabled']=false; $s['onedrive_enabled']=true; $s['google_calendar_enabled']=true; $s['outlook_enabled']=true; $s['remote_keep']=2; $s['calendar_address']='public';
update_option(Remote_Settings::OPTION, $s);
// Simulated OAuth: authorization URL + callback with state check
$url = Oauth_Client::authorization_url('microsoft'); parse_str(parse_url($url, PHP_URL_QUERY), $q);
echo "auth url has PKCE: ", (isset($q['code_challenge']) && $q['code_challenge_method']==='S256') ? 'yes':'no', "; scope=", $q['scope'], "\n";
echo "bad state: ", is_wp_error(Oauth_Client::finish('microsoft', str_repeat('a',64), 'code')) ? 'rejected' : 'ACCEPTED', "\n";
echo "finish: ", json_encode(Oauth_Client::finish('microsoft', $q['state'], 'code123')), "\n";
$gurl = Oauth_Client::authorization_url('google'); parse_str(parse_url($gurl, PHP_URL_QUERY), $gq);
echo "google finish: ", json_encode(Oauth_Client::finish('google', $gq['state'], 'gcode')), "\n";
echo "stored account: ", Oauth_Client::stored('microsoft')['account'], "; raw option is encrypted: ", str_contains(json_encode(get_option('feuer_einsatz_onedrive_credentials')), 'RT1') ? 'NO' : 'yes', "\n";
// OneDrive: small + large (resumable, with one dropped chunk)
$t = new OneDrive_Target();
echo "ready: ", $t->ready() ? 'yes':'no', "; test: ", json_encode($t->test()), "\n";
$big = wp_tempnam('big'); file_put_contents($big, random_bytes(12*1024*1024));
$r = $t->put($big, 'sicherungen/feuer-einsatz-backup-20260101-000000-manual-aaaaaaaa.zip');
echo "big put first try: ", is_wp_error($r) ? 'error: '.$r->get_error_message() : json_encode($r), "\n";
$r = $t->put($big, 'sicherungen/feuer-einsatz-backup-20260101-000000-manual-aaaaaaaa.zip');
echo "big put resumed: ", is_wp_error($r) ? 'error: '.$r->get_error_message() : json_encode($r), "; createUploadSession calls: ", count(array_filter($GLOBALS['calls'], fn($c)=>str_contains($c,'createUploadSession'))), "\n";
foreach (['20260102-000000-manual-bbbbbbbb','20260103-000000-manual-cccccccc'] as $n) $GLOBALS['drive']["Feuer Einsatzberichte/sicherungen/feuer-einsatz-backup-$n.zip"] = 1;
$items = FeuerEinsatz\Backup\Backup_Store::all();
echo "run_backup: ", json_encode(Remote_Sync::run_backup($items[0]['file'])), "\n";
echo "drive backups after prune: ", json_encode(array_values(array_filter(array_keys($GLOBALS['drive']), fn($k)=>str_ends_with($k,'.zip')))), "\n";
// Calendar
$id = 16; delete_post_meta($id, Calendar_Sync::META);
echo "payload: ", json_encode(Calendar_Sync::payload($id), JSON_UNESCAPED_UNICODE), "\n";
echo "cal 1: ", json_encode(Calendar_Sync::run($id)), "\n";
echo "cal 2 (no change): ", json_encode(Calendar_Sync::run($id)), "\n";
wp_update_post(['ID'=>$id,'post_title'=>'Kartentest geändert']);
echo "cal 3 (title changed): ", json_encode(Calendar_Sync::run($id)), "; google events: ", count($GLOBALS['gevents']), ", outlook events: ", count($GLOBALS['oevents']), "\n";
echo "outlook transactionId set: ", isset(array_values($GLOBALS['oevents'])[0]['transactionId']) ? 'yes' : 'no(after patch)', "\n";
wp_update_post(['ID'=>$id,'post_status'=>'draft']);
echo "cal 4 (unpublished): ", json_encode(Calendar_Sync::run($id)), "; google events: ", count($GLOBALS['gevents']), ", outlook events: ", count($GLOBALS['oevents']), "\n";
wp_update_post(['ID'=>$id,'post_status'=>'publish','post_title'=>'Kartentest']);
delete_option('feuer_einsatz_onedrive_sessions');
$s['onedrive_enabled']=false; $s['google_calendar_enabled']=false; $s['outlook_enabled']=false; update_option(Remote_Settings::OPTION, $s);
