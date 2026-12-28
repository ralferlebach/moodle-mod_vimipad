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
 * Past revisions on screen: the viewer of one revision, the player of all, and
 * the entry points that put them and the editor on a page.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {ApiClient} from '../src/api/service';
import {RevisionPlayer} from '../src/components/RevisionPlayer';
import {RevisionViewer} from '../src/components/RevisionViewer';
import editor from '../src/mount';
import {MountConfig, ServiceTransport} from '../src/types';
import {Stage} from './support/stage';

const t = (key: string): string => key;
const node = (id: string, label = id): object => ({stableid: id, type: 'concept', label, content: '', metadatajson: ''});
const create = (revision: number, id: string): object => ({
    revision, operationtype: 'node_create', payloadjson: JSON.stringify({stableid: id, type: 'concept', label: id}),
});
const workspace = (revision: number, nodes: object[], over: object = {}): object => ({
    workspaceid: 1, revision, locked: 0, profile: 'conceptmap', nodes, relations: [], containers: [],
    layoutjson: '{"v":1,"pos":{"a":{"x":300,"y":300}},"size":{}}', ...over,
});

let stage: Stage;
let replies: Record<string, (args: Record<string, number>) => unknown>;
const transport: ServiceTransport = async (method, args) => {
    const reply = replies[method.replace('mod_vimipad_', '')];
    return reply ? reply(args as Record<string, number>) : {};
};
const labels = (): (string | null)[] => stage.all('.vimipad-canvas-node').map(el => el.textContent);

beforeEach(() => {
    stage = new Stage();
    replies = {};
});
afterEach(async () => { await stage.close(); });

describe('one revision', () => {
    const show = (revision: number): Promise<void> => stage.render(React.createElement(
        RevisionViewer, {api: new ApiClient(transport, 7, true), workspaceid: 1, revision, t},
    ));

    test('is shown with the layout it had, as a map and as a list', async () => {
        replies.get_workspace = () => workspace(2, [node('a'), node('b')]);
        replies.get_revision_state = ({revision}) => workspace(revision, [node('a'), node('b')].slice(0, revision));
        await show(1);
        expect(labels()).toEqual(['a']);
        expect(stage.one('.vimipad-canvas-node').getAttribute('transform')).toBe('translate(300, 300)');
        await stage.pointer('.vimipad-canvas-node', 'pointerdown');
        await stage.click(stage.all('.nav-link')[1]);
        expect(stage.host.textContent).toContain('editor:norelations');
        await stage.click(stage.all('.nav-link')[0]);
        await show(2);
        expect(labels()).toEqual(['a', 'b']);
    });

    test('gives way to the current map, with a note, if the history has gaps', async () => {
        replies.get_workspace = () => workspace(2, [node('a', 'Water')], {revision: undefined, layoutjson: undefined});
        replies.get_revision_state = () => workspace(2, []);
        await show(1);
        expect(labels()).toEqual(['Water']);
        expect(stage.all('.vimipad-revision-incomplete')).toHaveLength(1);
    });

    test('says why it cannot be shown', async () => {
        replies.get_workspace = () => { throw new Error('no access'); };
        await show(1);
        expect(stage.one('.alert-danger').textContent).toBe('no access');
    });

    test.each([['the map', 'get_workspace'], ['the revision', 'get_revision_state']])(
        'an answer about %s after leaving changes nothing', async (_name, late) => {
            let release: (value: unknown) => void = () => undefined;
            replies.get_workspace = () => workspace(2, [node('a')]);
            replies.get_revision_state = () => workspace(2, [node('a')]);
            const usual = replies[late];
            replies[late] = () => new Promise(resolve => { release = resolve; });
            await show(1);
            await stage.render(React.createElement('p', null, 'elsewhere'));
            const errors = jest.spyOn(console, 'error').mockImplementation(() => undefined);
            await act(async () => { release(usual({})); });
            expect(stage.host.textContent).toBe('elsewhere');
            expect(errors).not.toHaveBeenCalled();
            errors.mockRestore();
        });

    test('a failure after leaving is not reported either', async () => {
        let fail: (error: Error) => void = () => undefined;
        replies.get_workspace = () => new Promise((_resolve, reject) => { fail = reject; });
        await show(1);
        await stage.render(React.createElement('p', null, 'elsewhere'));
        await act(async () => { fail(new Error('late')); });
        expect(stage.host.textContent).toBe('elsewhere');
    });
});

describe('the player', () => {
    const play = (maxRevision: number): Promise<void> => stage.render(React.createElement(
        RevisionPlayer, {api: new ApiClient(transport, 7, true), workspaceid: 1, maxRevision, t},
    ));
    const log = (operations: object[], more = 0): object => ({operations, hasmore: more > 0, nextrevision: more});

    test('starts over at the end, at the speed chosen, and can be stopped', async () => {
        jest.useFakeTimers();
        replies.get_workspace = () => workspace(2, [node('a'), node('b')]);
        replies.get_layout_history = () => ({history: [{revision: 1, layoutjson: '{"v":1,"pos":{"a":{"x":500,"y":500}},"size":{}}'}]});
        replies.get_operations = ({fromrevision}) => fromrevision === 1 ? log([create(1, 'a')], 2) : log([create(2, 'b')]);
        await play(2);
        expect(labels()).toEqual(['a', 'b']);
        await stage.click(stage.all('.vimipad-revision-speed button')[0]);
        expect(stage.all('.vimipad-revision-speed [aria-pressed="true"]')).toHaveLength(1);
        await stage.click(stage.named('revision:play'));
        expect(labels()).toEqual(['a']);
        expect(stage.one('.vimipad-canvas-node').getAttribute('transform')).toBe('translate(500, 500)');
        await stage.click(stage.named('revision:pause'));
        await act(async () => { jest.advanceTimersByTime(60000); });
        expect(labels()).toEqual(['a']);
        jest.useRealTimers();
    });

    test('shows what was loaded, and says so, where the log is too long', async () => {
        replies.get_workspace = () => workspace(900, [node('a')], {relations: undefined, containers: undefined, nodes: undefined});
        let request = 0;
        replies.get_operations = () => log(request < 150 ? [create(++request, `n${request}`)] : [], request < 150 ? request + 1 : 151);
        replies.get_layout_history = () => { throw new Error('not available'); };
        await play(900);
        await stage.wait(50);
        expect(stage.all('.vimipad-revision-truncated')).toHaveLength(1);
        expect(stage.one<HTMLInputElement>('.vimipad-revision-scrubber').max).toBe('150');
    });

    test('shows the current map where the log does not lead to it', async () => {
        const shared = {type: 'x', label: 'x'};
        replies.get_workspace = () => workspace(1, [{stableid: 'a', ...shared}], {
            layoutjson: undefined, relations: [{stableid: 'r', sourceid: 'a', targetid: 'a', direction: 1, ...shared}],
            containers: [{stableid: 'c', ...shared}],
        });
        replies.get_operations = () => log([]);
        await play(0);
        expect(stage.all('.vimipad-revision-incomplete')).toHaveLength(1);
        expect(labels()).toEqual(['x']);
    });

    test('says why it cannot play', async () => {
        replies.get_workspace = () => { throw new Error('no access'); };
        await play(1);
        expect(stage.host.textContent).toContain('no access');
    });

    test.each(['get_workspace', 'get_layout_history', 'get_operations'])(
        'an answer of %s after leaving changes nothing', async late => {
            const pending: ((value: unknown) => void)[] = [];
            replies.get_workspace = () => workspace(1, [node('a')]);
            replies.get_layout_history = () => ({history: []});
            replies.get_operations = () => log([create(1, 'a')]);
            const usual = replies[late];
            replies[late] = () => new Promise(resolve => { pending.push(resolve); });
            await play(1);
            expect(pending).toHaveLength(1);
            await stage.render(React.createElement('p', null, 'elsewhere'));
            await act(async () => { pending[0](usual({})); });
            expect(stage.host.textContent).toBe('elsewhere');
        });

    test('a failure after leaving is not reported', async () => {
        let fail: (error: Error) => void = () => undefined;
        replies.get_workspace = () => new Promise((_resolve, reject) => { fail = reject; });
        await play(1);
        await stage.render(React.createElement('p', null, 'elsewhere'));
        await act(async () => { fail(new Error('late')); });
        expect(stage.host.textContent).toBe('elsewhere');
    });
});

describe('entry points', () => {
    const page = window as unknown as {M?: unknown};
    const hosts: HTMLElement[] = [];
    /** A place on the page; React says there is no way back out of these mounts. */
    const place = (): HTMLElement => {
        const host = document.createElement('div');
        document.body.appendChild(host);
        hosts.push(host);
        return host;
    };
    const put = async (mount: (host: HTMLElement) => void): Promise<HTMLElement> => {
        const host = place();
        await act(async () => { mount(host); });
        return host;
    };
    beforeEach(() => {
        page.M = {str: {mod_vimipad: {'editor:norelations': 'No relations yet', 'revision:play': 'Play', 'editor:canvasview': 'Map'}},
            cfg: {behatsiterunning: true}};
        replies.get_workspace = () => workspace(1, [node('a')]);
        replies.get_revision_state = () => workspace(1, [node('a')]);
        replies.get_operations = () => ({operations: [create(1, 'a')], hasmore: false, nextrevision: 0});
    });
    afterEach(() => {
        delete page.M;
        hosts.splice(0).forEach(host => host.remove());
    });

    test('take their words from Moodle, the page\'s own first, and show the id of a missing one', async () => {
        const own = await put(host => editor.mount(host, {
            cmid: 7, callService: transport, initialView: 'list',
            getString: (key: string) => key === 'editor:listview' ? 'List' : undefined,
        } as unknown as MountConfig));
        expect(own.textContent).toContain('No relations yet');
        expect(own.textContent).toContain('editor:addnode');
        const plain = await put(host => editor.mount(host, {cmid: 7, callService: transport, initialView: 'list'}));
        expect(plain.textContent).toContain('No relations yet');
    });

    test('the two views of the past open read-only', async () => {
        const config = {cmid: 7, workspaceid: 1, revision: 1, callService: transport};
        const viewer = await put(host => editor.mountRevision(host, config));
        expect(viewer.textContent).toContain('Map');
        const player = await put(host => editor.mountPlayer(host, config));
        expect(player.textContent).toContain('Play');
        const words = {getString: (key: string) => key === 'revision:play' ? 'Go' : undefined as unknown as string};
        const again = await put(host => editor.mountPlayer(host, {...config, ...words, maxRevision: 1}));
        expect(again.textContent).toContain('Go');
        const other = await put(host => editor.mountRevision(host, {...config, ...words}));
        expect(other.textContent).toContain('Map');
    });

    test('without a transport they call the server themselves', async () => {
        delete page.M;
        for (const mount of [
            (host: HTMLElement) => editor.mount(host, {cmid: 7}),
            (host: HTMLElement) => editor.mountRevision(host, {cmid: 7, workspaceid: 1, revision: 1}),
            (host: HTMLElement) => editor.mountPlayer(host, {cmid: 7, workspaceid: 1, revision: 1}),
        ]) {
            expect((await put(mount)).textContent).toContain('Moodle configuration is not available');
        }
    });
});
