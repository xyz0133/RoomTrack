<?php
declare(strict_types=1);

// Supabase-backed API entry point used by the Vercel deployment. Local XAMPP
// continues to use api.php's existing MySQL implementation.
date_default_timezone_set('Asia/Manila');
$SB_URL = rtrim((string)getenv('SUPABASE_URL'), '/');
$SB_KEY = (string)getenv('SUPABASE_PUBLISHABLE_KEY');

function sb_out(int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function sb_input(): array {
    $value = json_decode(file_get_contents('php://input') ?: '{}', true);
    return is_array($value) ? $value : [];
}
function sb_call(string $url, string $method = 'GET', ?array $body = null, ?string $jwt = null, array $extra = [], ?string $apiKey = null): array {
    global $SB_KEY;
    $headers = ['apikey: ' . ($apiKey ?? $SB_KEY), 'Accept: application/json'];
    if ($jwt) $headers[] = 'Authorization: Bearer ' . $jwt;
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    foreach ($extra as $header) $headers[] = $header;
    $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        // PHP 8.0+ releases the cURL handle automatically. Calling curl_close()
        // on newer Vercel PHP runtimes emits a deprecation warning into output,
        // which would corrupt this endpoint's JSON response.
        if ($raw === false) throw new RuntimeException('Could not reach Supabase: ' . $error);
    } else {
        $context = stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$payload ?? '', 'timeout'=>20, 'ignore_errors'=>true]]);
        $raw = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $statusLine = (string)($responseHeaders[0] ?? '');
        $code = preg_match('/\s(\d{3})(?:\s|$)/', $statusLine, $match) ? (int)$match[1] : 0;
        if ($raw === false) {
            $lastError = error_get_last();
            throw new RuntimeException('Could not reach Supabase: ' . ($lastError['message'] ?? 'HTTP request failed.'));
        }
    }
    $decoded = json_decode($raw, true);
    return ['status' => $code, 'data' => $decoded, 'raw' => $raw];
}
function sb_rest(string $table, string $query = '', string $method = 'GET', ?array $body = null, ?string $jwt = null, array $extra = []): array {
    global $SB_URL;
    return sb_call($SB_URL . '/rest/v1/' . rawurlencode($table) . ($query !== '' ? '?' . $query : ''), $method, $body, $jwt, $extra);
}
function sb_rows(string $table, string $query, string $jwt): array {
    $r = sb_rest($table, $query, 'GET', null, $jwt);
    if ($r['status'] >= 400) throw new RuntimeException('Supabase read failed for ' . $table . ': ' . ($r['data']['message'] ?? $r['raw']));
    return is_array($r['data']) ? $r['data'] : [];
}
function sb_write(string $table, string $query, string $method, array $body, string $jwt): array {
    $r = sb_rest($table, $query, $method, $body, $jwt, ['Prefer: return=representation']);
    if ($r['status'] >= 400) sb_out($r['status'] === 409 ? 409 : 400, ['error' => $r['data']['message'] ?? $r['data']['details'] ?? 'Supabase could not save this change.']);
    return is_array($r['data']) ? $r['data'] : [];
}
function sb_cookie(string $name, string $value, int $expires): void {
    setcookie($name, $value, ['expires'=>$expires, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax']);
}
function sb_profile(string $jwt): ?array {
    $auth = sb_call($GLOBALS['SB_URL'] . '/auth/v1/user', 'GET', null, $jwt);
    if ($auth['status'] >= 400 || empty($auth['data']['id'])) return null;
    $id = (string)$auth['data']['id'];
    $rows = sb_rows('profiles', 'id=eq.' . rawurlencode($id) . '&select=id,email,display_name,role,section,profile_photo', $jwt);
    if (!$rows) return null;
    $p = $rows[0];
    $labels = ['department_chair'=>'Department Chair','lab_head'=>'Lab Head','professor'=>'Professor','student_president'=>'Student President'];
    return ['id'=>$p['id'], 'email'=>$p['email'] ?? ($auth['data']['email'] ?? ''), 'name'=>$p['display_name'] ?? '', 'role'=>$labels[$p['role'] ?? ''] ?? '', 'roleKey'=>$p['role'] ?? '', 'section'=>$p['section'] ?? '', 'profilePhoto'=>$p['profile_photo'] ?? '', 'accessToken'=>$jwt];
}
function sb_current(): ?array {
    $jwt = (string)($_COOKIE['rt_access'] ?? '');
    $profile = $jwt !== '' ? sb_profile($jwt) : null;
    if ($profile) return $profile;
    $refresh = (string)($_COOKIE['rt_refresh'] ?? '');
    if ($refresh === '') return null;
    $r = sb_call($GLOBALS['SB_URL'] . '/auth/v1/token?grant_type=refresh_token', 'POST', ['refresh_token'=>$refresh]);
    if ($r['status'] >= 400 || empty($r['data']['access_token'])) return null;
    $expiry = time() + (int)($r['data']['expires_in'] ?? 3600);
    sb_cookie('rt_access', (string)$r['data']['access_token'], $expiry);
    sb_cookie('rt_refresh', (string)($r['data']['refresh_token'] ?? $refresh), time() + 60*60*24*30);
    return sb_profile((string)$r['data']['access_token']);
}
function sb_require_user(?array $user): array { if (!$user) sb_out(401, ['error'=>'Please sign in.']); return $user; }
function sb_chair(array $user): bool { return ($user['roleKey'] ?? '') === 'department_chair'; }
function sb_manager(array $user): bool { return in_array($user['roleKey'] ?? '', ['department_chair','lab_head'], true); }
function sb_rest_path(string $id): string { return 'id=eq.' . rawurlencode($id); }
function sb_map_schedule(array $s): array {
    return ['id'=>$s['id'], 'subject'=>$s['subject'], 'section'=>$s['section'], 'professorId'=>$s['professor_id'] ?? '', 'professor'=>$s['professor_name'] ?? '', 'room'=>$s['room_name'], 'day'=>$s['day'], 'startTime'=>substr((string)$s['start_time'],0,5), 'endTime'=>substr((string)$s['end_time'],0,5), 'term'=>$s['term'] ?? '', 'status'=>$s['status'] ?? 'Draft'];
}
function sb_module_table(string $resource): ?string {
    return ['schedules'=>'schedules','calendar'=>'academic_events','issues'=>'maintenance_issues','equipment'=>'equipment','keys'=>'room_keys','key-transactions'=>'key_transactions','announcements'=>'announcements','schedule-changes'=>'schedule_change_requests'][$resource] ?? null;
}
function sb_module_map(string $resource, array $r): array {
    if ($resource === 'schedules') return sb_map_schedule($r);
    if ($resource === 'calendar') return ['id'=>$r['id'],'title'=>$r['title'],'type'=>$r['event_type'],'date'=>$r['start_date'],'endDate'=>$r['end_date'],'description'=>$r['description'] ?? ''];
    if ($resource === 'issues') return ['id'=>$r['id'],'room'=>$r['room_name'],'description'=>$r['description'],'reportedById'=>$r['reporter_id'],'status'=>$r['status'],'resolution'=>$r['resolution'] ?? ''];
    if ($resource === 'equipment') return ['id'=>$r['id'],'name'=>$r['name'],'room'=>$r['room_name'],'quantity'=>(int)$r['quantity'],'availableQuantity'=>(int)($r['available_quantity'] ?? $r['quantity']),'condition'=>$r['condition'],'notes'=>$r['notes'] ?? ''];
    if ($resource === 'keys') return ['id'=>$r['id'],'name'=>$r['name'],'room'=>$r['room_name'],'location'=>$r['location'] ?? ''];
    if ($resource === 'announcements') return ['id'=>$r['id'],'title'=>$r['title'],'message'=>$r['message'],'createdAt'=>$r['created_at']];
    if ($resource === 'key-transactions') return ['id'=>$r['id'],'keyId'=>$r['key_id'],'borrowerId'=>$r['borrower_id'],'checkedOutAt'=>$r['checked_out_at'],'returnedAt'=>$r['returned_at'],'status'=>$r['status']];
    return ['id'=>$r['id'],'scheduleId'=>$r['schedule_id'],'requesterId'=>$r['requester_id'],'description'=>$r['description'],'status'=>$r['status']];
}
function sb_module_payload(string $resource, array $p, array $user): array {
    if ($resource === 'schedules') {
        $professorId = trim((string)($p['professorId'] ?? ''));
        return ['subject'=>trim((string)($p['subject'] ?? '')), 'section'=>trim((string)($p['section'] ?? '')), 'professor_id'=>$professorId !== '' ? $professorId : null, 'professor_name'=>trim((string)($p['professor'] ?? '')), 'room_name'=>trim((string)($p['room'] ?? '')), 'day'=>(string)($p['day'] ?? ''), 'start_time'=>(string)($p['startTime'] ?? ''), 'end_time'=>(string)($p['endTime'] ?? ''), 'term'=>trim((string)($p['term'] ?? '')), 'status'=>($p['status'] ?? '') === 'Published' ? 'Published' : 'Draft', 'created_by'=>$user['id']];
    }
    if ($resource === 'calendar') return ['title'=>trim((string)($p['title'] ?? '')), 'event_type'=>(string)($p['type'] ?? 'Other'), 'start_date'=>(string)($p['date'] ?? ''), 'end_date'=>(string)($p['endDate'] ?? $p['date'] ?? ''), 'description'=>trim((string)($p['description'] ?? '')), 'created_by'=>$user['id']];
    if ($resource === 'issues') return ['room_name'=>(string)($p['room'] ?? ''),'description'=>trim((string)($p['description'] ?? '')),'reporter_id'=>$user['id']];
    if ($resource === 'equipment') {
        $quantity = max(1, (int)($p['quantity'] ?? 1));
        $available = array_key_exists('availableQuantity', $p) ? (int)$p['availableQuantity'] : $quantity;
        if ($available < 0 || $available > $quantity) sb_out(400, ['error'=>'Available quantity must be between zero and the total quantity.']);
        return ['name'=>trim((string)($p['name'] ?? '')),'room_name'=>(string)($p['room'] ?? ''),'quantity'=>$quantity,'available_quantity'=>$available,'condition'=>(string)($p['condition'] ?? 'Good'),'notes'=>(string)($p['notes'] ?? '')];
    }
    if ($resource === 'keys') return ['name'=>trim((string)($p['name'] ?? '')),'room_name'=>(string)($p['room'] ?? ''),'location'=>(string)($p['location'] ?? '')];
    if ($resource === 'announcements') return ['title'=>trim((string)($p['title'] ?? '')),'message'=>trim((string)($p['message'] ?? '')),'created_by'=>$user['id']];
    return [];
}
function sb_check_schedule_conflict(array $candidate, string $jwt, string $skipId = ''): void {
    if(empty($candidate['day'])||empty($candidate['start_time'])||empty($candidate['end_time'])||$candidate['start_time'] >= $candidate['end_time']) sb_out(400,['error'=>'Choose a valid day and class time.']);
    $rows=sb_rows('schedules','select=id,section,professor_id,room_name,day,start_time,end_time&day=eq.'.rawurlencode((string)$candidate['day']),$jwt);
    foreach($rows as $other){if((string)$other['id']===$skipId)continue;$start=substr((string)$other['start_time'],0,5);$end=substr((string)$other['end_time'],0,5);$a=substr((string)$candidate['start_time'],0,5);$b=substr((string)$candidate['end_time'],0,5);if($a >= $end || $start >= $b)continue;if(($other['room_name']??'')===($candidate['room_name']??'')||(!empty($candidate['professor_id'])&&($other['professor_id']??'')===$candidate['professor_id'])||(!empty($candidate['section'])&&mb_strtolower(trim((string)$other['section']))===mb_strtolower(trim((string)$candidate['section']))))sb_out(409,['error'=>'That room, professor, or section already has a class during the selected time.']);}
}
function sb_admin_call(string $url, string $method, array $body, string $secret): array {
    return sb_call($url, $method, $body, null, [], $secret);
}

$path = isset($_GET['path']) ? '/api/' . ltrim((string)$_GET['path'], '/') : (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$user = null;
try { $user = sb_current(); } catch (Throwable $e) { error_log('RoomTrack Supabase API auth: ' . $e->getMessage()); }

try {
    if ($path === '/api/auth/status' && $method === 'GET') sb_out(200, ['setupRequired'=>false,'authenticated'=>$user !== null,'isAdmin'=>$user ? sb_chair($user) : false,'email'=>$user['email'] ?? null,'name'=>$user['name'] ?? null,'role'=>$user['role'] ?? null,'section'=>$user['section'] ?? '']);
    if (in_array($path, ['/api/auth/login','/api/auth/lab-head-login'], true) && $method === 'POST') {
        $p=sb_input(); $email=strtolower(trim((string)($p['email']??''))); $password=(string)($p['password']??'');
        $r=sb_call($GLOBALS['SB_URL'].'/auth/v1/token?grant_type=password','POST',['email'=>$email,'password'=>$password]);
        if($r['status']>=400 || empty($r['data']['access_token'])) sb_out(401,['error'=>'Email or password is incorrect.']);
        $jwt=(string)$r['data']['access_token']; $profile=sb_profile($jwt);
        $expected=$path==='/api/auth/login'?'department_chair':'lab_head';
        if(!$profile || $profile['roleKey']!==$expected) sb_out(403,['error'=>$path==='/api/auth/login'?'This account is not the Department Chair account.':'This account is not the Laboratory Head account.']);
        sb_cookie('rt_access',$jwt,time()+(int)($r['data']['expires_in']??3600)); sb_cookie('rt_refresh',(string)$r['data']['refresh_token'],time()+60*60*24*30);
        sb_out(200,['ok'=>true,'role'=>$profile['role']]);
    }
    if ($path === '/api/auth/logout' && $method === 'POST') { sb_cookie('rt_access','',time()-3600); sb_cookie('rt_refresh','',time()-3600); sb_out(200,['ok'=>true]); }
    if ($path === '/api/auth/change-password' && $method === 'POST') {
        $u=sb_require_user($user); $p=sb_input(); $new=(string)($p['newPassword']??''); $current=(string)($p['currentPassword']??'');
        if(strlen($new)<12) sb_out(400,['error'=>'Choose a new password with at least 12 characters.']);
        $check=sb_call($GLOBALS['SB_URL'].'/auth/v1/token?grant_type=password','POST',['email'=>$u['email'],'password'=>$current]);if($check['status']>=400)sb_out(401,['error'=>'Current password is incorrect.']);
        $r=sb_call($GLOBALS['SB_URL'].'/auth/v1/user','PUT',['password'=>$new],$u['accessToken']);
        if($r['status']>=400) sb_out(400,['error'=>$r['data']['message']??'Could not update password.']); sb_out(200,['ok'=>true]);
    }
    if ($path === '/api/auth/profile' && $method === 'GET') { $u=sb_require_user($user); unset($u['accessToken'],$u['roleKey'],$u['id']); sb_out(200,['profile'=>$u]); }
    if ($path === '/api/auth/profile' && $method === 'PATCH') {
        $u=sb_require_user($user); $photo=(string)(sb_input()['profilePhoto']??'');
        if($photo && (!preg_match('/^data:image\/(png|jpeg|webp);base64,/',$photo)||strlen($photo)>1400000)) sb_out(400,['error'=>'Choose a PNG, JPG, or WebP image smaller than 1 MB.']);
        sb_write('profiles',sb_rest_path($u['id']),'PATCH',['profile_photo'=>$photo],$u['accessToken']); sb_out(200,['ok'=>true,'profilePhoto'=>$photo]);
    }
    if ($path === '/api/notifications' && $method === 'GET') {
        $u=sb_require_user($user);$rows=sb_rows('notifications','select=id,title,message,created_at,read_at&recipient_id=eq.'.rawurlencode($u['id']).'&order=created_at.desc&limit=50',$u['accessToken']);$items=array_map(static fn($r)=>['id'=>$r['id'],'title'=>$r['title'],'message'=>$r['message'],'createdAt'=>$r['created_at'],'readAt'=>$r['read_at']],$rows);$unread=count(array_filter($items,static fn($n)=>empty($n['readAt'])));sb_out(200,['notifications'=>$items,'unreadCount'=>$unread]);
    }
    if ($path === '/api/notifications/read-all' && $method === 'POST') {
        $u=sb_require_user($user);$r=sb_rest('notifications','recipient_id=eq.'.rawurlencode($u['id']).'&read_at=is.null','PATCH',['read_at'=>gmdate('Y-m-d\TH:i:s\Z')],$u['accessToken']);if($r['status']>=400)sb_out(400,['error'=>'Could not mark notifications read.']);sb_out(200,['ok'=>true]);
    }
    if (preg_match('#^/api/notifications/(\d+)/read$#',$path,$m) && $method === 'PATCH') {
        $u=sb_require_user($user);$r=sb_rest('notifications','id=eq.'.$m[1].'&recipient_id=eq.'.rawurlencode($u['id']),'PATCH',['read_at'=>gmdate('Y-m-d\TH:i:s\Z')],$u['accessToken']);if($r['status']>=400)sb_out(400,['error'=>'Could not mark notification read.']);sb_out(200,['ok'=>true]);
    }
    if ($path === '/api/state' && $method === 'GET') {
        $u=sb_require_user($user); $jwt=$u['accessToken'];
        $rooms=sb_rows('rooms','select=id,name,type,capacity,status,floor,facilities,equipment&order=name.asc',$jwt);
        if(!$rooms && sb_chair($u)){
            foreach([['ITECH 301','Public room',40,'Available','3rd Floor'],['ITECH 302','Public room',36,'Available','3rd Floor'],['Computer Lab 1','Restricted lab',30,'Available','4th Floor'],['Computer Lab 2','Restricted lab',28,'Available','4th Floor'],['Multimedia Room','Restricted room',24,'Available','2nd Floor'],['ITECH 204','Public room',42,'Available','2nd Floor']] as $seed) sb_write('rooms','','POST',['name'=>$seed[0],'type'=>$seed[1],'capacity'=>$seed[2],'status'=>$seed[3],'floor'=>$seed[4],'facilities'=>'','equipment'=>''],$jwt);
            $rooms=sb_rows('rooms','select=id,name,type,capacity,status,floor,facilities,equipment&order=name.asc',$jwt);
        }
        $profiles=sb_chair($u)?sb_rows('profiles','select=id,display_name,email,role,section&order=display_name.asc',$jwt):[];
        $reservations=sb_rows('reservations','select=id,requester_id,room_name,reservation_date,start_time,end_time,section,purpose,status,suggestion,created_at&order=created_at.asc',$jwt);
        $people=array_map(static function($p){$roles=['department_chair'=>'Department Chair','lab_head'=>'Lab Head','professor'=>'Professor / Adviser','student_president'=>'Student President'];return ['id'=>$p['id'],'name'=>$p['display_name'],'email'=>$p['email'],'role'=>$roles[$p['role']]??$p['role'],'section'=>$p['section']??'','status'=>'Active','loginReady'=>true];},$profiles);
        $requests=array_map(static function($r)use($profiles){$range=substr((string)$r['start_time'],0,5).'–'.substr((string)$r['end_time'],0,5);$person=null;foreach($profiles as $p)if($p['id']===$r['requester_id']){$person=$p;break;}return ['id'=>$r['id'],'requesterId'=>$r['requester_id'],'requester'=>$person['display_name']??'Room user','role'=>isset($person['role'])?ucwords(str_replace('_',' ',$person['role'])):'Room user','section'=>$r['section'],'room'=>$r['room_name'],'date'=>$r['reservation_date'],'time'=>$range,'purpose'=>$r['purpose'],'status'=>$r['status'],'suggestion'=>$r['suggestion']];},$reservations);
        sb_out(200,['people'=>$people,'rooms'=>array_map(static fn($r)=>['dbId'=>$r['id'],'id'=>$r['name'],'type'=>$r['type'],'capacity'=>(int)$r['capacity'],'status'=>$r['status'],'floor'=>$r['floor'],'facilities'=>$r['facilities'],'equipment'=>$r['equipment']],$rooms),'requests'=>$requests]);
    }
    if ($path === '/api/state' && $method === 'PUT') {
        $u=sb_require_user($user); if(!sb_manager($u)) sb_out(403,['error'=>'A Laboratory Head or Department Chair sign-in is required.']);
        $p=sb_input(); foreach(($p['rooms']??[]) as $room){$id=(string)($room['dbId']??'');$payload=['name'=>(string)($room['id']??''),'type'=>(string)($room['type']??'Public room'),'capacity'=>max(1,(int)($room['capacity']??1)),'status'=>(string)($room['status']??'Available'),'floor'=>(string)($room['floor']??''),'facilities'=>(string)($room['facilities']??''),'equipment'=>(string)($room['equipment']??'')];if(sb_chair($u)){if($id===''){sb_write('rooms','','POST',$payload,$u['accessToken']);}else{sb_write('rooms',sb_rest_path($id),'PATCH',$payload,$u['accessToken']);}}elseif($id!==''){$rpc=sb_call($GLOBALS['SB_URL'].'/rest/v1/rpc/roomtrack_set_room_status','POST',['p_room_id'=>$id,'p_status'=>$payload['status']],$u['accessToken']);if($rpc['status']>=400)sb_out(400,['error'=>$rpc['data']['message']??'Could not update classroom status.']);}}
        sb_out(200,['ok'=>true]);
    }
    if ($path === '/api/schedule-history' && $method === 'GET') {
        $u=sb_require_user($user);if(!sb_chair($u))sb_out(403,['error'=>'Department Chair sign-in required.']);$rows=sb_rows('schedule_versions','select=snapshot,action,changed_by,changed_at&order=changed_at.desc&limit=100',$u['accessToken']);$items=array_map(static fn($r)=>['payload'=>$r['snapshot'],'action'=>$r['action'],'changedBy'=>$r['changed_by'],'changedAt'=>$r['changed_at']],$rows);sb_out(200,['items'=>$items]);
    }
    if (preg_match('#^/api/reservations/([^/]+)/(messages|suggestion|suggestion-response)(?:/(\d+))?$#',$path,$m)) {
        $u=sb_require_user($user);$reservationId=$m[1];$action=$m[2];$messageId=$m[3]??'';
        $reservationRows=sb_rows('reservations',sb_rest_path($reservationId).'&select=id,requester_id,room_name,reservation_date,start_time,end_time,section,purpose,status,suggestion',$u['accessToken']);if(!$reservationRows)sb_out(404,['error'=>'Reservation not found.']);$reservation=$reservationRows[0];$owns=$reservation['requester_id']===$u['id'];$manager=sb_manager($u);
        if($action==='messages'){
            if(!$manager&&!$owns)sb_out(403,['error'=>'You can only view your own reservation conversation.']);
            if($method==='GET'){$rows=sb_rows('reservation_messages','reservation_id=eq.'.rawurlencode($reservationId).'&select=id,sender_id,message,created_at&order=created_at.asc',$u['accessToken']);$messages=array_map(static function($row)use($reservation){$isRequester=$row['sender_id']===$reservation['requester_id'];return ['id'=>$row['id'],'senderKind'=>$isRequester?'user':'admin','senderId'=>$row['sender_id'],'senderName'=>$isRequester?'Requester':'RoomTrack Admin','message'=>$row['message'],'createdAt'=>$row['created_at']];},$rows);sb_out(200,['messages'=>$messages,'suggestion'=>$reservation['suggestion']]);}
            if($method==='POST'){$message=trim((string)(sb_input()['message']??''));if($message===''||mb_strlen($message)>1000)sb_out(400,['error'=>'Write a message up to 1,000 characters.']);$rows=sb_write('reservation_messages','','POST',['reservation_id'=>$reservationId,'sender_id'=>$u['id'],'message'=>$message],$u['accessToken']);$row=$rows[0]??[];sb_out(201,['message'=>['id'=>$row['id']??'','senderKind'=>$owns?'user':'admin','senderName'=>$owns?$u['name']:$u['role'],'senderId'=>$u['id'],'message'=>$message,'createdAt'=>$row['created_at']??gmdate('Y-m-d\TH:i:s\Z')]]);}
            if($method==='DELETE'){$query='reservation_id=eq.'.rawurlencode($reservationId);if($messageId!=='')$query.='&id=eq.'.rawurlencode($messageId);elseif(!sb_chair($u))sb_out(403,['error'=>'Only the Department Chair can clear the full conversation.']);$r=sb_rest('reservation_messages',$query,'DELETE',null,$u['accessToken']);if($r['status']>=400)sb_out(400,['error'=>'Could not delete the selected message.']);sb_out(200,['ok'=>true]);}
            sb_out(405,['error'=>'Method not allowed.']);
        }
        if(!$manager)sb_out(403,['error'=>'Only a Laboratory Head or Department Chair can suggest a schedule.']);
        if($action==='suggestion'&&$method==='POST'){$p=sb_input();$room=trim((string)($p['room']??''));$date=(string)($p['date']??'');$start=(string)($p['start']??'');$end=(string)($p['end']??'');if(!$room||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||!preg_match('/^\d{2}:\d{2}$/',$start)||!preg_match('/^\d{2}:\d{2}$/',$end)||$start>=$end)sb_out(400,['error'=>'Choose a valid room, date, and time range.']);$check=sb_rows('rooms','select=type&name=eq.'.rawurlencode($room),$u['accessToken']);if(!$check||stripos($check[0]['type'],'public')!==false)sb_out(400,['error'=>'Choose a registered restricted room.']);$suggestion=['room'=>$room,'date'=>$date,'time'=>$start.'–'.$end,'status'=>'pending','createdAt'=>gmdate('Y-m-d\TH:i:s\Z')];$rpc=sb_call($GLOBALS['SB_URL'].'/rest/v1/rpc/roomtrack_set_reservation_suggestion','POST',['p_reservation_id'=>$reservationId,'p_suggestion'=>$suggestion],$u['accessToken']);if($rpc['status']>=400)sb_out(400,['error'=>'Run supabase/vercel_patch.sql in the Supabase SQL Editor to enable schedule proposals.']);sb_out(200,['suggestion'=>$suggestion]);}
        if($action==='suggestion-response'&&$method==='POST'){$p=sb_input();$decision=(string)($p['decision']??'');$suggestion=$reservation['suggestion']??null;if(!$owns)sb_out(403,['error'=>'Only the person who requested this room can respond.']);if(!is_array($suggestion)||($suggestion['status']??'')!=='pending')sb_out(409,['error'=>'There is no pending schedule suggestion.']);if(!in_array($decision,['accept','decline'],true))sb_out(400,['error'=>'Choose accept or decline.']);$rpc=sb_call($GLOBALS['SB_URL'].'/rest/v1/rpc/roomtrack_respond_to_reservation_suggestion','POST',['p_reservation_id'=>$reservationId,'p_decision'=>$decision],$u['accessToken']);if($rpc['status']>=400)sb_out(400,['error'=>'Run supabase/vercel_patch.sql in the Supabase SQL Editor to enable suggestion responses.']);$suggestion['status']=$decision==='accept'?'accepted':'declined';sb_out(200,['suggestion'=>$suggestion]);}
        sb_out(405,['error'=>'Method not allowed.']);
    }
    if ($path === '/api/reservations' && $method === 'POST') {
        $u=sb_require_user($user); if(!in_array($u['roleKey'],['lab_head','professor'],true))sb_out(403,['error'=>'Only a Laboratory Head or Professor can request a restricted room.']);
        $p=sb_input();$room=trim((string)($p['room']??''));$date=(string)($p['date']??'');$parts=preg_split('/\s*[–-]\s*/u',(string)($p['time']??''));$start=$parts[0]??'';$end=$parts[1]??'';
        if(!$room||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||!preg_match('/^\d{2}:\d{2}$/',$start)||!preg_match('/^\d{2}:\d{2}$/',$end)||$start >= $end)sb_out(400,['error'=>'Choose a valid classroom, date, start time, and end time.']);
        $rows=sb_rows('rooms','select=name,type&name=eq.'.rawurlencode($room),$u['accessToken']);if(!$rows||stripos($rows[0]['type'],'public')!==false)sb_out(400,['error'=>'Choose a registered restricted room.']);
        $created=sb_write('reservations','','POST',['requester_id'=>$u['id'],'room_name'=>$room,'reservation_date'=>$date,'start_time'=>$start,'end_time'=>$end,'section'=>(string)($p['section']??$u['section']),'purpose'=>trim((string)($p['purpose']??'')),'status'=>'Pending review'],$u['accessToken']);
        $r=$created[0]??[];sb_out(201,['request'=>['id'=>$r['id']??'','requesterId'=>$u['id'],'requester'=>$u['name'],'role'=>$u['role'],'section'=>$r['section']??'','room'=>$room,'date'=>$date,'time'=>$start.'–'.$end,'purpose'=>$r['purpose']??'','status'=>$r['status']??'Pending review']]);
    }
    if (preg_match('#^/api/reservations/([^/]+)/decision$#',$path,$m) && $method==='POST') {
        $u=sb_require_user($user);if(!sb_chair($u))sb_out(403,['error'=>'Only the Department Chair can approve or decline reservations.']);$decision=(string)(sb_input()['decision']??'');if(!in_array($decision,['approve','decline'],true))sb_out(400,['error'=>'Choose approve or decline.']);$rows=sb_write('reservations',sb_rest_path($m[1]),'PATCH',['status'=>$decision==='approve'?'Approved':'Declined'],$u['accessToken']);if(!$rows)sb_out(404,['error'=>'Reservation not found.']);if($decision==='approve'){$room=sb_rows('rooms','select=id&name=eq.'.rawurlencode((string)$rows[0]['room_name']),$u['accessToken']);if($room)sb_write('rooms',sb_rest_path((string)$room[0]['id']),'PATCH',['status'=>'Reserved'],$u['accessToken']);}sb_out(200,['request'=>$rows[0]]);
    }
    if ($path === '/api/users' && $method === 'POST') {
        $u=sb_require_user($user);if(!sb_chair($u))sb_out(403,['error'=>'Department Chair sign-in required.']);$secret=(string)getenv('SUPABASE_SECRET_KEY');if($secret==='')sb_out(503,['error'=>'Add SUPABASE_SECRET_KEY to Vercel before creating or removing accounts.']);$p=sb_input();$email=strtolower(trim((string)($p['email']??'')));$password=(string)($p['password']??'');$name=trim((string)($p['name']??''));$roles=['Student President'=>'student_president','Professor'=>'professor','Professor / Adviser'=>'professor','Lab Head'=>'lab_head'];$role=$roles[(string)($p['role']??'')]??'';if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12||$name===''||$role==='')sb_out(400,['error'=>'Enter a name, valid email, supported role, and password with at least 12 characters.']);
        $created=sb_admin_call($GLOBALS['SB_URL'].'/auth/v1/admin/users','POST',['email'=>$email,'password'=>$password,'email_confirm'=>true,'user_metadata'=>['display_name'=>$name]],$secret);if($created['status']>=400||empty($created['data']['id']))sb_out($created['status']===422?409:400,['error'=>$created['data']['msg']??$created['data']['message']??'Supabase could not create this account.']);$id=(string)$created['data']['id'];$updated=sb_write('profiles',sb_rest_path($id),'PATCH',['display_name'=>$name,'email'=>$email,'role'=>$role,'section'=>(string)($p['section']??'')],$u['accessToken']);$profile=$updated[0]??['id'=>$id,'email'=>$email,'display_name'=>$name,'role'=>$role,'section'=>(string)($p['section']??'')];$labels=['student_president'=>'Student President','professor'=>'Professor / Adviser','lab_head'=>'Lab Head'];sb_out(201,['user'=>['id'=>$id,'name'=>$name,'email'=>$email,'role'=>$labels[$role],'section'=>$profile['section'],'status'=>'Active','loginReady'=>true]]);
    }
    if (preg_match('#^/api/users/([^/]+)/section$#',$path,$m) && $method==='PATCH') {
        $u=sb_require_user($user);if(!sb_chair($u))sb_out(403,['error'=>'Department Chair sign-in required.']);$section=trim((string)(sb_input()['section']??''));$rows=sb_write('profiles',sb_rest_path($m[1]),'PATCH',['section'=>$section],$u['accessToken']);if(!$rows)sb_out(404,['error'=>'Account not found.']);sb_out(200,['section'=>$section]);
    }
    if (preg_match('#^/api/users/([^/]+)/(credentials)?$#',$path,$m) && in_array($method,['PATCH','DELETE'],true)) {
        $u=sb_require_user($user);if(!sb_chair($u))sb_out(403,['error'=>'Department Chair sign-in required.']);$secret=(string)getenv('SUPABASE_SECRET_KEY');if($secret==='')sb_out(503,['error'=>'Add SUPABASE_SECRET_KEY to Vercel before creating or removing accounts.']);$id=$m[1];
        if($method==='DELETE'){$r=sb_call($GLOBALS['SB_URL'].'/auth/v1/admin/users/'.rawurlencode($id),'DELETE',null,null,[],$secret);if($r['status']>=400)sb_out(400,['error'=>$r['data']['msg']??'Could not remove this account.']);sb_out(200,['ok'=>true]);}
        $p=sb_input();$email=strtolower(trim((string)($p['email']??'')));$password=(string)($p['password']??'');if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12)sb_out(400,['error'=>'Enter a valid email and password with at least 12 characters.']);$r=sb_admin_call($GLOBALS['SB_URL'].'/auth/v1/admin/users/'.rawurlencode($id),'PUT',['email'=>$email,'password'=>$password,'email_confirm'=>true],$secret);if($r['status']>=400)sb_out(400,['error'=>$r['data']['msg']??$r['data']['message']??'Could not update account credentials.']);sb_write('profiles',sb_rest_path($id),'PATCH',['email'=>$email],$u['accessToken']);sb_out(200,['ok'=>true]);
    }
    if (preg_match('#^/api/modules/([a-z-]+)(?:/([^/]+))?$#',$path,$m)) {
        $u=sb_require_user($user); $resource=$m[1]; $id=$m[2]??''; $table=sb_module_table($resource);
        if(!$table){ if(in_array($resource,['subjects','sections'],true)) sb_out(200,['items'=>[]]); sb_out(404,['error'=>'Unknown RoomTrack module.']); }
        $chair=sb_chair($u); $lab=($u['roleKey']??'')==='lab_head';
        if($method==='GET'){
            $query='select=*'; if($resource==='schedules')$query='select=*&order=created_at.desc'; elseif($resource==='calendar')$query='select=*&order=start_date.asc'; else $query='select=*&order=created_at.desc';
            $rows=sb_rows($table,$query,$u['accessToken']); sb_out(200,['items'=>array_map(static fn($r)=>sb_module_map($resource,$r),$rows)]);
        }
        $allowed=($resource==='schedules'||$resource==='calendar'||$resource==='announcements')?$chair:(in_array($resource,['issues','equipment','keys','key-transactions'],true)&&($lab||$chair));
        if(!$allowed) sb_out(403,['error'=>'Your account cannot change this module.']);
        if($method==='POST'){$payload=sb_module_payload($resource,sb_input(),$u);if(!$payload)sb_out(501,['error'=>'This module is read-only in the web console right now.']);if($resource==='schedules')sb_check_schedule_conflict($payload,$u['accessToken']);$rows=sb_write($table,'','POST',$payload,$u['accessToken']);$item=isset($rows[0])?sb_module_map($resource,$rows[0]):[];if($resource==='schedules'&&$rows)sb_write('schedule_versions','','POST',['schedule_id'=>$rows[0]['id'],'snapshot'=>$item,'action'=>$item['status']==='Published'?'published':'created','changed_by'=>$u['id']],$u['accessToken']);sb_out(201,['item'=>$item]);}
        if($method==='PATCH'&&$id!==''){$payload=sb_module_payload($resource,sb_input(),$u);if(!$payload)sb_out(501,['error'=>'This module is read-only in the web console right now.']);unset($payload['created_by']);if($resource==='schedules')sb_check_schedule_conflict($payload,$u['accessToken'],$id);$rows=sb_write($table,sb_rest_path($id),'PATCH',$payload,$u['accessToken']);if(!$rows)sb_out(404,['error'=>'Record not found.']);$item=sb_module_map($resource,$rows[0]);if($resource==='schedules')sb_write('schedule_versions','','POST',['schedule_id'=>$id,'snapshot'=>$item,'action'=>$item['status']==='Published'?'published':'updated','changed_by'=>$u['id']],$u['accessToken']);sb_out(200,['item'=>$item]);}
        if($method==='DELETE'&&$id!==''){$r=sb_rest($table,sb_rest_path($id),'DELETE',null,$u['accessToken']);if($r['status']>=400)sb_out(400,['error'=>$r['data']['message']??'Could not delete record.']);sb_out(200,['ok'=>true]);}
        sb_out(405,['error'=>'Method not allowed.']);
    }
    if(str_starts_with($path,'/api/')) sb_out(501,['error'=>'This API action has not been connected to the Supabase deployment yet.']);
    sb_out(404,['error'=>'Not found.']);
} catch(Throwable $e) {
    error_log('RoomTrack Supabase API: '.$e->getMessage());
    sb_out(502,['error'=>'RoomTrack could not complete the Supabase request. Check the Supabase project URL, API key, and database policies.']);
}
