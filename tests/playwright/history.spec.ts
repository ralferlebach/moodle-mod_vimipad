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
 * Browser stories for interim states and submissions, for the player, and for the contributions
 * that a teacher can have worked out.
 */

import {Browser, expect, Locator, Page, test} from '@playwright/test';
import {readEnv, TestUser} from './support/env';
import {addConcept, callService, canvasNode, login, openEditor, openTab, storedMap} from './support/vimipad';

const env = readEnv();
const idOf = (path: string): number => Number(new URLSearchParams(path.split('?')[1]).get('id'));

const enter = async(browser: Browser, user: TestUser): Promise<Page> => {
    const page = await (await browser.newContext()).newPage();
    await login(page, env.baseURL, user);
    return page;
};
const journal = (page: Page, path: string): Promise<void> => openTab(page, env.baseURL, path, {tab: 'journal'});
const states = (page: Page): Locator => page.locator('.vimipad-states tbody tr');
const viewer = '#vimipad-revision-viewer';
const film = (page: Page): Locator => page.locator(`${viewer} svg.vimipad-canvas`);
const labels = async(page: Page): Promise<string[]> => (await film(page).locator('.vimipad-canvas-node').allTextContents()).sort();
const placeIn = (page: Page, label: string): Promise<string | null> =>
    film(page).locator('.vimipad-canvas-node', {hasText: label}).getAttribute('transform');
const player = (page: Page, key: string): Locator => page.locator(`${viewer} [data-vimipad-player="${key}"]`);
const counter = (page: Page): Locator => page.locator(`${viewer} .vimipad-revision-counter`);

/** Add a concept and wait until it is stored with its place. */
const add = async(page: Page, path: string, label: string): Promise<void> => {
    await addConcept(page, label);
    await expect(canvasNode(page, label)).toBeVisible();
    await expect.poll(async() => (await storedMap(page, path)).nodes.some(node => node.label === label), {timeout: 20_000}).toBe(true);
};
/** Move a concept through the service of the editor. */
const move = async(page: Page, path: string, label: string, x: number, y: number): Promise<void> => {
    const map = await storedMap(page, path);
    const {stableid} = map.nodes.find(node => node.label === label)!;
    const answer = await callService(page, 'mod_vimipad_save_layout', {
        cmid: idOf(path), workspaceid: map.workspaceid, layoutjson: JSON.stringify({v: 1, pos: {[stableid]: {x, y}}}),
        viewportjson: '', mode: 'merge',
    });
    expect(answer.errorcode).toBeUndefined();
};
const keep = async(page: Page): Promise<void> => page.getByRole('button', {name: 'Keep the current state'}).click();
/** Show a state on its own. */
const showState = async(page: Page, name: string): Promise<void> => {
    await page.getByRole('button', {name: `Show ${name}`, exact: true}).click();
    await expect(film(page)).toBeVisible({timeout: 30_000});
    await expect(page.locator(`${viewer} .vimipad-revision-still`)).toBeVisible();
};

test('Z1 - interim states and submissions, opened again and handed in once more', async({browser}) => {
    test.setTimeout(240_000);
    const path = env.storyPaths.states;
    const ada = await enter(browser, env.userA);
    await openEditor(ada, env.baseURL, path);
    await add(ada, path, 'Seed');
    await journal(ada, path);
    await keep(ada);
    await expect(states(ada)).toHaveCount(1);
    // The same content in another arrangement is a state of its own.
    await move(ada, path, 'Seed', 1500, 900);
    await journal(ada, path);
    await keep(ada);
    await expect(states(ada)).toHaveCount(2);

    // A page that shows an older map keeps nothing.
    const ben = await enter(browser, env.userB);
    await journal(ada, path);
    await openEditor(ben, env.baseURL, path);
    await add(ben, path, 'Sprout');
    await keep(ada);
    await expect(ada.getByText('Nothing has been kept', {exact: false})).toBeVisible();
    await expect(states(ada)).toHaveCount(2);

    // Neither locked nor handed in so far.
    const teacher = await enter(browser, env.teacher);
    await openTab(teacher, env.baseURL, path, {tab: 'grade'});
    await expect(teacher.locator('a[href*="snapshotid="]')).toHaveCount(0);
    expect((await storedMap(ada, path)).locked).toBe(0);

    // Two clicks are one submission.
    await ada.getByRole('button', {name: 'Submit for grading'}).dblclick();
    await expect(states(ada)).toHaveCount(3);
    await expect(states(ada).first()).toContainText('Submission 1');
    await expect(ada.getByRole('button', {name: 'Keep the current state'})).toHaveCount(0);
    await openTab(teacher, env.baseURL, path, {tab: 'grade'});
    await expect(teacher.locator('a[href*="snapshotid="]')).toHaveCount(1);
    await teacher.locator('a[href*="snapshotid="]').click();
    await teacher.locator('input[name="reopen"]').locator('xpath=ancestor::form').locator('[type="submit"]').click();

    await openEditor(ada, env.baseURL, path);
    await add(ada, path, 'Leaf');
    await journal(ada, path);
    await ada.getByRole('button', {name: 'Submit for grading'}).click();
    await expect(states(ada)).toHaveCount(4);
    await expect(states(ada).locator('td:first-child')).toHaveText(['Submission 2', 'Submission 1', 'Interim state 2', 'Interim state 1']);

    // After a reload each of them is what it was.
    await ada.reload();
    await showState(ada, 'Interim state 1');
    expect(await labels(ada)).toEqual(['Seed']);
    const first = await placeIn(ada, 'Seed');
    await showState(ada, 'Interim state 2');
    expect(await labels(ada)).toEqual(['Seed']);
    expect(await placeIn(ada, 'Seed')).toBe('translate(1500, 900)');
    expect(first).not.toBe('translate(1500, 900)');
    await showState(ada, 'Submission 1');
    expect(await labels(ada)).toEqual(['Seed', 'Sprout']);
    await showState(ada, 'Submission 2');
    expect(await labels(ada)).toEqual(['Leaf', 'Seed', 'Sprout']);
    // One map is one entry to grade.
    await openTab(teacher, env.baseURL, path, {tab: 'grade'});
    await expect(teacher.locator('a[href*="snapshotid="]')).toHaveCount(1);
    await Promise.all([ada, ben, teacher].map(page => page.context().close()));
});

test('V1 - a map comes about again: two people, steered with the mouse and the keyboard', async({browser}) => {
    test.setTimeout(240_000);
    const path = env.storyPaths.player;
    const ada = await enter(browser, env.userA);
    const ben = await enter(browser, env.userB);
    await openEditor(ada, env.baseURL, path);
    await add(ada, path, 'Rain');
    await openEditor(ben, env.baseURL, path);
    await add(ben, path, 'River');
    await move(ada, path, 'Rain', -700, -400);
    const river = (await storedMap(ben, path)).nodes.find(node => node.label === 'River')!;
    const before = await storedMap(ben, path);
    await callService(ben, 'mod_vimipad_apply_operation', {
        cmid: idOf(path), workspaceid: before.workspaceid, baserevision: before.revision, operationtype: 'node_delete',
        payloadjson: JSON.stringify({stableid: river.stableid}),
    });

    // No state has been kept, nothing was written into the journal, nothing handed in.
    await journal(ada, path);
    await expect(states(ada)).toHaveCount(0);
    const untouched = await storedMap(ada, path);
    await ada.getByRole('button', {name: 'Play from the beginning until now'}).click();
    await expect(film(ada)).toBeVisible({timeout: 30_000});
    const total = Number(await ada.locator(`${viewer} .vimipad-revision-scrubber`).getAttribute('max'));
    expect(total).toBeGreaterThanOrEqual(4);
    // The stories ask for less movement, so it does not start by itself.
    await expect(counter(ada)).toHaveText(`Step 0 / ${total}`);
    expect(await labels(ada)).toEqual([]);

    const who = ada.locator(`${viewer} .vimipad-revision-who`);
    const tag = film(ada).locator('.vimipad-attribution-tag');
    await player(ada, 'forward').click();
    await expect(who).toContainText('Ada Author');
    await expect(who).toContainText('Added “Rain”');
    await expect(tag).toContainText('Ada Author');
    const color = (): Promise<string | null> => film(ada).locator('.vimipad-attribution rect').first().getAttribute('stroke');
    const adas = await color();
    // The tag covers no node.
    const boxes = await Promise.all([tag, film(ada).locator('.vimipad-canvas-node').first()].map(target => target.boundingBox()));
    expect(boxes[0]!.y + boxes[0]!.height <= boxes[1]!.y || boxes[0]!.y >= boxes[1]!.y + boxes[1]!.height
        || boxes[0]!.x + boxes[0]!.width <= boxes[1]!.x || boxes[0]!.x >= boxes[1]!.x + boxes[1]!.width).toBe(true);
    await player(ada, 'forward').click();
    await expect(who).toContainText('Ben Builder');
    expect(await color()).not.toBe(adas);
    expect(await labels(ada)).toEqual(['Rain', 'River']);

    // With the keyboard: the slider goes step by step, the buttons take Enter.
    await ada.locator(`${viewer} .vimipad-revision-scrubber`).focus();
    await ada.keyboard.press('End');
    await expect(counter(ada)).toHaveText(`Step ${total} / ${total}`);
    await expect(who).toContainText('Deleted “River”');
    await expect(film(ada).locator('.vimipad-attribution-gone')).toHaveCount(1);
    expect(await labels(ada)).toEqual(['Rain']);
    expect(await placeIn(ada, 'Rain')).toBe('translate(-700, -400)');
    await ada.keyboard.press('ArrowLeft');
    await expect(counter(ada)).toHaveText(`Step ${total - 1} / ${total}`);

    // Nobody waits for the original time: at 32 times the speed, without pauses, it is over soon.
    await ada.getByRole('button', {name: '32×'}).click();
    await ada.locator(`${viewer} .vimipad-revision-pauses button`).first().click();
    await player(ada, 'restart').focus();
    await ada.keyboard.press('Enter');
    await expect(counter(ada)).toHaveText(`Step ${total} / ${total}`, {timeout: 30_000});
    await expect(player(ada, 'play')).toHaveText(/Play/);

    // What Ben does meanwhile comes in only when it is loaded again. Looking has changed nothing.
    // Only the key for the hub is a new one each time.
    expect({...await storedMap(ada, path), collab: null}).toEqual({...untouched, collab: null});
    await openEditor(ben, env.baseURL, path);
    await add(ben, path, 'Sea');
    await expect(counter(ada)).toHaveText(`Step ${total} / ${total}`);
    expect(await labels(ada)).toEqual(['Rain']);
    await player(ada, 'refresh').click();
    await expect(counter(ada)).toHaveText(new RegExp(`Step 0 / ${total + 1}`));
    await player(ada, 'last').click();
    expect(await labels(ada)).toEqual(['Rain', 'Sea']);

    // Ranges, and the wrong way round.
    await journal(ada, path);
    await keep(ada);
    await expect(states(ada)).toHaveCount(1);
    await move(ada, path, 'Rain', 300, 300);
    await journal(ada, path);
    await ada.getByRole('button', {name: 'Play from the beginning until now'}).click();
    const [from, to] = ['from', 'to'].map(end => ada.locator(`${viewer} [data-vimipad-range="${end}"]`));
    await expect(from).toBeVisible({timeout: 30_000});
    await from.selectOption({index: 1});
    await expect(counter(ada)).toHaveText('Step 0 / 1', {timeout: 30_000});
    expect(await placeIn(ada, 'Rain')).toBe('translate(-700, -400)');
    await player(ada, 'last').click();
    expect(await placeIn(ada, 'Rain')).toBe('translate(300, 300)');
    await to.selectOption({index: 0});
    await expect(ada.locator(`${viewer} .vimipad-revision-still`)).toBeVisible({timeout: 30_000});
    await Promise.all([ada, ben].map(page => page.context().close()));
});

test('V2 - contributions are worked out for the teacher only, when asked for', async({browser}) => {
    test.setTimeout(150_000);
    // The map of the story before, or whatever is there of it.
    const path = env.storyPaths.player;
    const ada = await enter(browser, env.userA);
    await openEditor(ada, env.baseURL, path);
    await add(ada, path, 'Cloud');
    await journal(ada, path);
    await ada.getByRole('button', {name: 'Submit for grading'}).click();
    await expect(states(ada).first()).toContainText('Submission 1');

    const teacher = await enter(browser, env.teacher);
    const asked: string[] = [];
    teacher.on('request', request => {
        if ((request.postData() ?? '').includes('get_contributions')) {
            asked.push(request.url());
        }
    });
    await openTab(teacher, env.baseURL, path, {tab: 'grade'});
    await teacher.locator('a[href*="snapshotid="]').first().click();
    const snapshotid = Number(new URL(teacher.url()).searchParams.get('snapshotid'));
    await teacher.waitForLoadState('networkidle');
    expect(asked).toEqual([]);
    expect(await teacher.content()).not.toContain('The statistics show logged entries');
    await teacher.getByRole('button', {name: 'Work out the contributions'}).click();
    const report = teacher.locator('#vimipad-contributions');
    await expect(report).toContainText('The figures do not allow any direct conclusion', {timeout: 30_000});
    const people = report.locator('[data-vimipad-table="people"] tbody tr');
    await expect(people.filter({hasText: 'Ada Author'})).toHaveCount(1);
    await expect(people.filter({hasText: 'Ben Builder'})).toHaveCount(1);
    await expect(report.locator('table')).toHaveCount(6);
    const [total, ...kinds] = await Promise.all([
        people.filter({hasText: 'Ada Author'}).locator('td').first().innerText(),
        ...(await report.locator('[data-vimipad-table="kinds"] tbody tr', {hasText: 'Ada Author'}).locator('td').all())
            .map(cell => cell.innerText()),
    ]);
    expect(kinds.reduce((sum, text) => sum + parseInt(text, 10), 0)).toBe(parseInt(total, 10));

    // Whoever is in it, or in the course, gets nothing out of the service.
    for (const page of [ada, await enter(browser, env.userB)]) {
        const answer = await callService(page, 'mod_vimipad_get_contributions', {cmid: idOf(path), snapshotid});
        expect(answer).toEqual({errorcode: 'nopermissions'});
        await journal(page, path);
        await expect(page.locator('[data-vimipad-contributions]')).toHaveCount(0);
    }
    await Promise.all([ada, teacher].map(page => page.context().close()));
});
