// A fixed load of changes for the comparison of polling and push (k6), see push.mjs.
//
// Everybody who writes does so at fixed moments, whatever the answers take, so that every way of
// spreading the changes gets the same work. The label of a concept says when it was sent.
//
//     k6 run -e FIXTURE=collab.json -e PATTERN=steady|together -e DURATION=30 -e EVERY=2 vimipad-push.k6.js
//
// steady: one person of each group writes. together: all of a group write at the same moment.
import http from 'k6/http';
import {sleep} from 'k6';
import exec from 'k6/execution';
import {Counter, Rate, Trend} from 'k6/metrics';

const fixture = JSON.parse(open(__ENV.FIXTURE));
const groups = fixture.workspaceids.length;
const together = __ENV.PATTERN === 'together';
const duration = Number(__ENV.DURATION || '30');
const every = Number(__ENV.EVERY || '2');

const write = new Trend('push_write', true);
const confirmed = new Counter('push_confirmed');
const conflicts = new Counter('push_conflicts');
const errors = new Counter('push_errors');
const late = new Rate('push_late');

export const options = {
    scenarios: {writers: {
        executor: 'per-vu-iterations', vus: together ? fixture.tokens.length : groups,
        iterations: Math.floor(duration / every), maxDuration: `${duration * 3}s`,
    }},
    summaryTrendStats: ['p(50)', 'p(95)', 'p(99)', 'max'],
    thresholds: {push_errors: ['count==0']},
};

const call = (name, params) => {
    const response = http.post(`${fixture.baseurl}/webservice/rest/server.php`, Object.assign({
        wstoken: fixture.tokens[exec.vu.idInTest - 1], wsfunction: `mod_vimipad_${name}`, moodlewsrestformat: 'json',
        cmid: fixture.cmid, workspaceid: fixture.workspaceids[(exec.vu.idInTest - 1) % groups],
    }, params));
    let data = null;
    try {
        data = response.json();
    } catch (e) {
        // Counted below.
    }
    const code = data && data.errorcode ? data.errorcode : '';
    if (response.status !== 200 || data === null || (code && code !== 'error:revisionconflict')) {
        errors.add(1);
        console.error(`${name}: HTTP ${response.status} ${code}`);
        return {data: null, code: 'failed', took: response.timings.duration};
    }
    return {data, code, took: response.timings.duration};
};

let revision = 0;

export default function () {
    // The moments are the same for all: multiples of the interval on the clock.
    const step = every * 1000;
    const slot = Math.ceil((Date.now() + 1) / step) * step;
    sleep((slot - Date.now()) / 1000);
    late.add(Date.now() - slot > 100);
    const label = `${exec.vu.idInTest}-${exec.vu.iterationInScenario}@${Date.now()}`;
    for (let attempt = 0; attempt < 40; attempt++) {
        const {data, code, took} = call('apply_operation', {
            baserevision: revision, operationtype: 'node_create', payloadjson: JSON.stringify({type: 'concept', label}),
        });
        if (!code) {
            write.add(took);
            confirmed.add(1);
            revision = data.revision;
            console.log(`CONFIRMED ${JSON.stringify({label, revision, at: Date.now()})}`);
            return;
        }
        if (code === 'failed') {
            return;
        }
        conflicts.add(1);
        sleep(Math.random() * 0.15);
        const news = call('poll_changes', {sincerevision: revision, layoutsince: 0});
        revision = news.data ? news.data.revision : revision;
    }
    errors.add(1);
    console.error('given up');
}

export function handleSummary(data) {
    const of = (name, key) => (data.metrics[name] ? data.metrics[name].values[key] : 0);
    return {[__ENV.SUMMARY]: JSON.stringify({
        confirmed: of('push_confirmed', 'count'), conflicts: of('push_conflicts', 'count'), errors: of('push_errors', 'count'),
        late: of('push_late', 'rate'), requests: of('http_reqs', 'count'), received: of('data_received', 'count'), sent: of('data_sent', 'count'),
        write: {p50: of('push_write', 'p(50)'), p95: of('push_write', 'p(95)'), p99: of('push_write', 'p(99)')},
    })};
}
