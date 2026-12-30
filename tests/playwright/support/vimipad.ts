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
 * Page-object helpers for driving the mod_vimipad editor in Playwright. The
 * selectors mirror the accessible labels the editor exposes (the same ones the
 * Behat suite relies on), so they stay stable across styling changes. Because
 * those labels are localised, the helpers pin the session to English (via
 * `?lang=en`) — matching the Behat suite — so the tests pass on sites whose
 * default language is not English. The login form is targeted by its stable
 * Moodle field IDs, since it renders before any language preference applies.
 */

import {Locator, Page, expect} from '@playwright/test';
import {TestUser} from './env';

/**
 * Log a user in through the standard Moodle login form.
 *
 * @param page The browser page.
 * @param baseURL The site base URL.
 * @param user The user to log in as.
 */
export async function login(page: Page, baseURL: string, user: TestUser): Promise<void> {
    // Target the stable Moodle field IDs (language-independent); English for the
    // editor is forced later on the activity URL, not here — putting ?lang=en on
    // the login page can trigger a language redirect that staleness the login
    // token and makes the sign-in silently fail.
    for (let attempt = 1; attempt <= 3; attempt++) {
        await page.goto(`${baseURL}/login/index.php`, {waitUntil: 'domcontentloaded'});

        // Already signed in from a previous attempt? Moodle redirects away from
        // the login page on its own, so bail out early.
        if (!/\/login\//.test(page.url())) {
            return;
        }

        // The login page's own script empties the password field when it starts, so
        // typing before it has run submits a blank password.
        await scriptsReady(page);
        await page.locator('#username').fill(user.username);
        await page.locator('#password').fill(user.password);

        // Sometimes that script starts later still, and Moodle answers a blank password
        // with its error message. So look for either outcome, and try again at once.
        await page.locator('#loginbtn').click();
        await page.locator('#loginerrormessage, body:not(.pagelayout-login)').first()
            .waitFor({state: 'attached', timeout: 30_000});
        if (await page.locator('#loginerrormessage').count() === 0) {
            return;
        }
    }
    throw new Error(`Moodle refused to log in ${user.username}.`);
}

/**
 * Open a vimipad activity and wait for the React editor to mount (the loading
 * placeholder is gone and the "Add concept" control is present).
 *
 * @param page The browser page.
 * @param baseURL The site base URL.
 * @param activityPath The activity path.
 */
export async function openEditor(page: Page, baseURL: string, activityPath: string): Promise<void> {
    // Keep the whole session in English so the editor's accessible labels
    // elsewhere resolve on a site whose default language is not English.
    const sep = activityPath.includes('?') ? '&' : '?';
    const url = `${baseURL}${activityPath}${sep}lang=en`;
    // Wait for the editor to finish mounting. The canvas SVG (.vimipad-canvas)
    // renders as soon as React mounts on the default Canvas tab — a reliable,
    // language-independent signal (unlike the "Add concept" legend, which is a
    // form further down and is localised). A fresh browser context lazy-loads
    // the editor bundle, which can exceed a tight timeout on a real (slower)
    // site, so allow a generous timeout and one reload retry for transient
    // mount misses.
    for (let attempt = 1; attempt <= 2; attempt++) {
        await page.goto(url);
        try {
            await expect(page.locator('.vimipad-canvas')).toBeVisible({timeout: 30_000});
            return;
        } catch (error) {
            if (attempt === 2) {
                throw error;
            }
        }
    }
}

/**
 * Add a concept (node) with the given label through the editor's add form.
 *
 * @param page The browser page.
 * @param label The concept label.
 */
export async function addConcept(page: Page, label: string): Promise<void> {
    const addGroup = page.getByRole('group', {name: /Add concept/i});
    await addGroup.getByLabel(/Concept label/i).fill(label);
    await addGroup.getByRole('button', {name: /^Add$/}).click();
}

/**
 * Switch to the list view, where node labels render as plain, easily-asserted
 * table text (robust against canvas rendering differences).
 *
 * @param page The browser page.
 */
export async function openListView(page: Page): Promise<void> {
    await page.getByRole('link', {name: /^List$/}).click();
    await expect(page.getByRole('group', {name: /Add concept/i})).toBeVisible();
}

/**
 * Assert that a concept with the given label eventually appears — used to prove
 * a collaborator's change propagated through the polling sync.
 *
 * @param page The browser page.
 * @param label The concept label to wait for.
 */
export async function expectConceptEventually(page: Page, label: string): Promise<void> {
    // Assert the node on the live canvas, where the polling sync delivers a
    // collaborator's change. Scope to the canvas SVG so the label text of the
    // node is matched and not the identical <option>s in the relation editor's
    // Subject/Object selects (which would trip strict mode). We deliberately do
    // not switch to the List tab: the view tabs are server-side links, so a
    // switch is a full page reload that drops the live poll state.
    await expect(page.locator('.vimipad-canvas').getByText(label, {exact: false}))
        .toBeVisible({timeout: 30_000});
}

/**
 * Press and hold the pointer on the first node on the canvas. Pointer-down
 * acquires a collaboration edit lease on that node (released on pointer-up), so
 * this is how one client signals "I am editing this" to the others. Remember to
 * call releaseNode() afterwards.
 *
 * @param page The browser page.
 */
export async function beginHoldingNode(page: Page): Promise<void> {
    const node = page.locator('.vimipad-canvas-node').first();
    await expect(node).toBeVisible({timeout: 30_000});
    await node.hover();
    await page.mouse.down();
}

/**
 * Release the pointer, dropping the edit lease taken by beginHoldingNode().
 *
 * @param page The browser page.
 */
export async function releaseNode(page: Page): Promise<void> {
    await page.mouse.up();
}

/**
 * Assert that some node eventually renders as locked by another collaborator —
 * the observable form of presence (the client marks elements another user holds
 * with the vimipad-canvas-node-locked class; no collaborator name is rendered).
 *
 * @param page The browser page.
 */
export async function expectNodeLockedForOther(page: Page): Promise<void> {
    await expect(page.locator('.vimipad-canvas-node-locked').first())
        .toBeVisible({timeout: 30_000});
}

/**
 * Save the current map explicitly (the editor also autosaves, but the stories
 * assert an explicit save so the video shows the action). Falls back silently
 * if no Save control is present on a given build.
 *
 * @param page The browser page.
 */
export async function saveMap(page: Page): Promise<void> {
    const save = page.getByRole('button', {name: /^Save$/});
    if (await save.count() > 0) {
        await save.first().click();
    }
    // Give the debounced save/poll a moment to flush to the server.
    await page.waitForTimeout(2_000);
}

/**
 * Navigate to a course page as the current user.
 *
 * @param page The browser page.
 * @param baseURL The site base URL.
 * @param courseId The course id.
 */
export async function openCourse(page: Page, baseURL: string, courseId: string): Promise<void> {
    await page.goto(`${baseURL}/course/view.php?id=${courseId}&lang=en`);
}

/**
 * Wait until Moodle's scripts have started, so that buttons they bind react.
 *
 * @param page The browser page.
 */
export async function scriptsReady(page: Page): Promise<void> {
    await page.waitForFunction(() => {
        const pending = (window as unknown as {M?: {util?: {pending_js?: unknown[]}}}).M?.util?.pending_js;
        return document.readyState === 'complete' && Array.isArray(pending) && pending.length === 0;
    }, undefined, {timeout: 30_000});
}

/**
 * The canvas node showing a label.
 *
 * @param page The browser page.
 * @param label The label.
 * @returns The node locator.
 */
export function canvasNode(page: Page, label: string): Locator {
    return page.locator('.vimipad-canvas-node', {hasText: label}).first();
}

/**
 * Open a tab of an activity directly.
 *
 * @param page The browser page.
 * @param baseURL The site base URL.
 * @param activityPath The activity path.
 * @param params Extra URL parameters, e.g. {tab: 'journal', group: '7'}.
 */
export async function openTab(
    page: Page, baseURL: string, activityPath: string, params: Record<string, string>
): Promise<void> {
    await page.goto(`${baseURL}${activityPath}&${new URLSearchParams({...params, lang: 'en'})}`);
    await scriptsReady(page);
}

/**
 * Call a web service the way the editor does, from the user's own session.
 *
 * Stories use this for the question what the server allows, independent of what
 * the page offers.
 *
 * @param page A page of the logged-in user on this site.
 * @param methodname The web service.
 * @param args Its arguments.
 * @returns The answer, or the error code if it was refused.
 */
export async function callService<T>(
    page: Page, methodname: string, args: Record<string, unknown>
): Promise<{data?: T; errorcode?: string}> {
    return page.evaluate(async ([method, methodargs]) => {
        const cfg = (window as unknown as {M: {cfg: {wwwroot: string; sesskey: string}}}).M.cfg;
        const response = await fetch(`${cfg.wwwroot}/lib/ajax/service.php?sesskey=${cfg.sesskey}`, {
            method: 'POST', body: JSON.stringify([{index: 0, methodname: method, args: methodargs}]),
        });
        const [answer] = await response.json();
        return answer.error ? {errorcode: answer.exception.errorcode} : {data: answer.data};
    }, [methodname, args] as [string, Record<string, unknown>]);
}

/**
 * Tidy up the map through the menu, and wait until it is stored.
 *
 * @param page The browser page.
 * @param mode Gently, or arranged anew.
 * @param reach The whole map or what is selected.
 */
export async function tidyUp(page: Page, mode: 'gentle' | 'rebuild', reach: 'all' | 'selection' = 'all'): Promise<void> {
    await page.getByRole('button', {name: 'Tidy up', exact: true}).click();
    await page.locator(`.vimipad-tidy-${mode}-${reach}`).click();
    await expect(page.locator('.vimipad-tidy > button')).toBeEnabled({timeout: 30_000});
    await expect(page.locator('.vimipad-canvas')).toBeVisible();
}

/** A map as the server has it. */
export interface StoredMap {
    workspaceid: number;
    revision: number;
    locked: number;
    layoutjson: string;
    nodes: {stableid: string; label: string}[];
    relations: {stableid: string}[];
}

/**
 * What the server has stored of the map of this person.
 *
 * @param page A page of the logged-in user.
 * @param path The path of the activity.
 * @returns The map, and the places of the nodes by label.
 */
export async function storedMap(page: Page, path: string): Promise<StoredMap & {places: Record<string, {x: number; y: number}>}> {
    const cmid = Number(new URLSearchParams(path.split('?')[1]).get('id'));
    const map = (await callService<StoredMap>(page, 'mod_vimipad_get_workspace', {cmid})).data!;
    const {pos} = JSON.parse(map.layoutjson || '{"pos":{}}') as {pos: Record<string, {x: number; y: number}>};
    return {...map, places: Object.fromEntries(map.nodes.map(node => [node.label, pos[node.stableid]]))};
}
