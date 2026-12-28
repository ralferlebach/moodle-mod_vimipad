// Several people change one map at the same time (k6).
//
// Everybody adds, changes, connects and deletes concepts, saves positions and polls
// for the changes of the others, like the editor does. Two people who write at once
// get into a conflict: one of them is refused, fetches what is new and tries again.
// Now and then a change is sent on purpose from an old state. It must be refused.
//
//     k6 run -e FIXTURE=collab.json -e DURATION=60s vimipad-collaboration.k6.js
//
// See collaboration.php for the fixture and for the check afterwards. "summary.json"
// tells that check how many changes the server confirmed.
import http from 'k6/http';
import {check, sleep} from 'k6';
import exec from 'k6/execution';
import {Counter, Rate, Trend} from 'k6/metrics';

const fixture = JSON.parse(open(__ENV.FIXTURE || 'collab.json'));
const base = __ENV.BASE_URL || fixture.baseurl;
const budget = Number(__ENV.MAXMS || '1500');

const time = {
    apply_operation: new Trend('vimipad_write', true),
    save_layout: new Trend('vimipad_layout', true),
    poll_changes: new Trend('vimipad_poll', true),
    get_workspace: new Trend('vimipad_open', true),
};
const confirmed = new Counter('vimipad_confirmed');
const conflicts = new Counter('vimipad_conflicts');
const recovered = new Rate('vimipad_recovered');
const staleAccepted = new Counter('vimipad_stale_accepted');
const errors = new Counter('vimipad_errors');

export const options = {
    scenarios: {people: {executor: 'constant-vus', vus: fixture.tokens.length, duration: __ENV.DURATION || '60s'}},
    thresholds: {
        vimipad_write: [`p(95)<${budget}`],
        vimipad_poll: [`p(95)<${budget}`],
        // None of these is a matter of statistics.
        vimipad_errors: ['count==0'],
        vimipad_stale_accepted: ['count==0'],
        vimipad_recovered: ['rate==1'],
        vimipad_conflicts: ['count>0'],
    },
};

/** Calls a web service function as the person of this virtual user. */
function call(name, params) {
    const response = http.post(`${base}/webservice/rest/server.php`, Object.assign({
        wstoken: fixture.tokens[exec.vu.idInTest - 1], wsfunction: `mod_vimipad_${name}`, moodlewsrestformat: 'json',
        cmid: fixture.cmid,
    }, name === 'get_workspace' ? {} : {workspaceid: fixture.workspaceid}, params));
    time[name].add(response.timings.duration);
    let data = null;
    try {
        data = response.json();
    } catch (e) {
        data = null;
    }
    const code = data && data.errorcode ? data.errorcode : '';
    if (response.status !== 200 || data === null || (code && code !== 'error:revisionconflict')) {
        errors.add(1);
        console.error(`${name}: HTTP ${response.status} ${String(response.body).slice(0, 300)}`);
    }
    return {data, code};
}

// What this person knows of the map.
const map = {revision: 0, layouttime: 0, nodes: [], opened: false};

/** Takes in what the others did. */
function poll() {
    for (let more = true; more;) {
        const {data, code} = call('poll_changes', {sincerevision: map.revision, layoutsince: map.layouttime});
        if (!data || code) {
            return;
        }
        for (const operation of data.operations) {
            const {stableid} = JSON.parse(operation.payloadjson);
            if (operation.operationtype === 'node_create') {
                map.nodes.push(stableid);
            } else if (operation.operationtype === 'node_delete') {
                map.nodes = map.nodes.filter((id) => id !== stableid);
            }
            map.revision = operation.revision;
        }
        more = data.hasmore;
    }
}

/** The next change: mostly new concepts, sometimes the others. */
function change() {
    const dice = Math.random();
    const some = () => map.nodes[Math.floor(Math.random() * map.nodes.length)];
    const label = `${exec.vu.idInTest}-${exec.vu.iterationInScenario}`;
    if (map.nodes.length > 1 && dice < 0.25) {
        const [sourceid, targetid] = [some(), some()];
        if (sourceid !== targetid) {
            return ['relation_create', {sourceid, targetid, type: 'link', label}];
        }
    } else if (map.nodes.length > 0 && dice < 0.45) {
        return ['node_update', {stableid: some(), label}];
    } else if (map.nodes.length > 5 && dice < 0.55) {
        return ['node_delete', {stableid: some()}];
    }
    return ['node_create', {type: 'concept', label}];
}

/** Writes one change and, if somebody was faster, tries again from the new state. */
function write() {
    let refused = false;
    for (let attempt = 0; attempt < 25; attempt++) {
        const [operationtype, payload] = change();
        const {data, code} = call('apply_operation', {
            baserevision: map.revision, operationtype, payloadjson: JSON.stringify(payload),
        });
        if (!code) {
            if (data) {
                confirmed.add(1);
                if (refused) {
                    recovered.add(true);
                }
            }
            poll();
            return;
        }
        refused = true;
        conflicts.add(1);
        sleep(Math.random() * 0.2);
        poll();
    }
    recovered.add(false);
}

export default function () {
    if (!map.opened) {
        call('get_workspace', {});
        map.opened = true;
    }
    poll();
    write();
    if (map.revision > 1 && Math.random() < 0.1) {
        const {code} = call('apply_operation', {
            baserevision: map.revision - 1, operationtype: 'node_create', payloadjson: '{"type":"concept","label":"stale"}',
        });
        check(code, {'an old state is refused': (c) => c === 'error:revisionconflict'});
        if (!code) {
            staleAccepted.add(1);
            confirmed.add(1);
        }
    }
    if (map.nodes.length && Math.random() < 0.3) {
        const pos = {};
        pos[map.nodes[map.nodes.length - 1]] = {x: Math.round(Math.random() * 2000), y: Math.round(Math.random() * 1500)};
        call('save_layout', {layoutjson: JSON.stringify({v: 1, pos}), mode: 'merge'});
    }
    sleep(0.2 + Math.random() * 0.6);
}

export function handleSummary(data) {
    const count = (name) => (data.metrics[name] ? data.metrics[name].values.count : 0);
    const p95 = (name) => (data.metrics[name] ? Math.round(data.metrics[name].values['p(95)']) : null);
    const summary = {
        people: fixture.tokens.length, confirmed: count('vimipad_confirmed'), conflicts: count('vimipad_conflicts'),
        staleaccepted: count('vimipad_stale_accepted'), errors: count('vimipad_errors'), requests: count('http_reqs'),
        p95ms: {open: p95('vimipad_open'), poll: p95('vimipad_poll'), write: p95('vimipad_write'), layout: p95('vimipad_layout')},
    };
    return {
        [__ENV.SUMMARY || 'summary.json']: `${JSON.stringify(summary, null, 2)}\n`,
        stdout: `${JSON.stringify(summary, null, 2)}\n`,
    };
}
