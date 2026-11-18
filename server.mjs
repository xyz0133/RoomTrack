import { createServer } from 'node:http';
import { readFileSync, existsSync, mkdirSync } from 'node:fs';
import { resolve, extname, basename } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { randomBytes, randomUUID, scryptSync, timingSafeEqual } from 'node:crypto';
const root = process.cwd(), dataDir = resolve(root, 'data');
if (!existsSync(dataDir))
    mkdirSync(dataDir, {
        recursive: true
    });
const db = new DatabaseSync(resolve(dataDir, 'roomtrack.sqlite'));
db.exec(`PRAGMA journal_mode=WAL;
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,name TEXT NOT NULL,role TEXT NOT NULL,card_uid TEXT UNIQUE,status TEXT NOT NULL DEFAULT 'Active');
CREATE TABLE IF NOT EXISTS rooms(id INTEGER PRIMARY KEY,name TEXT NOT NULL UNIQUE,type TEXT NOT NULL,capacity INTEGER NOT NULL,status TEXT NOT NULL,floor TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS reservations(id TEXT PRIMARY KEY,payload TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS reservation_messages(id INTEGER PRIMARY KEY,reservation_id TEXT NOT NULL,sender_kind TEXT NOT NULL,sender_id TEXT NOT NULL,sender_name TEXT NOT NULL,message TEXT NOT NULL,created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS notifications(id INTEGER PRIMARY KEY,recipient_kind TEXT NOT NULL,recipient_id TEXT NOT NULL,reservation_id TEXT,title TEXT NOT NULL,message TEXT NOT NULL,created_at TEXT NOT NULL,read_at TEXT);
CREATE TABLE IF NOT EXISTS access_logs(id INTEGER PRIMARY KEY,payload TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS admins(id INTEGER PRIMARY KEY,email TEXT NOT NULL UNIQUE,password_hash TEXT NOT NULL);`);
db.exec('CREATE INDEX IF NOT EXISTS notifications_recipient_unread ON notifications(recipient_kind,recipient_id,read_at,id)');
const userCols = new Set(db.prepare('PRAGMA table_info(users)').all().map(x => x.name));
if (!userCols.has('email'))
    db.exec('ALTER TABLE users ADD COLUMN email TEXT');
if (!userCols.has('password_hash'))
    db.exec('ALTER TABLE users ADD COLUMN password_hash TEXT');
if (!userCols.has('section'))
    db.exec("ALTER TABLE users ADD COLUMN section TEXT NOT NULL DEFAULT ''");
db.exec('CREATE UNIQUE INDEX IF NOT EXISTS users_email_unique ON users(email) WHERE email IS NOT NULL');
if (!db.prepare('SELECT COUNT(*) AS n FROM users').get().n) {
    const add = db.prepare('INSERT INTO users(name,role,card_uid,status) VALUES(?,?,?,?)');
    for (const u of [['Mika Santos', 'Student President', 'UID-1842', 'Active'], ['Janelle Cruz', 'Student President', 'UID-2091', 'Active'], ['Prof. Carlo Reyes', 'Professor / Adviser', 'UID-7730', 'Active'], ['Prof. Ana Villanueva', 'Professor / Adviser', null, 'Pending card']])
        add.run(...u);
}
if (!db.prepare('SELECT COUNT(*) AS n FROM rooms').get().n) {
    const add = db.prepare('INSERT INTO rooms(name,type,capacity,status,floor) VALUES(?,?,?,?,?)');
    for (const r of [['ITECH 301', 'Public room', 40, 'Available', '3rd Floor'], ['ITECH 302', 'Public room', 36, 'Occupied', '3rd Floor'], ['Computer Lab 1', 'Restricted lab', 30, 'Reserved', '4th Floor'], ['Computer Lab 2', 'Restricted lab', 28, 'Available', '4th Floor'], ['Multimedia Room', 'Restricted room', 24, 'Available', '2nd Floor'], ['ITECH 204', 'Public room', 42, 'Available', '2nd Floor']])
        add.run(...r);
}
const sessions = new Map(), json = (res, status, value) => {
    res.writeHead(status, {
        'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store'
    });
    res.end(JSON.stringify(value));
};
async function body(req) {
    let raw = '';
    for await (const c of req)
        raw += c;
    return raw ? JSON.parse(raw) : {};
}
function notify(recipientKind, recipientId, reservationId, title, message) {
    db.prepare('INSERT INTO notifications(recipient_kind,recipient_id,reservation_id,title,message,created_at) VALUES(?,?,?,?,?,?)').run(recipientKind, String(recipientId), reservationId == null ? null : String(reservationId), String(title).slice(0, 120), String(message).slice(0, 500), new Date().toISOString());
}
function notifyAdmins(reservationId, title, message) {
    for (const admin of db.prepare('SELECT id FROM admins').all())
        notify('admin', admin.id, reservationId, title, message);
}
function requesterAccountId(request) {
    if (request.requesterId != null)
        return Number(request.requesterId);
    return db.prepare('SELECT id FROM users WHERE name=?').get(request.requester)?.id ?? null;
}
function notifyRequester(request, title, message) {
    const id = requesterAccountId(request);
    if (id != null)
        notify('user', id, request.id, title, message);
}
function sessionFor(req) {
    const c = (req.headers.cookie || '').split(';').map(x => x.trim()).find(x => x.startsWith('roomtrack_sid='));
    const token = c?.slice(14), s = token && sessions.get(token);
    if (!s || s.expires < Date.now()) {
        if (token)
            sessions.delete(token);
        return null;
    }
    if (s.kind === 'user' && !db.prepare('SELECT 1 FROM users WHERE id=?').get(s.id)) {
        sessions.delete(token);
        return null;
    }
    return s;
}
function issueSession(res, identity) {
    const token = randomBytes(32).toString('hex');
    sessions.set(token, {
        ...identity, expires: Date.now() + 8 * 60 * 60 * 1000
    });
    res.setHeader('Set-Cookie', `roomtrack_sid=${token}; HttpOnly; SameSite=Strict; Path=/; Max-Age=28800`);
}
function hashPassword(password) {
    const salt = randomBytes(16).toString('hex');
    return `${salt}:${scryptSync(password, salt, 64).toString('hex')}`;
}
function verifyPassword(password, stored) {
    if (!stored)
        return false;
    const [salt, expected] = stored.split(':');
    const actual = scryptSync(password, salt, 64), known = Buffer.from(expected, 'hex');
    return actual.length === known.length && timingSafeEqual(actual, known);
}
function timeRange(value) {
    const matches = [...String(value || '').matchAll(/(\d{1,2}):(\d{2})/g)].map(m => Number(m[1]) * 60 + Number(m[2]));
    return matches.length >= 2 ? [matches[0], matches[1]] : null;
}
function validDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(value || '')))
        return false;
    const parsed = new Date(`${value}T00:00:00.000Z`);
    return !Number.isNaN(parsed.valueOf()) && parsed.toISOString().slice(0, 10) === value;
}
function schedulesOverlap(a, b) {
    if (a.id === b.id || a.room !== b.room || a.date !== b.date || String(a.status || '').toLowerCase().includes('declined') || String(b.status || '').toLowerCase().includes('declined'))
        return false;
    const first = timeRange(a.time), second = timeRange(b.time);
    return first && second ? first[0] < second[1] && second[0] < first[1] : a.time === b.time;
}
function state(isAdmin = false, session = null) {
    const allRequests = db.prepare('SELECT payload FROM reservations ORDER BY rowid').all().map(r => JSON.parse(r.payload));
    const requests = allRequests.filter(r => isAdmin || (r.requesterId != null ? Number(r.requesterId) === Number(session?.id) : r.requester === session?.name)).map(r => {
        const latestMessage = db.prepare('SELECT sender_kind FROM reservation_messages WHERE reservation_id=? ORDER BY id DESC LIMIT 1').get(String(r.id));
        return {
            ...r,
            scheduleConflict: allRequests.some(other => schedulesOverlap(r, other)),
            lastMessageBy: latestMessage?.sender_kind || null
        };
    });
    const logs = isAdmin ? db.prepare('SELECT payload FROM access_logs ORDER BY id DESC').all().map(r => {
        const log = JSON.parse(r.payload);
        const user = log.cardUid ? db.prepare('SELECT section FROM users WHERE card_uid=?').get(log.cardUid) : db.prepare('SELECT section FROM users WHERE name=?').get(log.person);
        return { ...log, section: log.section || user?.section || '' };
    }) : [];
    return {
        people: db.prepare(isAdmin ? `SELECT id,name,role,email,section,COALESCE(card_uid,'Not assigned') AS card,status,(password_hash IS NOT NULL) AS loginReady FROM users ORDER BY id` : 'SELECT id FROM users ORDER BY id').all(), rooms: db.prepare('SELECT id,name AS room,type,capacity,status,floor FROM rooms ORDER BY id').all().map(r => ({
            id: r.room, dbId: r.id, type: r.type, capacity: r.capacity, status: r.status, floor: r.floor
        })), requests, logs
    };
}
function replaceState(data, isAdmin) {
    db.exec('BEGIN IMMEDIATE');
    try {
        if (isAdmin && Array.isArray(data.people)) {
            const find = db.prepare('SELECT id FROM users WHERE id=?'), upd = db.prepare('UPDATE users SET name=?,role=?,card_uid=?,status=?,email=COALESCE(?,email),password_hash=COALESCE(?,password_hash),section=? WHERE id=?'), ins = db.prepare('INSERT INTO users(name,role,card_uid,status,email,password_hash,section) VALUES(?,?,?,?,?,?,?)');
            for (const [i, p] of data.people.entries()) {
                const id = Number(p.id) || 0, name = String(p.name || '').slice(0, 120), role = String(p.role || 'Student President'), card = p.card && p.card !== 'Not assigned' ? String(p.card).slice(0, 80) : null, status = p.status === 'Pending card' ? 'Pending card' : 'Active', email = p.email ? String(p.email).trim().toLowerCase() : null, password = p.password ? hashPassword(String(p.password)) : null, section = String(p.section || '').trim().slice(0, 80);
                if (id && find.get(id))
                    upd.run(name, role, card, status, email, password, section, id);
                else
                    ins.run(name, role, card, status, email, password, section);
            }
        }
        if (isAdmin && Array.isArray(data.rooms)) {
            db.exec('DELETE FROM rooms');
            const add = db.prepare('INSERT INTO rooms(id,name,type,capacity,status,floor) VALUES(?,?,?,?,?,?)');
            for (const [i, r] of data.rooms.entries())
                add.run(Number(r.dbId || r.id) || i + 1, String(r.id || r.room || '').slice(0, 80), String(r.type || 'Public room').slice(0, 50), Math.max(1, Number(r.capacity) || 1), ['Available', 'Occupied', 'Reserved'].includes(r.status) ? r.status : 'Available', String(r.floor || '').slice(0, 80));
        }
        if (Array.isArray(data.requests)) {
            const add = db.prepare('INSERT OR IGNORE INTO reservations(id,payload) VALUES(?,?)');
            for (const [i, r] of data.requests.entries())
                add.run(String(r.id ?? i), JSON.stringify(r));
        }
        if (Array.isArray(data.logs)) {
            db.exec('DELETE FROM access_logs');
            const add = db.prepare('INSERT INTO access_logs(payload) VALUES(?)');
            for (const r of data.logs)
                add.run(JSON.stringify(r));
        }
        db.exec('COMMIT');
    }
    catch (e) {
        db.exec('ROLLBACK');
        throw e;
    }
}
const mime = {
    '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8'
};
const server = createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost'), session = sessionFor(req), isAdmin = session?.kind === 'admin', isUser = session?.kind === 'user';
    try {
        if (url.pathname === '/api/auth/status' && req.method === 'GET')
            return json(res, 200, {
                setupRequired: !db.prepare('SELECT 1 FROM admins LIMIT 1').get(), authenticated: Boolean(session), isAdmin: Boolean(isAdmin), email: session?.email || null, name: session?.name || null, role: session?.role || null, section: session?.section || ''
            });
        if (url.pathname === '/api/notifications' && req.method === 'GET') {
            if (!session)
                return json(res, 401, { error: 'Please sign in.' });
            const notifications = db.prepare('SELECT id,reservation_id AS reservationId,title,message,created_at AS createdAt,read_at AS readAt FROM notifications WHERE recipient_kind=? AND recipient_id=? ORDER BY id DESC LIMIT 50').all(session.kind, String(session.id));
            const unreadCount = db.prepare('SELECT COUNT(*) AS count FROM notifications WHERE recipient_kind=? AND recipient_id=? AND read_at IS NULL').get(session.kind, String(session.id)).count;
            return json(res, 200, { notifications, unreadCount });
        }
        if (url.pathname === '/api/notifications/read-all' && req.method === 'POST') {
            if (!session)
                return json(res, 401, { error: 'Please sign in.' });
            db.prepare('UPDATE notifications SET read_at=? WHERE recipient_kind=? AND recipient_id=? AND read_at IS NULL').run(new Date().toISOString(), session.kind, String(session.id));
            return json(res, 200, { ok: true });
        }
        const notificationReadRoute = url.pathname.match(/^\/api\/notifications\/(\d+)\/read$/);
        if (notificationReadRoute && req.method === 'PATCH') {
            if (!session)
                return json(res, 401, { error: 'Please sign in.' });
            const result = db.prepare('UPDATE notifications SET read_at=? WHERE id=? AND recipient_kind=? AND recipient_id=? AND read_at IS NULL').run(new Date().toISOString(), Number(notificationReadRoute[1]), session.kind, String(session.id));
            if (!result.changes)
                return json(res, 404, { error: 'Notification not found.' });
            return json(res, 200, { ok: true });
        }
        if (url.pathname === '/api/auth/setup' && req.method === 'POST') {
            if (db.prepare('SELECT 1 FROM admins LIMIT 1').get())
                return json(res, 409, {
                    error: 'Admin setup is already complete. Sign in instead.'
                });
            const p = await body(req), email = String(p.email || '').trim().toLowerCase(), password = String(p.password || '');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || password.length < 12)
                return json(res, 400, {
                    error: 'Enter a valid email and a password with at least 12 characters.'
                });
            const result = db.prepare('INSERT INTO admins(email,password_hash) VALUES(?,?)').run(email, hashPassword(password)), identity = {
                id: Number(result.lastInsertRowid), email, role: 'Administrator', kind: 'admin'
            };
            issueSession(res, identity);
            return json(res, 201, {
                ok: true, email
            });
        }
        if (url.pathname === '/api/auth/login' && req.method === 'POST') {
            const p = await body(req), email = String(p.email || '').trim().toLowerCase(), account = db.prepare('SELECT id,email,password_hash FROM admins WHERE email=?').get(email);
            if (!account || !verifyPassword(String(p.password || ''), account.password_hash))
                return json(res, 401, {
                    error: 'Email or password is incorrect.'
                });
            issueSession(res, {
                id: account.id, email: account.email, role: 'Administrator', kind: 'admin'
            });
            return json(res, 200, {
                ok: true
            });
        }
        if (url.pathname === '/api/auth/user-login' && req.method === 'POST') {
            const p = await body(req), email = String(p.email || '').trim().toLowerCase(), selected = String(p.role || ''), allowed = {
                'Student': 'Student President', 'Professor': 'Professor / Adviser'
            }, role = allowed[selected];
            if (!role)
                return json(res, 400, {
                    error: 'Choose Student or Professor / Adviser.'
                });
            const account = db.prepare('SELECT id,name,email,password_hash,section FROM users WHERE email=? AND role=?').get(email, role);
            if (!account || !verifyPassword(String(p.password || ''), account.password_hash))
                return json(res, 401, {
                    error: 'Email or password is incorrect for that destination.'
                });
            issueSession(res, {
                id: account.id, name: account.name, email: account.email, role, section: account.section, kind: 'user'
            });
            return json(res, 200, {
                ok: true
            });
        }
        if (url.pathname === '/api/auth/logout' && req.method === 'POST') {
            const token = (req.headers.cookie || '').split(';').map(x => x.trim()).find(x => x.startsWith('roomtrack_sid='))?.slice(14);
            if (token)
                sessions.delete(token);
            res.setHeader('Set-Cookie', 'roomtrack_sid=; HttpOnly; SameSite=Strict; Path=/; Max-Age=0');
            return json(res, 200, {
                ok: true
            });
        }
        if (url.pathname === '/api/reservations' && req.method === 'POST') {
            if (!isUser)
                return json(res, 401, {
                    error: 'Student or Professor sign-in required.'
                });
            const p = await body(req), room = String(p.room || ''), date = String(p.date || ''), time = String(p.time || ''), purpose = String(p.purpose || 'Classroom activity').slice(0, 240), record = db.prepare('SELECT name,type,status FROM rooms WHERE name=?').get(room);
            if (!record)
                return json(res, 400, {
                    error: 'Choose a registered classroom.'
                });
            if (record.type.toLowerCase().includes('public'))
                return json(res, 400, {
                    error: 'Public rooms use first-come, first-served access.'
                });
            if (!validDate(date) || !time)
                return json(res, 400, {
                    error: 'Choose a date and time.'
                });
            const section = String(p.section || session.section || '').trim().slice(0, 80);
            const request = {
                id: randomUUID(), requesterId: session.id, room, requester: session.name, role: session.role, section, date, time, purpose, status: 'Pending admin review', step: 0
            };
            request.scheduleConflict = db.prepare('SELECT payload FROM reservations').all().some(r => schedulesOverlap(request, JSON.parse(r.payload)));
            db.prepare('INSERT INTO reservations(id,payload) VALUES(?,?)').run(String(request.id), JSON.stringify(request));
            notifyAdmins(request.id, 'New reservation request', `${request.requester} requested ${request.room} for ${request.date} at ${request.time}.`);
            const warnings = [];
            if (request.scheduleConflict)
                warnings.push('Another reservation overlaps this room and time.');
            if (record.status === 'Occupied')
                warnings.push('This room is currently marked as occupied.');
            else if (record.status === 'Reserved')
                warnings.push('This room is currently marked as reserved.');
            return json(res, 201, {
                request, warnings
            });
        }
        const suggestionRoute = url.pathname.match(/^\/api\/reservations\/([^/]+)\/suggestion$/);
        if (suggestionRoute && req.method === 'POST') {
            if (!isAdmin)
                return json(res, 401, { error: 'Only an administrator can suggest a new schedule.' });
            const key = decodeURIComponent(suggestionRoute[1]), row = db.prepare('SELECT payload FROM reservations WHERE id=?').get(key);
            if (!row)
                return json(res, 404, { error: 'Reservation not found.' });
            const p = await body(req), room = String(p.room || ''), date = String(p.date || ''), start = String(p.start || ''), end = String(p.end || '');
            const request = JSON.parse(row.payload);
            if (String(request.status || '').toLowerCase().includes('declined'))
                return json(res, 409, { error: 'A declined reservation cannot be rescheduled.' });
            const roomRecord = db.prepare('SELECT type FROM rooms WHERE name=?').get(room), startMinutes = timeRange(`${start}-${end}`);
            if (!roomRecord || roomRecord.type.toLowerCase().includes('public'))
                return json(res, 400, { error: 'Choose a registered restricted room.' });
            if (!validDate(date) || !startMinutes || startMinutes[0] >= startMinutes[1])
                return json(res, 400, { error: 'Choose a valid date and a start time before the end time.' });
            const proposal = { id: `proposal-${key}`, room, date, time: `${start}\u2013${end}`, status: 'Pending requester response' };
            const conflict = db.prepare('SELECT payload FROM reservations').all().some(other => {
                const existing = JSON.parse(other.payload);
                return String(existing.id) !== String(request.id) && schedulesOverlap(proposal, existing);
            });
            if (conflict)
                return json(res, 409, { error: 'That room and time already overlap another reservation. Suggest a different option.' });
            request.suggestion = { room, date, time: proposal.time, status: 'pending', createdAt: new Date().toISOString() };
            db.prepare('UPDATE reservations SET payload=? WHERE id=?').run(JSON.stringify(request), key);
            const note = `Schedule proposal: ${room} on ${date}, ${proposal.time}. Please accept or decline in RoomTrack.`;
            db.prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)').run(key, 'admin', String(session.id), 'RoomTrack Admin', note, request.suggestion.createdAt);
            notifyRequester(request, 'Alternative schedule proposed', `Admin suggested ${room} on ${date} at ${proposal.time}.`);
            return json(res, 200, { suggestion: request.suggestion });
        }
        const suggestionResponseRoute = url.pathname.match(/^\/api\/reservations\/([^/]+)\/suggestion-response$/);
        if (suggestionResponseRoute && req.method === 'POST') {
            if (!isUser)
                return json(res, 401, { error: 'Only the requester can respond to this suggestion.' });
            const key = decodeURIComponent(suggestionResponseRoute[1]), row = db.prepare('SELECT payload FROM reservations WHERE id=?').get(key);
            if (!row)
                return json(res, 404, { error: 'Reservation not found.' });
            const request = JSON.parse(row.payload), ownsRequest = request.requesterId != null ? Number(request.requesterId) === Number(session.id) : request.requester === session.name;
            if (!ownsRequest)
                return json(res, 403, { error: 'You can only respond to your own reservation.' });
            const decision = String((await body(req)).decision || ''), suggestion = request.suggestion;
            if (!suggestion || suggestion.status !== 'pending')
                return json(res, 409, { error: 'There is no pending schedule suggestion for this reservation.' });
            if (!['accept', 'decline'].includes(decision))
                return json(res, 400, { error: 'Choose accept or decline.' });
            if (decision === 'accept') {
                const previousRoom = request.room;
                const wasApproved = String(request.status || '').toLowerCase().includes('approved');
                const proposed = { id: `proposal-${key}`, room: suggestion.room, date: suggestion.date, time: suggestion.time, status: request.status };
                const conflict = db.prepare('SELECT payload FROM reservations').all().some(other => {
                    const existing = JSON.parse(other.payload);
                    return String(existing.id) !== String(request.id) && schedulesOverlap(proposed, existing);
                });
                if (conflict)
                    return json(res, 409, { error: 'That schedule is no longer available. Ask the administrator for another option.' });
                request.room = suggestion.room;
                request.date = suggestion.date;
                request.time = suggestion.time;
                suggestion.status = 'accepted';
                if (wasApproved) {
                    const stillReserved = db.prepare('SELECT payload FROM reservations WHERE id<>?').all(key).some(other => {
                        const existing = JSON.parse(other.payload);
                        return existing.room === previousRoom && String(existing.status || '').toLowerCase().includes('approved');
                    });
                    if (previousRoom !== request.room && !stillReserved)
                        db.prepare("UPDATE rooms SET status='Available' WHERE name=?").run(previousRoom);
                    db.prepare("UPDATE rooms SET status='Reserved' WHERE name=?").run(request.room);
                }
            }
            else {
                suggestion.status = 'declined';
            }
            suggestion.respondedAt = new Date().toISOString();
            db.prepare('UPDATE reservations SET payload=? WHERE id=?').run(JSON.stringify(request), key);
            const note = decision === 'accept' ? `Accepted the proposed schedule: ${suggestion.room} on ${suggestion.date}, ${suggestion.time}.` : 'Declined the proposed schedule. Please contact me with another option.';
            db.prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)').run(key, 'user', String(session.id), session.name, note, suggestion.respondedAt);
            notifyAdmins(request.id, decision === 'accept' ? 'Schedule proposal accepted' : 'Schedule proposal declined', `${request.requester} ${decision === 'accept' ? 'accepted' : 'declined'} the proposed schedule for ${request.room}.`);
            return json(res, 200, { request });
        }
        const messageDeleteRoute = url.pathname.match(/^\/api\/reservations\/([^/]+)\/messages\/(\d+)$/);
        if (messageDeleteRoute && req.method === 'DELETE') {
            if (!session)
                return json(res, 401, { error: 'Please sign in.' });
            const key = decodeURIComponent(messageDeleteRoute[1]), messageId = Number(messageDeleteRoute[2]);
            const reservationRow = db.prepare('SELECT payload FROM reservations WHERE id=?').get(key);
            if (!reservationRow)
                return json(res, 404, { error: 'Reservation not found.' });
            const reservation = JSON.parse(reservationRow.payload);
            const ownsRequest = isUser && (reservation.requesterId != null ? Number(reservation.requesterId) === Number(session.id) : reservation.requester === session.name);
            if (!isAdmin && !ownsRequest)
                return json(res, 403, { error: 'You can only manage messages for your own reservation.' });
            const message = db.prepare('SELECT sender_kind,sender_id FROM reservation_messages WHERE id=? AND reservation_id=?').get(messageId, key);
            if (!message)
                return json(res, 404, { error: 'Message not found.' });
            if (!isAdmin && (message.sender_kind !== 'user' || message.sender_id !== String(session.id)))
                return json(res, 403, { error: 'You can only delete messages you sent.' });
            db.prepare('DELETE FROM reservation_messages WHERE id=?').run(messageId);
            return json(res, 200, { ok: true });
        }
        const messagesRoute = url.pathname.match(/^\/api\/reservations\/([^/]+)\/messages$/);
        if (messagesRoute && ['GET', 'POST', 'DELETE'].includes(req.method)) {
            if (!session)
                return json(res, 401, { error: 'Please sign in.' });
            const key = decodeURIComponent(messagesRoute[1]), reservationRow = db.prepare('SELECT payload FROM reservations WHERE id=?').get(key);
            if (!reservationRow)
                return json(res, 404, { error: 'Reservation not found.' });
            const reservation = JSON.parse(reservationRow.payload);
            const ownsRequest = isUser && (reservation.requesterId != null ? Number(reservation.requesterId) === Number(session.id) : reservation.requester === session.name);
            if (!isAdmin && !ownsRequest)
                return json(res, 403, { error: 'You can only view messages for your own reservation.' });
            if (req.method === 'GET') {
                const messages = db.prepare('SELECT id,sender_kind AS senderKind,sender_id AS senderId,sender_name AS senderName,message,created_at AS createdAt FROM reservation_messages WHERE reservation_id=? ORDER BY id').all(key);
                return json(res, 200, { messages, suggestion: reservation.suggestion || null });
            }
            if (req.method === 'DELETE') {
                if (!isAdmin)
                    return json(res, 403, { error: 'Only an administrator can clear a conversation.' });
                db.prepare('DELETE FROM reservation_messages WHERE reservation_id=?').run(key);
                return json(res, 200, { ok: true });
            }
            const p = await body(req), message = String(p.message || '').trim();
            if (!message || message.length > 1000)
                return json(res, 400, { error: 'Write a message up to 1,000 characters.' });
            const senderName = isAdmin ? 'RoomTrack Admin' : session.name;
            const createdAt = new Date().toISOString();
            const result = db.prepare('INSERT INTO reservation_messages(reservation_id,sender_kind,sender_id,sender_name,message,created_at) VALUES(?,?,?,?,?,?)').run(key, isAdmin ? 'admin' : 'user', String(session.id), senderName, message, createdAt);
            if (isAdmin)
                notifyRequester(reservation, 'New message from admin', `${senderName} sent a message about ${reservation.room}.`);
            else
                notifyAdmins(reservation.id, 'New reservation message', `${session.name} sent a message about ${reservation.room}.`);
            return json(res, 201, { message: { id: Number(result.lastInsertRowid), senderKind: isAdmin ? 'admin' : 'user', senderName, message, createdAt } });
        }
        const decisionRoute = url.pathname.match(/^\/api\/reservations\/([^/]+)\/decision$/);
        if (decisionRoute && req.method === 'POST') {
            if (!isAdmin)
                return json(res, 401, {
                    error: 'Only an administrator can approve or decline reservations.'
                });
            const p = await body(req), decision = String(p.decision || ''), key = decodeURIComponent(decisionRoute[1]), row = db.prepare('SELECT payload FROM reservations WHERE id=?').get(key);
            if (!row)
                return json(res, 404, {
                    error: 'Reservation not found.'
                });
            if (!['approve', 'decline'].includes(decision))
                return json(res, 400, {
                    error: 'Choose approve or decline.'
                });
            const request = JSON.parse(row.payload);
            if (!String(request.status).toLowerCase().includes('pending'))
                return json(res, 409, {
                    error: 'This reservation has already been reviewed.'
                });
            request.status = decision === 'approve' ? 'Approved' : 'Declined';
            request.step = 1;
            db.prepare('UPDATE reservations SET payload=? WHERE id=?').run(JSON.stringify(request), key);
            if (decision === 'approve')
                db.prepare("UPDATE rooms SET status='Reserved' WHERE name=?").run(request.room);
            notifyRequester(request, decision === 'approve' ? 'Reservation approved' : 'Reservation declined', `Your request for ${request.room} on ${request.date} at ${request.time} was ${decision === 'approve' ? 'approved' : 'declined'}.`);
            return json(res, 200, {
                request
            });
        }
        if (url.pathname === '/api/state' && req.method === 'GET') {
            if (!session)
                return json(res, 401, {
                    error: 'Please sign in.'
                });
            return json(res, 200, state(Boolean(isAdmin), session));
        }
        if (url.pathname === '/api/state' && req.method === 'PUT') {
            const payload = await body(req);
            if (!isAdmin)
                return json(res, 401, {
                    error: 'Administrator sign-in required.'
                });
            replaceState(payload, true);
            return json(res, 200, {
                ok: true
            });
        }
        if (url.pathname === '/api/users' && req.method === 'POST') {
            if (!isAdmin)
                return json(res, 401, {
                    error: 'Administrator sign-in required.'
                });
            const p = await body(req), name = String(p.name || '').trim(), role = String(p.role || ''), email = String(p.email || '').trim().toLowerCase(), password = String(p.password || ''), card = String(p.card || '').trim() || null, section = String(p.section || '').trim().slice(0, 80);
            if (!name || !email || !['Student President', 'Professor / Adviser'].includes(role) || password.length < 12)
                return json(res, 400, {
                    error: 'Enter a name, email, valid role, and password of at least 12 characters.'
                });
            const result = db.prepare('INSERT INTO users(name,role,email,password_hash,card_uid,status,section) VALUES(?,?,?,?,?,?,?)').run(name.slice(0, 120), role, email, hashPassword(password), card, card ? 'Active' : 'Pending card', section);
            return json(res, 201, {
                id: Number(result.lastInsertRowid)
            });
        }
        const credRoute = url.pathname.match(/^\/api\/users\/(\d+)\/credentials$/);
        if (credRoute && req.method === 'PATCH') {
            if (!isAdmin)
                return json(res, 401, {
                    error: 'Administrator sign-in required.'
                });
            const p = await body(req), email = String(p.email || '').trim().toLowerCase(), password = String(p.password || '');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || password.length < 12)
                return json(res, 400, {
                    error: 'Enter a valid email and password of at least 12 characters.'
                });
            const result = db.prepare('UPDATE users SET email=?,password_hash=? WHERE id=?').run(email, hashPassword(password), Number(credRoute[1]));
            if (!result.changes)
                return json(res, 404, {
                    error: 'User not found.'
                });
            return json(res, 200, {
                ok: true
            });
        }
        const removeRoute = url.pathname.match(/^\/api\/users\/(\d+)$/);
        if (removeRoute && req.method === 'DELETE') {
            if (!isAdmin)
                return json(res, 401, { error: 'Administrator sign-in required.' });
            const id = Number(removeRoute[1]), result = db.prepare('DELETE FROM users WHERE id=?').run(id);
            if (!result.changes)
                return json(res, 404, { error: 'User not found.' });
            for (const [token, s] of sessions)
                if (s.kind === 'user' && s.id === id)
                    sessions.delete(token);
            return json(res, 200, { ok: true });
        }
        const cardRoute = url.pathname.match(/^\/api\/users\/(\d+)\/card$/);
        if (cardRoute && req.method === 'PATCH') {
            if (!isAdmin)
                return json(res, 401, {
                    error: 'Administrator sign-in required.'
                });
            const p = await body(req), card = String(p.card || '').trim() || null, result = db.prepare("UPDATE users SET card_uid=?,status=? WHERE id=?").run(card, card ? 'Active' : 'Pending card', Number(cardRoute[1]));
            if (!result.changes)
                return json(res, 404, {
                    error: 'User not found.'
                });
            return json(res, 200, {
                ok: true
            });
        }
        const sectionRoute = url.pathname.match(/^\/api\/users\/(\d+)\/section$/);
        if (sectionRoute && req.method === 'PATCH') {
            if (!isAdmin)
                return json(res, 401, { error: 'Administrator sign-in required.' });
            const p = await body(req), section = String(p.section || '').trim().slice(0, 80), result = db.prepare('UPDATE users SET section=? WHERE id=?').run(section, Number(sectionRoute[1]));
            if (!result.changes)
                return json(res, 404, { error: 'User not found.' });
            return json(res, 200, { ok: true, section });
        }
        if (url.pathname.startsWith('/api/'))
            return json(res, 404, {
                error: 'API route not found.'
            });
        const requested = url.pathname === '/' ? (isAdmin ? 'admin.html' : isUser ? 'index.html' : 'login.html') : basename(decodeURIComponent(url.pathname));
        if (requested === 'admin.html' && !isAdmin) {
            res.writeHead(302, {
                location: '/login.html?next=admin'
            });
            return res.end();
        }
        if (requested === 'index.html' && !isUser) {
            res.writeHead(302, {
                location: '/login.html?next=user'
            });
            return res.end();
        }
        if (requested === 'login.html' && session) {
            res.writeHead(302, {
                location: isAdmin ? '/admin.html' : '/index.html'
            });
            return res.end();
        }
        const file = resolve(root, requested);
        if (!file.startsWith(root) || !existsSync(file))
            return json(res, 404, {
                error: 'Not found.'
            });
        res.writeHead(200, {
            'content-type': mime[extname(file)] || 'application/octet-stream'
        });
        res.end(readFileSync(file));
    }
    catch (e) {
        const conflict = String(e.message).includes('UNIQUE constraint failed');
        json(res, conflict ? 409 : 400, {
            error: conflict ? 'That email or RFID card is already registered.' : e.message
        });
    }
});
server.listen(4173, '127.0.0.1', () => console.log('RoomTrack is running at http://127.0.0.1:4173'));
