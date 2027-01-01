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
 * The player: what it shows, how it is steered, and that it lets go of a film for good.
 *
 * @module     mod_vimipad/tests/revision_player
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {ApiClient} from '../src/api/service';
import {RevisionPlayer} from '../src/components/RevisionPlayer';
import {isHistoryIncomplete} from '../src/components/RevisionViewer';
import {browserTime} from '../src/graph/playback_clock';
import {EditorState} from '../src/store/reducer';
import {added, RecordedMap} from './support/history';
import {installBrowser, Stage} from './support/stage';

const t = (key: string): string => key === 'revision:person' ? 'Person {$a}' : key === 'revision:elements' ? '{$a} elements' : key;

let stage: Stage;
const show = (map: RecordedMap, from = 'start', to = 'now', api = new ApiClient(map.transport, 7, true)): Promise<void> =>
    stage.render(React.createElement(RevisionPlayer, {api, workspaceid: 1, from, to, t}));
const labels = (): string[] => stage.all('.vimipad-canvas-node').map(node => node.textContent ?? '');
const counter = (): string => stage.one('.vimipad-revision-counter').textContent ?? '';
const press = (key: string): Promise<void> => stage.click(`[data-vimipad-player="${key}"]`);
const pass = (ms: number): Promise<void> => act(async () => { jest.advanceTimersByTime(ms); });
const running = (): boolean => stage.one('[data-vimipad-player="play"]').textContent?.includes('revision:pause') ?? false;
const choose = async (end: string, value: string): Promise<void> => {
    const select = stage.one<HTMLSelectElement>(`[data-vimipad-range="${end}"]`);
    select.value = value;
    await stage.fire(select, new Event('change', {bubbles: true}));
};

/** Three concepts by two people, ten seconds apart. */
const three = (): RecordedMap => new RecordedMap().add(
    ...added('a', 100, 100, {time: 100}), ...added('b', 400, 100, {time: 110, actor: 1}), ...added('c', 700, 100, {time: 120}),
);

beforeEach(() => {
    installBrowser();
    stage = new Stage();
    jest.useFakeTimers();
});
afterEach(async () => {
    await stage.close();
    jest.useRealTimers();
});

test('plays from the beginning to the end by itself, without a state that anybody has kept', async () => {
    await show(three());
    expect([running(), labels()]).toEqual([true, []]);
    await pass(0);
    expect(labels()).toEqual(['A']);
    await pass(9999);
    expect(labels()).toEqual(['A']);
    await pass(1);
    expect(labels()).toEqual(['A', 'B']);
    await stage.click(stage.all('.vimipad-revision-speed button')[5]);
    await pass(313);
    expect([labels(), running(), counter()]).toEqual([['A', 'B', 'C'], false, 'revision:step 3 / 3']);
    await press('play');
    expect([labels(), running()]).toEqual([[], true]);
});

test('can be stopped, taken step by step, and begun again', async () => {
    await show(three());
    await press('play');
    await pass(60000);
    expect([labels(), running()]).toEqual([[], false]);
    await press('forward');
    await press('forward');
    expect(labels()).toEqual(['A', 'B']);
    await press('back');
    expect(labels()).toEqual(['A']);
    await press('last');
    expect(labels()).toHaveLength(3);
    expect(stage.one<HTMLButtonElement>('[data-vimipad-player="forward"]').disabled).toBe(true);
    await press('first');
    expect(labels()).toEqual([]);
    await press('restart');
    expect(running()).toBe(true);
    await stage.type('.vimipad-revision-scrubber', '2');
    expect([labels(), running()]).toEqual([['A', 'B'], true]);
    await pass(10000);
    expect(labels()).toHaveLength(3);
    await stage.click(stage.all('.vimipad-revision-pauses button')[1]);
    expect(stage.one('.vimipad-revision-pauses [aria-pressed="true"]').textContent).toBe('1 s');
});

test('says at the element and in words who has done what', async () => {
    const map = three().add({type: 'node_delete', data: {stableid: 'b'}, time: 130, actor: 1});
    map.actors = ['Ada', ''];
    await show(map);
    await press('play');
    expect(stage.one('.vimipad-revision-who').textContent).toBe('revision:start');
    await press('forward');
    const color = (): string | null => stage.one('.vimipad-attribution rect').getAttribute('stroke');
    expect(stage.one('.vimipad-attribution-tag').textContent).toMatch(/^Ada · .*\d/);
    expect(stage.one('.vimipad-revision-who').textContent).toMatch(/^Ada · .* · revision:act_create “A”$/);
    expect(stage.one('.vimipad-revision-who').getAttribute('aria-live')).toBe('polite');
    const ada = color();
    await press('forward');
    // Somebody who is not to be named is a person all the same, and always the same one.
    expect(stage.one('.vimipad-attribution-tag').textContent).toMatch(/^Person 2 · /);
    const other = color();
    expect(other).not.toBe(ada);
    await press('forward');
    expect(color()).toBe(ada);
    await press('forward');
    expect(color()).toBe(other);
    expect(labels()).toEqual(['A', 'C']);
    const gone = stage.one('.vimipad-attribution-gone');
    expect(Number(gone.getAttribute('x')) + Number(gone.getAttribute('width')) / 2).toBeCloseTo(400);
});

test('counts the elements where one step has touched several', async () => {
    const map = three().add({data: {pos: {a: {x: 0, y: 0}, b: {x: 500, y: 0}}}, delta: true});
    await show(map, 'start', 'now');
    await press('last');
    expect(stage.one('.vimipad-revision-who').textContent).toContain('revision:act_layout (2 elements)');
    expect(stage.all('.vimipad-attribution-here')).toHaveLength(2);
});

test('plays between any two states, and says no to the wrong order', async () => {
    const map = new RecordedMap().add(...added('a', 1, 1)).mark('k1').add(...added('b', 2, 2)).mark('s2').add(...added('c', 3, 3));
    await show(map, 'k1', 's2');
    expect([labels(), counter()]).toEqual([['A'], 'revision:step 0 / 1']);
    expect(stage.all('[data-vimipad-range="from"] option').map(option => (option as HTMLOptionElement).value)).toEqual(['start', 'k1', 's2']);
    await choose('to', 'now');
    expect(counter()).toBe('revision:step 0 / 2');
    await choose('from', 's2');
    expect([labels(), counter()]).toEqual([['A', 'B'], 'revision:step 0 / 1']);
    await choose('to', 'k1');
    expect(stage.one('.alert-danger').textContent).toBe('the other way round');
    expect(stage.all('.vimipad-canvas')).toHaveLength(0);
    // The choice stays as it was made.
    expect(stage.one<HTMLSelectElement>('[data-vimipad-range="from"]').value).toBe('s2');
    await choose('from', 'k1');
    expect(stage.all('.vimipad-revision-still')).toHaveLength(1);
    expect([labels(), stage.all('[data-vimipad-player="play"]').length]).toEqual([['A'], 0]);
    expect(stage.one('.vimipad-revision-who').textContent).toContain('states:kept');
    await show(map, 'start', 's2');
});

test('a revision that a journal entry names', async () => {
    const map = three();
    map.states.r2 = {revision: 2, layoutid: 20};
    await show(map, 'start', 'r2');
    await press('last');
    expect(labels()).toEqual(['A', 'B']);
    expect(stage.one<HTMLSelectElement>('[data-vimipad-range="to"]').selectedOptions[0].textContent).toBe('journal:revisiontitle 2');
});

test('takes in new changes only when asked to', async () => {
    const map = three();
    await show(map);
    map.add(...added('d', 9, 9));
    await press('last');
    expect(labels()).toHaveLength(3);
    await press('refresh');
    await press('last');
    expect(labels()).toHaveLength(4);
});

test('says what is missing from the records', async () => {
    const map = three();
    map.contentgap = true;
    map.layoutgap = true;
    await show(map);
    expect(stage.all('.vimipad-revision-incomplete, .vimipad-revision-layoutgap')).toHaveLength(2);
});

test('stands still for somebody who has asked for less movement', async () => {
    const page = window as unknown as {matchMedia?: unknown};
    page.matchMedia = () => ({matches: true});
    await show(three());
    expect(running()).toBe(false);
    delete page.matchMedia;
});

test('an answer or a failure that comes after leaving changes nothing, and no timer is left', async () => {
    const map = three();
    let settle: (value: unknown) => void = () => undefined;
    let fail: (error: Error) => void = () => undefined;
    const slow = new ApiClient(() => new Promise((resolve, reject) => { settle = resolve; fail = reject; }), 7, true);
    const errors = jest.spyOn(console, 'error').mockImplementation(() => undefined);
    for (const end of [
        async () => settle(await map.transport('mod_vimipad_get_history', {from: 'start', to: 'now'})),
        async () => fail(new Error('late')),
    ]) {
        // eslint-disable-next-line no-await-in-loop
        await show(map, 'start', 'now', slow);
        // eslint-disable-next-line no-await-in-loop
        await stage.render(React.createElement('p', null, 'elsewhere'));
        // eslint-disable-next-line no-await-in-loop
        await act(end);
        expect(stage.host.textContent).toBe('elsewhere');
    }
    await show(map);
    const [set, clear] = [jest.spyOn(browserTime, 'set'), jest.spyOn(browserTime, 'clear')];
    await stage.render(React.createElement('p', null, 'elsewhere'));
    expect(clear).toHaveBeenCalledTimes(1);
    await pass(3600000);
    expect(set).not.toHaveBeenCalled();
    [set, clear].forEach(spy => spy.mockRestore());
    expect(errors).not.toHaveBeenCalled();
    errors.mockRestore();
});

test('says why it cannot play', async () => {
    await show(three(), 'start', 'k9');
    expect(stage.one('.alert-danger').textContent).toBe('no such state');
});

test('isHistoryIncomplete compares what is drawn, not only how much there is', () => {
    const state = (nodes: object[], workspaceid = 5): EditorState => ({
        workspaceid, nodes, relations: [{stableid: 'r'}], containers: [{stableid: 'c'}],
    }) as unknown as EditorState;
    const [a, b, c] = ['a', 'b', 'c'].map(stableid => ({stableid, label: 'x'}));
    expect(isHistoryIncomplete(state([a, b]), state([b, a]))).toBe(false);
    expect(isHistoryIncomplete(state([a, b]), state([a]))).toBe(true);
    expect(isHistoryIncomplete(state([a, b]), state([a, c]))).toBe(true);
    expect(isHistoryIncomplete(state([a, b]), state([a, {...b, label: 'y'}]))).toBe(true);
    expect(isHistoryIncomplete(state([a, b]), state([a], 6))).toBe(false);
});
