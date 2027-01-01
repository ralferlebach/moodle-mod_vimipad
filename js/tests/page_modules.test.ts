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
 * The page modules around the editor bundle: what they load and what they hand over.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {readdirSync, readFileSync} from 'fs';

const strings = jest.fn();
const ajax = jest.fn();
const exception = jest.fn();
jest.mock('core/str', () => ({get_strings: (requests: unknown) => strings(requests)}), {virtual: true});
jest.mock('core/ajax', () => ({call: (...all: unknown[]) => ajax(...all)}), {virtual: true});
jest.mock('core/notification', () => ({__esModule: true, default: {exception: (e: Error) => exception(e)}}), {virtual: true});

const render = jest.fn();
const replace = jest.fn((place: HTMLElement, html: string) => { place.innerHTML = html; });
jest.mock('core/templates', () => ({__esModule: true, default: {
    renderForPromise: (...all: unknown[]) => render(...all),
    replaceNodeContents: (place: HTMLElement, html: string) => replace(place, html),
}}), {virtual: true});

// @ts-expect-error The AMD sources have no type declarations.
import * as contributions from '../../amd/src/contributions';
// @ts-expect-error The AMD sources have no type declarations.
import * as editor from '../../amd/src/init';
// @ts-expect-error The AMD sources have no type declarations.
import * as revision from '../../amd/src/revision';
// @ts-expect-error The AMD sources have no type declarations.
import {STRING_KEYS, load} from '../../amd/src/editor_strings';

/** The string ids a source file names. */
const idsIn = (files: string[]): string[] => [...new Set(files.flatMap(
    file => [...readFileSync(file, 'utf-8').matchAll(/'((?:editor|constraint|journal|revision|states):[a-z_]+)'/g)].map(match => match[1]),
))];

const mount = jest.fn();
const mountRevision = jest.fn();
const mountPlayer = jest.fn();

/** Makes the page's loader answer with a module, or fail. */
const serve = (module: unknown, error?: Error): void => {
    (window as unknown as {require: unknown}).require = (
        names: string[], done: (m: unknown) => void, failed: (e: Error) => void,
    ) => {
        expect(names).toEqual(['mod_vimipad/editor_lazy']);
        if (error) {
            failed(error);
        } else {
            done(module);
        }
    };
};

/** Lets what has been started go on. */
const settle = async(): Promise<void> => { for (let i = 0; i < 9; i++) { await Promise.resolve(); } };

beforeEach(() => {
    jest.clearAllMocks();
    strings.mockImplementation(async(requests: {key: string}[]) => requests.map(({key}) => `<${key}>`));
    ajax.mockReturnValue([Promise.resolve('answer')]);
    Element.prototype.scrollIntoView = jest.fn();
    serve({mount, mountRevision, mountPlayer});
    document.body.innerHTML = '';
});

describe('the editor on a page', () => {
    test('nothing is loaded without a place for it', async() => {
        await editor.init(7);
        expect(strings).not.toHaveBeenCalled();
    });

    test('defaults', async() => {
        document.body.innerHTML = '<div id="vimipad-editor-root"></div>';
        await editor.init(7);
        const [element, options] = mount.mock.calls[0];
        expect(element.id).toBe('vimipad-editor-root');
        expect(options).toMatchObject({
            cmid: 7, groupid: 0, initialView: 'canvas', readonly: false, importGroups: 0,
            targetUserid: 0, arrangeIterations: undefined, arrangeShrink: true,
        });
        expect(options.getString('editor:undo')).toBe('<editor:undo>');
        expect(options.getString('editor:unknown')).toBeUndefined();
        await expect(options.callService('mod_vimipad_x', {a: 1})).resolves.toBe('answer');
        expect(ajax).toHaveBeenCalledWith([{methodname: 'mod_vimipad_x', args: {a: 1}}], true, true, false, 60000);
    });

    test('what the page asks for', async() => {
        document.body.innerHTML = '<div id="here" data-view="list" data-groupid="3" data-readonly="1" data-importgroups="2"'
            + ' data-targetuserid="9" data-arrangeiterations="50" data-arrangeshrink="0"></div>';
        serve({default: {mount}});
        await editor.init(7, 'here');
        expect(mount.mock.calls[0][1]).toMatchObject({
            groupid: 3, initialView: 'list', readonly: true, importGroups: 2, targetUserid: 9,
            arrangeIterations: 50, arrangeShrink: false,
        });
    });

    test.each([
        ['a bundle without an entry point', () => serve({}), 'did not expose mount()'],
        ['a bundle that does not load', () => serve(null, new Error('offline')), 'offline'],
        ['strings that do not load', () => strings.mockRejectedValue(new Error('no strings')), 'no strings'],
    ])('%s is reported in place', async(_, prepare, message) => {
        document.body.innerHTML = '<div id="vimipad-editor-root"></div>';
        prepare();
        await editor.init(7);
        expect(mount).not.toHaveBeenCalled();
        expect(document.getElementById('vimipad-editor-root')?.textContent).toContain(message);
        expect(exception).toHaveBeenCalledTimes(1);
    });
});

describe('the revisions in the journal', () => {
    const page = '<button data-vimipad-revision="4" data-workspaceid="5"></button>'
        + '<button data-vimipad-play="s6" data-vimipad-play-from="start" data-workspaceid="5"></button><div id="vimipad-revision-viewer"></div>';

    test('nothing is loaded without buttons or viewer', async() => {
        document.body.innerHTML = '<div id="vimipad-revision-viewer"></div>';
        await revision.init(7);
        document.body.innerHTML = '<button data-vimipad-revision="4"></button>';
        await revision.init(7);
        expect(strings).not.toHaveBeenCalled();
    });

    test('a button opens its revision, the other one plays up to it', async() => {
        document.body.innerHTML = page;
        await revision.init(7);
        expect(mountRevision).not.toHaveBeenCalled();
        const [show, play] = Array.from(document.querySelectorAll('button'));
        show.click();
        await settle();
        expect(mountRevision.mock.calls[0][1]).toMatchObject({cmid: 7, workspaceid: 5, revision: 4});
        play.click();
        await settle();
        const options = mountPlayer.mock.calls[0][1];
        expect(options).toMatchObject({cmid: 7, workspaceid: 5, from: 'start', to: 's6'});
        expect(options.getString('revision:play')).toBe('<revision:play>');
        expect(options.getString('other')).toBe('other');
        await expect(options.callService('mod_vimipad_y', {})).resolves.toBe('answer');
    });

    test('a click counts while the viewer is still on its way', async() => {
        document.body.innerHTML = page;
        const ready = revision.init(7);
        document.querySelectorAll('button')[1].click();
        expect(mountPlayer).not.toHaveBeenCalled();
        await ready;
        await settle();
        expect(mountPlayer).toHaveBeenCalledTimes(1);
    });

    test('has every string its map and list show', async() => {
        document.body.innerHTML = page;
        await revision.init(7);
        document.querySelector('button')?.click();
        await settle();
        const {getString} = mountRevision.mock.calls[0][1];
        const used = idsIn(['CanvasView', 'RelationListView', 'RevisionViewer', 'RevisionPlayer', 'LockSubmenu', 'NodeFormatToolbar']
            .map(name => `js/src/components/${name}.tsx`));
        expect(used.length).toBeGreaterThan(20);
        expect(used.filter(key => getString(key) !== `<${key}>`)).toEqual([]);
    });

    test('a button without numbers asks for nothing in particular', async() => {
        document.body.innerHTML = '<button data-vimipad-revision></button><button data-vimipad-play></button>'
            + '<div id="vimipad-revision-viewer"></div>';
        serve({default: {mountRevision, mountPlayer}});
        await revision.init(7);
        document.querySelectorAll('button').forEach(button => button.click());
        await settle();
        expect(mountRevision.mock.calls[0][1]).toMatchObject({workspaceid: 0, revision: 0});
        expect(mountPlayer.mock.calls[0][1]).toMatchObject({workspaceid: 0, to: ''});
    });

    test('an old bundle without the viewer is reported', async() => {
        document.body.innerHTML = page;
        serve({mount});
        await revision.init(7);
        expect(exception.mock.calls[0][0].message).toContain('did not expose mountRevision()');
    });

    test('a click without a viewer says why instead of doing nothing', async() => {
        document.body.innerHTML = page;
        serve(null, new Error('offline'));
        await revision.init(7);
        exception.mockClear();
        document.querySelector('button')?.click();
        await settle();
        expect(exception.mock.calls.map(([error]) => error.message)).toEqual(['offline']);
        expect(Element.prototype.scrollIntoView).not.toHaveBeenCalled();
    });

    test('a viewer that breaks down is reported', async() => {
        document.body.innerHTML = page;
        mountPlayer.mockImplementationOnce(() => { throw new Error('broken'); });
        await revision.init(7);
        document.querySelectorAll('button')[1].click();
        await settle();
        expect(exception.mock.calls.map(([error]) => error.message)).toEqual(['broken']);
    });
});

describe('the contributions to a submission', () => {
    const place = (): HTMLElement => document.getElementById('vimipad-contributions') as HTMLElement;
    const button = (): HTMLButtonElement => document.querySelector('button') as HTMLButtonElement;
    beforeEach(() => {
        document.body.innerHTML = '<button data-vimipad-contributions="12" data-cmid="7"></button><div id="vimipad-contributions"></div>';
        render.mockImplementation(async(name: string, context: {steps: number}) => ({html: `<p>${name} ${context.steps}</p>`, js: ''}));
    });

    test('are asked for with a click and not before', async() => {
        ajax.mockReturnValue([Promise.resolve({steps: 3})]);
        contributions.init();
        await settle();
        expect(ajax).not.toHaveBeenCalled();
        button().click();
        expect([button().disabled, place().getAttribute('aria-busy')]).toEqual([true, 'true']);
        await settle();
        expect(ajax.mock.calls[0][0]).toEqual([{methodname: 'mod_vimipad_get_contributions', args: {cmid: 7, snapshotid: 12}}]);
        expect(place().textContent).toBe('mod_vimipad/contributions 3');
        expect([button().disabled, place().getAttribute('aria-busy')]).toEqual([false, null]);
    });

    test('are gone if they are refused the next time', async() => {
        contributions.init();
        ajax.mockReturnValue([Promise.resolve({steps: 3})]);
        button().click();
        await settle();
        ajax.mockReturnValue([Promise.reject({message: 'No <b>right</b>', errorcode: 'nopermissions'})]);
        button().click();
        expect(place().textContent).toBe('');
        await settle();
        expect(place().querySelector('.alert-danger')?.textContent).toBe('No <b>right</b>');
        expect(button().disabled).toBe(false);
    });

    test('a page without the button', () => {
        document.body.innerHTML = '';
        expect(() => contributions.init()).not.toThrow();
    });
});

describe('a request that fails', () => {
    const gone = '<servererror>';
    const moodle = {message: 'Outdated', errorcode: 'error:revisionconflict'};

    /** The function for requests that the editor gets, and the one that the revisions get. */
    const transports = async() => {
        document.body.innerHTML = '<div id="vimipad-editor-root"></div><button data-vimipad-revision="4"></button>'
            + '<div id="vimipad-revision-viewer"></div>';
        await editor.init(7);
        await revision.init(7);
        document.querySelector('button')?.click();
        await settle();
        return [mount.mock.calls[0][1].callService, mountRevision.mock.calls[0][1].callService];
    };

    // Moodle 4.5 hands on what jQuery says, which is a text and empty without a connection.
    test.each([
        ['no connection, Moodle 4.5', '', gone],
        ['no answer in time, Moodle 4.5', 'timeout', gone],
        ['nothing at all', undefined, gone],
        ['no connection, Moodle 5.3', new TypeError('Failed to fetch'), gone],
        ['an error page instead of an answer', new SyntaxError('Unexpected token <'), gone],
        ['refused as a whole', {error: 'Your session has ended', errorcode: 'invalidsesskey'}, 'Your session has ended'],
        ['refused by the plugin', moodle, 'Outdated'],
    ])('says why: %s', async(_, reason, message) => {
        for (const call of await transports()) {
            ajax.mockReturnValue([Promise.reject(reason)]);
            await expect(call('mod_vimipad_x', {})).rejects.toMatchObject({message});
        }
    });

    test('what Moodle says keeps its code', async() => {
        for (const call of await transports()) {
            ajax.mockReturnValue([Promise.reject(moodle)]);
            await expect(call('mod_vimipad_x', {})).rejects.toBe(moodle);
        }
    });
});

describe('the map that somebody is about to agree to', () => {
    const mountValue = jest.fn();
    beforeEach(() => {
        document.body.innerHTML = '<div data-vimipad-shownmap=\'{"nodes":[]}\' data-formconfig=\'{"profile":"flowchart"}\'></div>';
    });

    test('is the one in the page, to look at only', async() => {
        serve({mountValue});
        await revision.show();
        const [place, options] = mountValue.mock.calls[0];
        expect(place).toBe(document.querySelector('[data-vimipad-shownmap]'));
        expect(options).toMatchObject({value: '{"nodes":[]}', profile: 'flowchart', formconfig: {profile: 'flowchart'}, readonly: true});
        expect(options.onChange('{}')).toBeUndefined();
        expect([options.getString('editor:undo'), options.getString('other')]).toEqual(['<editor:undo>', 'other']);
        expect(ajax).not.toHaveBeenCalled();
    });

    test('an old bundle is reported', async() => {
        serve({mount});
        await revision.show();
        expect(exception.mock.calls[0][0].message).toContain('did not expose mountValue()');
    });
});

describe('the strings of the editor', () => {
    test('are resolved for a page that embeds it', async() => {
        const getString = await load();
        expect(getString('editor:undo')).toBe('<editor:undo>');
        expect(getString('editor:unheardof')).toBe('editor:unheardof');
    });

    test('are all those the editor names', () => {
        const files = (readdirSync('js/src', {recursive: true}) as string[])
            .filter(name => /\.tsx?$/.test(name)).map(name => `js/src/${name}`);
        const missing = idsIn(files).filter(key => !STRING_KEYS.includes(key));
        // The two views of past revisions add their own, see amd/src/revision.js.
        expect(missing.filter(key => !/^(journal|revision|states):/.test(key))).toEqual([]);
    });

    test('all exist in the English language file', () => {
        const file = readFileSync('lang/en/vimipad.php', 'utf-8');
        expect(STRING_KEYS.filter((key: string) => !file.includes(`$string['${key}']`))).toEqual([]);
        expect(new Set(STRING_KEYS).size).toBe(STRING_KEYS.length);
    });
});
