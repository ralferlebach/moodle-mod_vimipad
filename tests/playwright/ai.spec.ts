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
 * A suggestion of the AI for a submission, from handing in to the grade in the gradebook.
 *
 * Everything between the button and the page is the real thing, Moodle's AI manager included. Only the
 * AI provider is one of the tests: it asks nobody, checks what it is asked, and answers from a list. These
 * stories need a site for tests of their own and are left out where it has not been prepared, see README.md.
 */

import {execFileSync} from 'child_process';
import {Browser, expect, Locator, Page, test} from '@playwright/test';
import {TestUser} from './support/env';
import {login, openTab, scriptsReady} from './support/vimipad';

interface Seed {
    course: number;
    people: Record<'ada' | 'ben' | 'teacher' | 'tutor', number>;
    activities: Record<'graded' | 'answers', number>;
    submissions: Record<'volcano' | 'drops', number>;
}
const control = process.env.VIMIPAD_AI_CONTROL ?? '';
const seed = JSON.parse(process.env.VIMIPAD_AI_SEED ?? '{}') as Seed;
const site = process.env.VIMIPAD_BASE_URL ?? 'http://localhost:8000';
test.skip(control === '', 'The provider of the tests is not installed (see README.md).');
test.describe.configure({mode: 'serial'});

const run = (...words: string[]): string => execFileSync('php', [control, ...words], {encoding: 'utf8'});
/** Which cases the provider has been asked, in order. */
const asked = (): string[] => (JSON.parse(run('calls')) as {case: string; action: string; number: number}[]).map(call => {
    expect(call.action).toBe('generate_text');
    return `${call.case} ${call.number}`;
});
const user = (name: 'ada' | 'ben' | 'teacher' | 'tutor'): TestUser =>
    ({username: `vimiai_${name}_${seed.course}`, password: `Vimi!pad_${name}1`, fullname: ''});
const pageAs = async(browser: Browser, name: 'ada' | 'ben' | 'teacher' | 'tutor'): Promise<Page> => {
    const page = await (await browser.newContext()).newPage();
    await login(page, site, user(name));
    return page;
};
const path = (activity: 'graded' | 'answers'): string => `/mod/vimipad/view.php?id=${seed.activities[activity]}`;
const detail = (activity: 'graded' | 'answers', submission: number): string =>
    `${site}${path(activity)}&tab=grade&snapshotid=${submission}&lang=en`;
/** The part of the page about the AI's suggestion: from its button or result on. */
const suggestion = (page: Page): Locator => page.locator('#region-main');
const ask = async(page: Page): Promise<void> => {
    await page.locator('.vimipad-runai-form button').click();
    await expect(page.locator('.vimipad-runai-form')).toHaveCount(0);
};
/** Whoever watches the video gets a moment to read. */
const pause = async(page: Page, place: Locator): Promise<void> => {
    await place.scrollIntoViewIfNeeded();
    await page.waitForTimeout(Number(process.env.VIMIPAD_READING_TIME ?? 0));
};
/** What a click on the button would send, without the button. */
const send = (page: Page, url: string): Promise<{status: number; text: string}> => page.evaluate(async address => {
    const sesskey = (window as unknown as {M: {cfg: {sesskey: string}}}).M.cfg.sesskey;
    const answer = await fetch(address, {method: 'POST', body: new URLSearchParams({sesskey, runai: '1'})});
    return {status: answer.status, text: await answer.text()};
}, url);
const anyscore = /% match|SCORE/;

test.beforeEach(() => {
    run('reset');
    for (const word of ['site', 'activity', 'policy', 'right']) {
        run(word, '1');
    }
});

test('KI1 - a suggestion of 80, and the teacher decides on 64', async({page}) => {
    test.setTimeout(180_000);
    // One after the other in the same window, so that the video shows it all.
    await login(page, site, user('ada'));
    await openTab(page, site, path('graded'), {tab: 'canvas'});
    await expect(page.locator('.vimipad-canvas-node')).toHaveCount(3, {timeout: 30_000});
    await openTab(page, site, path('graded'), {tab: 'journal'});
    await page.getByRole('button', {name: 'Submit for grading'}).click();
    await expect(page.getByText('Submitted for grading.').first()).toBeVisible();
    await pause(page, page.getByText('Submitted for grading.').first());

    await page.context().clearCookies();
    const teacher = page;
    await login(teacher, site, user('teacher'));
    await openTab(teacher, site, path('graded'), {tab: 'grade'});
    await pause(teacher, teacher.getByRole('row', {name: /Ada Author/}));
    await teacher.getByRole('row', {name: /Ada Author/}).getByRole('link', {name: 'View and grade'}).click();
    await expect(suggestion(teacher)).toContainText('Chlorophyll');
    // Looking at a submission asks nobody.
    expect(asked()).toEqual([]);
    await pause(teacher, teacher.locator('.vimipad-runai-form button'));
    await ask(teacher);
    const result = teacher.locator('.alert', {hasText: '80%'});
    await expect(result).toBeVisible();
    await expect(suggestion(teacher)).toContainText('The leaf map names the light and its product, and lacks the stomata.');
    await expect(suggestion(teacher)).not.toContainText('volcano');
    expect(asked()).toEqual(['leaf 1']);
    await pause(teacher, result);

    // It is a suggestion: there is no grade, neither in the form nor in the gradebook.
    const grade = teacher.locator('input[name="grade"]');
    await expect(grade).toHaveValue('');
    const book = async(): Promise<Locator> => {
        await teacher.goto(`${site}/grade/report/user/index.php?id=${seed.course}&userid=${seed.people.ada}&lang=en`);
        return teacher.getByRole('row', {name: /Energy of a leaf/});
    };
    const address = teacher.url();
    await expect(await book()).not.toContainText(/80|64/);

    await teacher.goto(address);
    await grade.fill('64');
    await teacher.locator('textarea[name="feedback"]').fill('Good on light and glucose. Where does the air come in?');
    await pause(teacher, grade);
    await teacher.getByRole('button', {name: 'Save grade'}).click();
    await expect(teacher.getByRole('row', {name: /Ada Author/})).toContainText(/Graded/);
    await teacher.goto(address);
    await teacher.reload();
    expect(Number(await grade.inputValue())).toBe(64);
    await pause(teacher, grade);
    const row = await book();
    await expect(row).toContainText('64.00');
    await expect(row).not.toContainText('80');
    await pause(teacher, row);

    // The other submission of the activity gets its own answer, and has no grade from it.
    await openTab(teacher, site, path('graded'), {tab: 'grade'});
    await teacher.getByRole('row', {name: /Ben Builder/}).getByRole('link', {name: 'View and grade'}).click();
    await ask(teacher);
    await expect(teacher.locator('.alert', {hasText: '35%'})).toBeVisible();
    await expect(suggestion(teacher)).toContainText('The volcano map has nothing to do with a leaf.');
    await expect(suggestion(teacher)).not.toContainText('lacks the stomata');
    await expect(grade).toHaveValue('');
    expect(asked()).toEqual(['leaf 1', 'volcano 1']);
    await pause(teacher, teacher.locator('.alert', {hasText: '35%'}));
});

test('KI2 - nought is a score, and no score is not nought', async({page}) => {
    test.setTimeout(180_000);
    const teacher = page;
    await login(teacher, site, user('teacher'));
    const url = detail('answers', seed.submissions.drops);
    const grade = teacher.locator('input[name="grade"]');
    await teacher.goto(url);
    await grade.fill('50');
    await teacher.getByRole('button', {name: 'Save grade'}).click();
    await expect(teacher.getByRole('row', {name: /Ada Author/})).toContainText(/Graded/);

    // What the provider says, and what the page makes of it. What was there before is never shown again.
    const answers: [string, RegExp, boolean][] = [
        ['First answer', /Suggestion: 0% match/, true],
        ['Second answer', /Its answer contains no score/, false],
        ['Third answer', /more than one score/, false],
        ['Fourth answer', /not a whole number from 0 to 100/, false],
        ['', /could not be completed/, false],
        ['', /could not be completed/, false],
        ['Seventh answer', /Suggestion: 65% match/, true],
    ];
    for (const [i, [words, message, score]] of answers.entries()) {
        await teacher.goto(url);
        await ask(teacher);
        await expect(suggestion(teacher)).toContainText(message);
        if (words) {
            await expect(suggestion(teacher)).toContainText(words);
        }
        for (const [other] of answers.filter(([name]) => name && name !== words)) {
            await expect(suggestion(teacher)).not.toContainText(other);
        }
        if (!score) {
            await expect(suggestion(teacher)).not.toContainText(/% match/);
        }
        expect(Number(await grade.inputValue()), 'the grade is as the teacher left it').toBe(50);
        expect(asked()).toEqual(Array.from({length: i + 1}, (_, k) => `drops ${k + 1}`));
        await pause(teacher, teacher.locator('#region-main .alert', {hasText: message}).first());
    }
    await teacher.goto(`${site}/grade/report/user/index.php?id=${seed.course}&userid=${seed.people.ada}&lang=en`);
    await expect(teacher.getByRole('row', {name: /Water in the air/})).toContainText('50.00');
});

for (const [word, what, message] of [
    ['site', 'AI is off for the site', /not available|unavailable/i],
    ['activity', 'AI is off in the activity', /not available|unavailable/i],
    ['right', 'the teacher may not use AI', /permission/i],
    ['policy', 'the teacher has not agreed to the policy', /policy/i],
] as [string, string, RegExp][]) {
    test(`KI3 - nobody is asked when ${what}`, async({browser}) => {
        const teacher = await pageAs(browser, 'teacher');
        const url = detail('answers', seed.submissions.drops);
        await teacher.goto(url);
        await expect(teacher.locator('.vimipad-runai-form')).toHaveCount(1);
        run(word, '0');
        // The page from before still has the button. It does nothing any more, and says why where there is a reason to.
        await teacher.locator('.vimipad-runai-form button').click();
        await scriptsReady(teacher);
        await expect(suggestion(teacher)).not.toContainText(anyscore);
        if (word === 'policy') {
            await expect(suggestion(teacher)).toContainText(message);
        } else {
            await expect(teacher.locator('.vimipad-runai-form')).toHaveCount(0);
            await teacher.goto(url);
            await expect(teacher.locator('.vimipad-runai-form')).toHaveCount(0);
        }
        expect((await send(teacher, url)).text).not.toMatch(anyscore);
        expect(asked()).toEqual([]);
        await teacher.context().close();
    });
}

test('KI4 - nobody is asked about a submission that is none of one\'s business', async({browser}) => {
    // A tutor of group A may use AI, for group A.
    const tutor = await pageAs(browser, 'tutor');
    await tutor.goto(detail('answers', seed.submissions.drops));
    await expect(tutor.locator('.vimipad-runai-form')).toHaveCount(1);
    await tutor.goto(detail('graded', seed.submissions.volcano));
    await expect(tutor.locator('.vimipad-runai-form')).toHaveCount(0);
    for (const [who, page] of [['tutor', tutor], ['learner', await pageAs(browser, 'ada')]] as [string, Page][]) {
        await page.goto(`${site}${path('graded')}&lang=en`);
        const answer = await send(page, detail('graded', seed.submissions.volcano));
        expect(answer.text, who).not.toMatch(anyscore);
        expect(answer.text, who).not.toContain('Magma');
        await page.context().close();
    }
    // A submission of one activity through the address of the other, even for somebody who may see both.
    const teacher = await pageAs(browser, 'teacher');
    await teacher.goto(`${site}${path('graded')}&lang=en`);
    expect((await send(teacher, detail('graded', seed.submissions.drops))).text).not.toMatch(anyscore);
    expect((await send(teacher, detail('answers', seed.submissions.volcano))).text).not.toMatch(anyscore);
    expect(asked()).toEqual([]);
    await teacher.context().close();
});
