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
 * Browser stories for the canvas and for tidying up: without borders, with mouse, finger and
 * keyboard, for one person and for two.
 */

import {Browser, CDPSession, expect, Locator, Page, test} from '@playwright/test';
import {readEnv} from './support/env';
import {addConcept, callService, canvasNode, login, openEditor, openTab, scriptsReady, storedMap, tidyUp} from './support/vimipad';

const env = readEnv();

const canvas = (page: Page): Locator => page.locator('svg.vimipad-canvas');
const view = async(page: Page): Promise<number[]> => (await canvas(page).getAttribute('viewBox'))!.split(' ').map(Number);
/** How many pixels of the screen a unit of the map is. */
const scale = (page: Page): Promise<number> => canvas(page).evaluate(el => (el as SVGSVGElement).getScreenCTM()!.a);
const middle = async(target: Locator): Promise<{x: number; y: number}> => {
    const box = (await target.boundingBox())!;
    return {x: box.x + box.width / 2, y: box.y + box.height / 2};
};
/** Where a node is drawn, in units of the map. */
const placeOf = async(page: Page, label: string): Promise<{x: number; y: number}> => {
    const [x, y] = (await canvasNode(page, label).getAttribute('transform'))!.match(/-?[\d.]+/g)!.map(Number);
    return {x, y};
};
const button = (page: Page, name: string): Locator => page.getByRole('button', {name, exact: true});

const enter = async(browser: Browser, user: typeof env.userA, path: string, options = {}): Promise<Page> => {
    const page = await (await browser.newContext(options)).newPage();
    await login(page, env.baseURL, user);
    await openEditor(page, env.baseURL, path);
    // The mouse is moved to places on the screen, so the whole canvas has to be there.
    await canvas(page).evaluate(el => el.scrollIntoView({block: 'center'}));
    return page;
};

/** Begin with a map that has these concepts only. */
const concepts = async(page: Page, labels: string[]): Promise<void> => {
    for (const label of labels) {
        await addConcept(page, label);
        await expect(canvasNode(page, label)).toBeVisible();
    }
};

test.describe('The canvas', () => {
    const path = env.storyPaths.canvas;

    test('E1 - a node is carried beyond every edge, and stays there for everybody', async({browser}) => {
        test.setTimeout(150_000);
        const ada = await enter(browser, env.userA, path);
        await concepts(ada, ['Traveller', 'Settler']);
        const settler = await placeOf(ada, 'Settler');
        for (const [name, dx, dy] of [['left', -1, 0], ['top', 0, -1]] as const) {
            const before = await placeOf(ada, 'Traveller');
            const frame = (await canvas(ada).boundingBox())!;
            const from = await middle(canvasNode(ada, 'Traveller'));
            await ada.mouse.move(from.x, from.y);
            await ada.mouse.down();
            // To the edge, and then the pointer rests there while the picture goes on.
            const x = dx < 0 ? Math.max(frame.x, 0) + 6 : from.x;
            const y = dy < 0 ? Math.max(frame.y, 0) + 6 : from.y;
            await ada.mouse.move(x, y, {steps: 12});
            await expect.poll(async() => {
                const now = await placeOf(ada, 'Traveller');
                return dx < 0 ? before.x - now.x : before.y - now.y;
            }, {timeout: 20_000}).toBeGreaterThan(1500);
            await ada.mouse.up();
            const resting = await placeOf(ada, 'Traveller');
            await ada.waitForTimeout(300);
            expect(await placeOf(ada, 'Traveller'), name).toEqual(resting);
        }
        const place = await placeOf(ada, 'Traveller');
        expect(Math.max(place.x, place.y)).toBeLessThan(0);
        expect(await placeOf(ada, 'Settler')).toEqual(settler);
        await expect.poll(async() => (await storedMap(ada, path)).places.Traveller?.x, {timeout: 15_000}).toBeCloseTo(place.x, 0);

        await ada.reload();
        await expect(canvasNode(ada, 'Traveller')).toBeAttached({timeout: 30_000});
        const again = await placeOf(ada, 'Traveller');
        expect(again.x).toBeCloseTo(place.x, 0);
        expect(again.y).toBeCloseTo(place.y, 0);
        const ben = await enter(browser, env.userB, path);
        const seen = await placeOf(ben, 'Traveller');
        expect([seen.x, seen.y].map(Math.round)).toEqual([place.x, place.y].map(Math.round));
        await Promise.all([ada, ben].map(page => page.context().close()));
    });

    test('E2 - fit, regular size, wheel and keys move the picture and nothing else', async({browser}) => {
        const ada = await enter(browser, env.userA, path);
        const before = await storedMap(ada, path);
        await button(ada, 'Fit to view').click();
        for (const label of ['Traveller', 'Settler']) {
            const [frame, node] = [(await canvas(ada).boundingBox())!, (await canvasNode(ada, label).boundingBox())!];
            expect(node.x).toBeGreaterThanOrEqual(frame.x - 1);
            expect(node.y).toBeGreaterThanOrEqual(frame.y - 1);
            expect(node.x + node.width).toBeLessThanOrEqual(frame.x + frame.width + 1);
            expect(node.y + node.height).toBeLessThanOrEqual(frame.y + frame.height + 1);
        }
        const [x, y, w, h] = await view(ada);
        await button(ada, '100 % (regular size)').click();
        expect(await scale(ada)).toBeCloseTo(1, 2);
        const regular = await view(ada);
        // The middle of the picture stays in the middle.
        expect(regular[0] + regular[2] / 2).toBeCloseTo(x + w / 2, 0);
        expect(regular[1] + regular[3] / 2).toBeCloseTo(y + h / 2, 0);

        const center = await middle(canvas(ada));
        await ada.mouse.move(center.x, center.y);
        await ada.keyboard.down('Control');
        await ada.mouse.wheel(0, -200);
        await ada.keyboard.up('Control');
        await expect.poll(() => scale(ada)).toBeGreaterThan(1.05);
        await canvas(ada).focus();
        await ada.keyboard.press('0');
        expect(await scale(ada)).toBeCloseTo(1, 2);
        const start = await view(ada);
        await ada.keyboard.press('ArrowRight');
        await ada.keyboard.press('ArrowDown');
        const moved = await view(ada);
        expect([moved[0] > start[0], moved[1] > start[1]]).toEqual([true, true]);
        await ada.keyboard.press('+');
        expect(await scale(ada)).toBeGreaterThan(1.05);
        await ada.keyboard.press('1');
        expect((await view(ada))[2]).toBeCloseTo(w, 0);
        await ada.waitForTimeout(2500);
        const after = await storedMap(ada, path);
        expect([after.revision, after.layoutjson]).toEqual([before.revision, before.layoutjson]);
        await ada.context().close();
    });

    test('E3 - giving up a drag puts the node back, and a trembling hand moves nothing', async({browser}) => {
        const ada = await enter(browser, env.userA, path);
        await button(ada, 'Fit to view').click();
        const before = await placeOf(ada, 'Settler');
        const from = await middle(canvasNode(ada, 'Settler'));
        for (const [far, key] of [[80, 'Escape'], [2, null]] as const) {
            await ada.mouse.move(from.x, from.y);
            await ada.mouse.down();
            await ada.mouse.move(from.x + far, from.y + far, {steps: 4});
            if (key) {
                expect(await placeOf(ada, 'Settler')).not.toEqual(before);
                await ada.keyboard.press(key);
            }
            await ada.mouse.up();
            expect(await placeOf(ada, 'Settler')).toEqual(before);
        }
        await ada.waitForTimeout(1500);
        expect((await storedMap(ada, path)).places.Settler).toEqual(before);
        await ada.context().close();
    });

    test('E4 - full screen, portrait and landscape keep the whole map in sight', async({browser}) => {
        const ben = await enter(browser, env.userB, path);
        for (const size of [{width: 1280, height: 800}, {width: 480, height: 900}, {width: 900, height: 480}]) {
            await ben.setViewportSize(size);
            await button(ben, 'Fit to view').click();
            for (const label of ['Traveller', 'Settler']) {
                const [frame, node] = [(await canvas(ben).boundingBox())!, (await canvasNode(ben, label).boundingBox())!];
                expect(node.x + node.width).toBeLessThanOrEqual(frame.x + frame.width + 1);
                expect(node.y).toBeGreaterThanOrEqual(frame.y - 1);
            }
        }
        await ben.setViewportSize({width: 1280, height: 800});
        await button(ben, '100 % (regular size)').click();
        await button(ben, 'Full view').click();
        await expect.poll(async() => (await canvas(ben).boundingBox())!.width).toBeGreaterThan(1200);
        // The size of the letters does not change with the size of the window.
        await expect.poll(() => scale(ben)).toBeCloseTo(1, 1);
        await ben.keyboard.press('Escape');
        await ben.context().close();
    });
});

test('E5 - new and copied concepts of two people get free places, which stay in the map, the player and the submission', async({browser}) => {
    test.setTimeout(150_000);
    const path = env.storyPaths.insertion;
    const ada = await enter(browser, env.userA, path);
    /** Pairs of nodes that lie on each other on the screen. */
    const piles = async(page: Page): Promise<string[]> => page.locator('.vimipad-canvas-node').evaluateAll(nodes => {
        const boxes = nodes.map(node => ({name: node.textContent, box: (node.querySelector('rect, ellipse, polygon, path') ?? node).getBoundingClientRect()}));
        return boxes.flatMap((one, i) => boxes.slice(i + 1).filter(({box}) => box.left < one.box.right - 1 && one.box.left < box.right - 1
            && box.top < one.box.bottom - 1 && one.box.top < box.bottom - 1).map(({name}) => `${one.name} / ${name}`));
    });
    const inSight = async(page: Page, node: Locator): Promise<void> => {
        const [frame, box] = [(await canvas(page).boundingBox())!, (await node.boundingBox())!];
        expect(box.x >= frame.x - 1 && box.y >= frame.y - 1 && box.x + box.width <= frame.x + frame.width + 1
            && box.y + box.height <= frame.y + frame.height + 1).toBe(true);
    };
    const nodes = (page: Page): Locator => page.locator('svg.vimipad-canvas .vimipad-canvas-node');
    const places = (page: Page, within = ''): Promise<string[]> => page.locator(`${within} svg.vimipad-canvas .vimipad-canvas-node`)
        .evaluateAll(all => all.map(node => `${node.textContent} ${node.getAttribute('transform')}`).sort());

    // Far away from where a map usually begins, where all coordinates are negative.
    await concepts(ada, ['Home']);
    await canvas(ada).focus();
    for (let i = 0; i < 36; i++) {
        await ada.keyboard.press('ArrowLeft');
        await ada.keyboard.press('ArrowUp');
    }
    const [x, y, w, h] = await view(ada);
    expect(Math.max(x + w, y + h)).toBeLessThan(0);
    const long = 'A concept with a name that takes much more room than usual';
    await concepts(ada, [long, 'Second', 'Third']);
    for (const label of [long, 'Second', 'Third']) {
        const place = await placeOf(ada, label);
        expect(Math.max(place.x, place.y)).toBeLessThan(0);
        await inSight(ada, canvasNode(ada, label));
    }
    expect(await view(ada)).toEqual([x, y, w, h]);
    for (let i = 0; i < 4; i++) {
        const before = await places(ada);
        const count = await nodes(ada).count();
        // The bar of the node that was chosen before lies above it, maybe over the next one.
        await canvas(ada).focus();
        await ada.keyboard.press('Escape');
        await nodes(ada).filter({hasText: long}).last().click();
        await ada.locator('.vimipad-node-dock').getByRole('button', {name: 'Duplicate'}).click();
        await expect(nodes(ada)).toHaveCount(count + 1);
        await inSight(ada, nodes(ada).last());
        // Nobody else has moved.
        expect((await places(ada)).filter(place => before.includes(place)).length).toBeGreaterThanOrEqual(count);
    }
    await canvas(ada).focus();
    await ada.keyboard.press('Escape');
    expect(await piles(ada)).toEqual([]);

    // Both at once: whoever comes second is told, and gets another place next time.
    const ben = await enter(browser, env.userB, path);
    await Promise.all([ada, ben].map((page, i) => addConcept(page, `Together ${i}`)));
    await ada.waitForTimeout(4000);
    for (const [i, page] of [ada, ben].entries()) {
        if (await nodes(page).filter({hasText: `Together ${i}`}).count() === 0) {
            await expect(page.locator('.alert-danger')).toBeVisible();
            await addConcept(page, `Together ${i}`);
        }
    }
    for (const page of [ada, ben]) {
        await expect(nodes(page)).toHaveCount(10, {timeout: 30_000});
        await button(page, 'Fit to view').click();
        await expect.poll(() => piles(page), {timeout: 30_000}).toEqual([]);
    }
    await expect.poll(() => places(ben), {timeout: 30_000}).toEqual(await places(ada));

    const stored = async(): Promise<unknown> => (await storedMap(ada, path)).places;
    const all = await stored();
    expect(Object.values(all as object)).toHaveLength(6);
    await concepts(ada, ['Once more']);
    const more = await stored();
    await button(ada, 'Undo').click();
    await expect.poll(stored, {timeout: 15_000}).toEqual(all);
    await button(ada, 'Redo').click();
    await expect.poll(stored, {timeout: 15_000}).toEqual(more);
    const shown = await places(ada);
    await ada.reload();
    await expect(nodes(ada)).toHaveCount(11, {timeout: 30_000});
    expect(await places(ada)).toEqual(shown);

    await openTab(ada, env.baseURL, path, {tab: 'journal'});
    const viewer = '#vimipad-revision-viewer';
    await ada.getByRole('button', {name: 'Play from the beginning until now'}).click();
    await expect(ada.locator(`${viewer} svg.vimipad-canvas`)).toBeVisible({timeout: 30_000});
    await ada.locator(`${viewer} [data-vimipad-player="last"]`).click();
    expect(await places(ada, viewer)).toEqual(shown);
    await ada.getByRole('button', {name: 'Submit for grading'}).click();
    await expect(ada.getByRole('button', {name: 'Show Submission 1', exact: true})).toBeVisible();
    await scriptsReady(ada);
    await ada.getByRole('button', {name: 'Show Submission 1', exact: true}).click();
    await expect(ada.locator(`${viewer} .vimipad-revision-still`)).toBeVisible({timeout: 30_000});
    expect(await places(ada, viewer)).toEqual(shown);
    await Promise.all([ada, ben].map(page => page.context().close()));
});

test('E6 - what is let go of in the middle of a movement stays exactly there, for everybody and in one step', async({browser}) => {
    test.setTimeout(150_000);
    const path = env.storyPaths.dense;
    const ada = await enter(browser, env.userA, path);
    await concepts(ada, ['Carried', 'Other']);
    const ben = await enter(browser, env.userB, path);
    const cmid = Number(new URLSearchParams(path.split('?')[1]).get('id'));
    const steps = async(): Promise<{type: string; actor: number}[]> => (await callService<{steps: {type: string; actor: number}[]}>(
        ada, 'mod_vimipad_get_history', {cmid, workspaceid: (await storedMap(ada, path)).workspaceid})).data!.steps;
    const saved: string[] = [];
    ada.on('request', request => {
        if ((request.postData() ?? '').includes('mod_vimipad_save_layout')) {
            saved.push(request.url());
        }
    });
    /** All of a drag within one task of the browser, so that it cannot draw in between. */
    const atOnce = (label: string, way: [string, number, number][]): Promise<void> => canvasNode(ada, label).evaluate((node, events) => {
        const box = node.getBoundingClientRect();
        const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
        const target = node.querySelector('rect, ellipse, path')!;
        events.forEach(([type, dx, dy]) => target.dispatchEvent(new PointerEvent(type, {
            bubbles: true, cancelable: true, pointerId: 1, pointerType: 'mouse', isPrimary: true, clientX: x + dx, clientY: y + dy,
        })));
        // With a real release the browser does this by itself.
        target.releasePointerCapture(1);
    }, way);
    const start = await placeOf(ada, 'Carried');
    const before = await steps();
    const revision = (await storedMap(ada, path)).revision;
    const unit = 1 / await scale(ada);
    const at = (dx: number, dy: number): {x: number; y: number} => ({x: Math.round(start.x + dx * unit), y: Math.round(start.y + dy * unit)});
    const near = (is: {x: number; y: number}, should: {x: number; y: number}): void => {
        expect(Math.abs(is.x - should.x)).toBeLessThanOrEqual(1);
        expect(Math.abs(is.y - should.y)).toBeLessThanOrEqual(1);
    };
    const ways: [[string, number, number][], [number, number]][] = [
        // Two movements and the release; the first is too small to be one.
        [[['pointerdown', 0, 0], ['pointermove', 1, 0], ['pointermove', 90, 60], ['pointerup', 90, 60]], [90, 60]],
        // The last step comes with the release only.
        [[['pointerdown', 0, 0], ['pointermove', -50, -20], ['pointerup', -60, -30]], [30, 30]],
    ];
    for (const [i, [way, to]] of ways.entries()) {
        await atOnce('Carried', way);
        await expect.poll(() => saved.length, {timeout: 15_000}).toBe(i + 1);
        const shown = await placeOf(ada, 'Carried');
        near(shown, at(...to));
        await expect.poll(async() => (await storedMap(ada, path)).places.Carried, {timeout: 15_000}).toEqual(shown);
        await expect.poll(async() => {
            const {x, y} = await placeOf(ben, 'Carried');
            return [Math.round(x), Math.round(y)];
        }, {timeout: 30_000}).toEqual([shown.x, shown.y]);
    }
    const last = await placeOf(ada, 'Carried');

    // Clicks and drags that are given up leave nothing behind.
    await atOnce('Carried', [['pointerdown', 0, 0], ['pointermove', 1, 1], ['pointerup', 1, 1]]);
    await atOnce('Other', [['pointerdown', 0, 0], ['pointermove', 80, 40], ['pointercancel', 0, 0], ['pointerup', 80, 40]]);
    await ada.waitForTimeout(1500);
    expect(saved).toHaveLength(2);
    const after = await steps();
    expect(after.slice(before.length).map(({type}) => type)).toEqual(['', '']);
    expect(new Set(after.map(({actor}) => actor)).size).toBe(1);
    expect((await storedMap(ada, path)).revision).toBe(revision);
    // Nothing is blocked for the other one.
    await expect(ben.locator('.vimipad-canvas-node-locked')).toHaveCount(0);

    await button(ada, 'Undo').click();
    await expect.poll(() => placeOf(ada, 'Carried'), {timeout: 15_000}).not.toEqual(last);
    near(await placeOf(ada, 'Carried'), at(90, 60));
    await button(ada, 'Redo').click();
    await expect.poll(() => placeOf(ada, 'Carried'), {timeout: 15_000}).toEqual(last);
    await expect.poll(async() => (await storedMap(ada, path)).places.Carried, {timeout: 15_000}).toEqual(last);
    await ada.reload();
    await expect(canvasNode(ada, 'Carried')).toBeAttached({timeout: 30_000});
    expect(await placeOf(ada, 'Carried')).toEqual(last);
    await Promise.all([ada, ben].map(page => page.context().close()));
});

test('E7 - a copy belongs to the containers of its original, or there is none', async({browser}) => {
    const path = env.storyPaths.containers;
    const ada = await enter(browser, env.userA, path);
    await button(ada, 'Fit to view').click();
    const nodes = (label: string): Locator => ada.locator('svg.vimipad-canvas .vimipad-canvas-node').filter({hasText: label});
    const copy = async(label: string): Promise<void> => {
        await canvas(ada).focus();
        await ada.keyboard.press('Escape');
        await nodes(label).first().click();
        await ada.locator('.vimipad-node-dock').getByRole('button', {name: 'Duplicate'}).click();
    };
    const before = await storedMap(ada, path);
    const picture = await view(ada);
    await copy('Tight');
    await expect(ada.locator('.alert-danger')).toContainText('There is no room for a copy of “Tight” in its container');
    await expect(nodes('Tight')).toHaveCount(1);
    await expect(button(ada, 'Undo')).toBeDisabled();
    expect(await view(ada)).toEqual(picture);
    const same = await storedMap(ada, path);
    expect([same.revision, same.layoutjson]).toEqual([before.revision, before.layoutjson]);

    await copy('Roomy');
    await expect(nodes('Roomy')).toHaveCount(2);
    const places = (): Promise<(string | null)[]> => nodes('Roomy').evaluateAll(all => all.map(node => node.getAttribute('transform')).sort());
    const shown = await places();
    for (const place of shown) {
        const [x, y] = place!.match(/-?[\d.]+/g)!.map(Number);
        expect(x > 1050 && x < 1550 && y > 480 && y < 880).toBe(true);
    }
    await button(ada, 'Undo').click();
    await expect(nodes('Roomy')).toHaveCount(1);
    await button(ada, 'Redo').click();
    await expect(nodes('Roomy')).toHaveCount(2);
    await ada.reload();
    await expect(nodes('Roomy')).toHaveCount(2, {timeout: 30_000});
    expect(await places()).toEqual(shown);
    await ada.context().close();
});

test('F1 - with fingers: one moves the picture or a node, two zoom, and a second one ends a drag', async({browser}) => {
    const path = env.storyPaths.touch;
    const page = await enter(browser, env.userA, path, {hasTouch: true, viewport: {width: 900, height: 700}});
    await concepts(page, ['Finger']);
    await canvas(page).scrollIntoViewIfNeeded();
    await button(page, 'Fit to view').click();
    await button(page, '100 % (regular size)').click();
    const cdp: CDPSession = await page.context().newCDPSession(page);
    const touch = (type: string, points: [number, number][]): Promise<unknown> => cdp.send('Input.dispatchTouchEvent', {
        type: type as 'touchStart', touchPoints: points.map(([x, y], id) => ({x, y, id})),
    });
    const at = await middle(canvasNode(page, 'Finger'));
    const before = await placeOf(page, 'Finger');

    // The finger is faster than the page is drawn: nothing here waits for anything, and the browser is slowed down.
    await cdp.send('Emulation.setCPUThrottlingRate', {rate: 6});
    await touch('touchStart', [[at.x, at.y]]);
    await Promise.all([
        ...Array.from({length: 8}, (_, i) => touch('touchMove', [[at.x + (i + 1) * 10, at.y + (i + 1) * 5]])),
        touch('touchEnd', []),
    ]);
    await cdp.send('Emulation.setCPUThrottlingRate', {rate: 1});
    const moved = await placeOf(page, 'Finger');
    expect(moved.x - before.x).toBeCloseTo(80, -1);
    expect(moved.y - before.y).toBeCloseTo(40, -1);
    await expect.poll(async() => (await storedMap(page, path)).places.Finger?.x, {timeout: 15_000}).toBeCloseTo(moved.x, 0);

    // A second finger comes down while the node is carried: the node goes back, and the two zoom.
    const now = await middle(canvasNode(page, 'Finger'));
    const size = await scale(page);
    await touch('touchStart', [[now.x, now.y]]);
    await touch('touchMove', [[now.x - 40, now.y]]);
    await touch('touchStart', [[now.x - 40, now.y], [now.x + 40, now.y + 120]]);
    for (let i = 1; i <= 8; i++) {
        await touch('touchMove', [[now.x - 40 - i * 8, now.y], [now.x + 40 + i * 8, now.y + 120]]);
    }
    await touch('touchEnd', []);
    expect(await placeOf(page, 'Finger')).toEqual(moved);
    expect(await scale(page)).toBeGreaterThan(size * 1.2);
    await page.context().close();
});

test.describe('Tidying up', () => {
    const overlap = async(page: Page, a: string, b: string): Promise<boolean> => {
        const [p, q] = [(await canvasNode(page, a).boundingBox())!, (await canvasNode(page, b).boundingBox())!];
        return p.x < q.x + q.width && q.x < p.x + p.width && p.y < q.y + q.height && q.y < p.y + p.height;
    };
    /** Put a node somewhere with the mouse. */
    const put = async(page: Page, label: string, onto: string, dx: number, dy: number): Promise<void> => {
        // The bar of a node that is still chosen could lie above this one.
        await canvas(page).focus();
        await page.keyboard.press('Escape');
        const [from, to] = [await middle(canvasNode(page, label)), await middle(canvasNode(page, onto))];
        await page.mouse.move(from.x, from.y);
        await page.mouse.down();
        await page.mouse.move(to.x + dx, to.y + dy, {steps: 10});
        await page.mouse.up();
    };

    test('T1 - gently, a part only, anew, taken back and done again, for both people', async({browser}) => {
        test.setTimeout(180_000);
        const path = env.storyPaths.tidy;
        const ada = await enter(browser, env.userA, path);
        await concepts(ada, ['One', 'Two', 'Three', 'Four']);
        // With some room around the map: near the edge the picture would go on under the pointer.
        await button(ada, 'Fit to view').click();
        await canvas(ada).focus();
        for (let i = 0; i < 3; i++) {
            await ada.keyboard.press('-');
        }
        await put(ada, 'Two', 'One', 20, 8);
        await put(ada, 'Four', 'Three', 20, 8);
        await canvas(ada).focus();
        await ada.keyboard.press('Escape');
        expect([await overlap(ada, 'One', 'Two'), await overlap(ada, 'Three', 'Four')]).toEqual([true, true]);
        await ada.waitForTimeout(1500);
        const ben = await enter(browser, env.userB, path);
        const messy = await storedMap(ada, path);

        // Only what is selected is moved.
        await canvasNode(ada, 'One').click({modifiers: ['Shift'], position: {x: 4, y: 4}});
        await canvasNode(ada, 'Two').click({modifiers: ['Shift']});
        await tidyUp(ada, 'gentle', 'selection');
        await expect.poll(() => overlap(ada, 'One', 'Two')).toBe(false);
        expect(await overlap(ada, 'Three', 'Four')).toBe(true);
        await expect.poll(async() => {
            const {places} = await storedMap(ben, path);
            return [places.Three, places.Four];
        }).toEqual([messy.places.Three, messy.places.Four]);

        await ada.keyboard.press('Escape');
        await tidyUp(ada, 'gentle');
        await expect.poll(() => overlap(ada, 'Three', 'Four')).toBe(false);
        await tidyUp(ada, 'rebuild');
        await ada.waitForTimeout(1000);
        const tidy = await storedMap(ada, path);
        // Once more changes nothing.
        await tidyUp(ada, 'rebuild');
        await ada.waitForTimeout(1500);
        expect((await storedMap(ada, path)).layoutjson).toBe(tidy.layoutjson);

        // Ben sees the same picture without having done anything.
        for (const label of ['One', 'Two', 'Three', 'Four']) {
            await expect.poll(() => placeOf(ben, label), {timeout: 30_000}).toEqual(await placeOf(ada, label));
        }
        for (let i = 0; i < 3; i++) {
            await button(ada, 'Undo').click();
            await ada.waitForTimeout(400);
        }
        await expect.poll(async() => (await storedMap(ada, path)).places, {timeout: 15_000}).toEqual(messy.places);
        for (let i = 0; i < 3; i++) {
            await button(ada, 'Redo').click();
            await ada.waitForTimeout(400);
        }
        await expect.poll(async() => (await storedMap(ada, path)).places, {timeout: 15_000}).toEqual(tidy.places);
        await ada.reload();
        await expect(canvasNode(ada, 'Four')).toBeVisible({timeout: 30_000});
        expect(await placeOf(ada, 'Four')).toEqual(tidy.places.Four);
        await Promise.all([ada, ben].map(page => page.context().close()));
    });

    test('T2 - of two people at the same time, the later one is told and changes nothing', async({browser}) => {
        test.setTimeout(150_000);
        const path = env.storyPaths.conflict;
        const ada = await enter(browser, env.userA, path);
        await concepts(ada, ['Left', 'Right']);
        await button(ada, 'Fit to view').click();
        await button(ada, '100 % (regular size)').click();
        await put(ada, 'Right', 'Left', 15, 8);
        await ada.waitForTimeout(1500);
        const ben = await enter(browser, env.userB, path);
        await button(ben, 'Fit to view').click();
        await button(ben, '100 % (regular size)').click();

        // The arrangement of Ada is on its way while Ben moves a node.
        let release: () => void = () => undefined;
        const held = new Promise<void>(resolve => { release = resolve; });
        await ada.route('**/lib/ajax/service.php*', async route => {
            if ((route.request().postData() ?? '').includes('apply_arrangement')) {
                await held;
            }
            await route.continue();
        });
        await button(ada, 'Tidy up').click();
        await ada.locator('.vimipad-tidy-gentle-all').click();
        const before = (await storedMap(ben, path)).places;
        await put(ben, 'Right', 'Right', 160, 90);
        await expect.poll(async() => (await storedMap(ben, path)).places.Right).not.toEqual(before.Right);
        const after = await storedMap(ben, path);
        release();
        await expect(ada.getByText('The map has been changed in the meantime.', {exact: false})).toBeVisible({timeout: 20_000});
        expect((await storedMap(ada, path)).layoutjson).toBe(after.layoutjson);
        await expect.poll(() => placeOf(ada, 'Right'), {timeout: 30_000}).toEqual(await placeOf(ben, 'Right'));
        // With the present state it works.
        await tidyUp(ada, 'rebuild');
        await expect.poll(async() => (await storedMap(ada, path)).layoutjson).not.toBe(after.layoutjson);
        await Promise.all([ada, ben].map(page => page.context().close()));
    });
});
