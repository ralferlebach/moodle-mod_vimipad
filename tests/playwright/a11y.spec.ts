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
import {addConcept, canvasNode, login, openEditor, openTab} from './support/vimipad';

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
});
