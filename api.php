<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
date_default_timezone_set('Asia/Manila');
session_name('roomtrack_sid');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['lifetime' => 28800, 'path' => '/', 'httponly' => true, 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'samesite' => 'Strict']);
    session_start();
}

function out(int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function input(): array {
    $data = json_decode(file_get_contents('php://input') ?: '{}', true);
    return is_array($data) ? $data : [];
}
function iso_now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function signed_in(): ?array {
    if (empty($_SESSION['id']) || empty($_SESSION['kind'])) return null;
    if ($_SESSION['kind'] === 'user') {
        $q = roomtrack_db()->prepare('SELECT 1 FROM users WHERE id=?');
        $q->execute([$_SESSION['id']]);
        if (!$q->fetchColumn()) { $_SESSION = []; session_destroy(); return null; }
    }
    return $_SESSION;
}
function is_admin(?array $s): bool { return ($s['kind'] ?? '') === 'admin'; }
function is_user(?array $s): bool { return ($s['kind'] ?? '') === 'user'; }
function is_lab_head(?array $s): bool { return is_user($s) && ($s['role'] ?? '') === 'Lab Head'; }
function is_manager(?array $s): bool { return is_admin($s) || is_lab_head($s); }
function issue_session(array $identity): void {
    session_regenerate_id(true);
    $_SESSION = $identity + ['expires' => time() + 28800];
}
function json_payload(?string $text): array { $value = json_decode((string)$text, true); return is_array($value) ? $value : []; }
function notify(string $kind, int|string $recipient, int|string|null $reservationId, string $title, string $message): void {
    $q = roomtrack_db()->prepare('INSERT INTO notifications(recipient_kind,recipient_id,reservation_id,title,message,created_at) VALUES(?,?,?,?,?,?)');
    $q->execute([$kind, (string)$recipient, $reservationId === null ? null : (string)$reservationId, mb_substr($title, 0, 120), mb_substr($message, 0, 500), iso_now()]);
}
function notify_admins(int|string|null $reservationId, string $title, string $message): void {
    foreach (roomtrack_db()->query('SELECT id FROM admins')->fetchAll() as $row) notify('admin', $row['id'], $reservationId, $title, $message);
    foreach (roomtrack_db()->query("SELECT id FROM users WHERE role='Lab Head'")->fetchAll() as $row) notify('user', $row['id'], $reservationId, $title, $message);
}
function notify_requester(array $request, string $title, string $message): void {
    $id = $request['requesterId'] ?? null;
    if ($id === null) {
        $q = roomtrack_db()->prepare('SELECT id FROM users WHERE name=? LIMIT 1'); $q->execute([$request['requester'] ?? '']); $id = $q->fetchColumn();
    }
    if ($id !== false && $id !== null) notify(($request['requesterKind'] ?? 'user') === 'admin' ? 'admin' : 'user', $id, $request['id'] ?? null, $title, $message);
}
function time_range(string $text): ?array {
    preg_match_all('/(\d{1,2}):(\d{2})/', $text, $matches, PREG_SET_ORDER);
    if (count($matches) < 2) return null;
    return [(int)$matches[0][1] * 60 + (int)$matches[0][2], (int)$matches[1][1] * 60 + (int)$matches[1][2]];
}
function valid_date(string $date): bool {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    return $d !== false && $d->format('Y-m-d') === $date;
}
function day_for(string $date): string { return gmdate('l', strtotime($date . ' 00:00:00 UTC')); }
function manila_now(): array {
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    return ['date' => $now->format('Y-m-d'), 'time' => $now->format('H:i')];
}
function records(string $resource): array {
    $q = roomtrack_db()->prepare('SELECT id,payload FROM module_records WHERE resource=? ORDER BY created_order DESC');
    $q->execute([$resource]);
    $items = array_map(static fn($row) => ['id' => (string)$row['id']] + json_payload($row['payload']), $q->fetchAll());
    if (in_array($resource, ['subjects', 'sections'], true)) {
        $seen = []; $items = array_values(array_filter($items, static function($item) use (&$seen) {
            $key = mb_strtolower(trim((string)($item['name'] ?? '')));
            if ($key === '' || isset($seen[$key])) return false;
            $seen[$key] = true; return true;
        }));
    }
    return $items;
}
function schedules_overlap(array $a, array $b): bool {
    if (($a['id'] ?? null) === ($b['id'] ?? null) || ($a['room'] ?? '') !== ($b['room'] ?? '') || ($a['date'] ?? '') !== ($b['date'] ?? '') || str_contains(strtolower((string)($a['status'] ?? '')), 'declined') || str_contains(strtolower((string)($b['status'] ?? '')), 'declined')) return false;
    $x = time_range((string)($a['time'] ?? '')); $y = time_range((string)($b['time'] ?? ''));
    return $x && $y ? ($x[0] < $y[1] && $y[0] < $x[1]) : (($a['time'] ?? '') === ($b['time'] ?? ''));
}
function schedule_conflict(array $candidate, ?string $skipId = null): string {
    $range = time_range((string)($candidate['startTime'] ?? '') . '-' . (string)($candidate['endTime'] ?? ''));
    if (empty($candidate['day']) || !$range) return 'Choose a day, start time, and end time.';
    if ($range[0] >= $range[1]) return 'The start time must be before the end time.';
    foreach (records('schedules') as $existing) {
        if ((string)$existing['id'] === (string)$skipId || ($existing['day'] ?? '') !== $candidate['day']) continue;
        $candidateTerm=(string)($candidate['termId']??$candidate['term']??'');$existingTerm=(string)($existing['termId']??$existing['term']??'');if($candidateTerm!==''&&$existingTerm!==''&&$candidateTerm!==$existingTerm)continue;
        $other = time_range((string)($existing['startTime'] ?? '') . '-' . (string)($existing['endTime'] ?? ''));
        if (!$other || $range[0] >= $other[1] || $other[0] >= $range[1]) continue;
        if (($existing['room'] ?? '') === ($candidate['room'] ?? '')) return 'Room ' . ($candidate['room'] ?? '') . ' is already scheduled at that time.';
        if (!empty($candidate['professorId']) && (string)($existing['professorId'] ?? '') === (string)$candidate['professorId']) return 'That professor already has a class at that time.';
        if (!empty($candidate['section']) && mb_strtolower(trim((string)($existing['section'] ?? ''))) === mb_strtolower(trim((string)$candidate['section']))) return 'That section already has a class at that time.';
    }
    return '';
}
function scheduled_class_conflict(array $request, int|string|null $userId): string {
    if (!valid_date((string)($request['date'] ?? ''))) return '';
    $day = day_for($request['date']); $requested = time_range((string)($request['time'] ?? ''));
    if (!$requested) return '';
    $db = roomtrack_db();
    foreach (records('schedules') as $item) {
        if (($item['status'] ?? '') !== 'Published' || ($item['day'] ?? '') !== $day) continue;
        $q = $db->prepare('SELECT 1 FROM class_cancellations WHERE schedule_id=? AND session_date=?'); $q->execute([(string)$item['id'], $request['date']]);
        if ($q->fetchColumn()) continue;
        $assigned = ($item['room'] ?? '') === ($request['room'] ?? '') || ($userId && !empty($item['professorId']) && (string)$item['professorId'] === (string)$userId) || (!empty($request['section']) && mb_strtolower(trim((string)($item['section'] ?? ''))) === mb_strtolower(trim((string)$request['section'])));
        $scheduled = time_range((string)($item['startTime'] ?? '') . '-' . (string)($item['endTime'] ?? ''));
        $q = $db->prepare('SELECT ended_time FROM class_sessions WHERE schedule_id=? AND session_date=?'); $q->execute([(string)$item['id'], $request['date']]); $ended = $q->fetchColumn();
        if ($scheduled && $ended !== false) { $partial = time_range((string)$item['startTime'] . '-' . (string)$ended); if ($partial) $scheduled[1] = min($scheduled[1], $partial[1]); }
        if ($assigned && $scheduled && $requested[0] < $scheduled[1] && $scheduled[0] < $requested[1]) {
            if (($item['room'] ?? '') === ($request['room'] ?? '')) return 'Room ' . $request['room'] . ' has a published class during that time.';
            if (!empty($item['professorId']) && (string)$item['professorId'] === (string)$userId) return 'You have a published class during that time.';
            return 'Section ' . ($request['section'] ?? '') . ' has a published class during that time.';
        }
    }
    return '';
}
function schedule_version(array $schedule, string $action, array $session): void {
    $q = roomtrack_db()->prepare('INSERT INTO schedule_versions(schedule_id,payload,changed_by,changed_at,action) VALUES(?,?,?,?,?)');
    $q->execute([(string)$schedule['id'], json_encode($schedule, JSON_UNESCAPED_UNICODE), $session['name'] ?? $session['email'] ?? '', iso_now(), $action]);
}
function notify_schedule_audience(array $schedule, string $title, string $message): void {
    $q = roomtrack_db()->prepare("SELECT id FROM users WHERE role='Student President' AND LOWER(TRIM(section))=LOWER(TRIM(?))"); $q->execute([(string)($schedule['section'] ?? '')]);
    foreach ($q->fetchAll() as $user) notify('user', $user['id'], null, $title, $message);
    if (!empty($schedule['professorId'])) notify('user', $schedule['professorId'], null, $title, $message);
}
function module_config(): array {
    return [
        'schedules'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Department Chair'],'delete'=>['Department Chair']],
        'subjects'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Department Chair'],'delete'=>['Department Chair']],
        'sections'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Department Chair'],'delete'=>['Department Chair']],
        'calendar'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Department Chair'],'delete'=>['Department Chair']],
        'issues'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'manage'=>['Lab Head']],
        'equipment'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Lab Head'],'delete'=>['Lab Head']],
        'workstations'=>['read'=>['Lab Head','Department Chair'],'write'=>['Lab Head'],'manage'=>['Lab Head'],'delete'=>['Lab Head']],
        'workstation-usage'=>['read'=>['Lab Head','Department Chair'],'write'=>['Lab Head'],'manage'=>['Lab Head']],
        'equipment-loans'=>['read'=>['Lab Head','Department Chair'],'write'=>['Lab Head'],'manage'=>['Lab Head']],
        'announcements'=>['read'=>['Student President','Professor / Adviser','Lab Head','Department Chair'],'write'=>['Department Chair'],'delete'=>['Department Chair']],
        'schedule-changes'=>['read'=>['Professor / Adviser','Department Chair'],'write'=>['Professor / Adviser'],'manage'=>['Department Chair']],
    ];
}
function state_data(bool $admin, array $session): array {
    $db = roomtrack_db(); $all = array_map(static fn($r) => json_payload($r['payload']), $db->query('SELECT payload FROM reservations ORDER BY created_order')->fetchAll());
    $requests = array_values(array_filter($all, static function($r) use ($admin, $session) {
        return $admin || ($session['role'] ?? '') === 'Lab Head' || (isset($r['requesterId']) ? (string)$r['requesterId'] === (string)$session['id'] : ($r['requester'] ?? '') === ($session['name'] ?? ''));
    }));
    foreach ($requests as &$request) {
        $q = $db->prepare('SELECT sender_kind FROM reservation_messages WHERE reservation_id=? ORDER BY id DESC LIMIT 1'); $q->execute([(string)$request['id']]);
        $request['lastMessageBy'] = $q->fetchColumn() ?: null;
        $request['scheduleConflict'] = false;
        foreach ($all as $other) if (schedules_overlap($request, $other)) { $request['scheduleConflict'] = true; break; }
    } unset($request);
    $people = $admin ? $db->query('SELECT id,name,role,email,section,status,(password_hash IS NOT NULL AND password_hash<>\'\') AS loginReady FROM users ORDER BY id')->fetchAll() : $db->query('SELECT id FROM users ORDER BY id')->fetchAll();
    $rooms = $db->query('SELECT id AS dbId,name AS id,type,capacity,status,floor,facilities,equipment FROM rooms ORDER BY id')->fetchAll();
    return ['people'=>$people,'rooms'=>$rooms,'requests'=>$requests];
}
function replace_state(array $data, bool $canUsers, bool $canRooms): void {
    $db = roomtrack_db(); $db->beginTransaction();
    try {
        if ($canUsers && is_array($data['people'] ?? null)) {
            $find = $db->prepare('SELECT id FROM users WHERE id=?');
            foreach ($data['people'] as $p) {
                $id = (int)($p['id'] ?? 0); $name = mb_substr((string)($p['name'] ?? ''),0,120); $role = (string)($p['role'] ?? 'Student President');
                $email = !empty($p['email']) ? strtolower(trim((string)$p['email'])) : null; $section = mb_substr(trim((string)($p['section'] ?? '')),0,80);
                $find->execute([$id]);
                if ($id && $find->fetchColumn()) {
                    $q=$db->prepare('UPDATE users SET name=?,role=?,status=?,email=COALESCE(?,email),password_hash=COALESCE(?,password_hash),section=? WHERE id=?'); $q->execute([$name,$role,'Active',$email,!empty($p['password'])?password_hash((string)$p['password'],PASSWORD_DEFAULT):null,$section,$id]);
                } else {
                    $q=$db->prepare('INSERT INTO users(name,role,status,email,password_hash,section,profile_photo) VALUES(?,?,?,?,?,?,?)'); $q->execute([$name,$role,'Active',$email,!empty($p['password'])?password_hash((string)$p['password'],PASSWORD_DEFAULT):null,$section,'']);
                }
            }
        }
        if ($canRooms && is_array($data['rooms'] ?? null)) {
            $db->exec('DELETE FROM rooms'); $q=$db->prepare('INSERT INTO rooms(id,name,type,capacity,status,floor,facilities,equipment) VALUES(?,?,?,?,?,?,?,?)');
            foreach ($data['rooms'] as $i=>$r) $q->execute([(int)($r['dbId'] ?? $r['id'] ?? 0) ?: $i+1,mb_substr((string)($r['id'] ?? $r['room'] ?? ''),0,80),mb_substr((string)($r['type'] ?? 'Public room'),0,50),max(1,(int)($r['capacity'] ?? 1)),in_array($r['status'] ?? '',['Available','Occupied','Reserved','Under Maintenance','Temporarily Unavailable'],true)?$r['status']:'Available',mb_substr((string)($r['floor'] ?? ''),0,80),mb_substr((string)($r['facilities'] ?? ''),0,1000),mb_substr((string)($r['equipment'] ?? ''),0,1000)]);
        }
        if (is_array($data['requests'] ?? null)) {
            $q=$db->prepare('INSERT IGNORE INTO reservations(id,payload) VALUES(?,?)');
            foreach ($data['requests'] as $i=>$r) $q->execute([(string)($r['id'] ?? $i),json_encode($r,JSON_UNESCAPED_UNICODE)]);
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

$db = null;
try {
    $db = roomtrack_db();
    if ((int)$db->query('SELECT COUNT(*) FROM rooms')->fetchColumn() === 0) {
        $q=$db->prepare('INSERT INTO rooms(name,type,capacity,status,floor,facilities,equipment) VALUES(?,?,?,?,?,?,?)');
        foreach ([['ITECH 301','Public room',40,'Available','3rd Floor'],['ITECH 302','Public room',36,'Occupied','3rd Floor'],['Computer Lab 1','Restricted lab',30,'Reserved','4th Floor'],['Computer Lab 2','Restricted lab',28,'Available','4th Floor'],['Multimedia Room','Restricted room',24,'Available','2nd Floor'],['ITECH 204','Public room',42,'Available','2nd Floor']] as $room) $q->execute([...$room,'','']);
    }
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        $q=$db->prepare('INSERT INTO users(name,role,status,section,profile_photo) VALUES(?,?,?,?,?)');
        foreach ([['Mika Santos','Student President'],['Janelle Cruz','Student President'],['Prof. Carlo Reyes','Professor / Adviser'],['Prof. Ana Villanueva','Professor / Adviser']] as $person) $q->execute([$person[0],$person[1],'Active','','']);
    }
    $session = signed_in(); $admin = is_admin($session); $user = is_user($session); $lab = is_lab_head($session); $manager = $admin || $lab;
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'; $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $p = [];

    if ($path === '/api/auth/status' && $method === 'GET') {
        $active = (int)$db->query("SELECT COUNT(*) FROM admins WHERE password_hash IS NOT NULL AND password_hash<>''")->fetchColumn();
        out(200,['setupRequired'=>$active===0,'authenticated'=>$session!==null,'isAdmin'=>$admin,'email'=>$session['email']??null,'name'=>$session['name']??null,'role'=>$session['role']??null,'section'=>$session['section']??'']);
    }
    if ($path === '/api/auth/profile' && $method === 'GET') {
        if (!$session) out(401,['error'=>'Please sign in.']);
        $table=$admin?'admins':'users'; $q=$db->prepare("SELECT * FROM {$table} WHERE id=?"); $q->execute([$session['id']]); $row=$q->fetch() ?: [];
        $profile=$admin?['email'=>$row['email']??'','profilePhoto'=>$row['profile_photo']??'']:['name'=>$row['name']??'','email'=>$row['email']??'','role'=>$row['role']??'','section'=>$row['section']??'','profilePhoto'=>$row['profile_photo']??''];
        out(200,['profile'=>$profile]);
    }
    if ($path === '/api/auth/profile' && $method === 'PATCH') {
        if (!$session) out(401,['error'=>'Please sign in.']); $p=input(); $photo=(string)($p['profilePhoto']??'');
        if ($photo && (!preg_match('/^data:image\/(png|jpeg|webp);base64,/', $photo) || strlen($photo)>1400000)) out(400,['error'=>'Choose a PNG, JPG, or WebP image smaller than 1 MB.']);
        $table=$admin?'admins':'users'; $q=$db->prepare("UPDATE {$table} SET profile_photo=? WHERE id=?"); $q->execute([$photo,$session['id']]); out(200,['ok'=>true,'profilePhoto'=>$photo]);
    }
    if ($path === '/api/notifications' && $method === 'GET') {
        if (!$session) out(401,['error'=>'Please sign in.']);
        $q=$db->prepare('SELECT id,reservation_id AS reservationId,title,message,created_at AS createdAt,read_at AS readAt FROM notifications WHERE recipient_kind=? AND recipient_id=? ORDER BY id DESC LIMIT 50'); $q->execute([$session['kind'],(string)$session['id']]); $items=$q->fetchAll();
        $q=$db->prepare('SELECT COUNT(*) FROM notifications WHERE recipient_kind=? AND recipient_id=? AND read_at IS NULL');$q->execute([$session['kind'],(string)$session['id']]);out(200,['notifications'=>$items,'unreadCount'=>(int)$q->fetchColumn()]);
    }
    if ($path === '/api/notifications/read-all' && $method === 'POST') { if(!$session)out(401,['error'=>'Please sign in.']);$q=$db->prepare('UPDATE notifications SET read_at=? WHERE recipient_kind=? AND recipient_id=? AND read_at IS NULL');$q->execute([iso_now(),$session['kind'],(string)$session['id']]);out(200,['ok'=>true]); }
    if (preg_match('#^/api/notifications/(\d+)/read$#',$path,$m) && $method==='PATCH') { if(!$session)out(401,['error'=>'Please sign in.']);$q=$db->prepare('UPDATE notifications SET read_at=? WHERE id=? AND recipient_kind=? AND recipient_id=? AND read_at IS NULL');$q->execute([iso_now(),$m[1],$session['kind'],(string)$session['id']]);if(!$q->rowCount())out(404,['error'=>'Notification not found.']);out(200,['ok'=>true]); }

    if ($path === '/api/auth/setup' && $method === 'POST') {
        $active=(int)$db->query("SELECT COUNT(*) FROM admins WHERE password_hash IS NOT NULL AND password_hash<>''")->fetchColumn(); if($active)out(409,['error'=>'Admin setup is already complete. Sign in instead.']);
        $p=input();$email=strtolower(trim((string)($p['email']??'')));$password=(string)($p['password']??'');if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12)out(400,['error'=>'Enter a valid email and a password with at least 12 characters.']);
        $hash=password_hash($password,PASSWORD_DEFAULT);$q=$db->query("SELECT id FROM admins WHERE password_hash IS NULL OR password_hash='' ORDER BY id LIMIT 1");$id=$q->fetchColumn();
        if($id){$q=$db->prepare('UPDATE admins SET email=?,password_hash=? WHERE id=?');$q->execute([$email,$hash,$id]);}else{$q=$db->prepare('INSERT INTO admins(email,password_hash,profile_photo) VALUES(?,?,?)');$q->execute([$email,$hash,'']);$id=(int)$db->lastInsertId();}
        issue_session(['id'=>(int)$id,'email'=>$email,'role'=>'Department Chair','kind'=>'admin']);out(201,['ok'=>true,'email'=>$email]);
    }
    if ($path === '/api/auth/login' && $method === 'POST') {
        $p=input();$email=strtolower(trim((string)($p['email']??'')));$q=$db->prepare('SELECT id,email,password_hash FROM admins WHERE email=?');$q->execute([$email]);$a=$q->fetch();if(!$a||!password_verify((string)($p['password']??''),(string)$a['password_hash']))out(401,['error'=>'Email or password is incorrect.']);issue_session(['id'=>(int)$a['id'],'email'=>$a['email'],'role'=>'Department Chair','kind'=>'admin']);out(200,['ok'=>true]);
    }
    if (in_array($path,['/api/auth/user-login','/api/auth/lab-head-login'],true)&&$method==='POST') {
        $p=input();$email=strtolower(trim((string)($p['email']??'')));$isLab=$path==='/api/auth/lab-head-login';$roles=['Student'=>'Student President','Professor'=>'Professor / Adviser'];$role=$isLab?'Lab Head':($roles[(string)($p['role']??'')]??'');if(!$role)out(400,['error'=>'Choose Student or Professor.']);
        $q=$db->prepare('SELECT id,name,email,password_hash,section,status FROM users WHERE email=? AND role=?');$q->execute([$email,$role]);$a=$q->fetch();if(!$a||($a['status']??'Active')!=='Active'||!password_verify((string)($p['password']??''),(string)$a['password_hash']))out(401,['error'=>'Email or password is incorrect for that destination.']);issue_session(['id'=>(int)$a['id'],'name'=>$a['name'],'email'=>$a['email'],'role'=>$role,'section'=>$a['section'],'kind'=>'user']);out(200,['ok'=>true,'role'=>$role]);
    }
    if ($path === '/api/auth/change-password' && $method === 'POST') {
        if(!$session)out(401,['error'=>'Please sign in to change your password.']);$p=input();$current=(string)($p['currentPassword']??'');$new=(string)($p['newPassword']??'');if(strlen($new)<12)out(400,['error'=>'Choose a new password with at least 12 characters.']);$table=$admin?'admins':'users';$q=$db->prepare("SELECT password_hash FROM {$table} WHERE id=?");$q->execute([$session['id']]);$old=$q->fetchColumn();if(!$old||!password_verify($current,(string)$old))out(401,['error'=>'Current password is incorrect.']);$q=$db->prepare("UPDATE {$table} SET password_hash=? WHERE id=?");$q->execute([password_hash($new,PASSWORD_DEFAULT),$session['id']]);out(200,['ok'=>true]);
    }
    if ($path === '/api/auth/logout' && $method === 'POST') { $_SESSION=[];if(ini_get('session.use_cookies')){$params=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$params['path'],$params['domain'],$params['secure'],$params['httponly']);}session_destroy();out(200,['ok'=>true]); }

    if ($path === '/api/reservations' && $method === 'POST') {
        if(!$user&&!$admin)out(401,['error'=>'A registered account is required.']);if($admin)out(403,['error'=>'The Department Chair reviews reservation requests; only a Lab Head can submit a room coordination request from this page.']);if(($session['role']??'')==='Student President')out(403,['error'=>'Students can view schedules and room availability but cannot request reservations.']);
        $p=input();$room=(string)($p['room']??'');$date=(string)($p['date']??'');$time=(string)($p['time']??'');$purpose=mb_substr((string)($p['purpose']??'Classroom activity'),0,240);$q=$db->prepare('SELECT name,type,status FROM rooms WHERE name=?');$q->execute([$room]);$record=$q->fetch();if(!$record)out(400,['error'=>'Choose a registered classroom.']);if(str_contains(strtolower($record['type']),'public'))out(400,['error'=>'Public rooms use first-come, first-served access.']);if(!valid_date($date)||!$time)out(400,['error'=>'Choose a date and time.']);$section=mb_substr(trim((string)($p['section']??$session['section']??'')),0,80);$conflict=scheduled_class_conflict(['room'=>$room,'date'=>$date,'time'=>$time,'section'=>$section],$user?$session['id']:null);if($conflict)out(409,['error'=>$conflict]);
        $request=['id'=>bin2hex(random_bytes(16)),'requesterId'=>$session['id'],'requesterKind'=>$admin?'admin':'user','room'=>$room,'requester'=>$session['name']??'Department Chair','role'=>$admin?'Department Chair':$session['role'],'section'=>$section,'date'=>$date,'time'=>$time,'purpose'=>$purpose,'status'=>'Pending admin review','step'=>0];$q=$db->prepare('SELECT payload FROM reservations');$q->execute();foreach($q->fetchAll() as $row)if(schedules_overlap($request,json_payload($row['payload']))){$request['scheduleConflict']=true;break;}$q=$db->prepare('INSERT INTO reservations(id,payload) VALUES(?,?)');$q->execute([$request['id'],json_encode($request,JSON_UNESCAPED_UNICODE)]);notify_admins($request['id'],'New reservation request',$request['requester'].' requested '.$room.' for '.$date.' at '.$time.'.');$warnings=[];if(!empty($request['scheduleConflict']))$warnings[]='Another reservation overlaps this room and time.';if($record['status']==='Occupied')$warnings[]='This room is currently marked as occupied.';elseif($record['status']==='Reserved')$warnings[]='This room is currently marked as reserved.';out(201,['request'=>$request,'warnings'=>$warnings]);
    }

    if (preg_match('#^/api/reservations/([^/]+)/(suggestion|suggestion-response|decision|messages)(?:/(\d+))?$#',$path,$m)) {
        $rid=rawurldecode($m[1]);$action=$m[2];$messageId=$m[3]??null;$q=$db->prepare('SELECT payload FROM reservations WHERE id=?');$q->execute([$rid]);$row=$q->fetch();
        if($action==='suggestion'&&$method==='POST'){
            if(!$manager)out(401,['error'=>'A lab head or department chair must suggest a new schedule.']);if(!$row)out(404,['error'=>'Reservation not found.']);$req=json_payload($row['payload']);if(str_contains(strtolower((string)$req['status']),'declined'))out(409,['error'=>'A declined reservation cannot be rescheduled.']);$p=input();$room=(string)($p['room']??'');$date=(string)($p['date']??'');$start=(string)($p['start']??'');$end=(string)($p['end']??'');$q=$db->prepare('SELECT type FROM rooms WHERE name=?');$q->execute([$room]);$roomRow=$q->fetch();$range=time_range($start.'-'.$end);if(!$roomRow||str_contains(strtolower($roomRow['type']),'public'))out(400,['error'=>'Choose a registered restricted room.']);if(!valid_date($date)||!$range||$range[0]>=$range[1])out(400,['error'=>'Choose a valid date and a start time before the end time.']);$proposal=['id'=>'proposal-'.$rid,'room'=>$room,'date'=>$date,'time'=>$start.'–'.$end,'status'=>'Pending requester response'];foreach($db->query('SELECT payload FROM reservations')->fetchAll() as $other)if(schedules_overlap($proposal,json_payload($other['payload']))&&($other['payload']??'')!==$row['payload'])out(409,['error'=>'That room and time already overlap another reservation. Suggest a different option.']);$req['suggestion']=['room'=>$room,'date'=>$date,'time'=>$proposal['time'],'status'=>'pending','createdAt'=>iso_now()];$q=$db->prepare('UPDATE reservations SET payload=? WHERE id=?');$q->execute([json_encode($req,JSON_UNESCAPED_UNICODE),$rid]);$q=$db->prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)');$q->execute([$rid,'admin',(string)$session['id'],'RoomTrack Admin','Schedule proposal: '.$room.' on '.$date.', '.$proposal['time'].'. Please accept or decline in RoomTrack.',$req['suggestion']['createdAt']]);notify_requester($req,'Alternative schedule proposed','Admin suggested '.$room.' on '.$date.' at '.$proposal['time'].'.');out(200,['suggestion'=>$req['suggestion']]);
        }
        if($action==='suggestion-response'&&$method==='POST'){
            if(!$user)out(401,['error'=>'Only the requester can respond to this suggestion.']);if(!$row)out(404,['error'=>'Reservation not found.']);$req=json_payload($row['payload']);$owns=isset($req['requesterId'])?(string)$req['requesterId']===(string)$session['id']:($req['requester']??'')===($session['name']??'');if(!$owns)out(403,['error'=>'You can only respond to your own reservation.']);$p=input();$decision=(string)($p['decision']??'');$s=$req['suggestion']??null;if(!$s||($s['status']??'')!=='pending')out(409,['error'=>'There is no pending schedule suggestion for this reservation.']);if(!in_array($decision,['accept','decline'],true))out(400,['error'=>'Choose accept or decline.']);
            if($decision==='accept'){$oldRoom=$req['room'];$wasApproved=str_contains(strtolower((string)$req['status']),'approved');$proposal=['id'=>'proposal-'.$rid,'room'=>$s['room'],'date'=>$s['date'],'time'=>$s['time'],'status'=>$req['status']];foreach($db->query('SELECT id,payload FROM reservations')->fetchAll() as $other)if((string)$other['id']!==$rid&&schedules_overlap($proposal,json_payload($other['payload'])))out(409,['error'=>'That schedule is no longer available. Ask the administrator for another option.']);$req['room']=$s['room'];$req['date']=$s['date'];$req['time']=$s['time'];$s['status']='accepted';if($wasApproved){$q=$db->prepare("SELECT payload FROM reservations WHERE id<>?");$q->execute([$rid]);$still=false;foreach($q->fetchAll() as $other){$v=json_payload($other['payload']);if(($v['room']??'')===$oldRoom&&str_contains(strtolower((string)($v['status']??'')),'approved')){$still=true;break;}}if($oldRoom!==$req['room']&&!$still){$q=$db->prepare("UPDATE rooms SET status='Available' WHERE name=?");$q->execute([$oldRoom]);}$q=$db->prepare("UPDATE rooms SET status='Reserved' WHERE name=?");$q->execute([$req['room']]);}}
            else $s['status']='declined';$s['respondedAt']=iso_now();$req['suggestion']=$s;$q=$db->prepare('UPDATE reservations SET payload=? WHERE id=?');$q->execute([json_encode($req,JSON_UNESCAPED_UNICODE),$rid]);$note=$decision==='accept'?'Accepted the proposed schedule: '.$s['room'].' on '.$s['date'].', '.$s['time'].'.':'Declined the proposed schedule. Please contact me with another option.';$q=$db->prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)');$q->execute([$rid,'user',(string)$session['id'],$session['name'],$note,$s['respondedAt']]);notify_admins($rid,$decision==='accept'?'Schedule proposal accepted':'Schedule proposal declined',($req['requester']??'Requester').' '.($decision==='accept'?'accepted':'declined').' the proposed schedule for '.$req['room'].'.');out(200,['request'=>$req]);
        }
        if($action==='decision'&&$method==='POST'){
            if(!$admin)out(403,['error'=>'Only the Department Chair can approve or decline reservations.']);if(!$row)out(404,['error'=>'Reservation not found.']);$decision=(string)(input()['decision']??'');if(!in_array($decision,['approve','decline'],true))out(400,['error'=>'Choose approve or decline.']);$req=json_payload($row['payload']);if(!str_contains(strtolower((string)($req['status']??'')),'pending'))out(409,['error'=>'This reservation has already been reviewed.']);$req['status']=$decision==='approve'?'Approved':'Declined';$req['step']=1;$q=$db->prepare('UPDATE reservations SET payload=? WHERE id=?');$q->execute([json_encode($req,JSON_UNESCAPED_UNICODE),$rid]);if($decision==='approve'){$q=$db->prepare("UPDATE rooms SET status='Reserved' WHERE name=?");$q->execute([$req['room']]);}notify_requester($req,$decision==='approve'?'Reservation approved':'Reservation declined','Your request for '.$req['room'].' on '.$req['date'].' at '.$req['time'].' was '.($decision==='approve'?'approved':'declined').'.');out(200,['request'=>$req]);
        }
        if($action==='messages'&&in_array($method,['GET','POST','DELETE'],true)){
            if(!$session)out(401,['error'=>'Please sign in.']);if(!$row)out(404,['error'=>'Reservation not found.']);$req=json_payload($row['payload']);$owns=$user&&(isset($req['requesterId'])?(string)$req['requesterId']===(string)$session['id']:($req['requester']??'')===($session['name']??''));if(!$manager&&!$owns)out(403,['error'=>'You can only view messages for your own reservation.']);
            if($method==='GET'){$q=$db->prepare('SELECT id,sender_kind AS senderKind,sender_id AS senderId,sender_name AS senderName,message,created_at AS createdAt FROM reservation_messages WHERE reservation_id=? ORDER BY id');$q->execute([$rid]);out(200,['messages'=>$q->fetchAll(),'suggestion'=>$req['suggestion']??null]);}
            if($method==='DELETE'&&$messageId===null){if(!$admin)out(403,['error'=>'Only the department chair can clear a conversation.']);$q=$db->prepare('DELETE FROM reservation_messages WHERE reservation_id=?');$q->execute([$rid]);out(200,['ok'=>true]);}
            if($method==='DELETE'){$q=$db->prepare('SELECT sender_kind,sender_id FROM reservation_messages WHERE id=? AND reservation_id=?');$q->execute([$messageId,$rid]);$msg=$q->fetch();if(!$msg)out(404,['error'=>'Message not found.']);if(!$manager&&($msg['sender_kind']!=='user'||$msg['sender_id']!==(string)$session['id']))out(403,['error'=>'You can only delete messages you sent.']);$q=$db->prepare('DELETE FROM reservation_messages WHERE id=?');$q->execute([$messageId]);out(200,['ok'=>true]);}
            $p=input();$message=trim((string)($p['message']??''));if($message===''||mb_strlen($message)>1000)out(400,['error'=>'Write a message up to 1,000 characters.']);$sender=$admin?'Department Chair':($lab?'Lab Head: '.$session['name']:($session['name']??''));$created=iso_now();$q=$db->prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)');$q->execute([$rid,$manager?'admin':'user',(string)$session['id'],$sender,$message,$created]);if($manager)notify_requester($req,'New message from admin',$sender.' sent a message about '.$req['room'].'.');else notify_admins($rid,'New reservation message',$session['name'].' sent a message about '.$req['room'].'.');out(201,['message'=>['id'=>(int)$db->lastInsertId(),'senderKind'=>$manager?'admin':'user','senderName'=>$sender,'message'=>$message,'createdAt'=>$created]]);
        }
    }

    if($path==='/api/state'&&$method==='GET'){if(!$session)out(401,['error'=>'Please sign in.']);out(200,state_data($admin,$session));}
    if($path==='/api/class-sessions'&&$method==='GET'){if(!$session)out(401,['error'=>'Please sign in.']);$today=manila_now()['date'];$q=$db->prepare('SELECT schedule_id AS scheduleId,session_date AS date,ended_time AS endedTime,ended_at AS endedAt FROM class_sessions WHERE session_date=?');$q->execute([$today]);out(200,['items'=>$q->fetchAll()]);}
    if($path==='/api/class-sessions/end'&&$method==='POST'){
        if(!$user||($session['role']??'')!=='Professor / Adviser')out(403,['error'=>'Only the assigned professor can end a class early.']);$p=input();$id=(string)($p['scheduleId']??'');$schedule=null;foreach(records('schedules')as$r)if((string)$r['id']===$id){$schedule=$r;break;}if(!$schedule||($schedule['status']??'')!=='Published'||(string)($schedule['professorId']??'')!==(string)$session['id'])out(404,['error'=>'That published class is not assigned to your account.']);$now=manila_now();$range=time_range((string)($schedule['startTime']??'').'-'.(string)($schedule['endTime']??''));$current=(time_range($now['time'].'-'.$now['time'])??[0])[0];if(($schedule['day']??'')!==day_for($now['date'])||!$range||$current<$range[0]||$current>=$range[1])out(409,['error'=>'A class can only be ended early during its scheduled time today.']);$q=$db->prepare('SELECT 1 FROM class_cancellations WHERE schedule_id=? AND session_date=?');$q->execute([$id,$now['date']]);if($q->fetchColumn())out(409,['error'=>'This class is cancelled today.']);try{$at=iso_now();$q=$db->prepare('INSERT INTO class_sessions(schedule_id,session_date,ended_time,ended_at,ended_by) VALUES(?,?,?,?,?)');$q->execute([$id,$now['date'],$now['time'],$at,$session['name']??$session['email']]);out(201,['item'=>['scheduleId'=>$id,'date'=>$now['date'],'endedTime'=>$now['time'],'endedAt'=>$at]]);}catch(PDOException $e){if(str_starts_with((string)$e->getCode(),'23'))out(409,['error'=>'This class has already been ended for today.']);throw $e;}
    }
    if($path==='/api/class-cancellations'&&$method==='GET'){
        if(!$session)out(401,['error'=>'Please sign in.']);$today=manila_now()['date'];$q=$db->prepare('SELECT schedule_id AS scheduleId,session_date AS date,reason,cancelled_at AS cancelledAt,cancelled_by AS cancelledBy FROM class_cancellations WHERE session_date>=?');$q->execute([$today]);$items=[];foreach($q->fetchAll()as$c){$s=null;foreach(records('schedules')as$r)if((string)$r['id']===(string)$c['scheduleId']){$s=$r;break;}if(!$s)continue;$role=$admin?'Department Chair':$session['role'];$allow=in_array($role,['Department Chair','Lab Head'],true)||($role==='Professor / Adviser'&&(string)$s['professorId']===(string)$session['id'])||($role==='Student President'&&mb_strtolower(trim((string)$s['section']))===mb_strtolower(trim((string)$session['section'])));if($allow)$items[]=$c+['subject'=>$s['subject']??'','section'=>$s['section']??'','room'=>$s['room']??'','startTime'=>$s['startTime']??'','endTime'=>$s['endTime']??''];}out(200,['items'=>$items]);
    }
    if($path==='/api/class-cancellations/cancel'&&$method==='POST'){
        if(!$user||($session['role']??'')!=='Professor / Adviser')out(403,['error'=>'Only the assigned professor can cancel a class.']);$p=input();$id=(string)($p['scheduleId']??'');$s=null;foreach(records('schedules')as$r)if((string)$r['id']===$id){$s=$r;break;}if(!$s||($s['status']??'')!=='Published'||(string)($s['professorId']??'')!==(string)$session['id'])out(404,['error'=>'That published class is not assigned to your account.']);$now=manila_now();$date=(string)($p['date']??$now['date']);$range=time_range((string)($s['startTime']??'').'-'.(string)($s['endTime']??''));if(!valid_date($date)||$date<$now['date']||$date>date('Y-m-d',time()+90*86400)||($s['day']??'')!==day_for($date)||!$range)out(400,['error'=>'Choose an upcoming date that matches this class day, within the next 90 days.']);$current=(time_range($now['time'].'-'.$now['time'])??[0])[0];if($date===$now['date']&&$current>=$range[1])out(409,['error'=>'This class has already ended for today.']);if($date===$now['date']){$q=$db->prepare('SELECT 1 FROM class_sessions WHERE schedule_id=? AND session_date=?');$q->execute([$id,$date]);if($q->fetchColumn())out(409,['error'=>'This class has already ended today.']);}$reason=mb_substr(trim((string)($p['reason']??'')),0,300);$at=iso_now();$by=$session['name']??$session['email'];try{$q=$db->prepare('INSERT INTO class_cancellations(schedule_id,session_date,reason,cancelled_at,cancelled_by) VALUES(?,?,?,?,?)');$q->execute([$id,$date,$reason,$at,$by]);}catch(PDOException $e){if(str_starts_with((string)$e->getCode(),'23'))out(409,['error'=>'This class is already cancelled for that date.']);throw $e;}$message=($s['subject']??'Class').' for '.($s['section']??'').' in '.($s['room']??'').', '.($s['startTime']??'').'–'.($s['endTime']??'').' is cancelled on '.$date.'.'.($reason?' Reason: '.$reason:'');$q=$db->prepare("SELECT id FROM users WHERE role='Student President' AND LOWER(TRIM(section))=LOWER(TRIM(?))");$q->execute([(string)($s['section']??'')]);foreach($q->fetchAll()as$u)notify('user',$u['id'],null,'Class cancelled today',$message);notify_admins(null,'Class cancelled today',$by.' cancelled '.$message);out(201,['item'=>['scheduleId'=>$id,'date'=>$date,'reason'=>$reason,'cancelledAt'=>$at,'cancelledBy'=>$by]]);
    }
    if($path==='/api/availability'&&$method==='GET'){
        if(!$session)out(401,['error'=>'Please sign in.']);$today=manila_now()['date'];$classes=[];foreach(records('schedules')as$s)if(($s['status']??'')==='Published')$classes[]=['id'=>$s['id'],'room'=>$s['room'],'day'=>$s['day'],'startTime'=>$s['startTime'],'endTime'=>$s['endTime']];$q=$db->prepare('SELECT schedule_id AS scheduleId,session_date AS date,ended_time AS endedTime FROM class_sessions WHERE session_date=?');$q->execute([$today]);$ended=$q->fetchAll();$q=$db->prepare('SELECT schedule_id AS scheduleId,session_date AS date FROM class_cancellations WHERE session_date>=?');$q->execute([$today]);$cancelled=$q->fetchAll();$reservations=[];foreach($db->query('SELECT payload FROM reservations')->fetchAll()as$r){$v=json_payload($r['payload']);if(!preg_match('/declined|cancelled/i',(string)($v['status']??'')))$reservations[]=['room'=>$v['room']??'','date'=>$v['date']??'','time'=>$v['time']??''];}out(200,['classes'=>$classes,'endedSessions'=>$ended,'cancelledClasses'=>$cancelled,'reservations'=>$reservations]);
    }
    if($path==='/api/state'&&$method==='PUT'){
        if(!$manager)out(401,['error'=>'A lab head or department chair sign-in is required.']);replace_state(input(),$admin,$admin||$lab);out(200,['ok'=>true]);
    }
    if($path==='/api/users'&&$method==='POST'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);
        $p=input();$name=trim((string)($p['name']??''));$role=(string)($p['role']??'');$role=['Student'=>'Student President','Professor'=>'Professor / Adviser'][$role]??$role;$email=strtolower(trim((string)($p['email']??'')));$password=(string)($p['password']??'');$section=mb_substr(trim((string)($p['section']??'')),0,80);
        if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($role,['Student President','Professor / Adviser','Lab Head'],true)||strlen($password)<12)out(400,['error'=>'Enter a name, email, valid role, and password of at least 12 characters.']);
        $q=$db->prepare('SELECT email,name FROM users WHERE lower(email)=? OR lower(name)=? LIMIT 1');$q->execute([$email,mb_strtolower($name)]);$existing=$q->fetch();if($existing){if(mb_strtolower((string)$existing['email'])===$email)out(409,['error'=>'That email is already registered.']);out(409,['error'=>'A user with that name already exists.']);}
        $q=$db->prepare('INSERT INTO users(name,role,email,password_hash,status,section,profile_photo) VALUES(?,?,?,?,?,?,?)');$q->execute([mb_substr($name,0,120),$role,$email,password_hash($password,PASSWORD_DEFAULT),'Active',$section,'']);out(201,['id'=>(int)$db->lastInsertId()]);
    }
    if(preg_match('#^/api/users/(\d+)/status$#',$path,$m)&&$method==='PATCH'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);$active=(bool)(input()['active']??false);if((int)$m[1]===(int)($session['id']??0))out(400,['error'=>'You cannot deactivate the signed-in account.']);$q=$db->prepare('UPDATE users SET status=? WHERE id=?');$q->execute([$active?'Active':'Inactive',$m[1]]);if(!$q->rowCount()){$q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$m[1]]);if(!$q->fetchColumn())out(404,['error'=>'User not found.']);}out(200,['ok'=>true,'status'=>$active?'Active':'Inactive']);
    }
    if(preg_match('#^/api/users/(\d+)/credentials$#',$path,$m)&&$method==='PATCH'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);$p=input();$email=strtolower(trim((string)($p['email']??'')));$password=(string)($p['password']??'');if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12)out(400,['error'=>'Enter a valid email and password of at least 12 characters.']);$q=$db->prepare('UPDATE users SET email=?,password_hash=? WHERE id=?');$q->execute([$email,password_hash($password,PASSWORD_DEFAULT),$m[1]]);$q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$m[1]]);if(!$q->fetchColumn())out(404,['error'=>'User not found.']);out(200,['ok'=>true]);
    }
    if(preg_match('#^/api/users/(\d+)/section$#',$path,$m)&&$method==='PATCH'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);$section=mb_substr(trim((string)(input()['section']??'')),0,80);$q=$db->prepare('UPDATE users SET section=? WHERE id=?');$q->execute([$section,$m[1]]);$q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$m[1]]);if(!$q->fetchColumn())out(404,['error'=>'User not found.']);out(200,['ok'=>true,'section'=>$section]);
    }
    if(preg_match('#^/api/users/(\d+)$#',$path,$m)&&$method==='PATCH'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);$p=input();$name=mb_substr(trim((string)($p['name']??'')),0,120);$email=strtolower(trim((string)($p['email']??'')));$section=mb_substr(trim((string)($p['section']??'')),0,80);if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL))out(400,['error'=>'Enter a name and valid email.']);$q=$db->prepare('UPDATE users SET name=?,email=?,section=? WHERE id=?');$q->execute([$name,$email,$section,$m[1]]);if(!$q->rowCount()){$q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$m[1]]);if(!$q->fetchColumn())out(404,['error'=>'User not found.']);}out(200,['ok'=>true]);
    }
    if(preg_match('#^/api/users/(\d+)$#',$path,$m)&&$method==='DELETE'){
        if(!$admin)out(401,['error'=>'Administrator sign-in required.']);$q=$db->prepare('SELECT status FROM users WHERE id=?');$q->execute([$m[1]]);$accountStatus=$q->fetchColumn();if($accountStatus===false)out(404,['error'=>'User not found.']);if(strtolower((string)$accountStatus)!=='inactive')out(409,['error'=>'Deactivate this account before deleting it.']);$q=$db->prepare('DELETE FROM users WHERE id=?');$q->execute([$m[1]]);out(200,['ok'=>true]);
    }
    if($path==='/api/terms'&&$method==='GET'){
        if(!$session)out(401,['error'=>'Please sign in.']);
        $names=[];foreach(records('schedules') as $schedule){$name=trim((string)($schedule['term']??''));if($name!==''&&!in_array($name,$names,true))$names[]=$name;}$names=array_reverse($names);
        if(!$names)$names=['Current term'];$last=count($names)-1;$items=[];foreach($names as $i=>$name)$items[]=['id'=>$name,'name'=>$name,'active'=>$i===$last];out(200,['terms'=>$items]);
    }

    if($path==='/api/schedule-history'&&$method==='GET'){
        if(!$admin)out(403,['error'=>'Department Chair access is required.']);$items=array_map(static function($r){$r['payload']=json_payload($r['payload']);return $r;},$db->query('SELECT schedule_id AS scheduleId,payload,changed_by AS changedBy,changed_at AS changedAt,action FROM schedule_versions ORDER BY id DESC LIMIT 200')->fetchAll());out(200,['items'=>$items]);
    }

    if(preg_match('#^/api/modules/([a-z-]+)(?:/([^/]+))?$#',$path,$m)){
        if(!$session)out(401,['error'=>'Please sign in.']);$resource=$m[1];$rawId=isset($m[2])?rawurldecode($m[2]):null;$configs=module_config();if(!isset($configs[$resource]))out(404,['error'=>'Module not found.']);$cfg=$configs[$resource];$role=$admin?'Department Chair':($session['role']??'');
        if($method==='GET'){
            if(!in_array($role,$cfg['read'],true))out(403,['error'=>'Your account cannot view this module.']);$items=records($resource);
            if($resource==='schedules'){if($role==='Student President')$items=array_values(array_filter($items,fn($i)=>($i['status']??'')==='Published'&&mb_strtolower(trim((string)($i['section']??'')))===mb_strtolower(trim((string)($session['section']??'')))));if($role==='Professor / Adviser')$items=array_values(array_filter($items,fn($i)=>($i['status']??'')==='Published'&&(string)($i['professorId']??'')===(string)$session['id']));if($role==='Lab Head')$items=array_values(array_filter($items,fn($i)=>($i['status']??'')==='Published'));}
            if($resource==='issues'&&!in_array($role,['Lab Head','Department Chair'],true))$items=array_values(array_filter($items,fn($i)=>(string)($i['reportedById']??'')===(string)$session['id']));if($resource==='schedule-changes'&&$role==='Professor / Adviser')$items=array_values(array_filter($items,fn($i)=>(string)($i['requestedById']??'')===(string)$session['id']));
            if($rawId){foreach($items as$item)if((string)$item['id']===$rawId)out(200,$item);out(404,['error'=>'Record not found.']);}out(200,['items'=>$items]);
        }
        if($method==='POST'){
            if(!in_array($role,$cfg['write'],true))out(403,['error'=>'Your account cannot add records here.']);$in=input();$id=bin2hex(random_bytes(16));$now=iso_now();$item=$in+['id'=>$id,'createdAt'=>$now];$item['id']=$id;$item['createdAt']=$now;
            if(in_array($resource,['subjects','sections'],true)){$item['name']=mb_substr(trim((string)($item['name']??'')),0,120);if($item['name']==='')out(400,['error'=>'Enter a name.']);foreach(records($resource)as$r)if(mb_strtolower(trim((string)$r['name']))===mb_strtolower($item['name']))out(409,['error'=>'That name is already in the list.']);}
            if($resource==='schedules'){$conflict=schedule_conflict($item);if($conflict)out(409,['error'=>$conflict]);$item['status']=($item['status']??'')==='Published'?'Published':'Draft';schedule_version($item,'created',$session);if($item['status']==='Published')notify_schedule_audience($item,'Class schedule published',($item['subject']??'Class').' for '.($item['section']??'').' is scheduled in '.($item['room']??'').' on '.($item['day']??'').', '.($item['startTime']??'').'–'.($item['endTime']??'').'.');}
            if($resource==='equipment-loans'){$stock=null;foreach(records('equipment')as$entry)if((string)$entry['id']===(string)($item['equipmentId']??'')){$stock=$entry;break;}if(!$stock)out(404,['error'=>'Equipment item not found.']);$quantity=max(1,(int)($item['quantity']??1));$available=(int)($stock['availableQuantity']??$stock['quantity']??0);if($available<$quantity)out(409,['error'=>'There are not enough available units for this loan.']);$stock['availableQuantity']=$available-$quantity;$q=$db->prepare('UPDATE module_records SET payload=? WHERE resource=? AND id=?');$q->execute([json_encode($stock,JSON_UNESCAPED_UNICODE),'equipment',(string)$stock['id']]);$item['quantity']=$quantity;$item['status']='Borrowed';$item['borrowedAt']=$now;}
            if($resource==='workstation-usage'){$station=null;foreach(records('workstations')as$entry)if((string)$entry['id']===(string)($item['workstationId']??'')){$station=$entry;break;}if(!$station)out(404,['error'=>'Workstation not found.']);$station['lastUsedBy']=$item['user']??'';$station['lastUsedAt']=$now;$item['usedAt']=$now;$q=$db->prepare('UPDATE module_records SET payload=? WHERE resource=? AND id=?');$q->execute([json_encode($station,JSON_UNESCAPED_UNICODE),'workstations',(string)$station['id']]);}
            if($resource==='issues'){$item['reportedById']=$session['id'];$item['reportedBy']=$session['name']??$session['email']??'';$item['status']='Open';$item['description']=mb_substr((string)($item['description']??''),0,1000);notify_admins(null,'Classroom issue reported',$item['reportedBy'].' reported an issue in '.($item['room']??'a classroom').'.');}
            if($resource==='schedule-changes'){$item['requestedById']=$session['id'];$item['requestedBy']=$session['name']??'';$item['status']='Pending review';$item['description']=mb_substr((string)($item['description']??''),0,1000);notify_admins(null,'Schedule change requested',$item['requestedBy'].' requested a class schedule change for '.($item['subject']??'a class').'.');}
            if($resource==='announcements'){$item['title']=mb_substr((string)($item['title']??''),0,120);$item['message']=mb_substr((string)($item['message']??''),0,1000);foreach($db->query('SELECT id FROM users')->fetchAll()as$u)notify('user',$u['id'],null,$item['title'],$item['message']);}
            $q=$db->prepare('INSERT INTO module_records(resource,id,payload) VALUES(?,?,?)');$q->execute([$resource,$id,json_encode($item,JSON_UNESCAPED_UNICODE)]);out(201,['item'=>$item]);
        }
        if($method==='PATCH'&&$rawId){$q=$db->prepare('SELECT payload FROM module_records WHERE resource=? AND id=?');$q->execute([$resource,$rawId]);$existingRow=$q->fetch();if(!$existingRow)out(404,['error'=>'Record not found.']);$existing=['id'=>$rawId]+json_payload($existingRow['payload']);$in=input();$canManage=in_array($role,$cfg['manage']??$cfg['write'],true);if(!$canManage)out(403,['error'=>'Your account cannot edit this record.']);$updated=array_merge($existing,$in,['id'=>$rawId,'updatedAt'=>iso_now()]);
            if($resource==='equipment-loans'&&($existing['status']??'')!=='Returned'&&($in['status']??'')==='Returned'){$stock=null;foreach(records('equipment')as$entry)if((string)$entry['id']===(string)($existing['equipmentId']??'')){$stock=$entry;break;}if(!$stock)out(404,['error'=>'Equipment inventory item not found.']);$stock['availableQuantity']=min((int)($stock['quantity']??0),(int)($stock['availableQuantity']??0)+(int)($existing['quantity']??1));$q=$db->prepare('UPDATE module_records SET payload=? WHERE resource=? AND id=?');$q->execute([json_encode($stock,JSON_UNESCAPED_UNICODE),'equipment',(string)$stock['id']]);$updated['status']='Returned';$updated['conditionReturned']=(string)($in['conditionReturned']??'Good');$updated['returnNotes']=(string)($in['returnNotes']??'');$updated['returnedAt']=iso_now();}
            if($resource==='schedules'){$conflict=schedule_conflict($updated,$rawId);if($conflict)out(409,['error'=>$conflict]);if(($in['status']??'')==='Published'&&($existing['status']??'')!=='Published')notify_schedule_audience($updated,'Class schedule published',($updated['subject']??'Class').' for '.($updated['section']??'').' is scheduled in '.($updated['room']??'').' on '.($updated['day']??'').', '.($updated['startTime']??'').'–'.($updated['endTime']??'').'.');schedule_version($updated,($in['status']??'')==='Published'?'published':'updated',$session);}
            if($resource==='issues'&&$canManage){$updated['status']=mb_substr((string)($in['status']??$existing['status']??'Open'),0,40);$updated['resolution']=mb_substr((string)($in['resolution']??$existing['resolution']??''),0,1000);notify('user',$existing['reportedById']??0,null,'Classroom issue updated','Your report for '.($existing['room']??'a classroom').' is now '.$updated['status'].'.');}
            if($resource==='schedule-changes'&&$canManage){$updated['status']=mb_substr((string)($in['status']??$existing['status']??''),0,40);$updated['response']=mb_substr((string)($in['response']??''),0,500);notify('user',$existing['requestedById']??0,null,'Schedule change request updated','Your request for '.($existing['subject']??'a class').' is '.$updated['status'].'.');}
            $q=$db->prepare('UPDATE module_records SET payload=? WHERE resource=? AND id=?');$q->execute([json_encode($updated,JSON_UNESCAPED_UNICODE),$resource,$rawId]);out(200,['item'=>$updated]);
        }
        if($method==='DELETE'&&$rawId&&in_array($role,$cfg['delete']??[],true)){$q=$db->prepare('DELETE FROM module_records WHERE resource=? AND id=?');$q->execute([$resource,$rawId]);if(!$q->rowCount())out(404,['error'=>'Record not found.']);out(200,['ok'=>true]);}
        out(405,['error'=>'Method not allowed.']);
    }
    if(str_starts_with($path,'/api/'))out(404,['error'=>'API route not found.']);
    out(404,['error'=>'Not found.']);
} catch (Throwable $e) {
    if($e instanceof PDOException && str_starts_with((string)$e->getCode(),'23')) out(409,['error'=>'That email or record already exists.']);
    error_log('RoomTrack PHP API: '.$e->getMessage());
    out(500,['error'=>'RoomTrack could not complete the request. Check the PHP and MySQL setup.']);
}
