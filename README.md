# TM Meeting Tools

A WordPress plugin that runs a Toastmasters club meeting from the phones in the room: the agenda, the timer, the Ah-Counter, the General Evaluator's notes and anonymous speech feedback from the audience. Afterwards, everything comes together on one results page per meeting.

It was built for [Malmö Toastmasters](https://malmo-tm.infinityfreeapp.com) but works for any club. It needs no app and no accounts for role holders: people open the meeting page and unlock the tools with one shared club password.

| Agenda | Timer | Ah-Counter | General Evaluator | Audience feedback |
| --- | --- | --- | --- | --- |
| ![Agenda](docs/screenshots/agenda.png) | ![Timer](docs/screenshots/timer.png) | ![Ah-Counter](docs/screenshots/ah-counter.png) | ![General Evaluator](docs/screenshots/general-evaluator.png) | ![Audience feedback](docs/screenshots/audience-feedback.png) |

## Features

### On the meeting page (phones)

- **Agenda**: the meeting split into Meet and Greet, Introduction, Speeches, Break, Table Topics and Feedback, with the planned start time of each part. Each prepared speech has a "Give Feedback" button.
- **Timer** (timekeeper):
  - Steps through the timed agenda points, with Previous / Next buttons and a dropdown to jump.
  - Tap to start and stop, with a full-screen green / yellow / red signal and vibration on every colour change. The screen stays awake.
  - Each time is saved when you stop. The clock survives a locked phone or a reload.
  - During Table Topics, typing a new speaker's name adds them to the agenda straight away. Guests can be ticked as "Guest", so they are timed but not rated.
  - A live timing report below the timer, grouped by agenda section.
- **Grammarian** (Ah-Counter and Grammarian in one):
  - One large button per filler word (ah, um, er, so, like, and, you know, well, repeat) plus a button for the Word of the Day. Every tap saves on its own, and -1 fixes a mistake.
  - Two boxes per speaker: "Outstanding expressions" and "Could be said better".
  - If the Word of the Day is not set yet, the Grammarian can set it. Once set, a collapsed example introduction of the role is shown.
  - A live report per person, showing the top two filler words and the Word of the Day count.
  - New table topic speakers from the timer appear within 5 seconds.
- **General Evaluator**:
  - Notes per meeting part, in agenda order: Setup, Meet and Greet, Opening, Toastmaster, Break, Table Topics Master, each evaluator, Ah-Counter, Grammarian, Timer, Closing and Overall impression.
  - Three guiding questions per part for inspiration.
  - Notes save while typing.
- **Audience feedback**: anonymous "What did they do great?" and "Where do they have potential?" for each prepared speech. No login needed. It is protected by a form nonce, a honeypot field and rate limiting.
  - Optional 1 to 5 stars on the 8 criteria of the evaluation form (Clarity, Vocal Variety, Eye Contact, Comfort Level shown first, the other 4 under "More"). A second tap on the chosen star clears the row.
  - The audience result per criterion is the median (with an even count the lower of the two middle values) and is only shown once at least 3 people rated it. The number of ratings is never shown.
- **Speech Evaluator**: the evaluation is saved as data (1 to 5 stars per criterion, a comment each and "Try this next time") in `feedback.ratings`, plus a readable copy in `body` for the e-ink report and the club manager's e-mails. Evaluations saved as plain text before still display.

The tools are mobile first and follow the site theme, including dark style variations.

### In wp-admin

| Meeting results | Agenda editor |
| --- | --- |
| ![Meeting results](docs/screenshots/admin-results.png) | ![Agenda editor](docs/screenshots/admin-agenda.png) |

| Settings | Members |
| --- | --- |
| ![Settings](docs/screenshots/admin-settings.png) | ![Members](docs/screenshots/admin-members.png) |

- **Meetings**: every new meeting starts from the standard agenda.
  - Pick people from the member list.
  - Speakers get a speech title.
  - Times show the agenda point's default as a placeholder; type over them to change a time for one meeting.
  - Drag rows to reorder them. Click a meeting's date to open its results.
- **Meeting result**: one table along the agenda showing:
  - the planned start of each point;
  - the real time, as a badge coloured by result (green within, red more than 30 s under or over);
  - the timing window;
  - the Grammarian's filler words, outstanding expressions and what could be said better;
  - the Word of the Day count;
  - the General Evaluator's notes.

  Each group of columns can be switched on and off. Below the table, each speech gets a card with the evaluator's stars and the audience's stars side by side (never combined), then the evaluator's comments; audience feedback is merged into one card per speaker.
- **Members**: name, Toastmasters ID (the tmclub.eu user ID), membership (active, drifting, inactive, paused until a date, departed) and mentor (read from easy-Speak, not editable here). The agenda editor's Person field is a dropdown of members. The club manager syncs members from tmclub.eu (easy-Speak) every time it sees them in a meeting; the list shows when each member was last synced.
- **Settings**:
  - Change the shared password for the meeting tools.
  - How many missed meetings make a member drifting or inactive, and how many days members (not seen in a meeting) and feedback are kept before they are deleted.
  - Edit the agenda points: name, category, default green / yellow / red times, whether the timekeeper times them, and their order (drag to change it).

### Housekeeping

- **Meet and Greet** takes 15 minutes and is the first point on the agenda: the meeting start (from tmclub.eu) is when Meet and Greet begins.
- A meeting is marked **Completed** automatically 30 minutes after its planned end (start time plus all agenda times).
- **Audience and evaluator feedback is deleted 7 days after it was given** (days set in *Settings*): it is for the speaker to read after the meeting, not to keep. The feedback card shows the date.
- **Members not seen in a meeting for 270 days (9 months) are deleted** (days set in *Settings*, checked once a day). Adding a member by hand counts as seeing them. Paused members are kept.
- **Membership**: new members are active, or inactive / departed when easy-Speak says so on the first sync. Later syncs do not overwrite it. An active member who misses 3 completed meetings becomes drifting, and after 8 inactive (both set in *Settings*); attending makes them active again. A paused member becomes active on the chosen date. Departed only changes by hand.

## Install

Needs WordPress 6.9 or newer (it uses the Abilities API) and PHP 7.4 or newer.

1. Zip the plugin folder itself (not its contents): `zip -r tm-meeting-tools.zip tm-meeting-tools`.
2. In wp-admin go to *Plugins > Add New > Upload Plugin*, choose the zip, then install and activate it. On hosts without uploads, copy the folder to `wp-content/plugins/` and activate it there.
3. In *Meeting Tools > Settings*, set the **password for the meeting tools** and check the agenda point times.
4. In *Meeting Tools > Members*, add the club members.
5. In *Meeting Tools > Meetings*, create the next meeting and fill in the people.
6. Add the blocks below to pages.

To update, upload the new zip the same way ("Replace current with uploaded"). Database changes run automatically. Deleting the plugin in wp-admin removes its tables and options.

## Blocks and shortcodes

| Block | Shortcode | Shows |
| --- | --- | --- |
| Meeting agenda and tools | `[tm_meeting]` or `[tm_meeting id="12"]` | The agenda plus tabs for the Timer, Ah-Counter and General Evaluator (after unlocking). |
| Speech feedback form | `[tm_feedback_form]` | Only the anonymous audience form, which works well behind a QR code. |
| – | `[tm_next_meeting]`, `[tm_next_meeting format="H:i" empty="soon"]` | The next meeting's date (default format `l j F`, e.g. "Monday 7 December") as plain text, for sentences such as a thank-you page. `empty` is shown when no meeting is planned. |
| – | `[tm_next_meeting_card address="Grynbodgatan 20, Malmö" button_text="Visit a free meeting" button_url="/visit" note="Free for guests" on_dark="1" empty="Every second Monday"]` | A card with the next meeting's date, "Doors open" time (the meeting start), theme, address (linked to a map), a button and an "Add to calendar" (.ics) download. All attributes are optional; `on_dark` gives white text for a dark hero image. Without `empty`, nothing is shown when no meeting is planned. Pages with the card are excluded from page caches, so the date is never stale. |
| Meeting results (private) | `[tm_meeting_report]` | The results with meeting and person filters. It only renders for admins, or on a page protected with a WordPress page password. |

Without an ID, the blocks show the next meeting, or the latest one if none is coming up. `?tm_meeting=ID` picks another meeting. You can link straight to a tab: `/meeting/#timer`, `#ah-counter`, `#feedback` (General Evaluator) or `#audience`.

## Reports on e-ink readers (OPDS, test mode)

The Timekeeper, Grammarian, Speech Evaluators and General Evaluator can give their report from an e-ink reader instead of a phone. Each report is an EPUB with the same data as the live report on the meeting page, one short page per screen. Readers fetch the reports from an OPDS catalog, which KOReader, Librera and most other e-book apps can open.

### Using it at a meeting

1. During the meeting, role holders fill in the tools on the meeting page as usual (timer, Ah-Counter, speech evaluation, General Evaluator notes).
2. Shortly before their report, they open the catalog on the reader. It lists one book per report role, for example "Timing report" by the Timekeeper, or "Speech evaluation for Anna" by her evaluator.
3. They tap their report. It downloads and opens, and they read it page by page.
4. Any later change (a new timing, an edited note) gives the report a new version, so tapping it again always gets the newest one.

The catalog shows today's meeting, or the latest past one when there is no meeting today.

| Book | Author | Contents |
|---|---|---|
| Timing report | Timekeeper | Every timed agenda point by section: time, verdict, allowed range. Summary at the end. |
| Ah-Counter report | Grammarian | Word of the Day and how often it was used, then one page per person: top two filler words, Word of the Day count, expressions, things to improve. |
| Speech evaluation for <speaker> | That speaker's evaluator | The saved evaluation: one page per criterion, then "Try this next time". |
| General Evaluator report | General Evaluator | One page per topic in agenda order. Topics without notes are listed together on the last page. |

### Reading cards on a Kobo Clara BW

Reading from a phone at the lectern looks like checking messages. An e-ink reader such as the Kobo Clara BW is about the size of a stack of moderator cards, has a paper-like screen that is easy to read under stage lights, and has no notifications. Dressed up as a card, it looks like you are reading normal moderator cards:

- **A card-style sleeve.** Put the reader in a slim cover or a cardstock or wooden frame shaped like a moderator card, with the club logo on the back. Leave the screen and a tap area free. The audience sees a card, the speaker sees the report.
- **One glance per page.** Each page holds a few lines in a large font, like a cue card. A tap on the right side turns to the next page.
- **One reader per report role.** The club can keep two or three readers that are handed to the Timekeeper, Grammarian and General Evaluator at the start of the meeting.

Setup, once per reader:

1. Install KOReader on the Kobo. Follow the Kobo instructions on the KOReader wiki. KOReader runs next to the normal Kobo software.
2. Connect the reader to the venue's Wi-Fi.
3. In KOReader, open Search (magnifier icon) > OPDS catalog > +, and add:
   - URL: `https://<club site>/wp-json/tm/v1/opds`
   - Username: anything
   - Password: the tools password (Settings > Change password for meeting tools)
4. Copy the two files from `koreader-patches/` in this repo to `.adds/koreader/patches/` on the Kobo (connect it to a computer by USB), then restart KOReader:
   - `2-opds-tap-to-open.lua`: tapping a book downloads it and opens it straight away, always the newest version. Long-press shows KOReader's normal download dialog.
   - `2-opds-autostart.lua`: when KOReader starts, it opens the catalog named in `CATALOG_TITLE` (change it to the name you gave the catalog in step 3).
5. Recommended KOReader settings for the meeting: a large font, and a longer auto-suspend time so the reader does not sleep during a report.

The reader must reach the site over HTTPS. The tools password goes over the network with every request, and the reports contain personal feedback.

### Endpoints

| Route | What |
|---|---|
| `GET /wp-json/tm/v1/opds` | OPDS 1.2 feed for today's meeting, otherwise the latest past one |
| `GET /wp-json/tm/v1/opds/meeting/<id>` | Feed for one meeting |
| `GET /wp-json/tm/v1/epub/<meeting>/<agenda item>/<date>_<role>_v<version>.epub` | The report, built on request |

- **Login**: HTTP Basic Auth with the tools password; any username. Wrong passwords are rate limited; empty passwords (some apps try those first) are not counted.
- **Links** in the feed are relative to the site root, so they work under whatever address the reader used.
- **Versions**: the file name and EPUB identifier carry the time the report last changed, so readers download a new file after every change. Old links redirect to the current version.
- **Apache with CGI/FastCGI** drops the `Authorization` header. If the reader keeps asking for the password, add `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` to `.htaccess`.
- Speech evaluations are deleted after the days set in Settings, so that book is empty afterwards.
- Local testing: `tests/opds-demo.php` creates a complete demo meeting dated today (see Tests). On a phone in the same network, use the computer's IP instead of `localhost`: `http://<computer IP>:8087/wp-json/tm/v1/opds`, password `club2026`.

### Files of this feature (to remove it)

The feature changes no existing tables or behaviour. It only reads the plugin's data through the existing classes (`TMMT_Meetings`, `TMMT_Results`, `TMMT_Roles`, `TMMT_Auth`, `TMMT_Report_View`).

New files:

| File | What |
|---|---|
| `tm-meeting-tools/includes/opds/class-tmmt-opds.php` | REST routes, Basic Auth, versions, raw XML/EPUB output |
| `tm-meeting-tools/includes/opds/class-tmmt-opds-reports.php` | The four report books (PHP ports of the JS live reports) |
| `tm-meeting-tools/includes/opds/class-tmmt-opds-agenda.php` | Agenda matching shared by the reports (sections, evaluators, GE topics) |
| `tm-meeting-tools/includes/opds/class-tmmt-opds-epub.php` | EPUB writer (ZipArchive) |
| `tm-meeting-tools/includes/opds/class-tmmt-opds-feed.php` | OPDS Atom feed |
| `tests/opds-smoke.php` | Smoke test |
| `tests/opds-demo.php` | Demo meeting for trying it on a device |
| `koreader-patches/2-opds-tap-to-open.lua` | KOReader patch: tap to download and open |
| `koreader-patches/2-opds-autostart.lua` | KOReader patch: open the catalog on start |

Changed files:

| File | Change |
|---|---|
| `tm-meeting-tools/tm-meeting-tools.php` | One comment, `require_once ... includes/opds/class-tmmt-opds.php` and `TMMT_OPDS::init();` |
| `tm-meeting-tools/uninstall.php` | `tmmt_opds_versions` added to the deleted options |
| `README.md` | This section and the two test commands under Tests |

Data in the database: the option `tmmt_opds_versions` (report versions) and the rate limit transients `tmmt_rl_opds_*`. No tables.

To remove the feature: delete the new files, undo the changes above, then delete the option with `wp option delete tmmt_opds_versions`. On readers, delete the two patches from `koreader/patches/`.

## Known limitations

- **Only active members are covered by the member progress and mentoring features.** Two groups have no process yet:
  - **Guests:** nothing follows up after a visit (thank-you, invitation to answer a Table Topic, membership offer after the second or third visit, personal chat with an officer).
  - **Drifting, dormant and leaving members:** nothing notices when a member stops coming, keeps declining roles or lets the membership run out, and there is no check-in, "we miss you" message or offboarding. Officers handle these cases by hand.

## How it works

- **Role holders are not WordPress users.** One shared password sets a cookie for 14 days. Changing the password signs out every phone. Wrong attempts are rate limited.
- **Every action is a WordPress ability** (`tm-meeting-tools/<name>`, all `show_in_rest`). The front-end tools call the same abilities through `/wp-json/wp-abilities/v1/abilities/<name>/run`, so permissions are decided in one place. Reads use GET (`?input[key]=value`), deletes use DELETE, and everything else uses POST with `{"input": {...}}`.
- **Data** lives in custom tables (prefix `wp_tmmt_`): `role_types` (agenda points), `members`, `meetings`, `agenda_items`, `timings`, `filler_counts`, `feedback`. Removing an agenda item keeps its results under the person's name. Deleting a meeting deletes its results.
- **Member progress data** (DB version 10, filled by the club manager sync and later by the progress page): `meeting_attendance` (answer and attendance per member and meeting), `goals`, `survey_answers`, `busy_periods`, `resources` (the club's links per recommendation topic), `email_queue`, `requests` (forgot-link and take-role work for the club manager) and `member_summary` (precalculated per member and path). Results (`agenda_items`, `timings`, `filler_counts`, `feedback`) carry the member's Toastmasters ID (`tm_id`) next to the name; the upgrade links existing rows whose name matches exactly one member.

### Abilities

Permission: *public* means anyone; *tools* means the tools cookie or an admin; *admin* means `manage_options` (change it with the `tmmt_manage_capability` filter).

| Ability | Permission | What it does |
| --- | --- | --- |
| `list-meetings`, `get-meeting` | public | Meetings and a full agenda with resolved timing. `get-meeting` without an ID returns the current meeting. |
| `create-meeting`, `delete-meeting` | admin | Create (optionally from the standard agenda) or delete a meeting with all its results. |
| `update-meeting` | admin; tools for the Word of the Day only | Change date, time, theme, Word of the Day or status. |
| `add-agenda-item` | admin; tools for table topic speakers | Add an agenda item, at the end or after a given item. |
| `update-agenda-item` | admin; tools to mark table topic guests or rename speakers added on the day | Change role, person, speech title, timing or the guest flag. |
| `remove-agenda-item`, `reorder-agenda-items` | admin | Remove or reorder agenda items. |
| `list-role-types` | public | Agenda points, categories, speech categories and filler words. |
| `create-role-type`, `update-role-type`, `delete-role-type` | admin | Manage agenda points. |
| `get-tools-status`, `unlock-tools`, `lock-tools` | public | Tools password and cookie. |
| `record-timing`, `clear-timing`, `get-timing-report`, `complete-meeting` | tools | Timer results. Recording again replaces the earlier time. |
| `save-filler-counts`, `list-filler-counts`, `delete-filler-counts` | tools | Grammarian counts, outstanding expressions and language to improve, one record per agenda item. |
| `save-general-evaluation`, `list-general-evaluation` | tools | The General Evaluator's notes per meeting part. |
| `submit-feedback` | public with the form nonce (audience); tools (evaluation) | Typed feedback. |
| `list-feedback`, `delete-feedback`, `get-results` | admin | All feedback and results for a meeting and/or person. |
| `list-members` | admin | Members with Toastmasters ID (tmclub.eu user ID) and when they were last synced. |
| `set-mentors` | admin | Replace all mentors with those from tmclub.eu (`{"mentors": [{"tm_id", "mentor_tm_id", "mentor_name"}]}`). |
| `sync-members` | admin | Add or update members from tmclub.eu (`{"members": [{"tm_id", "name", "membership"?, "attended_on"?}]}`) and mark them as synced now. Matches by Toastmasters ID, then by name among members without one. |

Example with WP-CLI:

```bash
wp eval 'print_r( wp_get_ability( "tm-meeting-tools/get-meeting" )->execute( array() ) );'
```

Example over REST, using an application password over HTTPS:

```bash
curl -u admin:APP_PASSWORD -H 'Content-Type: application/json' \
  -d '{"input":{"date":"2026-12-07","theme":"Winter","template":"standard"}}' \
  https://example.org/wp-json/wp-abilities/v1/abilities/tm-meeting-tools/create-meeting/run
```

### Filters

- `tmmt_manage_capability`: who counts as an admin (default `manage_options`).
- `tmmt_filler_words`: the Ah-Counter buttons.
- `tmmt_speech_categories`: speech types and their times.
- `tmmt_feedback_rate_limit`: audience submissions allowed per 5 minutes per IP (default 40, generous because the room shares one Wi-Fi).

## Development

The repo holds the plugin (`tm-meeting-tools/`), a Docker setup, the tests and the KOReader patches for the e-ink reports (`koreader-patches/`).

```bash
docker compose up -d     # WordPress 7.0 + MariaDB on http://localhost:8087 (WP_DEBUG on)
docker compose run --rm cli wp core install --url=http://localhost:8087 --title="TM local" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
docker compose run --rm cli wp rewrite structure '/%postname%/'
docker compose run --rm cli wp plugin activate tm-meeting-tools
```

The plugin folder is mounted into the container, so edits show up on reload. If WordPress cannot read the plugin, run `chmod -R o+rX tm-meeting-tools`.

### Tests

```bash
# Demo data: a meeting with people, the pages /meeting/ /feedback/ /results/
# (page password board2026) and the tools password club2026. Deletes all existing meetings.
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/seed.php

# Abilities, run inside WordPress
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/abilities-smoke.php

# OPDS feed and EPUBs (creates a meeting dated today and deletes it again; TMMT_KEEP=1 keeps it)
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-smoke.php

# OPDS demo: a complete meeting dated today with every role, timings and reports, to try on a reader
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-demo.php

# Browser end to end at phone width (needs Playwright: PLAYWRIGHT=/path/to/playwright/index.mjs)
node tests/e2e.mjs http://localhost:8087 ./screenshots
node tests/rest-and-editor.mjs http://localhost:8087 ./screenshots
node tests/dark.mjs http://localhost:8087 ./screenshots dark
```

If you lock yourself out of the tools while testing: `docker compose run --rm cli wp transient delete --all`.

## License

GPL-2.0-or-later, like WordPress itself. See [LICENSE](LICENSE) for the GNU General Public License version 2.
