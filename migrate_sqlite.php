<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
$sourceFile = __DIR__ . '/data/roomtrack.sqlite';
if (!is_file($sourceFile)) { fwrite(STDERR, "SQLite database not found: {$sourceFile}\n"); exit(1); }
fwrite(STDOUT, "This copies RoomTrack records from SQLite into the MySQL database.\n");
fwrite(STDOUT, "Existing account passwords will be cleared and need to be set again.\n");
fwrite(STDOUT, "Type MIGRATE to continue: ");
if (trim((string)fgets(STDIN)) !== 'MIGRATE') { fwrite(STDOUT, "Migration cancelled.\n"); exit(0); }

$sqlite = new PDO('sqlite:' . $sourceFile, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$mysql = roomtrack_db();
$tables = [
    'schedules'=>'schedules','subjects'=>'subjects','sections'=>'sections','academic_calendar'=>'calendar',
    'maintenance_issues'=>'issues','equipment'=>'equipment','room_keys'=>'keys','key_transactions'=>'key-transactions',
    'announcements'=>'announcements','schedule_changes'=>'schedule-changes'
];
$mysql->beginTransaction();
try {
    foreach ($sqlite->query('SELECT * FROM users ORDER BY id') as $u) {
        $q=$mysql->prepare('INSERT IGNORE INTO users(id,name,role,status,email,password_hash,section,profile_photo) VALUES(?,?,?,?,?,?,?,?)');
        $q->execute([$u['id'],$u['name'],$u['role'],$u['status']??'Active',$u['email']??null,null,$u['section']??'',$u['profile_photo']??'']);
    }
    foreach ($sqlite->query('SELECT * FROM admins ORDER BY id') as $a) {
        $q=$mysql->prepare('INSERT IGNORE INTO admins(id,email,password_hash,profile_photo) VALUES(?,?,NULL,?)');
        $q->execute([$a['id'],$a['email'],$a['profile_photo']??'']);
    }
    foreach ($sqlite->query('SELECT * FROM rooms ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO rooms(id,name,type,capacity,status,floor,facilities,equipment) VALUES(?,?,?,?,?,?,?,?)');
        $q->execute([$r['id'],$r['name'],$r['type'],$r['capacity'],$r['status'],$r['floor'],$r['facilities']??'',$r['equipment']??'']);
    }
    foreach ($sqlite->query('SELECT id,payload FROM reservations ORDER BY rowid') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO reservations(id,payload) VALUES(?,?)');$q->execute([(string)$r['id'],$r['payload']]);
    }
    foreach ($tables as $table=>$resource) {
        foreach ($sqlite->query("SELECT id,payload FROM `{$table}` ORDER BY rowid") as $r) {
            $q=$mysql->prepare('INSERT IGNORE INTO module_records(resource,id,payload) VALUES(?,?,?)');$q->execute([$resource,(string)$r['id'],$r['payload']]);
        }
    }
    foreach ($sqlite->query('SELECT * FROM class_sessions ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO class_sessions(id,schedule_id,session_date,ended_time,ended_at,ended_by) VALUES(?,?,?,?,?,?)');$q->execute([$r['id'],$r['schedule_id'],$r['session_date'],$r['ended_time'],$r['ended_at'],$r['ended_by']]);
    }
    foreach ($sqlite->query('SELECT * FROM class_cancellations ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO class_cancellations(id,schedule_id,session_date,reason,cancelled_at,cancelled_by) VALUES(?,?,?,?,?,?)');$q->execute([$r['id'],$r['schedule_id'],$r['session_date'],$r['reason'],$r['cancelled_at'],$r['cancelled_by']]);
    }
    foreach ($sqlite->query('SELECT * FROM schedule_versions ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO schedule_versions(id,schedule_id,payload,changed_by,changed_at,action) VALUES(?,?,?,?,?,?)');$q->execute([$r['id'],$r['schedule_id'],$r['payload'],$r['changed_by'],$r['changed_at'],$r['action']]);
    }
    foreach ($sqlite->query('SELECT * FROM reservation_messages ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO reservation_messages(id,reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?,?)');$q->execute([$r['id'],$r['reservation_id'],$r['sender_kind'],$r['sender_id'],$r['sender_name'],$r['message'],$r['created_at']]);
    }
    foreach ($sqlite->query('SELECT * FROM notifications ORDER BY id') as $r) {
        $q=$mysql->prepare('INSERT IGNORE INTO notifications(id,recipient_kind,recipient_id,reservation_id,title,message,created_at,read_at) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$r['id'],$r['recipient_kind'],$r['recipient_id'],$r['reservation_id'],$r['title'],$r['message'],$r['created_at'],$r['read_at']]);
    }
    $mysql->commit();
    fwrite(STDOUT, "Migration complete. RoomTrack records were copied into MySQL.\n");
    fwrite(STDOUT, "Use the login page to create a new Department Chair password, then set new passwords for users under Users & accounts.\n");
} catch (Throwable $e) {
    if ($mysql->inTransaction()) $mysql->rollBack();
    fwrite(STDERR, "Migration stopped: {$e->getMessage()}\n");
    exit(1);
}
