// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Compares how changes reach the others: A by polling, B by polling and push, C by push alone as
 * long as the connection is healthy. C is a trial of this script only. No setting of the plugin does it.
 *
 *     node push.mjs run <folder for the results> [--sizes=4,16,40] [--repeat=3] [--seconds=30] [--modes=A,B,C]
 *     node push.mjs faults <folder>
 *     node push.mjs report <folder>
 *     node push.mjs timing <folder>      (writes timing.php, see TIMING)
 *
 * Needs a disposable site with a Mercure hub, k6, and the packages of the plugin and of its
 * browser stories. Everybody in the test is a client of its own: the very classes of the editor,
 * bundled from js/src/collab, with a connection to the hub that stays open. Two of them are real
 * browsers with the editor. See README.md for how to set it up and take it down again.
 *
 * Environment: PHP (php), K6 (k6), HUB_PID, HUB_STOP and HUB_START (commands, for "faults"),
 * PROCESSES (patterns of pgrep by name, as JSON, for the use of CPU and memory), TIMING (the file that
 * timing.php writes, to tell the work of the server from the wait for it: `timing` puts that file into a folder of
 * your choice outside of Moodle. Start the server of the disposable site with
 * `VIMIPAD_TIMING=<file> php -d auto_prepend_file=<folder>/timing.php -S localhost:8000`).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {execFileSync, execSync, spawn} from 'child_process';
import {appendFileSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync} from 'fs';
import {createRequire} from 'module';
import {tmpdir} from 'os';
import {dirname, join} from 'path';
import {fileURLToPath, pathToFileURL} from 'url';

const here = dirname(fileURLToPath(import.meta.url));
const plugin = join(here, '../..');
const php = process.env.PHP ?? 'php';
const [action, folder, ...flags] = process.argv.slice(2);
const flag = (name, usual) => (flags.find(entry => entry.startsWith(`--${name}=`)) ?? `=${usual}`).split('=')[1];
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

/** How long everybody has to have the last change at the latest, in milliseconds. Fixed before the runs. */
const CONVERGENCE = 25000;
/** How long the clients run before anything is measured. */
const WARMUP = 8000;
/** What 95 of 100 requests for writing and for polling may take, as in vimipad-collaboration.k6.js. */
const BUDGET = Number(process.env.MAXMS ?? 1500);

const moodle = (...args) => execFileSync(php, [join(here, 'collaboration.php'), ...args.map(String)], {encoding: 'utf8'});

/** The clients of the editor, as they are in the bundle. */
const editorClients = async() => {
    const {build} = createRequire(join(plugin, 'package.json'))('esbuild');
    const outfile = join(tmpdir(), `vimipad-clients-${process.pid}.mjs`);
    await build({
        stdin: {contents: "export * from './poll_client'; export * from './push_client';", resolveDir: join(plugin, 'js/src/collab'), loader: 'ts'},
        bundle: true, format: 'esm', outfile, logLevel: 'error',
    });
    const module = await import(pathToFileURL(outfile));
    rmSync(outfile);
    return module;
};

/** An EventSource for Node that shows what comes over the line. */
class Subscription {
    isopen = false;
    onmessage = null;
    onerror = null;
    onopen = null;
    #abort = new AbortController();

    constructor(url, cookie, meter) {
        fetch(url, {headers: {accept: 'text/event-stream', cookie}, signal: this.#abort.signal}).then(async response => {
            if (!response.ok) {
                throw new Error(`hub: HTTP ${response.status}`);
            }
            this.isopen = true;
            this.onopen?.();
            const decoder = new TextDecoder();
            let text = '';
            for await (const chunk of response.body) {
                meter.bytes += chunk.length;
                text += decoder.decode(chunk, {stream: true});
                let end;
                while ((end = text.indexOf('\n\n')) >= 0) {
                    const data = text.slice(0, end).split('\n').filter(line => line.startsWith('data:')).map(line => line.slice(5).trim()).join('\n');
                    text = text.slice(end + 2);
                    if (data) {
                        this.onmessage?.({data});
                    }
                }
            }
            throw new Error('hub: closed');
        }).catch(error => {
            if (!this.#abort.signal.aborted) {
                this.onerror?.(error);
            }
        });
    }

    close() {
        this.#abort.abort();
    }
}

/** One person with the clients of the editor. */
class Person {
    revision = 0;
    applied = [];
    seen = new Map();
    /** What has happened, for the proof of the order: hints, requests, changes. */
    trace = [];
    meter = {requests: 0, bytes: 0, errors: 0, hints: 0, opened: 0, lost: 0, open: 0, most: 0, renewed: 0};
    #due = 0;
    /** The newest revision that a hint has told of. */
    #told = 0;

    constructor(fixture, number, mode, clients) {
        Object.assign(this, {fixture, number, mode, clients});
        this.workspaceid = fixture.workspaceids[number % fixture.workspaceids.length];
    }

    call = async(name, args) => {
        this.meter.requests++;
        const response = await fetch(`${this.fixture.baseurl}/webservice/rest/server.php`, {
            method: 'POST', body: new URLSearchParams({
                wstoken: this.fixture.tokens[this.number], wsfunction: name, moodlewsrestformat: 'json', ...args,
            }),
        });
        const text = await response.text();
        this.meter.bytes += text.length;
        const data = JSON.parse(text);
        if (data?.errorcode) {
            throw Object.assign(new Error(data.errorcode), {refused: true});
        }
        return data;
    };

    async start() {
        const {PollClient, PushClient} = this.clients;
        const map = await this.call('mod_vimipad_get_workspace', {
            cmid: this.fixture.cmid, groupid: this.fixture.groupids[this.number % this.fixture.groupids.length],
        });
        if (map.workspaceid !== this.workspaceid) {
            throw new Error('wrong map');
        }
        const {collab} = map;
        this.poll = new PollClient({
            cmid: this.fixture.cmid, workspaceid: this.workspaceid,
            adaptive: {base: collab.pollinterval, min: collab.pollmin, max: collab.pollmax, adaptive: collab.polladaptive === 1},
            transport: async(name, args) => {
                const at = Date.now();
                const answer = await this.call(name, args);
                this.push?.resume();
                // A request that begins behind what has been announced has been brought about by a hint, or would be.
                this.trace.push({what: 'delta', from: at, at: Date.now(), revision: answer.revision, timer: this.#due,
                    byhint: this.#told > args.sincerevision, news: answer.operations.length});
                return answer;
            },
            onOperations: operations => {
                for (const operation of operations) {
                    this.applied.push(operation.revision);
                    const {label} = JSON.parse(operation.payloadjson);
                    // A concept that is asked for twice, by the timer and by a hint, is one concept.
                    if (label && !this.seen.has(label)) {
                        this.seen.set(label, {at: Date.now(), revision: operation.revision, timer: this.#due});
                    }
                }
            },
            onError: error => {
                this.meter.errors++;
                // The same as in use_collaboration.ts: a refusal ends the subscription, no answer does not.
                if (error.refused) {
                    this.push?.suspend();
                }
            },
            schedule: (callback, ms) => {
                // The time of the timer, not that of a request that waits because of a hint.
                if (this.#told <= this.poll.getRevision()) {
                    this.#due = Date.now() + ms;
                }
                return setTimeout(callback, ms);
            },
        });
        this.poll.setRevision(map.revision);
        this.poll.start();
        if (this.mode !== 'A') {
            this.connect(collab, PushClient);
        }
    }

    connect(collab, PushClient) {
        let cookie = '';
        const factory = url => {
            const source = new Subscription(url, cookie, this.meter);
            let opened = null;
            Object.defineProperty(source, 'onopen', {get: () => () => {
                this.meter.opened++;
                this.meter.open++;
                this.meter.most = Math.max(this.meter.most, this.meter.open);
                this.trace.push({what: 'open', at: Date.now()});
                opened?.({});
                if (this.mode === 'C') {
                    // Once more, for what came between the last request and the connection.
                    this.poll.stop();
                    void this.poll.pollOnce();
                }
            }, set: handler => { opened = handler; }});
            const close = source.close.bind(source);
            let closed = false;
            source.close = () => {
                this.meter.open -= !closed && this.meter.open > 0 && source.isopen ? 1 : 0;
                closed = true;
                close();
            };
            // The client of the editor sets its own handlers after this. What is counted here comes before them.
            let own = null;
            let failed = null;
            Object.defineProperty(source, 'onmessage', {get: () => event => {
                this.meter.hints++;
                this.#told = Math.max(this.#told, JSON.parse(event.data).revision);
                this.trace.push({what: 'hint', at: Date.now(), revision: JSON.parse(event.data).revision, timer: this.#due});
                own?.(event);
            }, set: handler => { own = handler; }});
            Object.defineProperty(source, 'onerror', {get: () => error => {
                this.meter.lost++;
                this.trace.push({what: 'lost', at: Date.now()});
                failed?.(error);
                if (this.mode === 'C' && !this.stopped) {
                    // Back to the timer until there is a connection again.
                    this.poll.start();
                    this.again = setTimeout(() => this.connect(collab, PushClient), 2000);
                }
            }, set: handler => { failed = handler; }});
            return source;
        };
        // The client of the editor finds its own way back to the hub. The trial C has one of its own, above.
        const again = this.mode === 'C' ? {} : {
            renew: () => {
                this.meter.renewed++;
                return this.call('mod_vimipad_get_push_subscription', {cmid: this.fixture.cmid, workspaceid: this.workspaceid});
            },
            onReconnect: () => this.poll.hint(),
            schedule: setTimeout, cancel: clearTimeout,
        };
        const ask = this.mode === 'C' ? () => { void this.poll.pollOnce(); } : revision => this.poll.hint(revision);
        this.push = new PushClient(collab, ask, factory, value => { cookie = value.split(';')[0]; }, again);
        this.push.start();
    }

    stop() {
        this.stopped = true;
        clearTimeout(this.again);
        this.push?.stop();
        this.poll?.stop();
    }
}

/** Two browsers of the first group with the editor, which note when a concept appears on the canvas. */
const openBrowsers = async(fixture, count) => {
    const {chromium} = createRequire(join(plugin, 'tests/playwright/package.json'))('@playwright/test');
    const browser = await chromium.launch();
    const pages = [];
    for (let i = 0; i < count; i++) {
        const page = await (await browser.newContext()).newPage();
        const number = i * fixture.workspaceids.length;
        const meter = {requests: 0};
        page.on('request', request => { meter.requests += request.url().includes('/lib/ajax/service.php') ? 1 : 0; });
        await page.addInitScript(() => {
            window.vimiseen = {};
            const note = node => (node.textContent ?? '').match(/\d+-\d+@\d+/g)?.forEach(label => { window.vimiseen[label] ??= Date.now(); });
            addEventListener('DOMContentLoaded', () => new MutationObserver(changes => changes.forEach(change => change.addedNodes.forEach(note)))
                .observe(document.body, {childList: true, subtree: true}));
        });
        await page.goto(`${fixture.baseurl}/login/index.php`);
        await page.waitForLoadState('networkidle');
        await page.fill('#username', fixture.usernames[number]);
        await page.fill('#password', fixture.password);
        await page.click('#loginbtn');
        await page.goto(`${fixture.baseurl}/mod/vimipad/view.php?id=${fixture.cmid}&group=${fixture.groupids[0]}&lang=en`);
        await page.locator('svg.vimipad-canvas').waitFor({timeout: 60000});
        pages.push({page, meter, seen: () => page.evaluate(() => window.vimiseen)});
    }
    return {pages, close: () => browser.close()};
};

/** CPU seconds and memory of the servers, from /proc. */
const PROCESSES = JSON.parse(process.env.PROCESSES ?? '{"moodle":"php -S","database":"postgres","hub":"mercure run"}');
const usage = () => {
    const ticks = 100;
    const out = {};
    for (const [name, pattern] of Object.entries(PROCESSES)) {
        let pids = [];
        try {
            pids = execFileSync('pgrep', ['-f', pattern], {encoding: 'utf8'}).trim().split('\n');
        } catch {
            // None of them runs.
        }
        out[name] = {cpu: 0, memory: 0, pids: pids.length};
        for (const pid of pids) {
            try {
                const stat = readFileSync(`/proc/${pid}/stat`, 'utf8').split(') ')[1].split(' ');
                // Times of children that have ended belong to it, or a database would seem to do nothing.
                out[name].cpu += stat.slice(11, 15).reduce((sum, value) => sum + Number(value), 0) / ticks;
                out[name].memory += Number(readFileSync(`/proc/${pid}/smaps_rollup`, 'utf8').match(/^Pss:\s+(\d+)/m)?.[1] ?? 0) / 1024;
            } catch {
                // It has ended meanwhile, or belongs to somebody else.
            }
        }
    }
    return out;
};

/** How long the server itself worked on each function since a moment, from what timing.php has noted. */
const TIMING = process.env.TIMING;
const work = since => {
    const lines = TIMING && existsSync(TIMING) ? readFileSync(TIMING, 'utf8').split('\n').filter(Boolean).map(line => JSON.parse(line)) : [];
    const own = lines.filter(({at}) => at >= since);
    return own.length === 0 ? null : Object.fromEntries([...new Set(own.map(({name}) => name))].map(name => {
        const took = own.filter(entry => entry.name === name).map(entry => entry.took);
        return [name.replace('mod_vimipad_', ''), {...spread(took), sum: took.reduce((sum, value) => sum + value, 0)}];
    }));
};

const percentile = (values, share) => {
    const sorted = [...values].sort((a, b) => a - b);
    return sorted.length ? sorted[Math.min(sorted.length - 1, Math.ceil(share * sorted.length) - 1)] : null;
};
const spread = values => ({n: values.length, p50: percentile(values, 0.5), p95: percentile(values, 0.95), p99: percentile(values, 0.99),
    max: values.length ? Math.max(...values) : null});

/** Load from k6. Resolves with its summary and the confirmed changes. */
const load = (fixturefile, pattern, seconds) => new Promise((resolve, reject) => {
    const summary = join(tmpdir(), `vimipad-k6-${process.pid}.json`);
    const child = spawn(process.env.K6 ?? 'k6', ['run', '--quiet', '-e', `FIXTURE=${fixturefile}`, '-e', `PATTERN=${pattern}`, '-e', `DURATION=${seconds}`, '-e', `MAXMS=${BUDGET}`,
        '-e', `EVERY=${pattern === 'together' ? 5 : 2}`, '-e', `SUMMARY=${summary}`, join(here, 'vimipad-push.k6.js')]);
    let output = '';
    child.stdout.on('data', data => { output += data; });
    child.stderr.on('data', data => { output += data; });
    child.on('close', code => {
        if (!existsSync(summary)) {
            reject(new Error(output.slice(-2000)));
            return;
        }
        const confirmed = [...output.matchAll(/CONFIRMED ({.*?})"/g)].map(found => JSON.parse(found[1].replaceAll('\\"', '"')));
        const result = {...JSON.parse(readFileSync(summary, 'utf8')), code, changes: confirmed,
            messages: output.split('\n').filter(line => /level=error/.test(line)).slice(0, 5)};
        rmSync(summary);
        resolve(result);
    });
});

/** Seed, and keep the file with the tokens for as long as it is needed only. */
const seed = (people, groups) => {
    const text = moodle('seed', people, groups);
    const file = join(tmpdir(), `vimipad-fixture-${process.pid}.json`);
    writeFileSync(file, text, {mode: 0o600});
    return {fixture: JSON.parse(text), file, forget: () => rmSync(file, {force: true})};
};

/** One measurement. */
const measure = async(clients, {mode, people, pattern, repeat, seconds}) => {
    moodle('push', mode === 'A' ? 'off' : 'on');
    const groups = Math.max(1, Math.round(people / 4));
    const {fixture, file, forget} = seed(people, groups);
    const crowd = Array.from({length: people}, (_, number) => new Person(fixture, number, mode, clients));
    await Promise.all(crowd.map(person => person.start()));
    // A browser with the editor knows no trial C.
    const browsers = mode === 'C' ? {pages: [], close: () => undefined} : await openBrowsers(fixture, 2);
    await wait(WARMUP);
    crowd.forEach(person => Object.assign(person.meter, {requests: 0, bytes: 0, errors: 0, hints: 0}));
    browsers.pages.forEach(({meter}) => { meter.requests = 0; });
    const before = usage();
    const lagged = [];
    let beat = Date.now();
    const heart = setInterval(() => { lagged.push(Date.now() - beat - 100); beat = Date.now(); }, 100);
    const began = Date.now();
    const k6 = pattern === 'idle' ? {confirmed: 0, conflicts: 0, errors: 0, late: 0, requests: 0, received: 0, sent: 0, changes: [], write: null, poll: null, code: 0}
        : await load(file, pattern, seconds);
    if (pattern === 'idle') {
        await wait(seconds * 1000);
    }
    const lasted = (Date.now() - began) / 1000;
    const after = usage();
    const meters = crowd.map(person => ({...person.meter}));
    const polls = spread(crowd.flatMap(person => person.trace.filter(({what, from}) => what === 'delta' && from >= began).map(({from, at}) => at - from)));
    // Where the requests come from: asked by the timer or after a hint, for something new or in vain, and how many of a person at a time.
    const deltas = crowd.flatMap(person => person.trace.filter(({what, from}) => what === 'delta' && from >= began)
        .map((entry, _, all) => ({...entry, beside: all.some(other => other !== entry && other.from <= entry.from && other.at > entry.from)})));
    const count = test => deltas.filter(test).length;
    const origin = {timer: count(({byhint}) => !byhint), hint: count(({byhint}) => byhint), invain: count(({byhint, news}) => byhint && news === 0),
        beside: count(({beside}) => beside)};
    const server = work(began);
    const browserrequests = browsers.pages.map(({meter}) => meter.requests);

    // Until everybody has everything, and no longer than the limit.
    const revisions = fixture.workspaceids.map((_, group) => Math.max(0, ...k6.changes
        .filter(change => (Number(change.label.split('-')[0]) - 1) % groups === group).map(change => change.revision)));
    const behind = () => crowd.filter(person => person.poll.getRevision() < revisions[person.number % groups]);
    const ended = Date.now();
    while (behind().length > 0 && Date.now() - ended < CONVERGENCE) {
        await wait(50);
    }
    const missing = behind().length;
    const converged = Date.now() - ended;
    const seen = await Promise.all(browsers.pages.map(({seen: read}) => read()));
    if (seen.length > 0) {
        for (let i = 0; i < 100 && k6.changes.length > 0; i++) {
            const own = k6.changes.filter(change => (Number(change.label.split('-')[0]) - 1) % groups === 0).map(change => change.label);
            const now = await Promise.all(browsers.pages.map(({seen: read}) => read()));
            now.forEach((labels, number) => { seen[number] = labels; });
            if (now.every(labels => own.every(label => label in labels))) {
                break;
            }
            await wait(100);
        }
    }
    clearInterval(heart);

    const own = change => (Number(change.label.split('-')[0]) - 1) % groups;
    const visible = [];
    const beforetimer = [];
    const lost = [];
    const doubled = crowd.reduce((sum, person) => sum + person.applied.length - new Set(person.applied).size, 0);
    let foreign = 0;
    for (const change of k6.changes) {
        const sent = Number(change.label.split('@')[1]);
        crowd.forEach(person => {
            const at = person.seen.get(change.label);
            if (person.number % groups !== own(change)) {
                foreign += at ? 1 : 0;
            } else if (at) {
                visible.push(at.at - sent);
                beforetimer.push(at.at < at.timer);
            } else {
                lost.push(change.label);
            }
        });
    }
    const inbrowser = k6.changes.filter(change => own(change) === 0)
        .flatMap(change => seen.map(labels => labels[change.label] === undefined ? null : labels[change.label] - Number(change.label.split('@')[1])));
    // The order of one change for one person: confirmed, hint, request, on the screen.
    const proof = k6.changes.slice(0, 3).map(change => {
        const person = crowd.find(entry => entry.number % groups === own(change) && entry.seen.has(change.label));
        const at = person?.seen.get(change.label)?.at;
        const hint = person?.trace.find(entry => entry.what === 'hint' && entry.revision >= change.revision);
        const delta = person?.trace.find(entry => entry.what === 'delta' && entry.at <= at + 5 && entry.at >= at - 5);
        const sent = Number(change.label.split('@')[1]);
        return {revision: change.revision, confirmed: change.at - sent, hint: hint ? hint.at - sent : null,
            request: delta ? delta.from - sent : null, answer: delta ? delta.at - sent : null, visible: at ? at - sent : null};
    });
    crowd.forEach(person => person.stop());
    await browsers.close();

    const checks = [];
    for (const [group, workspaceid] of fixture.workspaceids.entries()) {
        const [one, two] = ['fixture', 'summary'].map(name => join(tmpdir(), `vimipad-${name}-${process.pid}-${group}.json`));
        writeFileSync(one, JSON.stringify({workspaceid}));
        writeFileSync(two, JSON.stringify({confirmed: k6.changes.filter(change => own(change) === group).length}));
        try {
            // Without a single change there is no layout and nothing to compare with.
            checks.push(pattern === 'idle' ? '' : moodle('verify', one, two));
        } catch (error) {
            checks.push(String(error.stdout));
        }
        [one, two].forEach(name => rmSync(name));
    }
    forget();
    const sum = key => meters.reduce((total, meter) => total + meter[key], 0);
    const hints = sum('hints');
    const wrong = checks.flatMap(text => text.split('\n').filter(line => line.startsWith('WRONG') && !line.includes('layouts of the map')));
    const kept = {write: k6.write && k6.write.p95 < BUDGET, poll: polls.p95 !== null && polls.p95 < BUDGET && (!k6.poll || k6.poll.p95 < BUDGET)};
    const connected = crowd.filter(person => person.meter.opened > 0).length;
    return {
        mode, people, groups, pattern, repeat, seconds: Math.round(lasted), at: new Date(began).toISOString(),
        visible: spread(visible), browser: spread(inbrowser.filter(value => value !== null)), browsermissing: inbrowser.filter(value => value === null).length,
        beforetimer: beforetimer.length ? beforetimer.filter(Boolean).length / beforetimer.length : null,
        confirmed: k6.confirmed, persecond: k6.confirmed / lasted, write: k6.write, poll: polls, writerpoll: k6.poll,
        budget: BUDGET, kept, conflicts: k6.conflicts, k6errors: k6.errors, messages: k6.messages,
        clienterrors: sum('errors'), requests: sum('requests'), perminute: sum('requests') / people / lasted * 60,
        browserperminute: browserrequests.length ? browserrequests.reduce((a, b) => a + b, 0) / browserrequests.length / lasted * 60 : null,
        clientbytes: sum('bytes'), k6bytes: k6.received + k6.sent, hints, connected, disconnected: sum('lost'),
        missing, lost: lost.length, doubled, foreign, converged,
        servers: Object.fromEntries(Object.keys(after).map(name => [name, {
            cpu: Math.max(0, after[name].cpu - before[name].cpu) / lasted * 100, memory: after[name].memory,
        }])),
        origin, server, generator: {late: k6.late, lag: spread(lagged)}, proof, wrong,
        // Without hints on the line, B and C would only show that polling works.
        ok: missing === 0 && lost.length === 0 && foreign === 0 && k6.errors === 0 && wrong.length === 0
            && (mode === 'A' ? connected === 0 : connected === people && (pattern === 'idle' || hints > 0)),
    };
};

const run = async() => {
    mkdirSync(folder, {recursive: true});
    const clients = await editorClients();
    const sizes = flag('sizes', '4,16,40').split(',').map(Number);
    const seconds = Number(flag('seconds', 30));
    const modes = flag('modes', 'A,B,C').split(',');
    try {
        for (let repeat = 1; repeat <= Number(flag('repeat', 3)); repeat++) {
            // Another one begins each time, so that none always gets the cold or the tired machine.
            const order = modes.map((_, i) => modes[(i + repeat - 1) % modes.length]);
            for (const people of sizes) {
                for (const pattern of flag('patterns', 'idle,steady,together').split(',')) {
                    for (const mode of order) {
                        const result = await measure(clients, {mode, people, pattern, repeat, seconds});
                        appendFileSync(join(folder, 'runs.jsonl'), JSON.stringify(result) + '\n');
                        const over = ['write', 'poll'].filter(which => result.kept[which] === false);
                        if (!result.ok || over.length > 0) {
                            process.exitCode = 1;
                        }
                        process.stdout.write(`${mode} ${people} ${pattern} #${repeat}: ${result.ok ? 'ok' : 'NOT OK'}${
                            over.map(which => `, OVER THE LIMIT FOR ${which === 'write' ? 'WRITING' : 'POLLING'}`).join('')}, p50 ${result.visible.p50} p95 ${
                            result.visible.p95} ms, ${result.perminute.toFixed(1)} requests per person and minute, p95 of writing ${
                            Math.round(result.write?.p95 ?? 0)} and polling ${result.poll.p95} ms\n`);
                    }
                }
            }
        }
    } finally {
        moodle('push', 'restore');
    }
};

/** What happens when something goes wrong. Each entry says what was expected and what was found. */
const faults = async() => {
    mkdirSync(folder, {recursive: true});
    const clients = await editorClients();
    const results = [];
    const say = (what, ok, found) => {
        results.push({what, ok, found});
        process.stdout.write(`${ok ? 'ok    ' : 'NOT OK'} ${what}: ${JSON.stringify(found)}\n`);
    };
    const hub = command => execSync(process.env[`HUB_${command}`], {stdio: 'ignore', shell: '/bin/bash'});
    const {fixture, forget} = seed(4, 2);
    const revisions = fixture.workspaceids.map(() => 0);
    const change = async(group, label) => {
        const writer = new Person(fixture, group, 'A', clients);
        const at = Date.now();
        const answer = await writer.call('mod_vimipad_apply_operation', {
            cmid: fixture.cmid, workspaceid: fixture.workspaceids[group], baserevision: revisions[group], operationtype: 'node_create',
            payloadjson: JSON.stringify({type: 'concept', label}),
        });
        revisions[group] = answer.revision;
        return at;
    };
    const until = async(test, limit) => {
        const began = Date.now();
        while (!test() && Date.now() - began < limit) {
            await wait(20);
        }
        return test() ? Date.now() - began : null;
    };
    /** Somebody of a group who is no writer. */
    const crowd = async mode => {
        moodle('push', 'on');
        const people = [2, 3].map(number => new Person(fixture, number, mode, clients));
        await Promise.all(people.map(person => person.start()));
        await until(() => people.every(person => person.meter.opened > 0), 5000);
        await wait(1500);
        return people;
    };
    try {
        // Two browsers with a timer of ten seconds: whatever they show earlier has come by a hint.
        moodle('push', 'on');
        const settings = ['pollinterval', 'pollmin'].map(name => [name, execFileSync(php, ['-r',
            `define('CLI_SCRIPT', true); require('${join(here, '../../../../config.php')}'); echo get_config('mod_vimipad', '${name}'); set_config('${name}', 10, 'mod_vimipad');`],
        {encoding: 'utf8'})]);
        const browsers = await openBrowsers(fixture, 2);
        const polls = browsers.pages.map(() => []);
        browsers.pages.forEach(({page}, i) => page.on('request', request => {
            if ((request.postData() ?? '').includes('poll_changes')) {
                polls[i].push(Date.now());
            }
        }));
        // Right after a request of the timer, with nine seconds to go.
        await until(() => polls.every(list => list.length > 0), 15000);
        await wait(500);
        const timers = polls.map(list => list[list.length - 1]);
        const label = `1-0@${Date.now()}`;
        const sent = await change(0, label);
        let shown = [];
        await until(() => true, 0);
        for (let i = 0; i < 200 && !(shown.length === 2 && shown.every(at => at)); i++) {
            shown = (await Promise.all(browsers.pages.map(({seen}) => seen()))).map(labels => labels[label]);
            await wait(25);
        }
        say('two browsers show the change of somebody else before their next timer', shown.length === 2
            && shown.every((at, i) => at && at < timers[i] + 9500),
        shown.map((at, i) => ({visibleafter: at ? at - sent : null, timerdueafter: timers[i] + 10000 - sent})));
        // The same two pages through a breakdown of the hub, and another one.
        const subscribed = browsers.pages.map(() => 0);
        const attempts = browsers.pages.map(() => 0);
        browsers.pages.forEach(({page}, i) => {
            page.on('request', request => { attempts[i] += request.url().includes('?topic=') ? 1 : 0; });
            page.on('response', response => { subscribed[i] += response.url().includes('?topic=') && response.status() === 200 ? 1 : 0; });
        });
        await Promise.all(browsers.pages.map(({page}) => page.evaluate(() => { window.vimisame = true; })));
        const everywhere = async(wanted, limit) => {
            const began = Date.now();
            for (;;) {
                const at = (await Promise.all(browsers.pages.map(({seen}) => seen()))).map(labels => labels[wanted] ?? null);
                if (at.every(value => value) || Date.now() - began > limit) {
                    return at;
                }
                await wait(25);
            }
        };
        for (const round of [1, 2]) {
            const known = [...subscribed];
            hub('STOP');
            await wait(500);
            const blind = `1-${round}0@${Date.now()}`;
            const without = await change(0, blind);
            const late = await everywhere(blind, 25000);
            say(`breakdown ${round}: both pages get the change by their timer`, late.every(at => at), late.map(at => at && at - without));
            const started = Date.now();
            hub('START');
            await until(() => subscribed.every((count, i) => count > known[i]), 90000);
            const connected = Date.now() - started;
            // Right after a request of the timer, so that the next one is far away.
            const counts = polls.map(list => list.length);
            await until(() => polls.every((list, i) => list.length > counts[i]), 25000);
            await wait(300);
            const again = polls.map(list => list[list.length - 1]);
            const hinted = `1-${round}1@${Date.now()}`;
            const with_ = await change(0, hinted);
            const quick = await everywhere(hinted, 25000);
            const same = await Promise.all(browsers.pages.map(({page}) => page.evaluate(() => window.vimisame === true)));
            say(`breakdown ${round}: with the hub back both pages get a change before their next timer, without being loaded again`,
                subscribed.every((count, i) => count === known[i] + 1) && same.every(Boolean)
                && quick.every((at, i) => at && at < again[i] + 9500),
                {connectedafter: connected, visibleafter: quick.map(at => at && at - with_), timerdueafter: again.map(at => at + 10000 - with_),
                    connections: subscribed.map((count, i) => count - known[i]), attempts: [...attempts], samepage: same});
        }
        const concepts = await Promise.all(browsers.pages.map(({page}) => page.locator('.vimipad-canvas-node').count()));
        const {operations: all} = await new Person(fixture, 0, 'A', clients).call('mod_vimipad_poll_changes',
            {cmid: fixture.cmid, workspaceid: fixture.workspaceids[0], sincerevision: 0});
        const created = all.filter(operation => operation.operationtype === 'node_create').length;
        say('after both breakdowns every page shows each concept once', concepts.every(count => count === created), {pages: concepts, server: created});
        await browsers.close();
        settings.forEach(([name, value]) => execFileSync(php, ['-r',
            `define('CLI_SCRIPT', true); require('${join(here, '../../../../config.php')}'); set_config('${name}', ${Number(value)}, 'mod_vimipad');`]));

        for (const mode of ['B', 'C']) {
            const people = await crowd(mode);
            const [near, far] = people;
            await change(0, `${mode} isolation`);
            await until(() => near.seen.has(`${mode} isolation`), 12000);
            await wait(1000);
            say(`${mode}: only the own group gets a hint`, near.meter.hints > 0 && far.meter.hints === 0 && !far.seen.has(`${mode} isolation`),
                {own: near.meter.hints, other: far.meter.hints});

            const known = near.applied.length;
            for (let i = 0; i < 3; i++) {
                moodle('hint', fixture.workspaceids[0], revisions[0]);
            }
            await wait(1500);
            say(`${mode}: the same hint three times more applies nothing twice`, near.applied.length === known
                && new Set(near.applied).size === near.applied.length, {hints: near.meter.hints, applied: near.applied.length});

            for (const round of [1, 2, 3]) {
                const lost = near.meter.lost;
                hub('STOP');
                await until(() => near.meter.lost > lost, 10000);
                await change(0, `${mode} without hub ${round}`);
                const blind = await until(() => near.seen.has(`${mode} without hub ${round}`), 15000);
                say(`${mode}: without the hub the timer brings the change (${round})`, blind !== null, {milliseconds: blind, open: near.meter.open});
                hub('START');
                const opened = near.meter.opened;
                const connected = await until(() => near.meter.opened > opened && far.meter.open === 1, 70000);
                await wait(300);
                const hints = near.meter.hints;
                const label = `${mode} hub again ${round}`;
                await change(0, label);
                const again = await until(() => near.seen.has(label), 15000);
                const {at, timer} = near.seen.get(label) ?? {};
                await wait(300);
                say(`${mode}: with the hub back the change arrives by a hint, before the timer (${round})`,
                    again !== null && near.meter.hints > hints && at < timer && near.meter.open === 1,
                    {connectedafter: connected, milliseconds: again, byhint: near.meter.hints > hints, beforetimer: at < timer, open: near.meter.open});
            }
            const {revision} = await near.call('mod_vimipad_get_workspace', {cmid: fixture.cmid, groupid: fixture.groupids[0]});
            say(`${mode}: after three breakdowns nothing is missing, nothing was applied twice, and there was one connection at a time`,
                near.poll.getRevision() === revision && new Set(near.applied).size === near.applied.length
                && near.applied.every((value, i) => i === 0 || value > near.applied[i - 1]) && near.meter.most === 1,
                {client: near.poll.getRevision(), server: revision, applied: near.applied.length, mostopen: near.meter.most,
                    renewed: near.meter.renewed, order: near.trace.slice(-9).map(({what, revision: to}) => to ? `${what} ${to}` : what)});
            people.forEach(person => person.stop());

            const last = await crowd(mode);
            moodle('push', 'deaf');
            await change(0, `${mode} last hint missing`);
            const stale = await until(() => last[0].seen.has(`${mode} last hint missing`), 60000);
            say(`${mode}: the last hint does not come although the connection is open`, mode === 'B' ? stale !== null : stale === null,
                stale === null ? 'still out of date after 60 seconds: the limit of C' : {milliseconds: stale});
            moodle('push', 'on');
            await change(0, `${mode} next hint`);
            const caught = await until(() => last[0].seen.has(`${mode} next hint`) && last[0].seen.has(`${mode} last hint missing`), 15000);
            say(`${mode}: the next hint brings both`, caught !== null, {milliseconds: caught});
            const server = await last[0].call('mod_vimipad_get_workspace', {cmid: fixture.cmid, groupid: fixture.groupids[0]});
            say(`${mode}: revision of the client and of the server`, last[0].poll.getRevision() === server.revision,
                {client: last[0].poll.getRevision(), server: server.revision});
            last.forEach(person => person.stop());
        }

        const [own, stranger] = await crowd('B');
        moodle('leave', fixture.usernames[2]);
        await until(() => own.meter.open === 0, 15000);
        const renewed = own.meter.renewed;
        const hints = own.meter.hints;
        await change(0, 'B after leaving');
        await wait(8000);
        say('B: whoever leaves the group loses the connection and gets no new token', own.meter.open === 0 && own.meter.hints === hints
            && own.meter.renewed === renewed && !own.seen.has('B after leaving') && stranger.meter.open === 1,
        {open: own.meter.open, hints: own.meter.hints - hints, asked: own.meter.renewed - renewed, others: stranger.meter.open});

        hub('STOP');
        await until(() => stranger.meter.open === 0, 10000);
        moodle('push', 'off');
        hub('START');
        await wait(12000);
        const asked = stranger.meter.renewed;
        await change(1, 'B switched off');
        const plain = await until(() => stranger.seen.has('B switched off'), 15000);
        say('B: push switched off during a breakdown: one question, then polling alone', plain !== null && stranger.meter.open === 0 && asked === 1
            && stranger.meter.renewed === asked, {milliseconds: plain, open: stranger.meter.open, asked});
        [own, stranger].forEach(person => person.stop());
    } finally {
        moodle('push', 'restore');
        forget();
        writeFileSync(join(folder, 'faults.json'), JSON.stringify(results, null, 1) + '\n');
    }
    process.exitCode = results.every(entry => entry.ok) ? 0 : 1;
};

/** The table of all runs. Repetitions are put together by their median, with the range in brackets. */
const report = () => {
    const runs = readFileSync(join(folder, 'runs.jsonl'), 'utf8').trim().split('\n').map(line => JSON.parse(line));
    const keys = [...new Set(runs.map(entry => `${entry.people}|${entry.pattern}`))];
    const median = (values, digits = 0) => {
        const known = values.filter(value => value !== null && value !== undefined);
        if (known.length === 0) {
            return 'n/a';
        }
        const show = value => value.toFixed(digits);
        return `${show(percentile(known, 0.5))} (${show(Math.min(...known))}–${show(Math.max(...known))})`;
    };
    const out = [];
    for (const key of keys) {
        const [people, pattern] = key.split('|');
        out.push('', `### ${people} people in groups of four, ${pattern}`, '');
        const rows = [
            ['until visible, p50 ms', entry => entry.visible.p50], ['p95 ms', entry => entry.visible.p95], ['p99 ms', entry => entry.visible.p99],
            ['in a browser, p50 ms', entry => entry.browser.p50], ['in a browser, p95 ms', entry => entry.browser.p95],
            ['shown before the next timer, %', entry => entry.beforetimer === null ? null : entry.beforetimer * 100],
            ['confirmed changes per second', entry => entry.persecond, 2], ['write, p95 ms', entry => entry.write?.p95],
            ['poll, p95 ms', entry => entry.poll?.p95], ['poll of the writers after a conflict, p95 ms', entry => entry.writerpoll?.p95],
            [`writing within ${BUDGET} ms`, null], [`polling within ${BUDGET} ms`, null],
            ['requests per person and minute', entry => entry.perminute, 1], ['the same of a browser', entry => entry.browserperminute, 1],
            ['conflicts, each tried again', entry => entry.conflicts], ['errors', entry => entry.k6errors + entry.clienterrors],
            ['connections open / lost', null], ['hints', entry => entry.hints], ['kB to all clients', entry => entry.clientbytes / 1024],
            ['CPU of Moodle, %', entry => entry.servers.moodle?.cpu, 1], ['CPU of the database, %', entry => entry.servers.database?.cpu, 1],
            ['CPU of the hub, %', entry => entry.servers.hub?.cpu, 1], ['memory of Moodle, MB', entry => entry.servers.moodle?.memory],
            ['memory of the database, MB', entry => entry.servers.database?.memory], ['memory of the hub, MB', entry => entry.servers.hub?.memory],
            ['lost / applied twice / of other groups', null], ['until everybody had everything, ms', entry => entry.converged],
            ['load generator late, %', entry => entry.generator.late * 100, 1], ['delay of the clients, p99 ms', entry => entry.generator.lag.p99],
            ['runs that passed', null],
        ];
        out.push('| Median of the repetitions (range) | A polling | B polling and push | C push alone (trial) |', '|---|---|---|---|');
        const of = mode => runs.filter(entry => `${entry.people}|${entry.pattern}` === key && entry.mode === mode);
        for (const [name, read, digits] of rows) {
            out.push(`| ${name} | ${['A', 'B', 'C'].map(mode => {
                const group = of(mode);
                const sum = field => group.reduce((total, entry) => total + entry[field], 0);
                if (read) {
                    return median(group.map(read), digits);
                }
                if (name.includes(' within ')) {
                    const which = name.startsWith('writing') ? 'write' : 'poll';
                    const known = group.filter(entry => entry[which]);
                    return known.length ? `${known.filter(entry => entry[which].p95 < BUDGET).length} of ${known.length}` : 'n/a';
                }
                if (name.startsWith('connections')) {
                    return `${sum('connected')} / ${sum('disconnected')}`;
                }
                return name.startsWith('lost') ? `${sum('lost')} / ${sum('doubled')} / ${sum('foreign')}` : `${group.filter(entry => entry.ok).length} of ${group.length}`;
            }).join(' | ')} |`);
        }
    }
    out.push('', '### Order of events, milliseconds after sending', '', '| Mode | People | Revision | Confirmed | Hint | Request | Answer | Visible |', '|---|---|---|---|---|---|---|---|');
    for (const mode of ['A', 'B', 'C']) {
        runs.filter(entry => entry.mode === mode && entry.pattern === 'steady' && entry.repeat === 1).forEach(entry => entry.proof.forEach(line => {
            const show = value => value === null ? 'none' : value;
            out.push(`| ${mode} | ${entry.people} | ${line.revision} | ${line.confirmed} | ${show(line.hint)} | ${show(line.request)} | ${show(line.answer)} | ${show(line.visible)} |`);
        }));
    }
    if (existsSync(join(folder, 'faults.json'))) {
        out.push('', '### Faults', '', '| What | Result | Found |', '|---|---|---|');
        JSON.parse(readFileSync(join(folder, 'faults.json'), 'utf8')).forEach(entry =>
            out.push(`| ${entry.what} | ${entry.ok ? 'as expected' : 'NOT OK'} | \`${JSON.stringify(entry.found)}\` |`));
    }
    process.stdout.write(out.join('\n').trim() + '\n');
};

/** Runs in front of Moodle and notes the function and two times of each web service call, nothing about who asks or what for. */
const timing = () => {
    mkdirSync(folder, {recursive: true});
    writeFileSync(join(folder, 'timing.php'), `<?php
if (getenv('VIMIPAD_TIMING') && is_string($_POST['wsfunction'] ?? null)) {
    register_shutdown_function(static function () {
        $began = $_SERVER['REQUEST_TIME_FLOAT'];
        file_put_contents(getenv('VIMIPAD_TIMING'), json_encode([
            'name' => preg_replace('/\\W/', '', $_POST['wsfunction']),
            'at' => (int) round($began * 1000), 'took' => (int) round((microtime(true) - $began) * 1000),
        ]) . "\\n", FILE_APPEND | LOCK_EX);
    });
}
`);
    process.stdout.write(`${join(folder, 'timing.php')}\n`);
};

if (!folder || !['run', 'faults', 'report', 'timing'].includes(action)) {
    process.stderr.write('Usage: node push.mjs run|faults|report|timing <folder> [--sizes=] [--repeat=] [--seconds=] [--patterns=]\n');
    process.exit(1);
}
await {run, faults, report, timing}[action]();
