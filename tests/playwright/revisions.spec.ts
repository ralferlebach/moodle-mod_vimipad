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
 * Browser test: a past revision is drawn with the sizes it had.
 *
 * Requires a seeded, running site - see seed.php and README.md.
 */

import {test, expect, Page} from '@playwright/test';
import {readEnv} from './support/env';
import {login, openEditor, addConcept, openTab, callService, canvasNode} from './support/vimipad';

const env = readEnv();

interface Size {w: number; h: number}

/**
 * The drawn size of a node in canvas units, independent of the zoom.
 *
 * @param page The page.
 * @param label The node label.
 * @param scope A selector the node must be inside.
 * @returns The width and height of its outline.
 */
async function drawnSize(page: Page, label: string, scope = 'body'): Promise<Size> {
    const outline = page.locator(`${scope} .vimipad-canvas-node`, {hasText: label}).first().locator('rect, ellipse').first();
    return outline.evaluate(el => el.tagName === 'ellipse'
        ? {w: 2 * Number(el.getAttribute('rx')), h: 2 * Number(el.getAttribute('ry'))}
        : {w: Number(el.getAttribute('width')), h: Number(el.getAttribute('height'))});
}

/** Drag the lower right corner of a node and wait until the size is stored. */
async function enlarge(page: Page, label: string, dx: number, dy: number): Promise<Size> {
    const node = canvasNode(page, label);
    // The bar of a node that is still chosen could lie above this one.
    const canvas = page.locator('svg.vimipad-canvas');
    await canvas.focus();
    await page.keyboard.press('Escape');
    // Something dragged towards the edge of the window moves the picture, so the whole canvas has to be in sight.
    await canvas.evaluate(el => el.scrollIntoView({block: 'center'}));
    const saved = page.waitForResponse(r => /save_layout/.test(r.url()) || /save_layout/.test(r.request().postData() ?? ''));
    await node.hover();
    const handle = node.locator('.vimipad-canvas-handle').last();
    await expect(handle).toBeAttached();
    const box = (await handle.boundingBox())!;
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await page.mouse.down();
    await page.mouse.move(box.x + dx, box.y + dy, {steps: 10});
    await page.mouse.up();
    await saved;
    return drawnSize(page, label);
}

/** Expect a node to be drawn in a size, allowing for rounding in the stored value. */
async function expectSize(page: Page, label: string, scope: string, expected: Size): Promise<void> {
    await expect(async() => {
        const actual = await drawnSize(page, label, scope);
        expect(actual.w).toBeCloseTo(expected.w, 0);
        expect(actual.h).toBeCloseTo(expected.h, 0);
    }).toPass({timeout: 10_000});
}

test('R1 - revision view and replay show the sizes of their revision', async ({page}) => {
    test.setTimeout(120_000);
    const cmid = Number(new URLSearchParams(env.individualPath.split('?')[1]).get('id'));
    const revision = async(): Promise<number> =>
        (await callService<{revision: number}>(page, 'mod_vimipad_get_workspace', {cmid})).data!.revision;
    const node = async(label: string): Promise<void> => {
        const before = await revision();
        await addConcept(page, label);
        await expect(canvasNode(page, label)).toBeVisible();
        await expect.poll(revision).toBeGreaterThan(before);
    };

    await login(page, env.baseURL, env.userB);
    // A second attempt finds what the first one has left. It starts with an empty map as well.
    const left = await callService<{workspaceid: number; nodes: {stableid: string}[]}>(page, 'mod_vimipad_get_workspace', {cmid});
    for (const {stableid} of left.data!.nodes) {
        const removed = await callService(page, 'mod_vimipad_apply_operation', {
            cmid, workspaceid: left.data!.workspaceid, baserevision: await revision(), operationtype: 'node_delete',
            payloadjson: JSON.stringify({stableid}),
        });
        expect(removed.errorcode).toBeUndefined();
    }
    await openEditor(page, env.baseURL, env.individualPath);
    await node('Rectangle');
    await node('Oval');
    // Turn the second node into an ellipse, so both outlines are covered.
    const state = await callService<{workspaceid: number; revision: number; nodes: {label: string; stableid: string}[]}>(
        page, 'mod_vimipad_get_workspace', {cmid}
    );
    const oval = state.data!.nodes.find(n => n.label === 'Oval')!;
    const change = await callService(page, 'mod_vimipad_apply_operation', {
        cmid, workspaceid: state.data!.workspaceid, baserevision: state.data!.revision, operationtype: 'node_update',
        payloadjson: JSON.stringify({stableid: oval.stableid, metadatajson: JSON.stringify({shape: 'ellipse'})}),
    });
    expect(change.errorcode).toBeUndefined();
    await openEditor(page, env.baseURL, env.individualPath);
    await expect(canvasNode(page, 'Oval').locator('ellipse').first()).toBeAttached({timeout: 30_000});

    const automatic = await drawnSize(page, 'Rectangle');
    const rectangle = await enlarge(page, 'Rectangle', 25, 20);
    const ellipse = await enlarge(page, 'Oval', 30, 25);
    expect(rectangle.w).toBeGreaterThan(automatic.w + 10);

    // Two more revisions; the entry below remembers the state in between.
    await node('Third');
    const earlier = await revision();
    const entry = await callService(page, 'mod_vimipad_add_journal_entry', {
        cmid, workspaceid: state.data!.workspaceid, entrytext: 'Before the second resize',
    });
    expect(entry.errorcode).toBeUndefined();
    await node('Fourth');
    const later = await enlarge(page, 'Rectangle', 40, 30);
    expect(later.w).toBeGreaterThan(rectangle.w + 10);
    const last = await revision();
    const final = await callService(page, 'mod_vimipad_add_journal_entry', {
        cmid, workspaceid: state.data!.workspaceid, entrytext: 'After it',
    });
    expect(final.errorcode).toBeUndefined();

    await openTab(page, env.baseURL, env.individualPath, {tab: 'journal'});
    const viewer = '#vimipad-revision-viewer';
    await page.locator(`[data-vimipad-revision="${earlier}"]`).first().click();
    await expect(page.locator(`${viewer} .vimipad-canvas-node`, {hasText: 'Rectangle'})).toBeVisible({timeout: 30_000});
    await expect(page.locator(`${viewer} .vimipad-revision-incomplete`)).toHaveCount(0);
    await expectSize(page, 'Rectangle', viewer, rectangle);
    await expectSize(page, 'Oval', viewer, ellipse);

    await page.locator(`[data-vimipad-play="r${last}"]`).first().click();
    const scrubber = page.locator(`${viewer} .vimipad-revision-scrubber`);
    await expect(scrubber).toBeVisible({timeout: 30_000});
    // The player goes by steps, and a resize is one as well. The steps with a node are found by their words.
    const total = Number(await scrubber.getAttribute('max'));
    const scrub = async(to: number): Promise<void> => {
        await scrubber.fill(String(to));
        await expect(page.locator(`${viewer} .vimipad-revision-counter`)).toContainText(`${to} /`);
    };
    const stepOf = async(words: string): Promise<number> => {
        for (let step = total; step > 0; step--) {
            await scrub(step);
            if ((await page.locator(`${viewer} .vimipad-revision-who`).textContent())!.includes(words)) {
                return step;
            }
        }
        throw new Error(`no step with ${words}`);
    };
    await scrub(await stepOf('“Third”'));
    await expectSize(page, 'Rectangle', viewer, rectangle);
    await expectSize(page, 'Oval', viewer, ellipse);
    await scrub(total);
    await expectSize(page, 'Rectangle', viewer, later);
    // Before it was resized for the first time, the node had its automatic size.
    await scrub(await stepOf('Added “Oval”'));
    await expectSize(page, 'Rectangle', viewer, automatic);
});
