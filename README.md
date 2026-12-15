# TM Meeting Tools

A WordPress plugin that runs a Toastmasters club meeting from the phones in the room: the agenda, the timer, the Ah-Counter, the General Evaluator's notes and anonymous speech feedback from the audience. Afterwards, everything comes together on one results page per meeting.

It was built for [Malmö Toastmasters](https://malmo-toastmasters.com) but works for any club. It needs no app and no accounts for role holders: people open the meeting page and unlock the tools with one shared club password.

| Agenda | Timer | Ah-Counter | General Evaluator | Audience feedback |
| --- | --- | --- | --- | --- |
| ![Agenda](docs/screenshots/agenda.png) | ![Timer](docs/screenshots/timer.png) | ![Ah-Counter](docs/screenshots/ah-counter.png) | ![General Evaluator](docs/screenshots/general-evaluator.png) | ![Audience feedback](docs/screenshots/audience-feedback.png) |

## Features

### On the meeting page (phones)

- **Agenda**: the meeting split into Meet and Greet, Introduction, Speeches, Break, Table Topics and Feedback, with the planned start time of each part (easy-Speak's for synced meetings, otherwise added up from the agenda). The meeting text above it shows two lines, with "Show more" for the rest. Speaker slots without a speaker, and open evaluator slots beyond one per speech, take no time (the easy-Speak sync leaves them off the agenda altogether; one of each always stays), and Table Topic speakers are part of the Table Topics Master's 11 minutes. Each prepared speech has a "Give Feedback" button.
- **Timer** (timekeeper):
  - Steps through the timed agenda points, with Previous / Next buttons and a dropdown to jump.
  - Tap to start and stop, with a full-screen green / yellow / red signal and vibration on every colour change. The screen stays awake.
  - Each time is saved when you stop. The clock survives a locked phone or a reload.
  - During Table Topics, typing a new speaker's name adds them to the agenda straight away. The name field suggests the club members (type to filter, or tap it for the whole list). Any other name is a guest, who is timed but not rated.
  - A live timing report below the timer, grouped by agenda section.
- **Grammarian** (Ah-Counter and Grammarian in one):
  - One large button per filler word (ah, um, er, so, like, and, you know, well, repeat) plus a button for the Word of the Day. Every tap saves on its own, and -1 fixes a mistake.
  - Two boxes per speaker: "Outstanding expressions" and "Could be said better".
  - If the Word of the Day is not set yet, the Grammarian can set it. Once set, a collapsed example introduction of the role is shown.
  - A live report per person, showing the top two filler words and the Word of the Day count.
  - New table topic speakers from the timer appear within 5 seconds.
- **General Evaluator**:
  - 1 to 5 stars for every meeting part and role (required before moving on, not for roles the meeting doesn't have, none for the General Evaluator). The stars show in the live report, the meeting results, the e-reader report, the member's recap e-mail and meeting history, and per role over time in the *Roles* chart on the progress page, with the median behind each role. Parts that belong to nobody (such as Setup or Break) show in the meeting results only.
  - Notes per meeting part, in agenda order: Setup, Meet and Greet, Opening, Toastmaster, Break, Table Topics Master, each evaluator, Ah-Counter, Grammarian, Timer, Closing and Overall impression.
  - Three guiding questions per part for inspiration.
  - Notes save while typing.
- **Audience feedback**: anonymous "What did you like?" and "What would make it even better?" for each prepared speech. No login needed. The form answers at once and sends in the background, keeping the text on the device and retrying until the server confirms (for up to a week, silently). It is protected by a form nonce, a honeypot field and rate limiting.
  - Optional 1 to 5 stars on six criteria of the evaluation form a listener can judge, in plainer words, under "What was your impression?". A second tap on the chosen star clears the row.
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
- **Members**: name with the member's club offices as small chips (President, VPE, VPM, VPPR, Secretary, Treasurer, SAA; read-only, synced daily from easy-Speak), Toastmasters ID (the tmclub.eu user ID), membership (active, drifting, inactive, paused until a date, departed) and mentor ("No mentor" marks members without one). The agenda editor's Person field is a dropdown of members. The club manager syncs members from tmclub.eu (easy-Speak) every time it sees them in a meeting; the list shows when each member was last synced.
  - **Add member** and each member's **Edit** open a dialog for name, Toastmasters ID, membership, pause date, mentor and feature flags; it saves that one member. A mentor picked here is replaced by easy-Speak's at the next member sync. **Delete** asks first; meetings keep the name.
  - For the VPE, under each member: last speech and attendance ("attended 5 of last 8"), goal status (on track, needs a push, off track, done) and the next recommendation, so you see who needs attention without opening every page.
  - **Send new personal link**: makes a new link to the member's progress page and e-mails it ("older links no longer work"). The old link stops working at once. Shows when the last link was sent.
  - **Try out (feature flags)**: one switch per outgoing action, off by default, set in the dialog; the ones that are on show under the member (see *Feature flags* under [How it works](#how-it-works)).
- **Settings**:
  - Change the shared password for the meeting tools.
  - How many days members (not seen in a meeting) and feedback are kept before they are deleted.
  - Edit the agenda points: name, category, default green / yellow / red times, whether the timekeeper times them, and their order (drag to change it).
  - **E-mails and member progress**: one switch per recap section and per e-mail type, how often the goal e-mail goes out, how long feedback of members who share it with their mentor is kept, how many upcoming meetings the club manager syncs and how far back it loads past meetings. See [E-mails](#e-mails-and-when-they-go-out).
  - **Offboarding reminders**: three stages, each with "after N missed meetings in a row" (defaults 3, 6, 8; the numbers must go up), each stage is a card (heading, description, then the number and "Send to"; a reminder with nobody ticked is off, there is no separate on/off box) and "Send to" (the member's mentor, President, VP Membership, VP Education; several allowed). Stage 1 and 3 are also the numbers that make a member drifting and inactive, so status and e-mail always agree; switching a reminder off never stops the status change. Saving never mails anyone about a streak they already have.
- **Recommended resources**: the club's own links behind each topic the tips know (speech skills such as "Vocal variety", the roles, Pathways levels 1 to 5). Per topic any number of resources (title, link, optional note such as "4 min"), in the order you drag them. A link can be any URL: a video, a PDF or a section of a club page. Topics are fixed: none can be added or renamed (no rule would point to them). The plugin ships no content: a topic without resources is never recommended.
- **E-mail log**: every e-mail that was queued, skipped, sent, retried or failed, with its full text, per day for the last 30 days.

### Member progress page

A read-only page per member, mobile first, opened with a personal link (`[tm_progress]`, see below). It only reads the WordPress database; nothing is fetched from easy-Speak while someone waits.

One page, with a settings gear next to the heading (tabs "General" and "Roles and speeches", the survey's questions; the survey page itself is opened from e-mail links). From the top: the path dropdown (only the member's own paths; `&path=<id>` in the link opens one), the goal card (goal and date in the heading, "Change goal", a full-width bar for the level being worked on, status, the recommendations (what to do next with a check button that signs up right away (members with the take-role flag; an easy-Speak link otherwise), and what to improve, linked to its resource) and "Show progress details" with the next project and every level), charts (a pie of all speeches and roles held, shares written in the slices, hover or tap one for how often and when last, speech ratings, all filler words per minute with one line for speeches and one for Table Topics, from 3 talks with data; every date is labelled and pointing or tapping near one shows its date and both values), roles held ("3x Toastmaster") and, last, an accordion of the member's meetings (date, theme, roles with their stars: a speech one rating halfway between evaluator and audience, a role the General Evaluator's; opened: timing, ratings side by side, notes, tips). "Export data" on that card downloads the member's own meetings as CSV, one row per meeting and one value per column. Progress is calculated by the plugin from the synced speeches and the built-in Pathways structure (all 11 paths), never read from or written to easy-Speak. Base Camp is TI's own system: the page says "speeches given", never "completed".

- **Survey**, pre-filled with the last answers: how often to take a role (every meeting, every second or every third) once per member; recommendations keep that many meetings between roles; per path the goal (complete a level, complete the path, give N speeches, hold a role for the first time, be ready for an event, compete in a contest) with a deadline, notes for the mentor, how often to give a speech, a role to try next and one to avoid. A contest goal is marked done by hand.
- **Settings** (a dialog; a tick saves right away): "My mentor may see the feedback I get for my speeches" (off by default), "Send me meeting recaps", and for mentors and the President, VPM and VPE "E-mails about my mentees" (it also covers the offboarding reminders). "Change goal" opens a dialog too.
- **Mentor view**: a mentor has a second button next to the gear. It opens a dialog with one card per mentee; a card shows that mentee's page in the same dialog (no survey answers). Feedback texts and stars only show when the mentee shares them, otherwise "Not shared". The mentor can change the mentee's goal, nothing else.
- **Personal link**: `/progress/<14 random characters>/`. The code stays in the address and no cookie is set. Wrong codes are limited to 10 per IP in 15 minutes. "Forgot your link?" asks for the easy-Speak username; the answer is always the same, whether the name is known or not. Limits: once per username per hour, 3 per username, 5 per IP and 30 for the whole site per day. The club manager looks the username up in easy-Speak and the new link goes to the member's easy-Speak e-mail address (this also replaces the old link).

### E-mails and when they go out

The plugin never sends e-mail itself: it queues it, and the club manager sends it through easy-Speak (see [Known limitations](#known-limitations)). Nothing goes out unless the e-mail is switched on in *Settings* **and** the member it reaches has the feature flag.

| E-mail | Goes to | When |
| --- | --- | --- |
| Meeting recap | Everyone with a role, speech, time, filler count or feedback at the meeting | About 15 minutes after the meeting is marked Completed (it is marked 30 minutes after its planned end), for meetings up to 3 days old. Sections: timing, evaluator stars and notes, evaluator's tip, audience stars and notes, the General Evaluator's notes on the role, filler words, Word of the Day and Grammarian notes, tips and next step (one action, led in by the goal status), the "Yes, I'll take it" link. Only sent if an enabled section has something for the member; the member can switch recaps off on their page. |
| Toastmaster preparation | The Toastmaster of the evening | 5 days before (right away when they sign up later). Speakers with title and evaluator, members to invite while a speech slot is open, a checklist and a link to the preparation page. Replaces the first-time role e-mail for this role. |
| Missing speech details | A speaker without an evaluator, speech title or description | 36 hours before the start. Once per meeting. |
| First-time role | The member taking a role they never held in a synced meeting | 4 days before the meeting (Grammarian 6 days, for the Word of the Day), or right away when they sign up later. Once per member and role, ever. Not for Speaker or Table Topics. Not sent if they dropped the role before. |
| Update your goals | The member, one e-mail with one link per path | Every N months (default 3), but not within 6 weeks after they changed a goal or answered the survey. |
| Your mentee updated their goals | The mentor | When the mentee changes a goal or the survey; at most one per mentee per day, never when the mentor made the change. |
| A goal is off track | The mentor | When a goal's status gets worse (on track → needs a push, needs a push → off track, on track → off track), once per change. |
| Personal link | The member | When the VPE clicks "Send new personal link" (no flag needed) or after a forgot-link request. |
| Offboarding 1: encourage | The member's mentor (default; set in *Settings*) | In the daily job once a member missed 3 meetings in a row (they become drifting). Asks to reach out personally, say they were missed, and invite them back with an easy role. |
| Offboarding 2: check in | Mentor and President (default) | After 6 missed meetings. Asks for a real conversation: the reasons, and the options (a break with a pause date in the member's Edit dialog, coming less often, another club, a supporter role). |
| Offboarding 3: inactive | President, VPM and mentor (default) | After 8 missed meetings (they become inactive). Asks for a final conversation, a personal thank-you, staying in touch with their consent (recorded in easy-Speak) and keeping the door open, then to set them inactive in easy-Speak. |

**Preparation e-mails.** Both go out from 09:00 site time. Officers edit subject and text under *Meeting Tools > Settings* (placeholders listed there, "Reset to default" per e-mail). The Toastmaster e-mail links to the published page with the address `toastmaster-of-the-evening`, or to the address set there; its starting content is in [docs/toastmaster-of-the-evening-page.html](docs/toastmaster-of-the-evening-page.html) (paste it into the code editor of a new page).

**Level finished reminder.** When a member gave the last speech of a Pathways level (as on their progress page), the daily job e-mails them to submit the level in Base Camp and the VP Education to approve it. Base Camp has no API, so the plugin cannot mark it there. Once per member, path and level, only for levels finished in the last 14 days, and only to recipients with the `email_level_complete` flag. Switch it off under *Settings → E-mails* ("Level finished reminder").

**Offboarding reminders.** Nothing is ever sent to the absent member. Every reminder starts with the member's facts (meetings missed in a row, last meeting attended, last role or speech, mentor, a link to the member in wp-admin) and then lists what to do, in plain words. Each recipient needs the `email_offboarding` flag and "E-mails about my mentees" on. A reminder goes out once per streak and only for the highest stage reached (someone who jumps from 2 to 9 missed meetings only gets the stage 3 e-mail); the next streak after the member comes back starts at stage 1 again. A recipient who resolves to nobody (no mentor, nobody holds VPM) is logged once in the E-mail log, not replaced by someone else: tick a board role as well if you want a safety net. The same person ticked twice (a mentor who is also President) gets one e-mail. Paused and departed members get no reminders, and an officer who set someone inactive by hand gets no stage 1 or 2 e-mail about them. The plugin does not change easy-Speak: setting someone inactive there stays a manual step.

**"Yes, I'll take it".** The recap's next step (a role or a speech slot) can carry a "Yes, I'll take it" link; for a speech slot the member fills in the title and description later in easy-Speak. It opens `/?tmmt_take=<code>`, a small page outside the theme. The code is single use, bound to one member, meeting and role slot, and runs out when the meeting starts. The page first checks the synced meeting: already taken → "Sorry, this role was just taken" plus a link to the meeting's easy-Speak sign-up page. Otherwise the member confirms (a plain link click never books anything, because mail apps open links on their own), the club manager assigns the role in easy-Speak and reads the meeting again, and the page shows "Done!", "taken" or "That didn't work, please sign up on easy-Speak". This takes up to a minute while the club manager polls every minute. Without the `take_role` flag there is no link.

### Housekeeping

- **Meet and Greet** takes 15 minutes and is the first point on the agenda: the meeting start (from tmclub.eu) is when Meet and Greet begins.
- A meeting is marked **Completed** automatically 30 minutes after its planned end (start time plus the planned agenda times).
- **Audience and evaluator feedback is deleted half a year (183 days) after it was given** (days set in *Settings*). The feedback card shows the date.
- **Members not seen in a meeting for 270 days (9 months) are deleted** (days set in *Settings*, checked in the daily job). Adding a member by hand counts as seeing them. Paused members are kept.
- **Membership**: new members are active, or inactive / departed when easy-Speak says so on the first sync. Later syncs do not overwrite it. An active member who misses 3 completed meetings in a row becomes drifting, and after 8 inactive (stage 1 and 3 of the offboarding reminders in *Settings*); attending makes them active again. A paused member becomes active on the chosen date. Departed only changes by hand. Checked in the daily job.
- **A meeting only counts as missed once its attendance is final**: when officers closed it in easy-Speak (the club manager then sends `attendance_final`) or 7 days after the meeting, whichever comes first. Before that only RSVPs and role holders are known, and someone who came without an RSVP would look absent. So drifting and inactive (and the reminders) can come up to a week after the meeting. Imported meetings and meetings not held yet never count.
- **Daily job** (WP-Cron event `tmmt_daily`, about 04:00 site time): refresh memberships, delete members not seen for too long, recalculate every member's summary, queue the offboarding reminders, in that order. While the club manager is pushing data (lock `tmmt_sync_lock`, set by the sync abilities for 10 minutes) it waits 15 minutes and tries again. Set up a real server cron for it, see [Install](#install).

### WhatsApp

*Meeting Tools > Settings > WhatsApp* connects the club's WhatsApp number through [Green API](https://green-api.com) and posts to the club group:

- **Connect / disconnect** with a QR code. The webhook is set up after login and removed on disconnect. If the instance is in use by another site, you have to click *Take over*.
- **Club group**: only groups where the number is an admin, the most recently active first.
- **Members**: match each member to a person in the group.
- **Posts**: seven days before a meeting an announcement and a poll of the open roles (closes 4½ hours before); four hours before a second poll for what is still open (closes when the meeting starts).
- **Votes** book roles through the club manager, only for members with *Booking roles* switched on. Changing or removing a vote gives back what that vote booked. The bot never sends private messages: someone who was too late is mentioned in the group.

If the Green API monthly allowance is used up when the announcement or role poll is due, the VP Education gets an e-mail with the theme, description, message and poll, to post and follow up by hand. The VP Education is also e-mailed (once per person and meeting) when someone votes whose WhatsApp account is not matched to a member. A message whose sending ends without a clear answer is not retried by itself, because it may have been posted: check the group, then press Retry.

Posting starts as soon as a club group is chosen. Member WhatsApp ids are stored: say so on the privacy page and tell the group that a bot reads poll votes.

### Speeches: which meeting, and in what order

- **Which meeting**: a speech taken with the poll's *Speaker* option or the *Take this role* button goes to the next meeting with fewer than 4 speeches and a free slot on easy-Speak, starting from the one asked about. If that is another day than the poll's, the group is told ("@Anna your speech is on 12 Jan"). Removing the vote gives the slot back wherever it was booked. A speech the member requested in easy-Speak is used, so title and project come with it.

The two switches under *Meeting Tools > Settings > Speeches* are **off** by default:

- **Order speakers by experience**: least experienced first (highest Pathways level, then speeches done in that path, then who signed up first). Speakers are moved on easy-Speak, each evaluator moves with their speaker, and one group message names who moved. It moves speakers up to the start of the meeting. On by default. An order is asked for once: what an officer changes by hand afterwards stays until the speakers change.
- **Schedule speech requests from easy-Speak**: requested speeches are booked into the next meeting with room, oldest request first, not before the member's first preferred date. On by default. Only for members with *Booking roles*, one upcoming speech per member, and each request only once.

Setup:

1. In *Meeting Tools > Settings*, enter the API URL, instance ID and token. Or set them in `wp-config.php` (values saved in Settings win):

   ```php
   define( 'GREEN_API_URL', 'https://....api.greenapi.com' );
   define( 'GREEN_API_INSTANCE_ID', '...' );
   define( 'GREEN_API_TOKEN', '...' );
   ```

2. Run the server cron every **minute** (instead of the 15 minutes under [Install](#install)).
3. The site must be reachable from the internet, so Green API can deliver the votes.

## Install

Needs WordPress 6.9 or newer (it uses the Abilities API) and PHP 7.4 or newer.

1. Zip the plugin folder itself (not its contents): `zip -r tm-meeting-tools.zip tm-meeting-tools`.
2. In wp-admin go to *Plugins > Add New > Upload Plugin*, choose the zip, then install and activate it. On hosts without uploads, copy the folder to `wp-content/plugins/` and activate it there.
3. In *Meeting Tools > Settings*, set the **password for the meeting tools** and check the agenda point times.
4. In *Meeting Tools > Members*, add the club members.
5. In *Meeting Tools > Meetings*, create the next meeting and fill in the people.
6. Add the blocks below to pages.
7. Give the daily job (`tmmt_daily`, about 04:00) a real clock instead of visitors. In `wp-config.php`, above "That's all, stop editing!":

   ```php
   define( 'DISABLE_WP_CRON', true );
   ```

   and on the server a cron line that calls `wp-cron.php` every 15 minutes (it runs only what is due; 15 minutes also covers the job's retry after a sync):

   ```
   */15 * * * * curl -fsS https://example.org/wp-cron.php?doing_wp_cron >/dev/null 2>&1
   ```

   or, with WP-CLI on the server: `*/15 * * * * cd /path/to/wordpress && wp cron event run --due-now >/dev/null 2>&1`. Without this the job still runs, but only when someone visits the site after 04:00.

To update, upload the new zip the same way ("Replace current with uploaded"). Database changes run automatically. Deleting the plugin in wp-admin removes its tables and options.

## Blocks and shortcodes

| Block | Shortcode | Shows |
| --- | --- | --- |
| Meeting agenda and tools | `[tm_meeting]` or `[tm_meeting id="12"]` | The agenda plus tabs for the Timer, Ah-Counter and General Evaluator (after unlocking). |
| Speech feedback form | `[tm_feedback_form]` | Only the anonymous audience form, which works well behind a QR code. |
| (none) | `[tm_next_meeting]`, `[tm_next_meeting format="H:i" empty="soon"]` | The next meeting's date (default format `l j F`, e.g. "Monday 7 December") as plain text, for sentences such as a thank-you page. `empty` is shown when no meeting is planned. |
| (none) | `[tm_next_meeting_card address="Grynbodgatan 20, Malmö" button_text="Visit a free meeting" button_url="/visit" note="Free for guests" on_dark="1" empty="Every second Monday"]` | A card with the next meeting's date, "Doors open" time (the meeting start), theme, address (linked to a map) and a button. All attributes are optional; `on_dark` gives white text for a dark hero image. Without `empty`, nothing is shown when no meeting is planned. Pages with the card are excluded from page caches, so the date is never stale. |
| (none) | `[tm_upcoming_meetings limit="5" empty=""]` | The coming meetings with date, start time, theme ("Club meeting" without one) and the meeting text (two lines, "Show more"). Not page cached. |
| Meeting results (private) | `[tm_meeting_report]` | The results with meeting and person filters. It only renders for admins, or on a page protected with a WordPress page password. |
| (none) | `[tm_progress]` | The [member progress page](#member-progress-page). Put it on one page (e.g. `/progress/`); personal links and e-mails point to the first published page that has it. Without a valid link it shows a short note and the forgot-link form (when that e-mail is switched on). |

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
  - **Members who keep declining roles or let the membership run out:** the offboarding reminders only look at missed meetings. An RSVP "no" still counts as absent (the stage 2 e-mail offers a pause), and nothing notices someone who comes but never takes a role or whose membership runs out.
  - **Board roles are matched by name.** easy-Speak's office names are mapped to President, VPE, VPM, VPPR, Secretary, Treasurer and SAA in `TMMT_Board_Roles::map()`. The map was written without the live roster: check the chips in *Members* after the first daily sync, and add any spelling that shows as an unknown chip (e.g. "VP Membership" spelled another way), or the VPM reminder finds nobody.

- **Sending still needs the club manager.** Daily work (status, deleting old members, summaries, offboarding reminders) runs in the plugin's own cron job `tmmt_daily`, called by a real server cron. Sending does not: easy-Speak has no mail API WordPress could use and allows one e-mail every 3 seconds, so the club manager (the bridge) calls the `tick` ability every minute, which also queues the work due within minutes (recaps, first-time role, goal and mentor e-mails), and sends the queued e-mails through easy-Speak. Queued reminders go out within a minute or two of the daily job. Once easy-Speak has an API and the bridge goes away, the tick's queueing can move into cron too and sending needs a new way out.

- **No votes and no AI summary in recaps.** The meeting tools record no votes (best speaker etc.), and the AI summary of audience notes lives in the club manager, not in WordPress. So recaps show neither; the "Votes won" switch has nothing to show yet.

- **Section ids are added when a page is saved, on the server.** The open block editor doesn't know about them until it is reloaded. If you rename a heading and save again in the same editor session in which it first got its id, it gets a new id from the new text and links to the old one break. Reload the editor after the first save before renaming headings.

- **"First time" means first time in the synced meetings.** Only the last 12 months (the backfill setting) are synced, so a long-time member can get a "first time as Timekeeper" e-mail for a role they did years ago.

## How it works

- **Role holders are not WordPress users.** One shared password sets a cookie for 90 days, renewed on each visit. Changing the password signs out every phone. Wrong attempts are rate limited.
- **Every action is a WordPress ability** (`tm-meeting-tools/<name>`, all `show_in_rest`). The front-end tools call the same abilities through `/wp-json/wp-abilities/v1/abilities/<name>/run`, so permissions are decided in one place. Reads use GET (`?input[key]=value`), deletes use DELETE, and everything else uses POST with `{"input": {...}}`.
- **Data** lives in custom tables (prefix `wp_tmmt_`): `role_types` (agenda points), `members`, `meetings`, `agenda_items`, `timings`, `filler_counts`, `feedback`, plus the member progress tables below. Removing an agenda item keeps its results under the person's name. Deleting a meeting deletes its results.
- **Member progress data** (DB version 11, filled by the club manager sync and later by the progress page): `meeting_attendance` (answer and attendance per member and meeting), `goals`, `survey_answers`, `resources` (the club's links per recommendation topic), `email_queue`, `requests` (forgot-link and take-role work for the club manager) and `member_summary` (precalculated per member and path). Results (`agenda_items`, `timings`, `filler_counts`, `feedback`) carry the member's Toastmasters ID (`tm_id`) next to the name; the upgrade links existing rows whose name matches exactly one member.
  - New columns: `members` (`es_username`, `joined_on`, `link_code`, `link_sent_at`, `recaps_on`, `mentor_mails_on`, `consent_feedback`, `feature_flags`; DB version 15: `club_roles` JSON list of offices, `offboarding_stage` 0-3, the highest reminder stage already handled), `meetings` (`es_meeting_id`, `synced_at`, `sync_hash`, `source` live / imported; DB version 15: `attendance_final`), `agenda_items` (`tm_id`, `es_role_item_id`, `slot`, `path_name`, `level`, `project`), `feedback.ratings` (JSON stars).
  - Speeches older than the synced window come in as *imported* meetings that only hold the speech lines, so path progress sees every speech.
  - `member_summary` is recalculated after a sync that changed something, once a day in the daily job (deadlines move closer without new data) and when the member saves something on the page. The page and the members list only read it. Feedback texts and stars are not copied into it, so the retention rules still apply.
  - Options for the progress features: `tmmt_goal_events` (goal status changes to worse, for the mentor e-mail), `tmmt_take_codes` ("take this role" codes), `tmmt_recap_meetings_done`, `tmmt_recaps_since` (recaps only for meetings from the day the feature first ran), `tmmt_progress_page_id`, `tmmt_email_subject_prefix` (e.g. `[Test] ` on a test site).
- **Recommendations and tips** follow fixed rules in code, no AI: see [docs/recommendations.md](docs/recommendations.md).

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
| `claim-speech-evaluation`, `list-speech-evaluation-claims`, `save-speech-evaluation` | tools | The Speech Evaluator: one phone claims a speech (device token), then saves its stars, comments and tip (`ratings`) plus a readable copy. |
| `list-feedback`, `delete-feedback`, `get-results` | admin | All feedback and results for a meeting and/or person. |
| `list-member-names` | tools | Member names (without departed members), for the timer's table topic speaker field. |
| `list-members` | admin | Members with Toastmasters ID (tmclub.eu user ID) and when they were last synced. |
| `set-mentors` | admin | Replace all mentors with those from tmclub.eu (`{"mentors": [{"tm_id", "mentor_tm_id", "mentor_name"}]}`). |
| `set-board-roles` | admin | Replace all club offices with easy-Speak's member list (`{"members": [{"tm_id", "club_roles": ["President"]}]}`). Members not listed or with an empty list hold none afterwards. Names are normalised (President, VPE, VPM, VPPR, Secretary, Treasurer, SAA); unknown names are kept as sent, easy-Speak's "Member" placeholder is dropped. The club manager calls it once a day. |
| `sync-members` | admin | Add or update members from tmclub.eu (`{"members": [{"tm_id", "name", "membership"?, "attended_on"?, "es_username"?, "joined_on"?}]}`) and mark them as synced now. Matches by Toastmasters ID, then by name among members without one. `es_username` and `joined_on` (Y-m-d) are kept when left out. `list-members` also returns each member's `feature_flags`, `recaps_on`, `mentor_mails_on`, `consent_feedback`. |
| `sync-meetings` | admin | Upsert meetings from easy-Speak, see below. |
| `tick` | admin | Hands out queued e-mails and requests to the club manager, see below. |
| `report-email`, `report-request` | admin | The club manager's result for a queued e-mail or a request, see below. |

#### Abilities for the club manager (bridge)

**`sync-meetings`** input `{"meetings": [Meeting]}`:

```json
{
  "es_meeting_id": "12345", "date": "2027-01-11", "time": "17:45", "theme": "",
  "source": "live", "hash": "sha1-of-what-you-send",
  "items": [
    {"role": "Speaker", "slot": 1, "es_role_item_id": "678", "tm_id": "112036", "person_name": "Alex W.",
     "speech_title": "…", "path_name": "Presentation Mastery", "level": 2, "project": "Active Listening"},
    {"role_type_id": 7, "slot": 2, "es_role_item_id": "678"}
  ],
  "attendance": [{"tm_id": "112036", "answer": "yes", "attended": true}]
}
```

A speech item may carry `green_sec` and `red_sec` (easy-Speak's minimum and maximum); they set that slot's timing, yellow halfway.

- The meeting is matched by `es_meeting_id`; a live meeting without one on the same date (made by hand or by the older sync) is linked. New live meetings start from the standard agenda, imported ones (`source: "imported"`, an old speech outside the synced window) are empty and marked completed.
- Same `hash` as last time: nothing is written (`status: "unchanged"`).
- Each item names its agenda point by `role_type_id` or by `role` (exact agenda point name). A slot is found by `es_role_item_id` + `slot` + agenda point, else it takes the next agenda line of that agenda point no easy-Speak slot holds yet, else a line is added after the last one of that agenda point. Open slots (no `tm_id` / `person_name`) are stored as empty lines, so open roles can be found later. The speech title only fills an empty one. Lines added on the day by the timer are never touched.
- After filling the slots, speaker slots without a speaker and open evaluator slots beyond one per speech are removed (one of each always stays; a slot with a speech title or recorded results stays). A later sync adds them again once someone signs up.
- `section_starts` (`{"intro": "18:00", "speech": "18:21", "break": …, "table_topic": …, "feedback": …, "end": "19:28"}`) sets the planned start of each part; left out keeps what is stored.
- `attendance` replaces the meeting's attendance (`answer`: `yes`, `no`, `maybe` or `""`); leave it out to keep it.
- `attendance_final: true` says officers closed the meeting in easy-Speak, so `attendance` shows who really came. Only then (or 7 days after the meeting) does the meeting count as missed for anyone. Left out keeps what is stored.
- The sync abilities (`sync-meetings`, `sync-members`, `set-mentors`, `set-board-roles`) set the lock `tmmt_sync_lock` for 10 minutes, so the daily job never reads half-pushed data.
- Output: `{"meetings": [{"es_meeting_id", "meeting_id", "status": "created"|"updated"|"unchanged"|"error", "warnings": [], "error": ""}]}`.

**`set-speech-queue`** input `{"speeches": [{"speech_id", "tm_id", "title"?, "project"?, "path"?, "requested_on"?, "preferences"?: ["YYYY-MM-DD"]}]}` replaces the list of speeches requested in easy-Speak that still wait for a meeting. A speaker `take_role` request then has `{"es_meeting_id", "meeting_id", "any": "speaker", "expires", "speech_id"?, "speech_only"?}`.

**`tick`** input `{"limit"?: 10, "requests_limit"?: 10}` (max 50). Runs the `tmmt_tick` action (where due work is worked out and queued), then hands out:

```json
{
  "emails":   [{"id": 4, "tm_id": "112036", "name": "Alex W.", "type": "recap", "subject": "…", "body": "<p>HTML</p>", "tries": 1}],
  "requests": [{"id": 2, "type": "take_role", "tm_id": "112036", "payload": {}, "status": "open", "result": null, "created_at": "…"}],
  "queued": 7,
  "settings": {"sync_upcoming_meetings": 5, "backfill_months": 12}
}
```

Handed-out e-mails and requests are hidden from the following ticks for 10 minutes, so overlapping ticks never send twice; without a result they come back after that.

**`report-email`** input `{"id", "status": "sent"|"failed", "error"?, "retry"?}`. `failed` with `retry: true` puts the e-mail back in the queue (given up after 5 tries). Output `{"id", "status": "queued"|"sent"|"failed", "tries"}`.

**`report-request`** input `{"id", "status": "done"|"failed", "result": {…}}`. Output the request. Per request type:

| Type | `payload` (from WordPress) | `result` (from the club manager) |
| --- | --- | --- |
| `take_role` | `{"es_meeting_id", "es_role_item_id", "slot"}`; `tm_id` is the member to book | `{"status": "assigned"|"taken"|"failed", "holder"?, "error"?}` after assigning the role in easy-Speak and reading the meeting again |
| `release_role` | `{"es_meeting_id", "es_role_item_id", "slot", "any"?}`; with `any` (`speaker` / `evaluator`) whichever slot of that kind the member holds now | `{"status": "released"}` |
| `reorder_speeches` | `{"es_meeting_id", "meeting_id", "order": [tm_id, …], "expires"}`: speakers in the wanted order, evaluators move with their speaker, nothing after `expires` | `{"status": "reordered", "moved": [{"tm_id", "slot"}]}` or `{"status": "failed", "error", "restored"?}` |
| `forgot_link` | `{"username"}` (lower case, as typed); `tm_id` is empty when WordPress doesn't know the username | `{"user_id": "112036"}` or `{"user_id": null}` when easy-Speak has no such user. The next tick sends the new personal link if that member has the `email_forgot_link` flag, otherwise nothing. |

**What a tick does** (each part on every tick unless said): queue meeting recaps for finished meetings; queue first-time role e-mails that are due; turn answered forgot-link requests into personal link e-mails; queue "off track" e-mails for goal status changes; once a day queue the goal e-mails that are due. The daily recalculation of every member's summary and goal status, the membership status and the offboarding reminders run in the daily cron job instead (see Housekeeping).

**E-mail queue.** The plugin never sends e-mail itself. Code queues e-mails with `TMMT_Email_Queue::enqueue( $tm_id, $type, $subject, $html, $dedupe_key = null )`, which refuses (and logs as skipped) unless the e-mail is switched on in *Settings*, the recipient has the matching feature flag (`recap` → `email_recap`, `first_role` → `email_first_role`, `tm_prep` → `email_tm_prep`, `speech_missing` → `email_speech_missing`, `goals` → `email_goals`, `mentor_goals_updated` / `mentor_off_track` → `email_mentor` on the mentor, `offboarding` → `email_offboarding` on the mentor or officer, `level_complete` → `email_level_complete` on the member and the VP Education, `forgot_link` → `email_forgot_link`; `personal_link` needs none) and, for recaps, mentor and offboarding e-mails, the member's own switch (`recaps_on`, `mentor_mails_on`) is on. `offboarding` has no switch of its own in the list: it is on while at least one reminder stage is on.

**E-mail log.** Every queued, skipped, sent, retried or failed e-mail is written with its full text to one file per day in `wp-content/uploads/tmmt-email-log-<random>/` (`.htaccess` deny-all, empty `index.php`, each file starts with `<?php exit; ?>` for servers that ignore `.htaccess`). Files older than 30 days are deleted on each write. *Meeting Tools > E-mail log* shows them.

**Feature flags.** Every outgoing action has a per-member flag, off by default, switched on in a member's dialog in *Members*: `email_recap`, `email_first_role`, `email_tm_prep`, `email_speech_missing`, `email_goals`, `email_mentor`, `email_offboarding`, `email_level_complete`, `email_forgot_link`, `take_role`. Code checks them with `tmmt_member_has_flag( $tm_id, $flag )`.

**Settings** (options): `tmmt_prep_templates`, `tmmt_email_toggles` (one switch per recap section and e-mail type, all on), `tmmt_goal_interval_months` (3), `tmmt_feedback_keep_days_consent` (365: feedback of members who share it with their mentor), `tmmt_sync_upcoming_meetings` (5), `tmmt_backfill_months` (12), `tmmt_offboarding` (per reminder stage `enabled` and `recipients`: `mentor`, `President`, `VPM`, `VPE`), `tmmt_member_drifting_meetings` (3, stage 1), `tmmt_member_checkin_meetings` (6, stage 2), `tmmt_member_inactive_meetings` (8, stage 3).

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

For WhatsApp, put `GREEN_API_URL`, `GREEN_API_INSTANCE_ID` and `GREEN_API_TOKEN` in `.env` (not committed). To try the admin page without a WhatsApp number, copy `tests/wa-fake-mu.php` into the container's `wp-content/mu-plugins/` (remove it afterwards).

The plugin folder is mounted into the container, so edits show up on reload. If WordPress cannot read the plugin, run `chmod -R o+rX tm-meeting-tools`.

### Tests

```bash
# Demo data: a meeting with people, the pages /meeting/ /feedback/ /results/
# (page password board2026) and the tools password club2026. Deletes all existing meetings.
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/seed.php

# Abilities, run inside WordPress
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/abilities-smoke.php

# Member progress data: upgrade, ratings, flags, settings, e-mail queue and log, sync-meetings, tick
# (uses the test account 155341 for feature flags; queued subjects start with "[Test]")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/mentor-data-smoke.php

# Star ratings in the browser (Speech Evaluator and audience form, makes and deletes its own meeting)
node tests/ratings-e2e.mjs http://localhost:8087 ./screenshots

# Member progress: Pathways matching and progress, goal status, filler rates, the recommendation rules,
# personal links and forgot-link, sync changes (made-up members "pg-...", deleted at the end)
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/progress-smoke.php

# Toastmaster and speaker preparation e-mails (made-up members "pm-...")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/prep-mails-smoke.php
# Meeting recap e-mail and "take this role" codes (made-up members "rc-...", queued subjects start with "[Test]")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/recap-smoke.php

# First-time role, goal, mentor and forgot-link e-mails on the tick (made-up members "mm-...")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/member-mails-smoke.php

# "Level finished" reminder (made-up members "lv-...")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/level-mails-smoke.php
# Offboarding reminders, daily cron job, board roles, "attendance is final" (made-up members "ob-...")
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/offboarding-smoke.php

# WhatsApp with a faked Green API (empties the WhatsApp tables, local only)
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/whatsapp-smoke.php

# Speech scheduling and order (made-up members "sp-...", other upcoming meetings are set aside while it
# runs; empties the WhatsApp tables, local only)
docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/speech-order-smoke.php

# Next-meeting card and its .ics
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/next-meeting-card-smoke.php

# Progress page in the browser at phone width (needs a page /progress/ with [tm_progress]): personal link,
# path dropdown, goal, survey, mentor view, forgot-link, no request leaving the site
node tests/progress-e2e.mjs http://localhost:8087 ./screenshots

# "Yes, take this role" page with the three club manager results, plus the # copy-link button
node tests/take-role-e2e.mjs http://localhost:8087 ./screenshots

# OPDS feed and EPUBs (creates a meeting dated today and deletes it again; TMMT_KEEP=1 keeps it)
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-smoke.php

# OPDS demo: a complete meeting dated today with every role, timings and reports, to try on a reader
docker compose run --rm -v $PWD/tests:/tests:ro cli wp eval-file /tests/opds-demo.php

# Browser end to end at phone width (needs Playwright: PLAYWRIGHT=/path/to/playwright/index.mjs).
# e2e.mjs needs seed.php first, which deletes all meetings: back up your wp_tmmt_* tables before.
# Too many test runs lock the tools password: clear it with `wp transient delete --all`.
node tests/e2e.mjs http://localhost:8087 ./screenshots
node tests/rest-and-editor.mjs http://localhost:8087 ./screenshots
node tests/dark.mjs http://localhost:8087 ./screenshots dark
```

If you lock yourself out of the tools while testing: `docker compose run --rm cli wp transient delete --all`.

## License

GPL-2.0-or-later, like WordPress itself. See [LICENSE](LICENSE) for the GNU General Public License version 2.
