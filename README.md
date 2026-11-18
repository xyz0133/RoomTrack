# RoomTrack prototype

RoomTrack stores people, login credentials, RFID card UIDs, classrooms, reservations, and access logs in a local SQLite database.

## Start RoomTrack

Double-click `start-roomtrack.bat`, or run `\.\start-roomtrack.bat` in PowerShell from this folder. When the terminal says the server is running, visit `http://127.0.0.1:4173`.

## Sign in and review reservations

The welcome page offers **Student** and **Admin** destinations, plus a **Professor or Adviser** sign-in link. First-time Admin setup creates the admin email and password. Admin sign-in opens the separate admin console.

Administrators register student and professor accounts in the console. Each account uses an email and a password of at least 12 characters. For seeded demo people, use **People & RFID cards → Login details** to assign credentials.

Student and Professor/Adviser users can submit restricted-room requests. Only an administrator can approve or decline them in **Reservations** in the admin console. User pages show request status without decision buttons.

The launcher uses the Node.js runtime bundled with this Codex setup, so Node does not need to be on your PATH. SQLite data is created in `data/roomtrack.sqlite`. Use the local server rather than opening the HTML files directly.

This prototype is bound to this computer. Use demo data until full deployment security, account recovery, and institutional approval are in place. Starter RFID UIDs are demo values; replace them with card UIDs read from your actual reader during hardware integration.
