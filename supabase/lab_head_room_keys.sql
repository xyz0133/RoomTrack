-- Room key checkout history for assigned Laboratory Heads.
create table if not exists public.web_room_keys (
  id uuid primary key default gen_random_uuid(),
  room_id uuid not null references public.rooms(id) on delete cascade,
  room_name text not null,
  key_label text not null,
  taken_by text not null,
  taken_at timestamptz not null default now(),
  returned_at timestamptz,
  notes text not null default '',
  recorded_by uuid references public.profiles(id) on delete set null
);

create index if not exists web_room_keys_room_taken_idx
  on public.web_room_keys (room_id, taken_at desc);

alter table public.web_room_keys enable row level security;

drop policy if exists "Lab heads read keys for assigned labs" on public.web_room_keys;
create policy "Lab heads read keys for assigned labs"
  on public.web_room_keys for select to authenticated
  using (exists (
    select 1 from public.rooms r
    where r.id = web_room_keys.room_id and r.lab_head_id = auth.uid()
  ));

drop policy if exists "Lab heads record keys for assigned labs" on public.web_room_keys;
create policy "Lab heads record keys for assigned labs"
  on public.web_room_keys for insert to authenticated
  with check (recorded_by = auth.uid() and exists (
    select 1 from public.rooms r
    where r.id = web_room_keys.room_id and r.lab_head_id = auth.uid()
  ));

drop policy if exists "Lab heads return keys for assigned labs" on public.web_room_keys;
create policy "Lab heads return keys for assigned labs"
  on public.web_room_keys for update to authenticated
  using (exists (
    select 1 from public.rooms r
    where r.id = web_room_keys.room_id and r.lab_head_id = auth.uid()
  ))
  with check (exists (
    select 1 from public.rooms r
    where r.id = web_room_keys.room_id and r.lab_head_id = auth.uid()
  ));

notify pgrst, 'reload schema';
