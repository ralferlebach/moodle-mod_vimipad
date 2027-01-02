# mod_vimipad — Playwright collaboration tests

These browser tests cover what the Behat suite cannot: **multiple clients editing
the same map at once**. Two users open one course-mode ViMi Pad, and a change by
one must reach the other through the polling sync. They need a **running Moodle
site** with mod_vimipad installed — they do not run inside `moodle-plugin-ci`'s
static jobs, and they cannot run in a sandbox without a stable browser.

## What they check

- A concept added by user A appears for user B.
- Both users see each other in the presence list.
- Concurrent edits from both users converge for everyone.

## Prerequisites

- A disposable Moodle site (CI service container or a local dev site) reachable
  over HTTP, with mod_vimipad installed and upgraded.
- Node and the Playwright browsers.

## Run it

```bash
# 1. Install (from this directory).
cd mod/vimipad/tests/playwright
npm install
npm run install-browsers

# 2. Seed the shared course-mode fixture and load the exports it prints.
#    seed.php bootstraps Moodle via its own path, so the working directory does
#    not matter. It also emits VIMIPAD_BASE_URL from the site's wwwroot, so no
#    manual base URL is needed — it works for root and subdirectory installs.
eval "$(php seed.php)"

# 3. Go.
npm test
```

To point the run at a different host (e.g. a reverse proxy) you can still override
the base URL after seeding:

```bash
export VIMIPAD_BASE_URL="https://your.site/moodle"
npm test
```

`seed.php` is a Moodle CLI script. It creates a course, a course-mode activity
and three users with known passwords, then prints `export VIMIPAD_*` lines that
the specs read via `support/env.ts` — including `VIMIPAD_BASE_URL`, taken from
`$CFG->wwwroot`.

## Notes

- Collaboration is poll-based, so assertions wait up to ~30s to converge; that is
  expected, not slowness.
- The specs run **serially with one worker** because both clients share one map.
- Passwords here are throwaway fixtures for a disposable site — never point this
  at production.

## The canvas, tidying up, states and the player

| Story | Checks |
|---|---|
| E1–E4 | carrying a node beyond the edges, fit and 100 %, giving up a drag, full view and other frames |
| E5 | new and copied nodes of two people get free places, kept by undo, reload, player and submission |
| F1 | the same with fingers |
| T1, T2 | tidying up a part and the whole map in both modes, undo, two people at once |
| Z1 | interim states, submissions, opened again and handed in once more |
| V1 | the player: steps, names, keyboard, pauses, ranges |
| V2 | contributions, for the teacher only |

## Every map looks the same everywhere (reference.spec.ts)

`tests/fixtures/representation/maps.json` has 20 maps with every form, shape, connector, style and place that matters, together with
what has to be seen. `browser.js` there compares a drawing with it, by what is on the screen and not by a picture. The other three
plugins use it as well.

| Story | Checks |
|---|---|
| M - *map* | the editor, a second person, tidied up and taken back, after a reload, an interim state, a submission, the grading page and the player |
| P - *map* | six maps against pictures in `pictures/`, at the same size of the window and without the letters |

With `VIMIPAD_MATRIX=/some/folder` each comparison is noted down there, by Jest too. `node ../fixtures/representation/matrix.mjs /some/folder`
makes a table of it.

There are no letters in the pictures, as every system draws them a little differently. To take them again: `npx playwright test reference.spec.ts -g "P - " --update-snapshots`, and look at every one of them.

## The AI's suggestion for a grade (ai.spec.ts)

These stories need an AI provider that is part of the tests, in `ai/provider`. It asks nobody. It checks what it is asked, answers from a
list, and notes down which case it was, never the prompt. Use a site that has no other AI provider; `control.php` refuses anything else.

```bash
php ai/control.php install       # puts the provider into this site
eval "$(php ai/control.php env)" # a course for the stories, once before every run
npx playwright test ai.spec.ts   # VIMIPAD_READING_TIME=2500 makes pauses for whoever watches the videos
php ai/control.php calls         # which cases have been asked
php ai/control.php remove        # takes the provider out again
```

| Story | Checks |
|---|---|
| KI1 | from handing in to a suggestion of 80 %; the teacher decides on 64, which is what the gradebook has |
| KI2 | 0 is a score. No score, two scores, 250, an empty answer and a failure are none. The next attempt works. The grade stays. |
| KI3 | nobody is asked if AI is off for the site or the activity, without the right, or without consent to the policy |
| KI4 | nobody is asked about a submission of another group or another activity |

Without `VIMIPAD_AI_CONTROL` they are skipped, and a skipped story proves nothing. They need Moodle 4.5 or later.

## Accessibility (a11y.spec.ts)

| Story | Checks |
|---|---|
| X0 | control: an unnamed button added on purpose is reported |
| X1 | no violation of the WCAG 2.2 A and AA rules that axe can check |
| X2 | the main task can be done with the keyboard alone |
| X3 | the page stays usable at 200 % zoom, without scrolling sideways |

An automatic check finds only part of all barriers. A clean result is no statement of conformance.
