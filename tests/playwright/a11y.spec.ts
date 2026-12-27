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
 * Accessibility of the ViMi Pad editor and its pages: automatic checks against WCAG 2.2 A and AA with axe, use
 * without a mouse, and use at 200 % zoom. An automatic check finds only part of
 * all barriers; a clean result is no statement of conformance.
 */

import AxeBuilder from '@axe-core/playwright';
import {test, expect, Page} from '@playwright/test';
import {readEnv} from './support/env';
import {addConcept, canvasNode, login, openEditor, openListView, openTab} from './support/vimipad';

const env = readEnv();

/**
 * The rules a region of the page breaks, with the elements concerned.
 *
 * @param page The page.
 * @param region The region to check.
 */
async function violations(page: Page, region = '[role="main"]'): Promise<string[]> {
    const result = await new AxeBuilder({page}).include(region)
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    // Something must have been checked, or an empty list says nothing.
    expect(result.passes.length).toBeGreaterThan(5);
    return result.violations.map(v => `${v.id}: ${v.nodes.map(n => n.target.join(' ')).join(', ')}`);
}

/**
 * Add a concept without a mouse: reach the field, type, move on to the button, press it.
 *
 * @param page The page.
 * @param label The concept label.
 */
async function addByKeyboard(page: Page, label: string): Promise<void> {
    const group = page.getByRole('group', {name: /Add concept/i});
    const button = group.getByRole('button', {name: /^Add$/});
    await group.getByLabel(/Concept label/i).focus();
    await page.keyboard.type(label);
    for (let i = 0; i < 12 && !await button.evaluate(b => b === document.activeElement); i++) {
        await page.keyboard.press('Tab');
    }
    await expect(button).toBeFocused();
    // The focus can be seen.
    const marked = await button.evaluate(b => {
        const style = getComputedStyle(b);
        return style.boxShadow !== 'none' || (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0);
    });
    expect(marked).toBe(true);
    await page.keyboard.press('Enter');
}

test.describe('mod_vimipad - accessibility', () => {
    // The check must be able to fail, or the other results are worth nothing.
    test('X0 - control: a nameless button is reported', async ({page}) => {
        await login(page, env.baseURL, env.userA);
        await openEditor(page, env.baseURL, env.individualPath);
        await page.evaluate(() => document.querySelector('[role="main"]')!.append(document.createElement('button')));
        expect((await violations(page)).join()).toContain('button-name');
    });

    test('X1 - the pages of a learner and of a teacher', async ({browser}) => {
        test.setTimeout(120_000);
        const learner = await (await browser.newContext()).newPage();
        await login(learner, env.baseURL, env.userA);
        await openEditor(learner, env.baseURL, env.individualPath);
        await addConcept(learner, 'Readable');
        await expect(canvasNode(learner, 'Readable').first()).toBeVisible();
        expect(await violations(learner)).toEqual([]);
        for (const tab of ['journal', 'revisions']) {
            await openTab(learner, env.baseURL, env.individualPath, {tab});
            expect(await violations(learner), tab).toEqual([]);
        }
        await openTab(learner, env.baseURL, env.consentPath, {tab: 'journal'});
        await expect(learner.locator('[data-vimipad-shownmap] svg').first()).toBeVisible({timeout: 30_000});
        await learner.getByText('The map in words').click();
        expect(await violations(learner), 'joint submission').toEqual([]);
        const teacher = await (await browser.newContext()).newPage();
        await login(teacher, env.baseURL, env.teacher);
        await openTab(teacher, env.baseURL, env.gradedPath, {tab: 'grade'});
        expect(await violations(teacher), 'grade').toEqual([]);
        await learner.context().close();
        await teacher.context().close();
    });

    // Drawing with the mouse has an equal: the form below the canvas.
    test('X2 - a concept can be added with the keyboard alone', async ({page}) => {
        await login(page, env.baseURL, env.userA);
        await openEditor(page, env.baseURL, env.individualPath);
        const label = 'Keyboard ' + Date.now().toString(36);
        await addByKeyboard(page, label);
        await expect(canvasNode(page, label)).toBeVisible();
        await page.reload();
        await expect(canvasNode(page, label)).toBeVisible({timeout: 30_000});
    });

    // 1280 x 800 at 200 % leaves 640 x 400 CSS pixels.
    test('X3 - the editor stays usable at 200 % zoom', async ({page}) => {
        await page.setViewportSize({width: 640, height: 400});
        await login(page, env.baseURL, env.userA);
        await openEditor(page, env.baseURL, env.individualPath);
        const label = 'Zoomed ' + Date.now().toString(36);
        await addConcept(page, label);
        await expect(canvasNode(page, label)).toBeAttached();
        const wider = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        expect(wider).toBeLessThanOrEqual(0);
    });

    // 1280 x 1024 at 400 % leaves 320 x 256 CSS pixels, less than a small phone has.
    test('X4 - all pages stay usable at 400 % zoom and on small screens', async ({browser}) => {
        test.setTimeout(180_000);
        const small = async(user: typeof env.userA): Promise<Page> => {
            const page = await (await browser.newContext({viewport: {width: 320, height: 256}})).newPage();
            await login(page, env.baseURL, user);
            return page;
        };
        // What sticks out of the page to the right and does not scroll by itself, such as a
        // map or a wide table may. Nobody should have to scroll in two directions to read.
        const sticksOut = (page: Page): Promise<string[]> => page.evaluate(() => {
            const scrolls = (e: Element | null): boolean => !!e && e !== document.body
                && (['auto', 'scroll'].includes(getComputedStyle(e).overflowX) || e.tagName === 'svg' || scrolls(e.parentElement));
            return [...document.querySelectorAll('[role="main"] *')]
                .filter(e => e.getBoundingClientRect().right > window.innerWidth + 1 && e.getBoundingClientRect().width > 0)
                .filter(e => !scrolls(e.parentElement))
                .map(e => `${e.tagName}.${e.getAttribute('class')}`);
        });
        const learner = await small(env.userA);
        await openEditor(learner, env.baseURL, env.individualPath);
        const label = 'Small ' + Date.now().toString(36);
        await addConcept(learner, label);
        await expect(canvasNode(learner, label)).toBeAttached();
        expect(await sticksOut(learner), 'editor').toEqual([]);
        // No button of the canvas is under another one, and the fields follow each other closely.
        expect(await learner.evaluate(() => {
            const boxes = [...document.querySelectorAll('.vimipad-canvas-actions')].map(e => e.getBoundingClientRect());
            const rows = [...document.querySelectorAll('.vimipad-controls-row > *')].map(e => e.getBoundingClientRect());
            return {
                toolbars: boxes.length,
                covered: boxes.some((a, i) => boxes.some((b, k) => i < k && a.left < b.right && b.left < a.right
                    && a.top < b.bottom && b.top < a.bottom)),
                tall: rows.filter(r => r.height > 200).length,
            };
        })).toEqual({toolbars: 2, covered: false, tall: 0});
        for (const tab of ['journal', 'revisions', 'feedback']) {
            await openTab(learner, env.baseURL, env.individualPath, {tab});
            expect(await sticksOut(learner), tab).toEqual([]);
        }
        await openTab(learner, env.baseURL, env.consentPath, {tab: 'journal'});
        await expect(learner.locator('[data-vimipad-shownmap] svg').first()).toBeVisible({timeout: 30_000});
        expect(await sticksOut(learner), 'joint submission').toEqual([]);
        const teacher = await small(env.teacher);
        await openTab(teacher, env.baseURL, env.gradedPath, {tab: 'grade'});
        expect(await sticksOut(teacher), 'submissions').toEqual([]);
        const open = teacher.getByRole('link', {name: /View and grade/i}).first();
        if (await open.count()) {
            await open.click();
            expect(await sticksOut(teacher), 'grading').toEqual([]);
        }
        await learner.context().close();
        await teacher.context().close();
    });

    /** Keyboard alone, and what is said about it. The list is the way to read and edit a map without seeing it. */
    test('X5 - a map can be read and edited in the list', async ({page}) => {
        await login(page, env.baseURL, env.userA);
        await openEditor(page, env.baseURL, env.individualPath);
        await openListView(page);
        const spoken = page.locator('.vimipad-sr-only[role="status"]');
        const [first, second] = ['Water ', 'Steam '].map(word => word + Date.now().toString(36));
        for (const label of [first, second]) {
            await addByKeyboard(page, label);
            await expect(spoken).toHaveText(new RegExp(`Added: ${label}`));
            // The focus stays where it was while the edit was on its way.
            await expect(page.getByRole('group', {name: /Add concept/i}).getByRole('button', {name: /^Add$/})).toBeFocused();
        }
        const relation = page.getByRole('group', {name: /Add relation/i});
        await relation.getByLabel('Subject').selectOption({label: first});
        await relation.getByPlaceholder('Relation').fill('becomes');
        await relation.getByLabel('Object').selectOption({label: second});
        await relation.getByRole('button', {name: /^Add$/}).focus();
        await page.keyboard.press('Enter');
        await expect(spoken).toHaveText(new RegExp(`Added: ${first} becomes ${second}`));
        const list = page.locator('.vimipad-listview');
        await expect(list.getByRole('row', {name: new RegExp(`${first} becomes ${second}`)})).toBeVisible();
        expect(await violations(page, '.vimipad-editor')).toEqual([]);
        // Rename a concept, then delete it.
        await list.getByRole('button', {name: `Rename concept: ${first}`}).focus();
        await page.keyboard.press('Enter');
        await page.keyboard.press('ControlOrMeta+a');
        await page.keyboard.type(`${first} cold`);
        await page.keyboard.press('Enter');
        await expect(spoken).toHaveText(new RegExp(`Changed: ${first} cold`));
        await expect(list.getByRole('button', {name: `Rename concept: ${first} cold`})).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(list.getByRole('button', {name: `Delete concept: ${first} cold`})).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(spoken).toHaveText(new RegExp(`Deleted: ${first} cold`));
        await expect(list.getByRole('heading', {name: 'Concepts and relations'})).toBeFocused();
        await expect(list.getByRole('row', {name: new RegExp(second)})).toHaveCount(0);
    });
});
