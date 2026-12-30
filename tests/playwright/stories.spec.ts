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
 * User-story browser tests for mod_vimipad, grouped by role (Admin, Teacher,
 * Student). Each test records a video on every run - see playwright.config.ts.
 *
 * Requires a seeded, running site - see seed.php and README.md.
 */

import {test, expect, Page} from '@playwright/test';
import {readEnv} from './support/env';
import {
    login, openEditor, addConcept, openListView, saveMap, openCourse, openTab, callService, canvasNode, scriptsReady,
} from './support/vimipad';

const env = readEnv();

test.describe('mod_vimipad - Admin stories', () => {
    test.skip(!env.admin.password, 'Set VIMIPAD_ADMIN_PASS to run the admin stories.');

    // A1: the admin controls the AI feedback feature site-wide and the switch
    // actually takes effect. The plugin ships with it enabled
    // (settings.php default 1), so the story verifies that an admin can turn it
    // OFF and that the choice persists - which is the decision that matters for
    // a site that must not contact an external service.
    test('A1 - an admin can switch the AI feedback feature off', async ({page}) => {
        await login(page, env.baseURL, env.admin);
        await page.goto(`${env.baseURL}/admin/settings.php?section=modsettingvimipad&lang=en`);

        // Moodle renders an admin checkbox as two inputs sharing the name: a
        // hidden "0" fallback plus the visible checkbox. Target the checkbox by
        // type, or the first match is the hidden input and never becomes visible.
        const aiToggle = page.locator('input[type="checkbox"][name="s_mod_vimipad_enableai"], #id_s_mod_vimipad_enableai').first();
        await expect(aiToggle).toBeVisible({timeout: 15_000});

        // Turn it off and save.
        if (await aiToggle.isChecked()) {
            await aiToggle.uncheck();
        }
        await page.getByRole('button', {name: /Save changes/i}).first().click();

        // Reload the settings page: the feature must still be off.
        await page.goto(`${env.baseURL}/admin/settings.php?section=modsettingvimipad&lang=en`);
        await expect(aiToggle).not.toBeChecked({timeout: 15_000});

        // Restore the shipped default so later stories see a normal site.
        await aiToggle.check();
        await page.getByRole('button', {name: /Save changes/i}).first().click();
    });

    // A2: the plugin shows as installed and enabled in the activity overview.
    test('A2 - ViMi Pad appears as an installed activity module', async ({page}) => {
        await login(page, env.baseURL, env.admin);
        await page.goto(`${env.baseURL}/admin/modules.php?lang=en`);
        await expect(page.getByRole('cell', {name: /ViMi Pad/i}).first()).toBeVisible({timeout: 15_000});
    });
});

test.describe('mod_vimipad - Teacher stories', () => {
    // T1: a teacher adds a ViMi Pad activity to a course.
    test('T1 - a teacher creates a ViMi Pad activity', async ({page}) => {
        test.skip(!env.courseId, 'Set VIMIPAD_COURSE_ID to run the create-activity story.');
        await login(page, env.baseURL, env.teacher);

        // Add the activity straight through modedit (the activity chooser is a
        // JS flow that changes between Moodle versions; modedit is stable).
        await page.goto(`${env.baseURL}/course/modedit.php?add=vimipad&course=${env.courseId}&section=1&return=0&lang=en`);
        await page.locator('#id_name').fill('Teacher-made map');
        await page.locator('#id_submitbutton2').click();

        await openCourse(page, env.baseURL, env.courseId);
        await expect(page.getByText('Teacher-made map').first()).toBeVisible({timeout: 15_000});
    });

    // T2: a map goes from the learner's submission to the teacher's grade and
    // back, and completes the activity on the way.
    test('T2 - a submitted map is graded and the learner sees grade, feedback and completion', async ({browser}) => {
        const label = 'Osmosis ' + Date.now();
        // Signs and even markup are part of what a teacher may want to say about a map.
        const feedback = 'Clear structure, but a<b & "c" <b>need</b> an example: <img src="x">';
        const cmid = new URLSearchParams(env.gradedPath.split('?')[1]).get('id')!;

        const learner = await (await browser.newContext()).newPage();
        await login(learner, env.baseURL, env.userA);
        await openEditor(learner, env.baseURL, env.gradedPath);
        await addConcept(learner, label);
        await expect(canvasNode(learner, label)).toBeVisible();
        await saveMap(learner);
        await openTab(learner, env.baseURL, env.gradedPath, {tab: 'journal'});
        await learner.getByRole('button', {name: 'Submit for grading'}).click();
        await expect(learner.getByText('Submitted for grading.').first()).toBeVisible();
        // Nothing is graded yet: no feedback tab, and the activity is not complete.
        await expect(learner.getByRole('link', {name: 'Feedback', exact: true})).toHaveCount(0);

        // The submission locks the map, for a direct call as well.
        const state = await callService<{workspaceid: number; revision: number; locked: number}>(
            learner, 'mod_vimipad_get_workspace', {cmid: Number(cmid)}
        );
        expect(state.data!.locked).toBe(1);
        const edit = await callService(learner, 'mod_vimipad_apply_operation', {
            cmid: Number(cmid), workspaceid: state.data!.workspaceid, baserevision: state.data!.revision,
            operationtype: 'node_create', payloadjson: JSON.stringify({type: 'concept', label: 'Too late'}),
        });
        expect(edit.errorcode).toBe('error:workspacelocked');

        const teacher = await (await browser.newContext()).newPage();
        await login(teacher, env.baseURL, env.teacher);
        await openTab(teacher, env.baseURL, env.gradedPath, {tab: 'grade'});
        const row = teacher.getByRole('row', {name: new RegExp(env.userA.fullname)});
        await row.getByRole('link', {name: 'View and grade'}).click();
        await teacher.locator('input[name="grade"]').fill('85');
        await teacher.locator('textarea[name="feedback"]').fill(feedback);
        await teacher.getByRole('button', {name: 'Save grade'}).click();
        await expect(row).toContainText(/Graded/);

        await openTab(learner, env.baseURL, env.gradedPath, {tab: 'feedback'});
        await expect(learner.locator('.vimipad-feedback-grade')).toContainText('85.00 / 100.00');
        await expect(learner.locator('.vimipad-feedback-text')).toHaveText(feedback);
        await expect(learner.locator('img[src="x"]')).toHaveCount(0);
        // The learner sees the very map that was graded.
        await learner.locator('.vimipad-showstate').click();
        await expect(learner.locator('#vimipad-revision-viewer').getByText(label).first()).toBeVisible({timeout: 30_000});
        // The gradebook and the completion say the same.
        await learner.goto(`${env.baseURL}/grade/report/user/index.php?id=${env.courseId}&lang=en`);
        await expect(learner.getByRole('row', {name: /Graded map/})).toContainText('85.00');
        await openCourse(learner, env.baseURL, env.courseId);
        const card = learner.locator(`#module-${cmid}`);
        await expect(card.locator('[data-region="completion-info"]')).toContainText('Done');

        await learner.context().close();
        await teacher.context().close();
    });

    // T3: whatever a learner calls a concept, it stays text on the grading page. The
    // menu of an annotation once took such a label as markup.
    test('T3 - a label with a script in it does nothing on the grading page', async ({browser}) => {
        const hostile = '</option></select><img src="x" onerror="window.vimiattack = 1">';
        const cmid = Number(new URLSearchParams(env.gradedPath.split('?')[1]).get('id'));
        const learner = await (await browser.newContext()).newPage();
        await login(learner, env.baseURL, env.userB);
        await openEditor(learner, env.baseURL, env.gradedPath);
        const state = await callService<{workspaceid: number; revision: number}>(
            learner, 'mod_vimipad_get_workspace', {cmid}
        );
        const added = await callService(learner, 'mod_vimipad_apply_operation', {
            cmid, workspaceid: state.data!.workspaceid, baserevision: state.data!.revision,
            operationtype: 'node_create', payloadjson: JSON.stringify({type: 'concept', label: hostile}),
        });
        expect(added.errorcode).toBeUndefined();
        await openTab(learner, env.baseURL, env.gradedPath, {tab: 'journal'});
        await learner.getByRole('button', {name: 'Submit for grading'}).click();
        await expect(learner.getByText('Submitted for grading.').first()).toBeVisible();

        const teacher = await (await browser.newContext()).newPage();
        await login(teacher, env.baseURL, env.teacher);
        await openTab(teacher, env.baseURL, env.gradedPath, {tab: 'grade'});
        await teacher.getByRole('row', {name: new RegExp(env.userB.fullname)})
            .getByRole('link', {name: 'View and grade'}).click();
        const menu = teacher.locator('#vimipad-annotation-target');
        await expect(menu.locator('option')).toHaveCount(2);
        await expect(menu.locator('option').nth(1)).toHaveText(`Concept: ${hostile}`);
        await expect(teacher.locator('img[src="x"]')).toHaveCount(0);
        expect(await teacher.evaluate(() => (window as unknown as {vimiattack?: number}).vimiattack)).toBeUndefined();

        await learner.context().close();
        await teacher.context().close();
    });

    // T4: saving something twice is one step, and one that did not arrive is none. The learner's part, a
    // review, follows the same rule. The log of the course, which teachers read, is what counts.
    test('T4 - the same once more is not logged, and a failed attempt can be repeated', async ({browser}) => {
        test.setTimeout(120_000);
        const cmid = new URLSearchParams(env.peerPath.split('?')[1]).get('id')!;
        const stamp = Date.now().toString(36);
        const teacher = await (await browser.newContext()).newPage();
        const reviewer = await (await browser.newContext()).newPage();
        await login(teacher, env.baseURL, env.teacher);
        await login(reviewer, env.baseURL, env.userB);
        const log = await teacher.context().newPage();
        const logged = async(event: string) => {
            await log.goto(`${env.baseURL}/report/log/index.php?chooselog=1&id=${env.courseId}&modid=${cmid}&perpage=1000&lang=en`);
            await expect(log.locator('#region-main')).toContainText('Peer review');
            return log.locator('#region-main').getByRole('cell', {name: event, exact: true}).count();
        };
        // The request never arrives. The browser shows its own page, and whoever comes back finds the state from before.
        const cutOff = async(page: Page, press: () => Promise<void>) => {
            const lost = page.waitForEvent('requestfailed', request => request.method() === 'POST');
            await page.route('**/mod/vimipad/view.php**', route =>
                (route.request().method() === 'POST' ? route.abort('internetdisconnected') : route.fallback()));
            await press().catch(() => undefined);
            await lost;
            await page.unroute('**/mod/vimipad/view.php**');
        };

        const review = async() => {
            await openTab(reviewer, env.baseURL, env.peerPath, {tab: 'peer'});
            await reviewer.getByRole('link', {name: /^(Review|Edit)/}).click();
            await expect(reviewer.locator('#region-main')).toContainText('a<b of Ada');
        };
        const submission = async() => {
            await openTab(teacher, env.baseURL, env.peerPath, {tab: 'grade'});
            await teacher.getByRole('row', {name: new RegExp(env.userA.fullname)}).getByRole('link', {name: 'View and grade'}).click();
            await scriptsReady(teacher);
        };
        const steps = [{
            event: 'Your review', page: reviewer, open: review, done: 'Your review was saved.',
            fields: {'#vimipad-peerscore': '64', '#vimipad-peercomment': `Review ${stamp}`}, button: 'Save review',
        }, {
            event: 'Edit and accept the feedback', page: teacher, open: submission, done: 'Feedback accepted.',
            fields: {'#vimipad-ai-accepted': `Draft, revised ${stamp}`}, button: 'Accept as feedback',
        }, {
            event: 'Snapshot graded', page: teacher, open: submission, done: 'Grade saved.',
            fields: {'input[name="grade"]': '73', 'textarea[name="feedback"]': `Feedback ${stamp}`}, button: 'Save grade',
        }];
        for (const {event, page, open, done, fields, button} of steps) {
            const entries = Object.entries(fields);
            const values = async() => Promise.all(entries.map(([field]) => page.locator(field).inputValue()));
            const press = () => page.locator('#region-main').getByRole('button', {name: button}).click();
            const fill = async() => {
                for (const [field, value] of entries) {
                    await page.locator(field).fill(value);
                }
            };
            const before = await logged(event);
            await open();
            const old = await values();
            await fill();
            await cutOff(page, press);
            await open();
            expect(await values(), event).toEqual(old);
            expect(await logged(event), event).toBe(before);

            // The next attempt arrives, and is there after opening the page again.
            await fill();
            await press();
            await expect(page.getByText(done).first()).toBeVisible();
            await open();
            const stored = await values();
            expect(stored.map((value, i) => (/^\d/.test(value) ? String(Number(value)) : value) === entries[i][1])).not.toContain(false);
            expect(await logged(event), event).toBe(before + 1);

            // Once more without a change: the page says the same, the log does not.
            await press();
            await expect(page.getByText(done).first()).toBeVisible();
            await open();
            expect(await values(), event).toEqual(stored);
            expect(await logged(event), event).toBe(before + 1);
        }
        await teacher.context().close();
        await reviewer.context().close();
    });

    // T5: the gradebook can refuse a grade without an error. The teacher is told, and grading is done only when
    // the grade has arrived.
    test('T5 - a locked gradebook is mentioned, and grading again after that counts', async ({browser}) => {
        test.setTimeout(90_000);
        const cmid = new URLSearchParams(env.peerPath.split('?')[1]).get('id')!;
        const teacher = await (await browser.newContext()).newPage();
        await login(teacher, env.baseURL, env.teacher);
        const other = await teacher.context().newPage();
        const setup = `${env.baseURL}/grade/edit/tree`;
        const lock = async(action: 'lock' | 'unlock') => {
            await other.goto(`${setup}/index.php?id=${env.courseId}&lang=en`);
            const item = await other.locator(`tr.item:has(a[href$="/mod/vimipad/view.php?id=${cmid}"])`).getAttribute('data-itemid')
                ?? '';
            const sesskey = await other.evaluate(() => (window as any).M.cfg.sesskey);
            await other.goto(`${setup}/action.php?id=${env.courseId}&action=${action}&eid=ig${item}&sesskey=${sesskey}`);
        };
        const logged = async() => {
            await other.goto(`${env.baseURL}/report/log/index.php?chooselog=1&id=${env.courseId}&modid=${cmid}&perpage=1000&lang=en`);
            await expect(other.locator('#region-main')).toContainText('Peer review');
            return other.locator('#region-main').getByRole('cell', {name: 'Snapshot graded', exact: true}).count();
        };
        const save = async(grade: string) => {
            await openTab(teacher, env.baseURL, env.peerPath, {tab: 'grade'});
            await teacher.getByRole('row', {name: new RegExp(env.userA.fullname)}).getByRole('link', {name: 'View and grade'}).click();
            await scriptsReady(teacher);
            await teacher.locator('input[name="grade"]').fill(grade);
            await teacher.locator('#region-main').getByRole('button', {name: 'Save grade'}).click();
        };
        const refused = teacher.getByText('This activity is locked in the gradebook.');
        await save('30');
        await expect(teacher.getByText('Grade saved.').first()).toBeVisible();
        await expect(refused).toHaveCount(0);
        const before = await logged();
        await lock('lock');
        try {
            await save('31');
            await expect(refused).toBeVisible();
            expect(await logged()).toBe(before);
        } finally {
            await lock('unlock');
        }
        for (let i = 0; i < 2; i++) {
            await save('31');
            await expect(teacher.getByText('Grade saved.').first()).toBeVisible();
            await expect(refused).toHaveCount(0);
            expect(await logged()).toBe(before + 1);
        }
        await teacher.context().close();
    });
});

test.describe('mod_vimipad - Student stories', () => {
    // S1: a student builds a map and it survives a reload.
    test('S1 - a student adds a concept that persists across a reload', async ({page}) => {
        await login(page, env.baseURL, env.userA);
        await openEditor(page, env.baseURL, env.individualPath);

        const label = 'Photosynthesis ' + Date.now();
        await addConcept(page, label);
        await saveMap(page);

        // Reload the activity from scratch. The node with this very label must be
        // drawn again, exactly once, and the server must hold it.
        await openEditor(page, env.baseURL, env.individualPath);
        await expect(page.locator('.vimipad-canvas-node', {hasText: label})).toHaveCount(1, {timeout: 30_000});
        await expect(canvasNode(page, label)).toBeVisible();
        const cmid = Number(new URLSearchParams(env.individualPath.split('?')[1]).get('id'));
        const state = await callService<{nodes: {label: string; stableid: string}[]}>(
            page, 'mod_vimipad_get_workspace', {cmid}
        );
        const stored = state.data!.nodes.filter(n => n.label === label);
        expect(stored).toHaveLength(1);
        expect(stored[0].stableid).toMatch(/^node_[0-9a-f]{12}$/);

        // The list view names it too.
        await openListView(page);
        await expect(page.locator('.vimipad-editor')).toContainText(label);
    });

    // S2: people write what they need: signs, quotation marks, other scripts, even markup.
    // It all is text, the same for the author after a reload and for somebody else.
    test('S2 - unusual characters come back as they were, for others too', async ({browser}) => {
        const stamp = Date.now().toString(36);
        const first = `a<b & "c" ${stamp}`;
        const second = `<img src="x" onerror="window.vimiattack = 1"> 水 {{x}} ${stamp}`;
        const says = `x > y & it's <b>so</b> ${stamp}`;
        const author = await (await browser.newContext()).newPage();
        await login(author, env.baseURL, env.userA);
        await openEditor(author, env.baseURL, env.activityPath);
        await addConcept(author, first);
        await addConcept(author, second);
        const relation = author.getByRole('group', {name: /Add relation/i});
        await relation.getByLabel('Subject').selectOption({label: first});
        await relation.getByPlaceholder('Relation').fill(says);
        await relation.getByLabel('Object').selectOption({label: second});
        await relation.getByRole('button', {name: /^Add$/}).click();
        await expect(author.locator('.vimipad-canvas-relation').filter({hasText: stamp})).toHaveCount(1);
        await saveMap(author);

        const other = await (await browser.newContext()).newPage();
        await login(other, env.baseURL, env.userB);
        const cmid = Number(new URLSearchParams(env.activityPath.split('?')[1]).get('id'));
        for (const page of [author, other]) {
            await openEditor(page, env.baseURL, env.activityPath);
            for (const label of [first, second]) {
                await expect(page.locator('.vimipad-canvas-node', {hasText: label})).toHaveCount(1, {timeout: 30_000});
            }
            const state = await callService<{nodes: {label: string}[]; relations: {label: string}[]}>(
                page, 'mod_vimipad_get_workspace', {cmid}
            );
            expect(state.errorcode).toBeUndefined();
            expect(state.data!.nodes.map(n => n.label)).toEqual(expect.arrayContaining([first, second]));
            expect(state.data!.relations.map(r => r.label)).toContain(says);
            await expect(page.locator('img[src="x"]')).toHaveCount(0);
            expect(await page.evaluate(() => (window as unknown as {vimiattack?: number}).vimiattack)).toBeUndefined();
            await openListView(page);
            await expect(page.locator('.vimipad-editor')).toContainText(second);
            await expect(page.locator('.vimipad-editor')).toContainText(says);
        }
        await author.context().close();
        await other.context().close();
    });

    // S3: a review for another learner. The map and the comment are text, and the author stays unnamed.
    test('S3 - a peer review keeps what was written and names nobody', async ({browser}) => {
        const comment = 'x < 5 & "y" <b>so</b>\n<img src="x" onerror="window.vimiattack = 1"> 水';
        const page = await (await browser.newContext()).newPage();
        await login(page, env.baseURL, env.userA);
        for (const score of ['70', '80']) {
            await openTab(page, env.baseURL, env.peerPath, {tab: 'peer'});
            await expect(page.getByRole('link', {name: /^(Review|Edit)/})).toHaveCount(1);
            await page.getByRole('link', {name: /^(Review|Edit)/}).click();
            const main = page.locator('#region-main');
            await expect(main).toContainText('a<b of Ben <img src="x"');
            await expect(main).not.toContainText(env.userB.fullname);
            await expect(page.locator('img[src="x"]')).toHaveCount(0);
            expect(await page.evaluate(() => (window as unknown as {vimiattack?: number}).vimiattack)).toBeUndefined();
            if (score === '80') {
                await expect(page.locator('#vimipad-peercomment')).toHaveValue(comment);
                await expect(page.locator('#vimipad-peerscore')).toHaveValue('70');
            }
            await page.locator('#vimipad-peerscore').fill(score);
            await page.locator('#vimipad-peercomment').fill(comment);
            await page.locator('#region-main input[type="submit"]').click();
            await expect(page.getByRole('link', {name: /^(Review|Edit)/})).toHaveCount(1);
        }
        await page.context().close();
    });
});
