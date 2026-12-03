# How the recommendations work

This page explains how the plugin decides a member's **next step** (which role or speech) and the **tips** (which resource to read or watch) on the progress page and in the meeting recap, and how a **goal** gets its colour. It is written for a VPE who wants to know why the plugin suggests something, and for a developer who wants to change the rules.

Everything here is fixed rules in code. There is no AI and no free-text analysis. The same data always gives the same result.

Where the code lives (all in `tm-meeting-tools/includes/`):

| File | What |
| --- | --- |
| `class-tmmt-summary.php` | Collects each member's data into one input and stores the result in `member_summary` |
| `class-tmmt-recommend.php` | The next role or speech |
| `class-tmmt-role-ladder.php` | Role names, the ladder and the readiness gates |
| `class-tmmt-recommend-tips.php` | The resource tips and the praise |
| `class-tmmt-recommend-text.php` | The sentences shown to the member |
| `class-tmmt-recap-next.php` | The recap's tips and "Your next step" (its own wording, see below) |
| `class-tmmt-goals.php` | Goal status (green / amber / red) and the "off track" events |
| `class-tmmt-pathways.php`, `class-tmmt-path-progress.php` | The Pathways structure and a member's progress in a path |
| `class-tmmt-resources.php` | The topics and the club's resources behind them |

`TMMT_Recommend` and `TMMT_Recommend_Tips` don't touch the database: they get one array in and give one array out, which makes them easy to test (`tests/progress-smoke.php`).

## When it is calculated

A member's summary (progress, goal status, next step, tips) is recalculated:

- after a sync from easy-Speak that changed something for them,
- once a day, on the first tick of the day (deadlines move closer even without new data),
- when the member (or their mentor) saves something on the progress page,
- right before their meeting recap is built.

The page and the members list only read the stored result.

## The data it uses

- **Meetings** synced from easy-Speak: the last 12 months, the next 5 (both settings) and older speeches as "imported" meetings. Each agenda line knows who held it (`tm_id`) and, for speeches, the Pathways path, level and project.
- **Roles** are recognised from the agenda point names: Timekeeper (also "Timer"), Ah-Counter, Grammarian, Table Topics Master, Table Topics speaker, Evaluator, General Evaluator, Toastmaster, Speaker (any agenda point of the category speech). A combined "Grammarian and Ah-Counter" counts as **Grammarian**, because it needs the Word of the Day prepared. "Timekeeper Introduction" and "Timekeeper Report" at one meeting count as one role. Points such as Break or President's Introduction are no role.
- **Attendance**: easy-Speak's attendance, plus every meeting where the member held a role.
- **Ratings**: the Speech Evaluator's 1 to 5 stars per criterion, and the audience's stars. For the audience, each criterion's result is the median, with an even count the lower of the two middle values, and only when at least 3 people rated it.
- **Timing**: the time the Timekeeper saved, against the green and red time.
- **Filler words**: the Grammarian's counts. Fillers per minute = filler words (not the Word of the Day) ÷ timed minutes. A talk needs a time of at least 30 seconds, otherwise it has no rate.
- **Survey**: speech pace, roles per month, role to try, role to avoid, goal.
- **Busy periods** the member entered on the page.
- **Resources** the club entered per topic.

The **main path** is the path of the member's latest speech, otherwise the first path they set a goal or answered the survey for. The next speech, the pace and the role to try / avoid come from the main path's survey answers.

## The next step

```mermaid
flowchart TD
    A[Start] --> B{No Ice Breaker yet<br>and no speech booked?}
    B -- yes --> B1{Open speech slot?}
    B1 -- yes --> R1[Ice Breaker + speech slot]
    B1 -- no --> C
    B -- no --> C{Latest role meeting had a role<br>held for the first time,<br>and it is still fresh?}
    C -- yes, slot open --> R2[Same role once more]
    C -- no --> D{Speech due?}
    D -- yes --> D1{Kind of the next project}
    D1 -- speech / elective --> D2{Open speech slot?}
    D2 -- yes --> R3[Next project + speech slot]
    D1 -- speech + evaluate, part 2 --> D3{Open Evaluator slot?}
    D3 -- yes --> R4[Take the Evaluator role]
    D1 -- education slot --> D4{An allowed upcoming meeting?}
    D4 -- yes --> R5[Ask the VPE for an education slot]
    D1 -- outside the meeting --> R6[Talk to your mentor / VPE]
    D2 -- no --> E
    D3 -- no --> E
    D4 -- no --> E
    D -- no --> E{Role ladder:<br>first candidate with an open slot}
    E -- found --> R7[That role]
    E -- none --> F{Why not?}
    F -- a meeting was in a busy period --> R8[Busy until ... enjoy the meetings]
    F -- roles-per-month limit --> R9[Enough roles this month]
    F -- no open slot fits --> R10[Enjoy the meeting, answer a Table Topic]
```

The steps run in this order; the first one that finds an open slot wins.

### Every slot must be open and allowed

Every suggestion needs an **open slot** in one of the synced upcoming meetings (the next 5 by default): an easy-Speak role slot with nobody in it. The earliest allowed meeting wins. A meeting is not allowed when:

- it falls into one of the member's **busy periods**,
- the member already has a role in that meeting,
- the member's **roles per month** limit (1 or 2; "every meeting" means no limit) is reached for that calendar month. It counts meetings with a role in that month, past and already booked; answering a Table Topic doesn't count.

### 0. New members

A member is **new** when they have no Ice Breaker yet, or joined less than 6 weeks (42 days) ago. Someone with 2 or more speeches but no Ice Breaker on record counts as having done it (another club, an older manual).

- No Ice Breaker yet (and no speech booked) → **Ice Breaker + the first open speech slot**. If no speech slot is open, the steps below still run.
- On the ladder, new members only get the first roles: **Timekeeper** and **Ah-Counter**.

### 1. First time in a role → the same role once more

Look at the most recent past meeting where the member held a role. For each role they held there **for the first time** (it appears exactly once in their history), suggest it again, so they can use the General Evaluator's notes. Skipped when:

- the role is **Timekeeper, Ah-Counter, Speaker or Table Topics speaker** (little to practise in a second round),
- it is the member's "role to avoid",
- that meeting is not fresh any more: it must be the latest meeting they attended **or** at most **60 days** ago. Someone who was Toastmaster 5 months ago and has been to meetings since gets the ladder instead.

After the second time the role is no longer "first time", so the ladder takes over.

### 2. A speech is due

A speech is due when the member has had their Ice Breaker, no speech is booked yet, and the days since their last speech are at least their **pace**: every month (30 days), every 6 weeks (42, the default), every 2 months (61). "When I'm ready" means never due. A member who never gave a speech is due.

The suggestion is the **next project** of the main path, and what to do depends on its kind:

| Kind | Projects | Next step |
| --- | --- | --- |
| speech | most projects, and electives | "Time for a speech: a speech slot is open on 13 Jan. Next project: Level 2: Active Listening." |
| speech + evaluate | Evaluation and Feedback (Level 1): part 1 is a speech, part 2 is evaluating someone | part 1: speech slot; part 2: "Take the Evaluator role on … to finish …" |
| education slot | Successful Club Series (Levels 3 to 5), Better Speaker Series (Level 4), Leadership Excellence Series (Level 5) | "Ask the VPE for an education slot on …" (the first allowed upcoming meeting; nothing to book, so no button) |
| outside the meeting | Introduction to Toastmasters Mentoring (Level 2), High Performance Leadership, Team Building, Manage Successful Events | "It happens outside the meeting, so talk to your mentor or the VPE about it." |

All kinds count as done when they are in the speech list. Multi-part projects ("Evaluation and Feedback - 1" and "- 2") count when all parts are there. For an elective slot the text gives an example ("an elective of your choice, e.g. …").

If no fitting slot is open, the ladder below runs.

### 3. The role ladder

The ladder, easiest first: **Timekeeper → Ah-Counter → Grammarian → Table Topics Master → Evaluator → General Evaluator → Toastmaster**. Speaker is not on the ladder; speeches follow the pace.

Candidates, in this order:

1. the survey's **role to try**,
2. roles **never held**, in ladder order (fill the gaps before stepping up),
3. roles held before, the one held **longest ago** first.

A candidate is dropped when:

- it is the **role to avoid**,
- the member is new and it is not Timekeeper or Ah-Counter,
- the member held it at their **last two** roles already (never 3 times in a row),
- the member is **not ready** for it:

| Role | Ready when |
| --- | --- |
| Timekeeper, Ah-Counter | always |
| Grammarian | attended at least 2 meetings |
| Table Topics Master | attended at least 4 meetings and answered at least 2 Table Topics |
| Evaluator | gave at least 2 speeches |
| General Evaluator | evaluated at least 2 times and held at least 4 different roles |
| Toastmaster | held Table Topics Master and Evaluator, and at least 5 different roles |

"Different roles" counts every role ever held except answering a Table Topic (Speaker counts).

The first candidate with an open, allowed slot wins.

### 4. Nothing fits

- If a meeting was skipped because of a busy period: "You're busy until 15 Feb. Enjoy the meetings, no role needed."
- Else, if the roles-per-month limit stopped it: "You have as many roles this month as you wanted. Enjoy the meeting."
- Else: "No open role in the next meetings fits right now. Enjoy the meeting and answer a Table Topic!"

### The resource with the next step

A speech slot links the resource of the project's level (topic "Level 2"); a role links the role's resource (topic "Toastmaster"). Education and outside projects get none.

### "Your next step" in the recap

The recap turns the next step into a short list:

1. A lead-in from the status of the main path's goal, without goal details:
   - green: "You're on track with your goal. Based on it, we recommend:"
   - amber: "You're a little behind with your goal. Based on it, we recommend:"
   - red: "Your goal has become hard to reach. Based on it, we recommend:"
   - done: "You reached your goal, well done! We recommend:" and below the list a link to set a new one
   - no goal (or the "Goal progress" recap section switched off): "We recommend:"

   For amber and red, a gentle hint follows the list: "If your goal feels too tight, your mentor Alex can help you adjust it:" with a link to the survey of that path.
2. **One** recommended action, as a question, with the role or project linked to its resource:
   - role: "How about being [Timekeeper](…) on 13 Jan?"
   - first time in a role: "How about being Toastmaster once more on 13 Jan? That's when the General Evaluator's tips pay off."
   - Evaluator for "Evaluation and Feedback": "How about being Evaluator on 13 Jan? It finishes Level 1: Evaluation and Feedback (part 2)."
   - speech: "How about giving your next speech on 13 Jan? Next project: [Level 2: Active Listening](…)." (Ice Breaker: "How about giving your [Ice Breaker](…) on 13 Jan?")
   - education slot, outside the meeting, nothing fits: the sentences of the steps above, nothing to book.

   Below a bookable action: a **"Yes, I'll take it"** link (see the next section). For a speech slot also: "You can fill in the title and description later in easy-Speak."
3. Only when the member gave a speech at this meeting: "Mark Level 1: Evaluation and Feedback (part 1) complete in [Base Camp](https://basecamp.toastmasters.org/)." (plus the level line, see Base Camp below).

There is no separate goal section any more; the lead-in replaces it.

### "Yes, I'll take it"

When the next step is a speech slot, a role or the Evaluator role for "Evaluation and Feedback", the recap shows a "Yes, I'll take it" link that books exactly that slot (only for members with the `take_role` flag). The link opens a confirm page; the booking goes to the club manager as a `take_role` request with `es_meeting_id`, `es_role_item_id`, `slot` and `role` (`speaker` for a speech slot). A speech slot books the Speaker line like any role; the confirm page and the "Done!" page say the member fills in the title and description later in easy-Speak. See the README.

Not verified yet: in easy-Speak's officer view an empty Speaker line has no "assign member" control (speeches are booked through "Request a speech" / assigning a requested speech), so the club manager's `assignRoleChecked` may answer `failed` for Speaker slots. The member then sees "That didn't work. Please sign up on easy-Speak" with the link.

## Tips after a talk

Tips are about the member's **latest talk** (a speech or a Table Topics answer). In the recap they only appear when the member spoke at that meeting.

### Speech with ratings: one tip per rating source

The evaluator and the audience are never combined into one score:

- **Evaluator**: the criterion with the fewest stars → recap: "Your evaluator recommends practicing vocal variety:" + a resource (progress page: "Your evaluator rated vocal variety lowest").
- **Audience**: the criterion with the lowest median (only criteria with at least 3 ratings) → recap: "The audience recommends practicing eye contact:" + a resource (progress page: "The audience rated eye contact lowest").
- If both point to the **same topic**, it is shown once: "Your evaluator and the audience recommend practicing vocal variety:" (progress page: "Your evaluator and the audience agree: vocal variety.").
- The skill names in the recap: clarity and structure, vocal variety, eye contact, gestures and body language, audience awareness, speaking with confidence (Comfort Level), making your speech interesting (Interest), supporting your points (Well Supported).
- A **tie** inside one source goes to the criterion whose topic was not in the last 2 recaps, otherwise the first one in the evaluation form's order (Clarity, Vocal Variety, Eye Contact, Gestures, Audience Awareness, Comfort Level, Interest, Well Supported).
- If the chosen topic has **no resources** or was in the **last 2 recaps**, that source gives no tip (it doesn't move on to its second-lowest criterion).

| Criterion | Topic |
| --- | --- |
| Clarity | Clarity / organizing |
| Vocal Variety | Vocal variety |
| Eye Contact | Eye contact |
| Gestures | Gestures & body language |
| Audience Awareness | Audience awareness |
| Comfort Level | Confidence |
| Interest | Interest (openings, storytelling) |
| Well Supported | Well supported, or Clarity / organizing when Well supported has no resources |

### No rating tip: the strongest other signal

When the talk gave no rating tip (no ratings, or no usable topic), the plugin gives **one** tip from the first of these signals whose topic has resources and was not in the last 2 recaps:

For a **speech**:

1. over the red time → Preparation & practice ("Your speech went over the red time."),
2. under the green time → Clarity / organizing,
3. filler words high → the filler topic below,
4. the level of the next project in the main path (Level 1 when there is none) → "For your next steps: Level 2."

For a **Table Topics answer**: filler words high first, then the timing rules, then Impromptu speaking, then the level.

**Filler words high** means: fillers per minute above the **club median** for that kind of talk (speeches and Table Topics separately), taken over all talks of the last 12 months. The progress page names the rate, the median and the top word ("Filler words: 3.1 per minute (club median 1.8). Mostly "so". Try a short pause instead."). The recap already shows the rate in its language section, so its tip doesn't say "filler words" again: 'Try a short pause instead of "so" (you're above the club median of 1.8 per minute):' + a resource. The topic follows the most used filler word:

| Most used | Topic |
| --- | --- |
| um, ah, er, so, and | Pausing |
| repeat | Preparation & practice |
| like, you know, well, anything else | Filler words |

### Praise instead of a tip

- **Fewer filler words**: the rate of this talk, rounded to one decimal, is below the average of their last 3 talks before it → "Fewer filler words: down from 3.1 to 1.2 per minute." No filler tip is given then (other tips still are). In the recap this goes on the filler line of the language section: "Filler words: 1.2 per minute (so ×2). Down from 3.1, well done!"
- **Word of the Day** used → "You used the Word of the Day ("momentum")." The recap instead says how often, in its language section: 'Word of the Day ("momentum"): used 2 times' (or "not used this time" when the Grammarian counted the member but the count is 0).

### The recap's language section

So that "filler words" appears only once, the recap has one section "Your language" per talk: "Filler words: 0.6 per minute (so ×3, um ×1)", the Word of the Day count, "Outstanding expressions: …" and "Things to improve: …" (the Grammarian's notes). The timing section reads "Speaker 1: on time, 6:48 (green 5:00, red 7:00)".

### Resource rotation and "not twice in a row"

- Each recap records the topics of its tips and the resources it linked. A topic that was in **either of the last 2 recaps** is skipped.
- Within a topic the club's resources rotate: the **first one this member was not sent yet**, in the club's order; when all were sent, the one sent longest ago.
- A topic without resources is never recommended, so a club can switch a rule off by leaving its topic empty.

### Base Camp

Pathways completion is TI's own system, which the plugin can't read or write. After a speech the recap's next step always ends with "Mark Level 1: Ice Breaker complete in Base Camp" (the project from the agenda, linked to Base Camp; "this project" when the agenda has none), and when that speech filled the last open project of a level, "Level 2: all speeches given. Complete it in Base Camp". The progress page says "speeches given", never "completed".

## Goal status

Each path can have one goal with a deadline. The status is worked out from what is left and the days to the deadline:

**interval** = days left ÷ projects (or speeches) left, i.e. how often the member must speak from now on.

| Status | Shown as | When |
| --- | --- | --- |
| green | On track | interval ≥ the member's own pace for that path (30 / 42 / 61 days; 42 when they chose "when I'm ready" or didn't say) |
| amber | Needs a push | interval ≥ 15 days (up to 2 speeches a month) |
| red | Off track | interval < 15 days, or the deadline has passed with something left |
| done | Done | nothing left |

Per goal type:

| Goal | Left | Special rules |
| --- | --- | --- |
| Complete level N | open projects (parts) of levels 1 to N | |
| Complete the path | open projects of all 5 levels | |
| Give N speeches | N minus speeches in this path since the goal was set | |
| Hold role X for the first time | 1 until held | green with 28 or more days left, amber with 14 or more, else red; done once held |
| Be ready for an event | 1 until a speech in this path was given after the goal was set, then 0 | 0 left gives green (not done); done once the event date has passed |
| Compete in a contest | none | no status until the member or mentor marks it done |

A goal without a deadline is green while something is left. The page and the mentor e-mail show the interval as "1 speech every 3 weeks".

### Off-track events

When a stored status gets **worse** (green → amber, amber → red, green → red), the plugin records an event, and the next tick e-mails the mentor once ("Anna's goal "Complete Level 2" is now amber: 2 projects left, 1 speech every 3 weeks needed"). If the member is in a busy period, the e-mail says "busy until …". Staying amber records nothing; getting better records nothing. A new or changed goal (type, target or deadline) starts without a status, so its first calculation never counts as a step down. Busy periods don't change the status.

The members list shows each member's worst goal status, so the VPE sees who needs a talk.

## Deliberately not done

- **Guests** and **drifting, dormant or leaving members** have no track: the rules assume an active or new member (see "Known limitations" in the README).
- **No AI / LLM**: free text (audience notes, the General Evaluator's notes, the evaluator's comments) is shown as written, never analysed. So there is no "your last role went badly → do it again".
- **Club need as a tie-breaker** (an empty Toastmaster slot 4 days before the meeting beats a perfect ladder step): not used; the member's own ladder decides.
- **Contests**: no contest-season timing; a contest goal is only marked done by hand.
- **Officer load**: an officer's office doesn't count as load for the roles-per-month limit.
- **Goal category boosts** from the decision tree (e.g. "leadership" prefers Toastmaster): not used; only "role to try" and "role to avoid" steer the ladder.
- **Votes** (best speaker etc.) are not recorded by the meeting tools, so they play no part.

## Where the code differs from the plan

The plan (`mentor-page-concept.md`, sections 6.2 to 6.6) and the VPE decision tree it is based on describe the same idea; the code differs in these details:

1. **Repeat after the first time**: the plan says "not for Timekeeper / Ah-Counter if it went fine". The code never repeats Timekeeper, Ah-Counter, Speaker or Table Topics, because it can't tell whether a role went fine.
2. **Freshness of the repeat** (latest meeting attended or at most 60 days ago) is not in the plan; it was added so old first-time roles don't keep coming back.
3. **Readiness gates**: the code uses the decision tree's full table (Grammarian after 2 meetings, Table Topics Master after 4 meetings and 2 Table Topics, General Evaluator also needs 4 different roles, Toastmaster also needs 5). The plan only names examples.
4. **"Different roles"** counts Speaker as a role.
5. **Ladder order**: role to try, then roles never held, then roles held before by how long ago. The plan says "easier roles never held first" and "prefer the role to try" without saying which comes first.
6. **New member** also means "joined less than 6 weeks ago", not only "no Ice Breaker"; and 2 speeches without an Ice Breaker on record count as having done it.
7. **"so" / "and" fillers**: the plan says Pausing + Clarity / organizing (transitions); the code gives Pausing only. "well" goes to Filler words (not in the plan).
8. **Well Supported** has its own topic in the code, falling back to Clarity / organizing when it has no resources; the plan maps it straight to Clarity / organizing.
9. **Filler drop** is measured against the average of the last 3 talks (rounded to one decimal). The plan says "dropped vs. their last 3 talks" without saying how.
10. **A rating source whose lowest topic is unusable** (no resources, or in the last 2 recaps) gives no tip at all instead of trying its next criterion. The plan only says such topics are skipped.
11. **Table Topics** without fillers above the median also gets the timing rules before Impromptu speaking; the plan only lists "filler / timing rule, else Impromptu".
12. **Goal status thresholds**: the plan gives no numbers. The code uses the member's pace for green and 15 days (2 speeches a month) as the amber / red line, from the decision tree's "red if more than 2 speeches per month". The decision tree's "amber ≤ 1.5× target" for a pure speech-pace goal is not used.
13. **Goal e-mail** is also held back when the member changed a goal or answered the survey in the last 6 weeks; the plan only says "every N months".
14. **First-time role e-mail** also skips the Table Topics speaker, not only Speaker.
15. **Leadership Excellence Series**: its exact easy-Speak name is still unverified (nobody in the club has done it yet).
