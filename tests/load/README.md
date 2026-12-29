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
