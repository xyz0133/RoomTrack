-- Required for RoomTrack's registration-style schedule import notifications
-- and schedules where the registration sheet does not specify a room.
begin;

alter table public.schedules
  alter column room_id drop not null;

-- COR imports do not include an assigned professor; NULL represents TBA.
alter table public.schedules
  alter column professor_id drop not null;

drop policy if exists "notif insert own" on public.notifications;
create policy "notif insert own" on public.notifications
  for insert to authenticated
  with check (user_id = (select auth.uid()));

grant insert on public.notifications to authenticated;

-- A Lab Head may update their profile photo, but cannot alter their own role,
-- email, name, active state, or other account fields through direct Supabase calls.
create or replace function public.roomtrack_restrict_self_profile_update()
returns trigger
language plpgsql
set search_path = public
as $$
begin
  if auth.uid() = old.id and public.app_role() <> 'chair'::public.user_role
     and (to_jsonb(new) - 'avatar_url') is distinct from (to_jsonb(old) - 'avatar_url') then
    raise exception 'Only the Department Chair can manage account details.' using errcode = '42501';
  end if;
  return new;
end;
$$;

drop trigger if exists roomtrack_restrict_self_profile_update on public.profiles;
create trigger roomtrack_restrict_self_profile_update
  before update on public.profiles
  for each row execute function public.roomtrack_restrict_self_profile_update();

commit;
