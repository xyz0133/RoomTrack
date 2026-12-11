-- RoomTrack's initial Supabase schema.
-- Run only in the intended Supabase project. This creates empty tables and RLS policies.

create table if not exists public.profiles (
  id uuid primary key references auth.users(id) on delete cascade,
  email text not null unique,
  display_name text not null default '',
  role text not null default 'student_president'
    check (role in ('department_chair', 'lab_head', 'professor', 'student_president')),
  section text not null default '',
  profile_photo text not null default '',
  created_at timestamptz not null default now()
);

create table if not exists public.rooms (
  id uuid primary key default gen_random_uuid(),
  name text not null unique,
  type text not null default 'Public room',
  capacity integer not null default 1 check (capacity > 0),
  floor text not null default '',
  facilities text not null default '',
  equipment text not null default '',
  status text not null default 'Available'
    check (status in ('Available', 'Occupied', 'Reserved', 'Under Maintenance', 'Temporarily Unavailable')),
  created_at timestamptz not null default now()
);

create table if not exists public.schedules (
  id uuid primary key default gen_random_uuid(),
  subject text not null,
  section text not null,
  professor_id uuid references public.profiles(id) on delete set null,
  professor_name text not null default '',
  room_name text not null,
  day text not null check (day in ('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday')),
  start_time time not null,
  end_time time not null,
  term text not null default '',
  status text not null default 'Draft' check (status in ('Draft', 'Published')),
  created_by uuid references public.profiles(id) on delete set null,
  created_at timestamptz not null default now(),
  check (start_time < end_time)
);
create index if not exists schedules_section_day on public.schedules (lower(section), day);
create index if not exists schedules_professor_day on public.schedules (professor_id, day);
create index if not exists schedules_room_day on public.schedules (room_name, day);

create table if not exists public.academic_events (
  id uuid primary key default gen_random_uuid(),
  title text not null,
  event_type text not null default 'Other',
  start_date date not null,
  end_date date not null,
  description text not null default '',
  created_by uuid references public.profiles(id) on delete set null,
  created_at timestamptz not null default now(),
  check (start_date <= end_date)
);

create table if not exists public.reservations (
  id uuid primary key default gen_random_uuid(),
  requester_id uuid not null references public.profiles(id) on delete cascade,
  room_name text not null,
  reservation_date date not null,
  start_time time not null,
  end_time time not null,
  section text not null default '',
  purpose text not null default '',
  status text not null default 'Pending review'
    check (status in ('Pending review', 'Approved', 'Declined', 'Cancelled')),
  suggestion jsonb,
  created_at timestamptz not null default now(),
  check (start_time < end_time)
);
create index if not exists reservations_room_date on public.reservations (room_name, reservation_date);
create index if not exists reservations_requester on public.reservations (requester_id, created_at desc);

create table if not exists public.reservation_messages (
  id bigint generated always as identity primary key,
  reservation_id uuid not null references public.reservations(id) on delete cascade,
  sender_id uuid not null references public.profiles(id) on delete cascade,
  message text not null check (length(message) between 1 and 1000),
  created_at timestamptz not null default now()
);

create table if not exists public.schedule_change_requests (
  id uuid primary key default gen_random_uuid(),
  schedule_id uuid not null references public.schedules(id) on delete cascade,
  requester_id uuid not null references public.profiles(id) on delete cascade,
  description text not null,
  status text not null default 'Pending review' check (status in ('Pending review', 'Approved', 'Declined')),
  created_at timestamptz not null default now(),
  reviewed_at timestamptz
);

create table if not exists public.schedule_versions (
  id bigint generated always as identity primary key,
  schedule_id uuid not null references public.schedules(id) on delete cascade,
  snapshot jsonb not null,
  action text not null,
  changed_by uuid references public.profiles(id) on delete set null,
  changed_at timestamptz not null default now()
);

create table if not exists public.class_sessions (
  id bigint generated always as identity primary key,
  schedule_id uuid not null references public.schedules(id) on delete cascade,
  session_date date not null,
  ended_time time not null,
  ended_by uuid not null references public.profiles(id) on delete restrict,
  ended_at timestamptz not null default now(),
  unique (schedule_id, session_date)
);

create table if not exists public.class_cancellations (
  id bigint generated always as identity primary key,
  schedule_id uuid not null references public.schedules(id) on delete cascade,
  session_date date not null,
  reason text not null default '',
  cancelled_by uuid not null references public.profiles(id) on delete restrict,
  cancelled_at timestamptz not null default now(),
  unique (schedule_id, session_date)
);

create table if not exists public.maintenance_issues (
  id uuid primary key default gen_random_uuid(),
  room_name text not null,
  description text not null,
  reporter_id uuid not null references public.profiles(id) on delete restrict,
  status text not null default 'Open' check (status in ('Open', 'In progress', 'Resolved')),
  resolution text not null default '',
  created_at timestamptz not null default now(),
  resolved_at timestamptz
);

create table if not exists public.equipment (
  id uuid primary key default gen_random_uuid(),
  name text not null,
  room_name text not null,
  quantity integer not null default 1 check (quantity > 0),
  available_quantity integer not null default 0,
  condition text not null default 'Good',
  notes text not null default '',
  created_at timestamptz not null default now(),
  constraint equipment_available_quantity_check check (available_quantity >= 0 and available_quantity <= quantity)
);

create table if not exists public.room_keys (
  id uuid primary key default gen_random_uuid(),
  name text not null,
  room_name text not null,
  location text not null default '',
  created_at timestamptz not null default now()
);

create table if not exists public.key_transactions (
  id uuid primary key default gen_random_uuid(),
  key_id uuid not null references public.room_keys(id) on delete restrict,
  borrower_id uuid not null references public.profiles(id) on delete restrict,
  checked_out_at timestamptz not null default now(),
  returned_at timestamptz,
  status text not null default 'Checked out' check (status in ('Checked out', 'Returned'))
);

create table if not exists public.announcements (
  id uuid primary key default gen_random_uuid(),
  title text not null,
  message text not null,
  created_by uuid not null references public.profiles(id) on delete restrict,
  created_at timestamptz not null default now()
);

create table if not exists public.notifications (
  id bigint generated always as identity primary key,
  recipient_id uuid not null references public.profiles(id) on delete cascade,
  title text not null,
  message text not null,
  read_at timestamptz,
  created_at timestamptz not null default now()
);
create index if not exists notifications_recipient_unread on public.notifications (recipient_id, read_at, created_at desc);

-- Auth-created users always start as students. Elevated roles must be assigned
-- by the Department Chair through a trusted admin workflow, never by signup metadata.
create or replace function public.create_roomtrack_profile()
returns trigger
language plpgsql
security definer
set search_path = ''
as $$
begin
  insert into public.profiles (id, email, display_name, role, section)
  values (
    new.id,
    coalesce(new.email, ''),
    coalesce(nullif(new.raw_user_meta_data ->> 'display_name', ''), split_part(coalesce(new.email, ''), '@', 1)),
    'student_president',
    ''
  )
  on conflict (id) do nothing;
  return new;
end;
$$;
create trigger on_auth_user_created_roomtrack
  after insert on auth.users
  for each row execute function public.create_roomtrack_profile();

create or replace function public.roomtrack_role()
returns text
language sql
stable
security definer
set search_path = ''
as $$
  select p.role from public.profiles p where p.id = (select auth.uid()) limit 1;
$$;

create or replace function public.roomtrack_section()
returns text
language sql
stable
security definer
set search_path = ''
as $$
  select p.section from public.profiles p where p.id = (select auth.uid()) limit 1;
$$;

grant execute on function public.roomtrack_role() to authenticated;
grant execute on function public.roomtrack_section() to authenticated;
grant usage on schema public to authenticated;
revoke all on all tables in schema public from anon;
revoke all on all sequences in schema public from anon;
grant select, insert, update, delete on all tables in schema public to authenticated;
grant usage, select on all sequences in schema public to authenticated;

create or replace function public.roomtrack_set_room_status(p_room_id uuid, p_status text)
returns void
language plpgsql
security definer
set search_path = ''
as $$
begin
  if (select public.roomtrack_role()) not in ('department_chair', 'lab_head') then
    raise exception 'Only the Department Chair or Laboratory Head can update room status.' using errcode = '42501';
  end if;
  if p_status not in ('Available', 'Occupied', 'Reserved', 'Under Maintenance', 'Temporarily Unavailable') then
    raise exception 'Invalid room status.' using errcode = '22023';
  end if;
  update public.rooms set status = p_status where id = p_room_id;
  if not found then raise exception 'Room not found.' using errcode = 'P0002'; end if;
end;
$$;
revoke all on function public.roomtrack_set_room_status(uuid, text) from public, anon;
grant execute on function public.roomtrack_set_room_status(uuid, text) to authenticated;

alter table public.profiles enable row level security;
alter table public.rooms enable row level security;
alter table public.schedules enable row level security;
alter table public.academic_events enable row level security;
alter table public.reservations enable row level security;
alter table public.reservation_messages enable row level security;
alter table public.schedule_change_requests enable row level security;
alter table public.schedule_versions enable row level security;
alter table public.class_sessions enable row level security;
alter table public.class_cancellations enable row level security;
alter table public.maintenance_issues enable row level security;
alter table public.equipment enable row level security;
alter table public.room_keys enable row level security;
alter table public.key_transactions enable row level security;
alter table public.announcements enable row level security;
alter table public.notifications enable row level security;

create policy "profiles read own or chair" on public.profiles
  for select to authenticated
  using (id = (select auth.uid()) or (select public.roomtrack_role()) = 'department_chair');
create policy "chair manages profiles" on public.profiles
  for all to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "signed-in users read rooms" on public.rooms
  for select to authenticated using (true);
create policy "chair manages rooms" on public.rooms
  for all to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "users read schedules for their role" on public.schedules
  for select to authenticated
  using (
    (select public.roomtrack_role()) in ('department_chair', 'lab_head')
    or (status = 'Published' and (select public.roomtrack_role()) = 'professor' and professor_id = (select auth.uid()))
    or (status = 'Published' and (select public.roomtrack_role()) = 'student_president' and lower(trim(section)) = lower(trim((select public.roomtrack_section()))))
  );
create policy "chair manages schedules" on public.schedules
  for all to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "signed-in users read academic events" on public.academic_events
  for select to authenticated using (true);
create policy "chair manages academic events" on public.academic_events
  for all to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "reservation participants read reservations" on public.reservations
  for select to authenticated
  using (requester_id = (select auth.uid()) or (select public.roomtrack_role()) in ('department_chair', 'lab_head'));
create policy "professor or lab head creates own reservation" on public.reservations
  for insert to authenticated
  with check (requester_id = (select auth.uid()) and (select public.roomtrack_role()) in ('professor', 'lab_head'));
create policy "chair reviews reservations" on public.reservations
  for update to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "reservation participants read messages" on public.reservation_messages
  for select to authenticated
  using (
    (select public.roomtrack_role()) in ('department_chair', 'lab_head')
    or exists (select 1 from public.reservations r where r.id = reservation_id and r.requester_id = (select auth.uid()))
  );
create policy "reservation participants send messages" on public.reservation_messages
  for insert to authenticated
  with check (
    sender_id = (select auth.uid())
    and (
      (select public.roomtrack_role()) in ('department_chair', 'lab_head')
      or exists (select 1 from public.reservations r where r.id = reservation_id and r.requester_id = (select auth.uid()))
    )
  );

create policy "professors and chair read schedule changes" on public.schedule_change_requests
  for select to authenticated
  using (requester_id = (select auth.uid()) or (select public.roomtrack_role()) = 'department_chair');
create policy "assigned professor requests schedule change" on public.schedule_change_requests
  for insert to authenticated
  with check (
    requester_id = (select auth.uid())
    and (select public.roomtrack_role()) = 'professor'
    and exists (select 1 from public.schedules s where s.id = schedule_id and s.professor_id = (select auth.uid()))
  );
create policy "chair reviews schedule changes" on public.schedule_change_requests
  for update to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "chair reads schedule history" on public.schedule_versions
  for select to authenticated using ((select public.roomtrack_role()) = 'department_chair');
create policy "chair records schedule history" on public.schedule_versions
  for insert to authenticated with check ((select public.roomtrack_role()) = 'department_chair');

create policy "signed-in users read class sessions" on public.class_sessions
  for select to authenticated using (true);
create policy "assigned professor ends class" on public.class_sessions
  for insert to authenticated
  with check (
    ended_by = (select auth.uid())
    and (select public.roomtrack_role()) = 'professor'
    and exists (select 1 from public.schedules s where s.id = schedule_id and s.professor_id = (select auth.uid()))
  );

create policy "signed-in users read class cancellations" on public.class_cancellations
  for select to authenticated
  using (exists (select 1 from public.schedules s where s.id = schedule_id));
create policy "assigned professor cancels class" on public.class_cancellations
  for insert to authenticated
  with check (
    cancelled_by = (select auth.uid())
    and (select public.roomtrack_role()) = 'professor'
    and exists (select 1 from public.schedules s where s.id = schedule_id and s.professor_id = (select auth.uid()))
  );

create policy "reporter and managers read issues" on public.maintenance_issues
  for select to authenticated
  using (reporter_id = (select auth.uid()) or (select public.roomtrack_role()) in ('department_chair', 'lab_head'));
create policy "signed-in users report issues" on public.maintenance_issues
  for insert to authenticated
  with check (reporter_id = (select auth.uid()));
create policy "managers update issues" on public.maintenance_issues
  for update to authenticated
  using ((select public.roomtrack_role()) in ('department_chair', 'lab_head'))
  with check ((select public.roomtrack_role()) in ('department_chair', 'lab_head'));

create policy "signed-in users read equipment" on public.equipment
  for select to authenticated using (true);
create policy "lab head manages equipment" on public.equipment
  for all to authenticated
  using ((select public.roomtrack_role()) = 'lab_head')
  with check ((select public.roomtrack_role()) = 'lab_head');

create policy "signed-in users read room keys" on public.room_keys
  for select to authenticated using (true);
create policy "lab head manages room keys" on public.room_keys
  for all to authenticated
  using ((select public.roomtrack_role()) = 'lab_head')
  with check ((select public.roomtrack_role()) = 'lab_head');

create policy "borrower and managers read key transactions" on public.key_transactions
  for select to authenticated
  using (borrower_id = (select auth.uid()) or (select public.roomtrack_role()) in ('department_chair', 'lab_head'));
create policy "signed-in user creates own key transaction" on public.key_transactions
  for insert to authenticated
  with check (borrower_id = (select auth.uid()) and (select public.roomtrack_role()) in ('professor', 'lab_head'));
create policy "lab head updates key transactions" on public.key_transactions
  for update to authenticated
  using ((select public.roomtrack_role()) = 'lab_head')
  with check ((select public.roomtrack_role()) = 'lab_head');

create policy "signed-in users read announcements" on public.announcements
  for select to authenticated using (true);
create policy "chair manages announcements" on public.announcements
  for all to authenticated
  using ((select public.roomtrack_role()) = 'department_chair')
  with check ((select public.roomtrack_role()) = 'department_chair');

create policy "users read own notifications" on public.notifications
  for select to authenticated using (recipient_id = (select auth.uid()));
create policy "users mark own notifications read" on public.notifications
  for update to authenticated
  using (recipient_id = (select auth.uid()))
  with check (recipient_id = (select auth.uid()));
revoke update on public.notifications from authenticated;
grant update (read_at) on public.notifications to authenticated;
