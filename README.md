# RoomTrack

RoomTrack uses a PHP API and a MySQL/MariaDB database. Use XAMPP and phpMyAdmin for local development. The Admin and Laboratory Head web console uses the existing HTML, CSS, and JavaScript screens; student and professor accounts remain available for the phone app API.

## First-time setup

1. Open the XAMPP Control Panel and start **MySQL**.
2. Open phpMyAdmin at `http://localhost/phpmyadmin`.
3. Import `schema.sql`. It creates the `roomtrack` database and its tables.
4. If your MySQL username or password differs from the XAMPP defaults, update the values at the top of `config.php`.
5. To keep your current local data, open PowerShell in this folder and run `C:\xampp\php\php.exe migrate_sqlite.php`. Type `MIGRATE` when prompted. This copies accounts, rooms, schedules, reservations, messages, and notifications from `data/roomtrack.sqlite`. It leaves the SQLite file untouched.
6. Double-click `start-roomtrack.bat`. Keep its window open and open the address it prints.

The migration resets existing passwords because the old Node server used a password format PHP cannot verify. On first sign-in, create a new Department Chair password. Then use **Users & accounts → Login details** to set new passwords for Laboratory Head and phone-app accounts.

For later runs, start MySQL in XAMPP and double-click `start-roomtrack.bat` again.

## Database settings

`config.php` defaults to the usual local XAMPP setup: MySQL at `127.0.0.1`, database `roomtrack`, user `root`, and an empty password. Change these settings if your XAMPP account uses a password.

This local setup is intended for development. Before publishing it, configure production database credentials, HTTPS, and access controls.

## Publish a browser demo

Choose PHP hosting that supports PHP 8.1 or newer, MySQL/MariaDB, and Apache `.htaccess` rules. Create a database in the host control panel, then import `schema_hosting.sql` into that already-created database. Copy `config.local.php.example` to `config.local.php` and fill in the database host, database name, username, and password from the host. `config.local.php` is excluded from Git.

Upload the site files to the host's web folder. Do not upload local logs or the `data` folder. Use the host's HTTPS address when signing in. On first launch, create the Department Chair account, then add the Laboratory Head account in **Users & accounts**.

Free hosts may restrict third-party apps from calling a site's PHP API. Confirm that phone-app API requests are allowed before choosing a free host; otherwise only browser access may work.
# Vercel + Supabase web deployment

The XAMPP/local path continues to use the MySQL API. On Vercel, `api.php`
switches to `supabase_api.php` and authenticates with Supabase Auth. The web
console reads and updates the normalized tables used by the Android app
(`profiles`, `rooms`, `schedules`, `reservations`, `room_keys`, and related
tables). Do not deploy against the older `supabase/schema.sql` web prototype.

For a new, empty Supabase project, first apply
`RoomTrack-Android/sql/RoomTrack-schema-database.sql` from the supplied Android
export. If the Android app already uses a project with data,
do not rerun that setup script; run `supabase/android_web_addons.sql` only. It
adds separate web inventory, announcement, and reservation conversation tables
without replacing Android records. Review the SQL before running it.

In the Vercel project settings, add these **Production** environment variables:

- `SUPABASE_URL`: the project URL (`https://<project-ref>.supabase.co`)
- `SUPABASE_PUBLISHABLE_KEY`: the project's `sb_publishable_...` key
- `SUPABASE_SECRET_KEY`: a server-only `sb_secret_...` key, needed only for
  Department Chair account creation, credential changes, and account removal

Mark `SUPABASE_SECRET_KEY` as a **Secret**. Never put it in HTML, JavaScript,
Git, or the Kotlin app. The browser-safe publishable key is not a replacement
for the server-only secret used by Supabase Auth's administrative endpoints.

The browser console's room chat and equipment inventory require
`supabase/android_web_addons.sql` to be applied to the Android database. The
mobile app's Supabase project URL and publishable key must match the two Vercel
variables above. Do not add the secret key to the Android app or any browser
code.

After adding or changing environment variables, redeploy the Vercel project.
The Vercel PHP function uses the community `vercel-php` runtime; Vercel's
container runtime is the more durable hosting option for PHP projects.
