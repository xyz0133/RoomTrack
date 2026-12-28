-- RoomTrack web-only records that complement the Android schema.
-- Additive/idempotent: preserves existing Android users, rooms, schedules and reservations.

create table if not exists public.web_equipment (
  id uuid primary key default gen_random_uuid(),
  name text not null,
  room_name text not null,
  quantity integer not null default 1 check (quantity > 0),
  available_quantity integer not null default 1 check (available_quantity >= 0 and available_quantity <= quantity),
  condition text not null default 'Good',
  notes text not null default '',
  updated_at timestamptz not null default now()
);

create table if not exists public.web_workstations (
  id uuid primary key default gen_random_uuid(),
  room_name text not null,
  workstation_number text not null,
  installed_software text[] not null default '{}',
  status text not null default 'Available',
  notes text not null default '',
  last_used_by text not null default '',
  last_used_at timestamptz,
  updated_at timestamptz not null default now(),
  unique(room_name, workstation_number)
);

create table if not exists public.web_workstation_usage (
  id uuid primary key default gen_random_uuid(),
  workstation_id uuid not null references public.web_workstations(id) on delete cascade,
  room_name text not null,
  workstation_number text not null,
  user_id uuid references public.profiles(id) on delete set null,
  user_name text not null,
  used_at timestamptz not null default now(),
  notes text not null default ''
);

create table if not exists public.web_equipment_loans (
  id uuid primary key default gen_random_uuid(),
  equipment_id uuid references public.web_equipment(id) on delete set null,
  equipment_name text not null,
  room_name text not null default '',
  quantity integer not null default 1 check(quantity > 0),
  borrower_id uuid references public.profiles(id) on delete set null,
  borrower_name text not null,
  condition_out text not null default 'Good',
  condition_returned text not null default '',
  status text not null default 'Borrowed' check(status in ('Borrowed','Returned')),
  borrowed_at timestamptz not null default now(),
  returned_at timestamptz,
  notes text not null default ''
);

create table if not exists public.web_announcements (
  id uuid primary key default gen_random_uuid(),
  title text not null,
  message text not null,
  created_by uuid references public.profiles(id) on delete set null,
  created_at timestamptz not null default now()
);

create table if not exists public.web_reservation_messages (
  id bigint generated always as identity primary key,
  reservation_id uuid not null references public.reservations(id) on delete cascade,
  sender_id uuid not null references public.profiles(id) on delete cascade,
  message text not null check (length(message) between 1 and 1000),
  created_at timestamptz not null default now()
);

alter table public.reservations
  add column if not exists web_suggestion jsonb;

alter table public.web_equipment enable row level security;
alter table public.web_workstations enable row level security;
alter table public.web_workstation_usage enable row level security;
alter table public.web_equipment_loans enable row level security;
alter table public.web_announcements enable row level security;
alter table public.web_reservation_messages enable row level security;

drop policy if exists "web equipment manager access" on public.web_equipment;
create policy "web equipment manager access" on public.web_equipment
  for all to authenticated
  using ((select public.app_role()) in ('lab_head','chair'))
  with check ((select public.app_role()) in ('lab_head','chair'));

drop policy if exists "web workstation manager access" on public.web_workstations;
create policy "web workstation manager access" on public.web_workstations
  for all to authenticated using ((select public.app_role()) in ('lab_head','chair'))
  with check ((select public.app_role()) in ('lab_head','chair'));
drop policy if exists "web workstation usage manager access" on public.web_workstation_usage;
create policy "web workstation usage manager access" on public.web_workstation_usage
  for all to authenticated using ((select public.app_role()) in ('lab_head','chair'))
  with check ((select public.app_role()) in ('lab_head','chair'));
drop policy if exists "web equipment loan manager access" on public.web_equipment_loans;
create policy "web equipment loan manager access" on public.web_equipment_loans
  for all to authenticated using ((select public.app_role()) in ('lab_head','chair'))
  with check ((select public.app_role()) in ('lab_head','chair'));

drop policy if exists "web announcements read" on public.web_announcements;
create policy "web announcements read" on public.web_announcements
  for select to authenticated using (true);
drop policy if exists "web announcements chair write" on public.web_announcements;
create policy "web announcements chair write" on public.web_announcements
  for all to authenticated
  using ((select public.app_role()) = 'chair')
  with check ((select public.app_role()) = 'chair');

grant select, insert, update, delete on public.web_equipment to authenticated;
grant select, insert, update, delete on public.web_workstations to authenticated;
grant select, insert, update, delete on public.web_workstation_usage to authenticated;
grant select, insert, update, delete on public.web_equipment_loans to authenticated;
grant select, insert, update, delete on public.web_announcements to authenticated;
grant select, insert, delete on public.web_reservation_messages to authenticated;

drop policy if exists "reservation conversation participants read" on public.web_reservation_messages;
create policy "reservation conversation participants read" on public.web_reservation_messages
  for select to authenticated using (
    sender_id = auth.uid()
    or (select public.app_role()) in ('chair','lab_head')
    or exists (select 1 from public.reservations r where r.id = reservation_id and r.requested_by = auth.uid())
  );
drop policy if exists "reservation conversation participants write" on public.web_reservation_messages;
create policy "reservation conversation participants write" on public.web_reservation_messages
  for insert to authenticated with check (
    sender_id = auth.uid()
    and ((select public.app_role()) in ('chair','lab_head')
      or exists (select 1 from public.reservations r where r.id = reservation_id and r.requested_by = auth.uid()))
  );
drop policy if exists "reservation conversation sender delete" on public.web_reservation_messages;
create policy "reservation conversation sender delete" on public.web_reservation_messages
  for delete to authenticated using (
    sender_id = auth.uid() or (select public.app_role()) in ('chair','lab_head')
  );

create or replace function public.roomtrack_web_respond_suggestion(
  p_reservation_id uuid,
  p_decision text
) returns jsonb
language plpgsql security definer set search_path = public as $$
declare
  v_res public.reservations%rowtype;
  v_suggestion jsonb;
begin
  if p_decision not in ('accept','decline') then
    raise exception 'Choose accept or decline.' using errcode = '22023';
  end if;
  select * into v_res from public.reservations
  where id = p_reservation_id and requested_by = auth.uid() for update;
  if not found then raise exception 'Reservation not found.' using errcode = 'P0002'; end if;
  v_suggestion := v_res.web_suggestion;
  if v_suggestion is null or v_suggestion ->> 'status' <> 'pending' then
    raise exception 'There is no pending schedule proposal.' using errcode = '22023';
  end if;
  v_suggestion := jsonb_set(v_suggestion, '{status}', to_jsonb(case when p_decision = 'accept' then 'accepted' else 'declined' end));
  if p_decision = 'accept' then
    update public.reservations set room_id = (v_suggestion ->> 'roomId')::uuid,
      reserve_date = (v_suggestion ->> 'date')::date,
      start_time = (v_suggestion ->> 'start')::time,
      end_time = (v_suggestion ->> 'end')::time,
      web_suggestion = v_suggestion
    where id = p_reservation_id;
  else
    update public.reservations set web_suggestion = v_suggestion where id = p_reservation_id;
  end if;
  return v_suggestion;
end $$;

revoke all on function public.roomtrack_web_respond_suggestion(uuid,text) from public, anon;
grant execute on function public.roomtrack_web_respond_suggestion(uuid,text) to authenticated;

create or replace function public.roomtrack_notify_announcement(
  p_title text,
  p_message text
) returns void
language plpgsql security definer set search_path = public as $$
begin
  if (select public.app_role()) <> 'chair' then
    raise exception 'Only the Department Chair can publish announcements.' using errcode = '42501';
  end if;
  insert into public.notifications(user_id,title,body,kind)
  select id, left(p_title,120), left(p_message,1000), 'announcement'
  from public.profiles where is_active;
end $$;

revoke all on function public.roomtrack_notify_announcement(text,text) from public, anon;
grant execute on function public.roomtrack_notify_announcement(text,text) to authenticated;
