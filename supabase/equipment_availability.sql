-- Run this once in the Supabase SQL Editor for an existing RoomTrack project.
-- Existing inventory is treated as fully available until staff adjust the count.
alter table public.equipment
  add column if not exists available_quantity integer;

update public.equipment
set available_quantity = quantity
where available_quantity is null;

alter table public.equipment
  alter column available_quantity set default 0,
  alter column available_quantity set not null;

do $$
begin
  if not exists (
    select 1 from pg_constraint
    where conname = 'equipment_available_quantity_check'
      and conrelid = 'public.equipment'::regclass
  ) then
    alter table public.equipment
      add constraint equipment_available_quantity_check
      check (available_quantity >= 0 and available_quantity <= quantity);
  end if;
end $$;
