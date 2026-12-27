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
 * Browser tests for looking after groups: who may open and change the map of a
 * group they do not belong to (#20, #21), and importing one map into every group
 * at once (#22). Each story asks twice: what the page offers, and what the server
 * answers to a direct call.
 *
 * Requires a seeded, running site - see seed.php and README.md.
 */

import {test, expect, Browser, Page} from '@playwright/test';
import {readEnv, TestUser} from './support/env';
import {login, openEditor, addConcept, openTab, callService, canvasNode} from './support/vimipad';

const env = readEnv();
const cmidOf = (path: string): number => Number(new URLSearchParams(path.split('?')[1]).get('id'));

interface State {workspaceid: number; revision: number; nodes: {label: string}[]}

/** Open a page as a user in a context of its own. */
async function pageAs(browser: Browser, user: TestUser): Promise<Page> {
    const page = await (await browser.newContext()).newPage();
    await login(page, env.baseURL, user);
    return page;
}

/** Open the map of a group and wait until its content is drawn. */
async function openGroup(page: Page, path: string, letter: 'A' | 'B' | 'C'): Promise<void> {
    await openEditor(page, env.baseURL, `${path}&group=${env.groups[letter]}`);
}

/** Try to add a concept to the map of a group by a direct call. */
async function addDirectly(page: Page, workspaceid: number, revision: number): Promise<string | undefined> {
    const answer = await callService(page, 'mod_vimipad_apply_operation', {
        cmid: cmidOf(env.groupPath), workspaceid, baserevision: revision, operationtype: 'node_create',
        payloadjson: JSON.stringify({type: 'concept', label: 'Forced'}),
    });
    return answer.errorcode;
}

/** The state of a group's map, as the server reports it to the user. */
async function stateOf(page: Page, path: string, letter: 'A' | 'B' | 'C'): Promise<{data?: State; errorcode?: string}> {
    return callService<State>(page, 'mod_vimipad_get_workspace', {cmid: cmidOf(path), groupid: Number(env.groups[letter])});
}

const addForm = (page: Page) => page.getByRole('group', {name: /Add concept/i});
const selector = (page: Page) => page.locator('.groupselector select');

test.describe('mod_vimipad - looking after groups', () => {
    test('G1 - a tutor who may only look switches groups but changes nothing', async ({browser}) => {
        const page = await pageAs(browser, env.tutorViewer);
        await openGroup(page, env.groupPath, 'A');
        await expect(canvasNode(page, 'Work of A')).toBeVisible();
        // Moodle's menus act once the choice is final, i.e. when the menu is left.
        await selector(page).focus();
        await selector(page).selectOption({label: 'Group B'});
        await selector(page).blur();
        await expect(canvasNode(page, 'Work of B')).toBeVisible({timeout: 30_000});
        await expect(canvasNode(page, 'Work of A')).toHaveCount(0);
        await expect(addForm(page)).toHaveCount(0);

        const state = await stateOf(page, env.groupPath, 'B');
        expect(await addDirectly(page, state.data!.workspaceid, state.data!.revision)).toBe('error:notingroup');
        // Looking after groups does not make a grader.
        await expect(page.getByRole('link', {name: 'Grading', exact: true})).toHaveCount(0);
        await page.context().close();
    });

    test('G2 - a tutor who may edit changes a group they do not belong to', async ({browser}) => {
        const page = await pageAs(browser, env.tutorHelper);
        await openGroup(page, env.groupPath, 'B');
        const label = 'Hint ' + Date.now();
        await addConcept(page, label);
        await expect(canvasNode(page, label)).toBeVisible();
        await expect.poll(async() => (await stateOf(page, env.groupPath, 'B')).data!.nodes.map(n => n.label)).toContain(label);
        expect((await stateOf(page, env.groupPath, 'A')).data!.nodes.map(n => n.label)).not.toContain(label);
        await page.context().close();
    });

    test('G3 - an administrator edits a group without joining it', async ({browser}) => {
        test.skip(!env.admin.password, 'Set VIMIPAD_ADMIN_PASS to run the administrator story.');
        const page = await pageAs(browser, env.admin);
        await openGroup(page, env.groupPath, 'A');
        const label = 'By admin ' + Date.now();
        await addConcept(page, label);
        await expect(canvasNode(page, label)).toBeVisible();
        await expect.poll(async() => (await stateOf(page, env.groupPath, 'A')).data!.nodes.map(n => n.label)).toContain(label);
        await page.context().close();
    });

    test('G4 - a learner stays in their own group', async ({browser}) => {
        const page = await pageAs(browser, env.userA);
        // Asking for another group in the address opens the own one.
        await openGroup(page, env.groupPath, 'B');
        await expect(canvasNode(page, 'Work of A')).toBeVisible();
        await expect(canvasNode(page, 'Work of B')).toHaveCount(0);
        await expect(selector(page)).toHaveCount(0);
        await expect(addForm(page)).toBeVisible();
        expect((await stateOf(page, env.groupPath, 'B')).errorcode).toBe('error:notingroup');
        await page.context().close();
    });

    test('G5 - switching cross-group editing off makes foreign groups read-only', async ({browser}) => {
        const teacher = await pageAs(browser, env.teacher);
        const settings = `${env.baseURL}/course/modedit.php?update=${cmidOf(env.groupPath)}&return=1&lang=en`;
        const set = async(on: boolean): Promise<void> => {
            await teacher.goto(settings);
            await teacher.getByRole('button', {name: 'Expand all'}).click();
            const box = teacher.locator('#id_allowcrossgroupedit');
            await expect(box).toBeVisible();
            await box.setChecked(on);
            await teacher.locator('#id_submitbutton').click();
            await expect(teacher).toHaveURL(/view\.php/);
        };

        const helper = await pageAs(browser, env.tutorHelper);
        await openGroup(helper, env.groupPath, 'B');
        await expect(addForm(helper)).toBeVisible();
        await set(false);
        try {
            await openGroup(helper, env.groupPath, 'B');
            await expect(canvasNode(helper, 'Work of B')).toBeVisible();
            await expect(addForm(helper)).toHaveCount(0);
            const state = await stateOf(helper, env.groupPath, 'B');
            expect(await addDirectly(helper, state.data!.workspaceid, state.data!.revision)).toBe('error:notingroup');
        } finally {
            await set(true);
        }
        await openGroup(helper, env.groupPath, 'B');
        await expect(addForm(helper)).toBeVisible();
        await teacher.context().close();
        await helper.context().close();
    });
});

test.describe('mod_vimipad - agreeing to a joint submission', () => {
    // Nothing is handed in here, so that the story can be repeated.
    test('C1 - the page shows the map that is agreed to, and a newer one is refused first', async ({browser}) => {
        test.setTimeout(120_000);
        const learner = await pageAs(browser, env.userA);
        const helper = await pageAs(browser, env.tutorHelper);
        await openGroup(learner, env.consentPath, 'A');
        await openGroup(helper, env.consentPath, 'A');
        const change = async(label: string): Promise<void> => {
            await addConcept(helper, label);
            await expect.poll(async() => (await stateOf(helper, env.consentPath, 'A')).data!.nodes.map(n => n.label))
                .toContain(label);
        };
        const shown = learner.locator('[data-vimipad-shownmap]');
        const start = learner.getByRole('button', {name: 'Start submission process'});

        // Changed after the learner has looked at the map, before the learner opens the page.
        const first = 'Seen ' + Date.now().toString(36);
        await change(first);
        await openTab(learner, env.baseURL, env.consentPath, {tab: 'journal'});
        await expect(canvasNode(learner, first)).toBeVisible({timeout: 30_000});
        await expect(shown.getByRole('button', {name: /Add concept/i})).toHaveCount(0);
        await expect(learner.getByText('Consent fixture')).toHaveCount(1);
        await learner.getByText('The map in words').click();
        await expect(learner.locator('.vimipad-shown-outline').getByText(first)).toBeVisible();

        // Changed while the page is open: nobody has agreed to that.
        const second = 'Unseen ' + Date.now().toString(36);
        await change(second);
        await start.click();
        await expect(learner.getByText(/has changed since you opened this page/)).toBeVisible();
        await expect(canvasNode(learner, second)).toBeVisible({timeout: 30_000});
        await expect(start).toBeVisible();
        await learner.context().close();
        await helper.context().close();
    });
});

test.describe('mod_vimipad - importing into all groups', () => {
    const template = JSON.stringify({
        formatversion: 1, generator: 'mod_vimipad', activity: 'Template', exportedat: 0,
        data: {
            profile: 'conceptmap', revision: 1,
            nodes: [
                {stableid: 'node_aaaaaaaaaaa1', type: 'concept', label: 'Question'},
                {stableid: 'node_aaaaaaaaaaa2', type: 'concept', label: 'Answer'},
            ],
            relations: [{
                stableid: 'rel_aaaaaaaaaaa1', sourceid: 'node_aaaaaaaaaaa1', targetid: 'node_aaaaaaaaaaa2',
                type: 'link', label: 'leads to', direction: 1,
            }],
            containers: [], memberships: [],
            layout: {v: 1, pos: {node_aaaaaaaaaaa1: {x: 900, y: 800}, node_aaaaaaaaaaa2: {x: 1400, y: 800}}, size: {}},
        },
    });
    const labels = async(page: Page, letter: 'A' | 'B' | 'C'): Promise<string[]> =>
        (await stateOf(page, env.groupImportPath, letter)).data!.nodes.map(n => n.label).sort();
    const choose = async(page: Page): Promise<void> => {
        await page.locator('.vimipad-tools-panel input[type=file]').setInputFiles({
            name: 'template.json', mimeType: 'application/json', buffer: Buffer.from(template),
        });
    };

    test('I1 - appending, then replacing, reaches every group of a teacher who is in none', async ({browser}) => {
        const page = await pageAs(browser, env.teacher);
        await openTab(page, env.baseURL, env.groupImportPath, {tab: 'tools', group: env.groups.A});
        await page.getByRole('checkbox', {name: 'Import into all groups'}).check();
        await choose(page);
        await expect(page.locator('.vimipad-import-done')).toContainText('3 groups', {timeout: 30_000});
        for (const letter of ['A', 'B', 'C'] as const) {
            expect(await labels(page, letter)).toEqual(['Answer', 'Question', `Work of ${letter}`]);
        }

        await page.getByRole('checkbox', {name: 'Replace existing map'}).check();
        await choose(page);
        const warning = page.locator('.vimipad-import-confirm');
        await expect(warning).toContainText('3 groups');
        // Nothing has happened yet, and stepping back keeps it that way.
        await warning.getByRole('button', {name: 'Cancel'}).click();
        expect(await labels(page, 'B')).toContain('Work of B');
        await choose(page);
        await warning.getByRole('button', {name: 'Confirm'}).click();
        await expect(page.locator('.vimipad-import-done')).toContainText('3 groups', {timeout: 30_000});

        for (const letter of ['A', 'B', 'C'] as const) {
            expect(await labels(page, letter)).toEqual(['Answer', 'Question']);
            await openGroup(page, env.groupImportPath, letter);
            await expect(canvasNode(page, 'Question')).toBeVisible();
            await expect(canvasNode(page, `Work of ${letter}`)).toHaveCount(0);
        }
        await page.context().close();
    });

    test('I2 - a member of a group is not offered it and is refused', async ({browser}) => {
        const page = await pageAs(browser, env.userA);
        await openTab(page, env.baseURL, env.groupImportPath, {tab: 'tools'});
        await expect(page.getByRole('checkbox', {name: 'Replace existing map'})).toBeVisible({timeout: 30_000});
        await expect(page.getByRole('checkbox', {name: 'Import into all groups'})).toHaveCount(0);
        const answer = await callService(page, 'mod_vimipad_import_map_all_groups', {
            cmid: cmidOf(env.groupImportPath), json: template, mode: 'replace',
        });
        expect(answer.errorcode).toBe('nopermissions');
        await page.context().close();
    });
});
