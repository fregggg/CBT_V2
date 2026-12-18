# CBT v2

Computer-based testing for multiple-choice exams. It replaces the old `cbt/` app.

- **Candidates** sign in with their registration number and a **PIN** printed on their examination slip, see the exams assigned to them, and write them on a one-question-per-screen interface: question grid, flags, keyboard shortcuts and a calculator. Every answer is saved as it is chosen and kept on the computer if the network drops. The server controls the clock and submits automatically when time runs out.
- **Sittings** group papers written on the same occasion (e.g. Paper 1, 2 and 3 of a hospital final). Assigning a candidate to a sitting assigns every paper; candidates see the papers together, go straight from one to the next, and can be required to write them in order. The Exam Office sees a candidate-by-paper grid and combined results.
- **Proctoring.** The exam screen shows the candidate's passport (or a nursing emblem when none is uploaded), full name, matric number, level and programme. A proctored paper runs in full screen: leaving full screen, switching windows or opening another tab is a violation, reported live to the monitor. After a set number of violations the paper is locked until an invigilator unlocks it, or submitted automatically. Shortcuts for copying, printing, saving and developer tools are blocked. Only one exam window can be open: opening the exam again shuts the older window out. Optional camera snapshots every minute.
- **Power cuts.** If a computer goes off, the candidate signs in again on any computer and continues on the same question with every answer intact. With *Stop the clock while a computer is off* (on by default), the clock stops after 90 seconds without a signal and resumes where it stopped; every pause is shown on the monitor and the attempt's timeline.
- **Only ICT decides who sees results.** After a paper, students see only that it was submitted. An ICT administrator presses *Show results to students* (per paper, or for a whole sitting) and can hide them again at any time. Students can then print a **result slip** with a verification code. Invigilators never see scores or answer keys.
- **Nothing opens by itself.** A paper (new, edited, uploaded or migrated) is never available to candidates until the Exam Office or ICT presses **Make available**. Closing a paper can also submit everyone still writing (*Submit all unfinished*).
- **Pictures in questions** (diagrams, charts, photographs), stored privately and shown only to candidates writing that paper.
- **Backups and maintenance.** *System & backups* makes and downloads backups, checks the installation's health, and shows the cron job that backs up daily and tidies up.
- **The Exam Office** (staff sign-in at `/admin/`, or the short address `/examoffice`) creates papers, uploads questions (pasted straight from Word with the marking scheme, the old `.txt` format, or CSV), imports candidates, assigns exams by group or list, watches the hall live (add time, submit for a candidate, send announcements), and sees results with ranking, statistics and a question analysis that flags likely wrong answer keys.
- **Reports.** Letter grades from a scale set under *Settings* (70+ A … below 40 F by default) on every result, slip and download. Excel (.xlsx) and CSV downloads of paper and sitting results. A printable **official result sheet** per paper (summary, grades, students who did not write, signature lines for the Exam Officer, Head of Exam Office and ICT). Printable **student report cards**, one page per student with every paper of a sitting (or all papers), average, overall grade and remark, printed for a whole class at once.
- **Result portal for semester results** (`/result.php`, linked from the sign-in page). The Exam Office uploads each final result (e.g. *ND II, First Semester 2025/2026*) by pasting the broadsheet from Excel or uploading a CSV. Each result has its own grading: **letter grades only** (A, B, C, D … with no CGPA, e.g. Basic Nursing courses such as FON221TC) or **grade points on the 4.00 scale** (NBTE: units × points, GPA per semester, cumulative CGPA and class of diploma, for ND). Students check a result with a **scratch card** (serial number and 12-digit PIN; a card belongs to the first student who uses it and works a set number of times) or, when the Exam Office leaves the result **open**, with their matric number and surname. Students see and print a statement of result with their grades, carry-over courses and, on the 4.00 scale, GPA and CGPA. As with CBT results, only ICT publishes a result to students or hides it. *Scratch cards* makes print runs (10 cards per A4 page), shows who used each card, and withdraws lost ones.

Requirements: PHP 7.4 or later with `pdo_mysql` and `mbstring`, and MySQL 5.7+ or MariaDB 10.2+. No Composer and no internet access are needed in the exam hall.

## Folders

| Folder | Contents | Web access |
|---|---|---|
| `/` | Candidate pages (`index.php`, `home.php`, `start.php`, `exam.php`, `done.php`) | yes |
| `admin/` | Exam Office (staff) | yes, sign-in required |
| `examoffice/` | Short address that leads to the Exam Office sign-in | yes |
| `api/` | The exam screen's save endpoint | yes, candidate session required |
| `assets/` | CSS, JavaScript, Bootstrap, logo, uploaded images | yes |
| `app/` | Application code | blocked by `.htaccess` |
| `config/` | `config.php`, which holds the database password | blocked |
| `database/` | Schema, install and migration tools | blocked |
| `storage/` | Error log, sessions, backups, uploaded question files, passports (`photos/`), question pictures (`questions/`) and camera snapshots (`snapshots/`) | blocked; images are served only to those allowed, by `media.php` |

## Roles

| Role | Can do |
|---|---|
| Head of Exam Office | Everything except showing results to students: papers, candidates, results, semester results, scratch cards, staff accounts and settings |
| Exam officer | Sittings, papers, questions, candidates, **making papers available**, results and semester results: upload, grading, open or scratch-card checking (cannot show them to students), resetting attempts, activity log |
| ICT administrator | Live monitor and proctoring, **making papers available**, results, and **alone shows or hides results for students** (CBT papers and semester results), scratch cards, staff accounts, settings, backups. Cannot change papers |
| Invigilator | Live monitor: lock/unlock, add time, submit, announcements, reprint a lost PIN. **No scores, no answer keys, cannot open a paper** |

## Question file formats

Text, one question per line (the old system's format):

```
The length of the ureter measures:|{'10-15cm'_'15-20cm'_'20-24cm'_'25-30cm'}|{D}
```

CSV with a header row (in Excel: *Save as > CSV UTF-8*):

```
question,option_a,option_b,option_c,option_d,option_e,answer
```

Questions may have 2 to 5 options. An answer of `BONUS` gives every candidate the mark. To fix a wrong answer key after an exam, edit the question: scores are recalculated automatically.

## Passports

On *Candidates*, press **Upload passports** and select many photos at once. Name each file after the registration number: `BM-23-008.jpg` or `BM23008.jpg` for `BM/23/008`. JPG, PNG or WebP under 2 MB. One photo can also be uploaded on the candidate's page. `storage/photos/` must be writable by PHP.

## Proctoring: what a browser can and cannot do

A web page cannot physically stop someone pressing Alt+Tab, Ctrl+T or the power button. What this system does is make every such action **visible and costly**: the exam leaves full screen, the moment is recorded and shown live on the monitor, and the paper locks or submits at the limit you set. For a complete lock-down on hall computers, also run the browser in kiosk mode, for example a shortcut to
`chrome.exe --kiosk --incognito https://your-site/exam/cbt-v2/`
(close it with Alt+F4 after the exam). Camera snapshots need HTTPS on the live site; browsers only allow the camera on secure pages.

## Candidate PINs

Candidates need a PIN (switch this off under *System & backups* only if you must). On *Candidates*, select candidates (or *all matching*) and press **PIN slips for those without**: a printable A4 sheet of 8 slips opens, each with the crest, passport, matric number, level and PIN. PINs are stored encrypted, so they appear only on that sheet: print it straight away. A lost slip: an invigilator opens the candidate and presses **New PIN**. A CSV import may also carry a `pin` column. After 6 wrong PINs a registration number is blocked for 15 minutes; other candidates on the same network are not affected.

## Pictures in questions

Name the picture inside the question, `Identify the part labelled X [img:heart.jpg]` (or in a CSV `image` column), upload the question file, then on the paper's *Questions* tab use **Upload pictures** to send all the pictures at once. A picture named `12.jpg` goes to question 12. Missing pictures are listed on the tab and on the dashboard.

## Upgrading an existing v2 database

After installing a newer version, press **Update database** under *System & backups* (or run `php database/install.php`). It adds any new tables and columns (sittings in 2.1; passports, proctoring, the resumable clock and result release in 2.2; semester results and scratch cards in 2.5) and leaves your data alone. Papers keep their settings; proctoring is switched on for every paper (3 violations, then lock) and can be changed under *Paper settings*.

## Running locally (XAMPP)

1. Create an empty database, e.g. `cbt_v2`, with collation `utf8mb4_unicode_ci`.
2. Copy `config/config.sample.php` to `config/config.php` and fill in the database details. Use `'environment' => 'development'` while testing.
3. Create the tables and your account:
   ```
   php database/install.php --name="Your Name" --email=you@example.com --password="a-long-password"
   ```
4. Put the folder under `htdocs`, or run `php -S 127.0.0.1:8090 -t .` from this folder. Candidates use `/`, administrators use `/admin/`.

## Hosting on Namecheap (cPanel shared hosting)

See **DEPLOY-NAMECHEAP.md** in the release folder for the full, step-by-step guide: database, upload, `setup.php`, PHP version, SSL, cron job and the exam-day checklist. In short: create a MySQL database in cPanel, import the database file in phpMyAdmin, upload and extract the code, open `setup.php` in the browser (it asks for a code kept in `storage/setup-code.txt`), then sign in and fix anything red under *System & backups*.

## Moving the live system to v2

The old system keeps running until step 6, and its database is only read, never changed.

1. **Back up the live site.** In cPanel, download the old `cbt` folder (in particular `files/`, which holds the question files) and export its database from phpMyAdmin.
2. **Import that export locally** into a database such as `legacy_cbt`.
3. **Migrate locally** into a fresh, empty v2 database (after step 3 of *Running locally*):
   ```
   php database/migrate_legacy.php --legacy-db=legacy_cbt --files="C:/path/to/downloaded/cbt/files" --dry-run
   php database/migrate_legacy.php --legacy-db=legacy_cbt --files="C:/path/to/downloaded/cbt/files"
   ```
   Read the report. Fix any *question file not found* message by finding the file, then migrate again into an empty database. Migrated exams arrive as **Draft** (or **Closed** when everyone has written them), so nothing opens by surprise.
4. **Check locally**: sign in, compare a few results with the old system, open an exam and write it as a test candidate.
5. **Create the live database**: in cPanel, create a new database and user, then use phpMyAdmin to import an export of your local v2 database.
6. **Upload the code**: upload this folder, *without* `config/config.php` and without the contents of `storage/` (but keep its empty `photos/` and `snapshots/` folders, which must be writable), to the place where the old `cbt` folder was. Rename the old folder first (e.g. to `cbt-old`) rather than deleting it.
7. **Configure**: on the server, copy `config/config.sample.php` to `config/config.php` and set the live database name, user and password, `'environment' => 'production'`, and `base_url` (e.g. `https://www.standardnursingsciencesmx.com/exam/cbt`).
8. **Test on the live site** before an exam day: admin sign-in, a test candidate writing a short test exam, and the monitor.

Do the switch on a day with no exams. The migration reflects the old database at the moment you export it: results written on the old system after the export are not included.

## Security notes

- Every database query uses prepared statements, and every form and API call is protected by a CSRF token.
- Administrator passwords are stored as bcrypt hashes. Passwords migrated from the old system (which stored them in plain text) still work: ask everyone to change theirs under *My account*.
- Sign-in attempts are rate-limited per computer, and every important action is recorded in the activity log.
- The answer key is never sent to the candidate's browser.
- The optional per-exam **access code** stops candidates starting an exam before it is announced in the hall, and stops anyone who only knows a registration number from starting an exam for someone else.
