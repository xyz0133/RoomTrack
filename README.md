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
