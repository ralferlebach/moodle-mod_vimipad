# mod_vimipad — load tests (JMeter)

`vimipad-read-endpoints.jmx` drives the read-heavy web-service functions —
`get_workspace`, `get_operations`, `get_layout_history`, `get_revision_state` —
against a seeded **large** map, to check server response times and catch N+1
regressions. It runs against a live Moodle over the REST web service; it is not
part of the static `moodle-plugin-ci` jobs.

>
> **Shortcut (recommended):** run
> ```
> make load-seed      # seeds a large map + op-log + REST token
> make jmeter         # (or: make load-k6)
> ```
> `make load-seed` stores BASE_URL/TOKEN/WORKSPACEID/CMID in `tests/load/.load-env`,
> which `make jmeter` / `make load-k6` read automatically — no `eval`, no copying
> values. Command-line overrides (`make jmeter TOKEN=…`) still win. The manual
> steps below are the alternative if you'd rather mint the token yourself.

## 1. Seed a large map

Use the plugin generator's large profile (1000 nodes / 2000 relations /
200 containers) plus a long operation history. In a disposable site's PHPUnit
bootstrap or a small CLI:

```php
$gen = $generator->get_plugin_generator('mod_vimipad');
$ws  = $gen->create_map_profile($instance, $userid, 'large');
$gen->create_collaboration_history($ws, 20000); // heavy op-log for get_operations
```

Note the resulting **workspace id** and the activity **course-module id**.

## 2. Enable web services and mint a token

On the site: enable the REST protocol, add the four `mod_vimipad_get_*` read
functions to an external service, and create a token for an enrolled user with
`mod/vimipad:view`. Copy the token.

## 3. Run

```bash
jmeter -n -t vimipad-read-endpoints.jmx \
  -Jbase_url=http://localhost:8000 \
  -Jtoken=YOUR_TOKEN \
  -Jworkspaceid=WORKSPACE_ID \
  -Jcmid=CMID \
  -Jrevision=2000 \
  -Jthreads=25 -Jrampup=10 -Jloops=20 \
  -Jmaxduration=2000 \
  -l vimipad-load-results.jtl
```

All parameters have defaults (see the plan's User Defined Variables). The run
fails a sample if the response contains `"exception"` or exceeds `maxduration`
(default 2000 ms — a server-side budget, looser than the ~200 ms client-side
interaction target).

## 4. Read the results

`vimipad-load-results.jtl` feeds JMeter's Summary/Aggregate report. Watch the
95th-percentile latency of `get_operations` and `get_revision_state` as the
op-log grows: a jump that scales with history size points at an N+1 or a missing
index rather than raw data volume.

## Several people on one map

The runs above only read. This one writes, with several people on the same map at the same time, and
then looks at what is in the database:

```bash
php mod/vimipad/tests/load/collaboration.php seed 10 > /tmp/collab.json
k6 run -e FIXTURE=/tmp/collab.json -e SUMMARY=/tmp/summary.json -e DURATION=60s \
    mod/vimipad/tests/load/vimipad-collaboration.k6.js
php mod/vimipad/tests/load/collaboration.php verify /tmp/collab.json /tmp/summary.json
```

| Limit | Why |
|---|---|
| no error, no change accepted from an old state | either would mean lost work; no tolerance |
| every refused change goes through after fetching what is new | the editor promises this to its users |
| at least one conflict | without one the run has not tested what it is for |
| write and poll below 1500 ms for 95 % | the editor polls every few seconds and writes in the background |
| as many log entries as confirmed changes, revisions without a gap | the check afterwards |
| the map equals what the log leads to, no relation without an end | the check afterwards |

Needs a disposable site. The fixture holds web service tokens: do not keep or publish it.

## Push compared with polling (#58)

`push.mjs` answers whether the push service (Mercure) is worth it. Everybody in the test is a client of its own, made of the
very classes of the editor, with a connection to the hub that stays open. Two real browsers with the editor
take part, and k6 writes. Three modes:

| Mode | What it is |
|---|---|
| A | polling as usual, push switched off |
| B | push switched on, as the plugin does it: a hint brings a request at once, and polling goes on |
| C | a trial that exists in this script only: while the connection to the hub is open nobody polls |

### Setting it up

A site for tests of its own, on a machine that does nothing else, and a hub of its own. Never a site that people use.

```bash
cd mod/vimipad && npm ci                     # esbuild, for the classes of the editor
cd tests/playwright && npm ci && npm run install-browsers
# The hub is entered in the settings of ViMi Pad: address and key for publishing.
cd ../load
export HUB_STOP='systemctl stop mercure' HUB_START='systemctl start mercure'   # or whatever stops and starts yours
node push.mjs timing /tmp/push && export TIMING=/tmp/timing.log   # optional, see the head of push.mjs
export PROCESSES='{"moodle":"php-fpm","database":"postgres","hub":"mercure run"}'  # what belongs to which server
node push.mjs faults /tmp/push               # what happens when something goes wrong, 8 minutes
node push.mjs run /tmp/push                  # 81 runs, an hour and a half
node push.mjs report /tmp/push > /tmp/push/report.md
```

`--sizes=4,16,40 --patterns=idle,steady,together --modes=A,B,C --repeat=3 --seconds=30` is the default of `run`. In each repetition another
mode begins. Every run has a course of its own with the same content, eight seconds to warm up, and changes at fixed moments. Fixed
beforehand: everybody has to have the last change within 25 seconds. In `idle` nobody writes, in `steady` one person of each group
writes every two seconds, in `together` all of them write on the same map at the same moment, every five seconds.

A run counts only if nothing is missing on any client, nothing of another group has arrived, the log and the map of
the server fit together, and, for B and C, everybody was connected and hints came in.

Apart from that, 95 of 100 requests for writing and for polling have to be answered within 1500 ms, the limit of
`vimipad-collaboration.k6.js` (`MAXMS` changes it). A run beyond it is reported with its figures and as `OVER THE LIMIT`, and the script ends
with an error.

### Taking it down

`run` and `faults` put the settings for push back as they were, and delete the file with the web service tokens. The
courses and the people `vimi_together_…` remain, so throw the site away. The results contain neither names nor tokens.

### What it cannot say

The time until a change is visible and the number of requests hold for other sites, as they follow from the intervals. The use of CPU and
memory does not: it depends on the web server. Everything runs on one machine, load included.

### Result for 1.2.0 (2026-12-30)

81 runs of 20 seconds, all of them passed: no change was lost, applied twice or shown to another group. Moodle 4.5.17, PHP 8.3
(`php -S` with 8 workers), PostgreSQL 16, Mercure 1.1.10, k6 1.4.0, 2 processor cores for everything. Median of three
repetitions, people in groups of four.

| People, pattern | visible p50 A / B / C | p95 A / B / C | requests per person and minute A / B / C | CPU of Moodle % A / B / C | hub % B / C |
|---|---|---|---|---|---|
| 4, idle | – / – / – | – / – / – | 6.0 / 6.0 / 0.0 | 2 / 2 / 0 | 0.0 / 0.0 |
| 4, steady | 1443 / 207 / 154 ms | 5332 / 283 / 182 ms | 25.5 / 55.6 / 32.5 | 13 / 18 / 7 | 0.1 / 0.1 |
| 4, together | 1533 / 668 / 533 ms | 2918 / 1210 / 868 ms | 18.5 / 75.1 / 47.3 | 13 / 28 / 15 | 0.2 / 0.1 |
| 16, idle | – / – / – | – / – / – | 6.0 / 6.0 / 0.0 | 5 / 5 / 0 | 0.0 / 0.0 |
| 16, steady | 1471 / 420 / 339 ms | 4027 / 667 / 525 ms | 28.7 / 56.3 / 29.7 | 29 / 47 / 23 | 0.3 / 0.3 |
| 16, together | 2345 / 2334 / 1803 ms | 6003 / 3836 / 2860 ms | 20.1 / 70.1 / 45.7 | 44 / 81 / 54 | 0.4 / 0.4 |
| 40, idle | – / – / – | – / – / – | 6.0 / 6.0 / 0.0 | 11 / 11 / 0 | 0.0 / 0.0 |
| 40, steady | 1378 / 1225 / 782 ms | 3407 / 2083 / 1115 ms | 30.3 / 52.4 / 29.0 | 65 / 89 / 53 | 0.6 / 0.6 |
| 40, together | 5386 / 5602 / 4700 ms | 10508 / 19607 / 13694 ms | 23.9 / 34.6 / 26.9 | 91 / 91 / 90 | 0.5 / 0.6 |

What follows from it:

* **Push makes working together quicker, not cheaper.** With up to 16 people who take turns, half of the changes are visible after 0.2 to 0.4
  seconds instead of 1.5. The slowest five percent take 0.3 to 0.7 seconds instead of 4 to 5. If many write at the same moment, the
  advantage is small.
* **It costs requests.** While people are working there are about 1.5 to 4 times as many, since every hint brings one
  and polling goes on. Moodle needs up to twice the computing time. The hub needs next to nothing.
* **On a server at its limit push makes it worse.** With 40 people writing at the same moment, the slowest five percent waited 20 seconds
  instead of 11, and fewer changes got through.

**Recommendation:** Leave push off by default. Switch it on where small groups work on a map at the same time, a delay of one or two
seconds disturbs them, and the server has room to spare. It is no means to relieve a server.

**C is no recommendation.** Without the timer there are fewer requests than in B, and none at rest. But if the last hint gets lost while the connection
stays open, a client remains out of date until the next one comes. In the test that was more than 60 seconds. A timer with
a long interval as a safety net could have both, which would be a change of its own.

**The limit of 1500 ms** (95 of 100 requests, 2026-12-31, 20 runs): with up to 16 people writing took 67 to 756 ms and polling 76 to 825 ms. With
40 people who take turns it was at most 1106 and 1114 ms. With 40 who write at the same moment A stayed within the limit with 1088 to 1276 ms, and
B went beyond it in every run, with 1664 to 1952 ms for writing and 1712 to 1960 ms for polling.

### Fewer requests with push (2026-12-31, #63)

Where the time went in B with 40 people writing at the same moment, measured with `TIMING`: the server worked as long on each request as in A, and
announcing a change cost next to nothing. But there were nearly twice as many polls, and hundreds of them ran beside another one
of the same client. The rest was waiting for a free process of the server.

Since then a client has one request under way, follows hints at a distance of at least a second and four times the last answer, and its timer
begins anew after each of them. 95 of 100 requests, in milliseconds, three runs each, everything else as above:

| | A writing | A polling | A polling after a conflict | B writing | B polling | B polling after a conflict |
|---|---|---|---|---|---|---|
| before | 1088 / 1276 / 1248 | 1072 / 1167 / 1207 | 943 / 1246 / 1218 | 1664 / 1753 / 1952 | 1785 / 1712 / 1960 | 1910 / 1833 / 2071 |
| after | 937 / 978 / 930 | 899 / 1064 / 926 | 905 / 1093 / 945 | 1106 / 1291 / 1040 | 1099 / 1336 / 1180 | 1093 / 1352 / 1394 |

Nothing was lost, applied twice or shown to another group, and as many changes were offered and confirmed as before (160 in each run). With 4 and 16 people who
take turns, half of the changes were visible after 0.13 and 0.33 seconds.

**Where it ends:** B keeps the limit on this machine, with little to spare. In another series, while other programs ran beside it, one of three runs went
beyond it with 1728 ms. So the recommendation stays: push is off by default, and whoever has more than about 40 people writing at the same moment on
such a server should leave it off.

**A breakdown of the hub:** the editor connects again by itself, see `push_client.ts`. In `faults` two pages in browsers and the clients went through
several breakdowns. After each of them the next change came by a hint again, with one connection each and nothing missing or applied twice.

## Figures for grading a large cohort (2026-12-29, #48)

One map for a whole course, completion by grade switched on. Moodle 4.5.17, PHP 8.3, PostgreSQL 16, developer
debugging on, so real sites are rather faster.

| People | First grade | Correction | Saved again without a change | Memory |
|---|---|---|---|---|
| 100 | 2.9 s | 2.3 s | 0.5 s | 8 MB |
| 500 | 15 s | 11 s | 1.7 s | 15 MB |
| 1000 | 31 s | 20 s | 4.4 s | 16 MB |
| 2000 | 73 s | 42 s | 11 s | 18 MB |

The time is what the gradebook, its history, its events and the completion of Moodle take for each person: about 79
reads and 10 writes. Handing over all grades at once was tried and is not faster. Doing it later in the
background would mean that a teacher sees "saved" and learners see nothing yet, so grading stays as it is, with
a time limit of PHP that grows with the number of people. If a web server or proxy gives up nevertheless, the grades are stored in the plugin already, and saving once
more completes the gradebook. `grading_lifecycle_test` covers that.
