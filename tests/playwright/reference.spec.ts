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
 * Every reference map on every way it takes through the activity, compared with what has to be seen.
 *
 * The maps are the ones of the unit tests. They come into the activity as an import, are edited by
 * one person and seen by another, taken back, kept, handed in and played.
 */

import {createRequire} from 'module';
import {join} from 'path';
import {expect, Locator, Page, test} from '@playwright/test';
import {readEnv} from './support/env';
import {login, openEditor, openTab, scriptsReady, storedMap, tidyUp} from './support/vimipad';

const env = readEnv();
interface ReferenceMap {id: string; profile: string; stored: {nodes: object[]}}
const {maps, deviationsOf} = createRequire(__filename)(join(env.referenceDir, 'browser.js')) as {
    maps: ReferenceMap[];
    deviationsOf: (svg: Locator, map: ReferenceMap, suite: string, path: string, byorder: boolean) => Promise<string[]>;
};
const suite = `playwright mod_vimipad, Moodle ${process.env.VIMIPAD_MOODLE ?? ''}`.trim();

/** Expect a map to look like its reference. It is given a moment to be drawn. */
const expectReference = async(svg: Locator, map: ReferenceMap, path: string): Promise<void> => {
    await expect(svg.locator('.vimipad-canvas-node')).toHaveCount(map.stored.nodes.length, {timeout: 30_000});
    expect(await deviationsOf(svg, map, suite, path, true), path).toEqual([]);
};

const canvas = (page: Page): Locator => page.locator('svg.vimipad-canvas');
const film = (page: Page): Locator => page.locator('#vimipad-revision-viewer svg.vimipad-canvas');

// Before the others: these hand the maps in, and a map that is locked shows no handles.
test.describe('Pictures', () => {
    for (const id of ['all-conceptmap', 'all-stockflow', 'structure-tree', 'structure-fishbone', 'nested', 'routed-mindmap']) {
        test(`P - ${id} looks as it did`, async({page}) => {
            await login(page, env.baseURL, env.userB);
            await page.setViewportSize({width: 1280, height: 900});
            await openEditor(page, env.baseURL, env.referencePaths[id]);
            await expect(canvas(page).locator('.vimipad-canvas-node').first()).toBeVisible();
            // The themes of the Moodle versions leave the canvas a little more or less room and have letters and
            // buttons of their own. The map itself has to be the same.
            await page.addStyleTag({content: '.vimipad-canvas-wrap { position: fixed !important; inset: 0 auto auto 0; z-index: 99999; width: 800px; height: 480px; }'
                + ' svg.vimipad-canvas { width: 800px !important; height: 480px !important; border: 0 !important; }'
                + ' .vimipad-canvas-actions { opacity: 0; }'});
            await page.getByRole('button', {name: 'Fit to view'}).click();
            await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
            await page.mouse.move(1200, 880);
            // The text of a concept is in the middle of it, give or take what letters are rounded to.
            const beside = await canvas(page).locator('.vimipad-canvas-node').evaluateAll(nodes => nodes.flatMap(node => {
                const [box, text] = ['foreignObject', 'foreignObject span'].map(part => node.querySelector(part)!.getBoundingClientRect());
                const off = [box.x + box.width / 2 - text.x - text.width / 2, box.y + box.height / 2 - text.y - text.height / 2];
                return text.width > 0 && Math.max(...off.map(Math.abs)) <= 2 ? [] : [`${node.textContent}: ${off}`];
            }));
            expect(beside).toEqual([]);
            // Every system draws letters in its own way, so there are none in the picture. What they say and how they are
            // set is compared in the stories below.
            await page.addStyleTag({content: 'svg.vimipad-canvas text, svg.vimipad-canvas foreignObject span { visibility: hidden !important; }'});
            // One missing arrowhead is more than that, except on a map so large that it is a dot. The stories below find that.
            await expect(canvas(page)).toHaveScreenshot(`${id}.png`, {maxDiffPixels: 3});
        });
    }
});

for (const map of maps) {
    test(`M - ${map.id}`, async({browser}) => {
        test.setTimeout(240_000);
        const path = env.referencePaths[map.id];
        const [ada, ben, teacher] = await Promise.all([1, 2, 3].map(async() => (await browser.newContext()).newPage()));
        await login(ada, env.baseURL, env.userA);
        await openEditor(ada, env.baseURL, path);
        await expectReference(canvas(ada), map, 'edited');
        await login(ben, env.baseURL, env.userB);
        await openEditor(ben, env.baseURL, path);
        await expectReference(canvas(ben), map, 'second person');

        // Whatever tidying up does, taking it back brings the very same picture, here, there and after a reload.
        const before = await storedMap(ada, path);
        await tidyUp(ada, 'rebuild');
        await expect.poll(async() => (await storedMap(ada, path)).layoutjson, {timeout: 30_000}).not.toBe(before.layoutjson);
        await ada.getByRole('button', {name: 'Undo', exact: true}).click();
        await expect.poll(async() => JSON.parse((await storedMap(ada, path)).layoutjson).pos, {timeout: 30_000})
            .toEqual(JSON.parse(before.layoutjson).pos);
        await expectReference(canvas(ada), map, 'tidied up and taken back');
        await ada.reload();
        await expectReference(canvas(ada), map, 'reloaded');
        await expect(async() => expectReference(canvas(ben), map, 'changes of somebody else')).toPass({timeout: 30_000});

        await openTab(ada, env.baseURL, path, {tab: 'journal'});
        await ada.getByRole('button', {name: 'Keep the current state'}).click();
        await expect(ada.locator('.vimipad-states tbody tr')).toHaveCount(1);
        await ada.locator('[name="dosubmit"]').locator('xpath=ancestor::form').locator('[type="submit"]').click();
        await expect(ada.locator('.vimipad-states tbody tr')).toHaveCount(2);
        await scriptsReady(ada);
        await ada.locator('.vimipad-states [data-vimipad-play^="k"]:not([data-vimipad-play-from="start"])').click();
        await expectReference(film(ada), map, 'interim state');
        await ada.locator('.vimipad-states [data-vimipad-play^="s"]:not([data-vimipad-play-from="start"])').click();
        await expectReference(film(ada), map, 'submission');
        await openEditor(ada, env.baseURL, path);
        await expectReference(canvas(ada), map, 'submitted map, read-only');

        await login(teacher, env.baseURL, env.teacher);
        await openTab(teacher, env.baseURL, path, {tab: 'grade'});
        await teacher.locator('a[href*="snapshotid="]').first().click();
        await scriptsReady(teacher);
        await teacher.locator('.vimipad-playstate').click();
        await expect(film(teacher)).toBeVisible({timeout: 30_000});
        // An import is one step, with its arrangement.
        await teacher.locator('.vimipad-revision-scrubber').fill('1');
        await expectReference(film(teacher), map, 'grading, picture in between');
        await teacher.locator('[data-vimipad-player="last"]').click();
        await expectReference(film(teacher), map, 'grading, last picture');
        await Promise.all([ada, ben, teacher].map(page => page.context().close()));
    });
}
