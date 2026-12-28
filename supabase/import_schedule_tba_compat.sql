-- Imported schedules may not include a professor or room.
-- Keep those assignments nullable so the API can store them as TBA.
alter table public.schedules alter column professor_id drop not null;
alter table public.schedules alter column room_id drop not null;
