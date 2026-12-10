-- Add the safe reservation actions required by the web API.
-- This patch is idempotent and can be run in the Supabase SQL Editor.

create or replace function public.roomtrack_set_reservation_suggestion(
  p_reservation_id uuid,
  p_suggestion jsonb
)
returns void
language plpgsql
security definer
set search_path = ''
as $$
begin
  if (select public.roomtrack_role()) not in ('department_chair', 'lab_head') then
    raise exception 'Only the Department Chair or Laboratory Head can suggest a reservation time.' using errcode = '42501';
  end if;
  update public.reservations
  set suggestion = p_suggestion
  where id = p_reservation_id and status not in ('Declined', 'Cancelled');
  if not found then raise exception 'Reservation not found or already closed.' using errcode = 'P0002'; end if;
end;
$$;

create or replace function public.roomtrack_respond_to_reservation_suggestion(
  p_reservation_id uuid,
  p_decision text
)
returns void
language plpgsql
security definer
set search_path = ''
as $$
declare
  v_reservation public.reservations%rowtype;
  v_suggestion jsonb;
  v_range text;
  v_start text;
  v_end text;
begin
  if p_decision not in ('accept', 'decline') then
    raise exception 'Choose accept or decline.' using errcode = '22023';
  end if;
  select * into v_reservation from public.reservations
  where id = p_reservation_id and requester_id = (select auth.uid())
  for update;
  if not found then raise exception 'Reservation not found.' using errcode = 'P0002'; end if;
  v_suggestion := v_reservation.suggestion;
  if v_suggestion is null or v_suggestion ->> 'status' <> 'pending' then
    raise exception 'There is no pending schedule suggestion.' using errcode = '22023';
  end if;
  v_suggestion := jsonb_set(v_suggestion, '{status}', to_jsonb(case when p_decision = 'accept' then 'accepted' else 'declined' end));
  if p_decision = 'accept' then
    v_range := replace(v_suggestion ->> 'time', '–', '-');
    v_start := split_part(v_range, '-', 1);
    v_end := split_part(v_range, '-', 2);
    update public.reservations set
      room_name = v_suggestion ->> 'room',
      reservation_date = (v_suggestion ->> 'date')::date,
      start_time = v_start::time,
      end_time = v_end::time,
      suggestion = v_suggestion
    where id = p_reservation_id;
  else
    update public.reservations set suggestion = v_suggestion where id = p_reservation_id;
  end if;
end;
$$;

revoke all on function public.roomtrack_set_reservation_suggestion(uuid, jsonb) from public, anon;
revoke all on function public.roomtrack_respond_to_reservation_suggestion(uuid, text) from public, anon;
grant execute on function public.roomtrack_set_reservation_suggestion(uuid, jsonb) to authenticated;
grant execute on function public.roomtrack_respond_to_reservation_suggestion(uuid, text) to authenticated;

drop policy if exists "chair deletes reservation messages" on public.reservation_messages;
create policy "chair deletes reservation messages" on public.reservation_messages
  for delete to authenticated
  using ((select public.roomtrack_role()) = 'department_chair');

drop policy if exists "sender deletes own reservation messages" on public.reservation_messages;
create policy "sender deletes own reservation messages" on public.reservation_messages
  for delete to authenticated
  using (sender_id = (select auth.uid()));
