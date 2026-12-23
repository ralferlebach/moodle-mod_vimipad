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
 * Tests for importing one map into all groups (#22): when the control is shown,
 * which call each combination makes, and that replacing asks first.
 *
 * @module     mod_vimipad/tests/import_all_groups
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {act} from 'react';
import {mount} from '../src/mount';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

const DOC = '{"generator":"mod_vimipad","data":{"nodes":[]}}';

interface Call {method: string; args: Record<string, unknown>}

describe('import into all groups', () => {
    let host: HTMLDivElement;
    let calls: Call[];

    const settle = async(): Promise<void> => {
        for (let i = 0; i < 15; i++) {
            // eslint-disable-next-line no-await-in-loop
            await act(async() => { await new Promise(resolve => setTimeout(resolve, 2)); });
        }
    };

    const open = async(importGroups: number, readonly = false): Promise<void> => {
        await act(async() => {
            mount(host, {
                cmid: 5, readonly, initialView: 'tools', importGroups, getString: key => key === 'editor:importallreplaceconfirm'
                    ? 'replace in {$a} groups' : key,
                callService: async(method, args) => {
                    calls.push({method, args});
                    if (method === 'mod_vimipad_get_workspace') {
                        return {workspaceid: 9, revision: 0, locked: 0, profile: 'conceptmap', layoutjson: '',
                            nodes: [], relations: [], containers: [], collab: {}};
                    }
                    return method === 'mod_vimipad_import_map_all_groups' ? {groups: 3, nodes: 6} : {};
                },
            });
        });
        await settle();
    };

    const box = (name: string): HTMLInputElement | null => host.querySelector(`.vimipad-import-${name} input`);
    const tick = async(name: string): Promise<void> => { await act(async() => box(name)?.click()); };

    const choose = async(): Promise<void> => {
        const input = host.querySelector('input[type=file]') as HTMLInputElement;
        const file = new File([DOC], 'map.json');
        Object.defineProperty(file, 'text', {value: async() => DOC});
        Object.defineProperty(input, 'files', {value: [file], configurable: true});
        await act(async() => { input.dispatchEvent(new Event('change', {bubbles: true})); });
        await settle();
    };

    const imports = (): Call[] => calls.filter(c => c.method.startsWith('mod_vimipad_import_map'));

    beforeEach(() => {
        host = document.createElement('div');
        document.body.appendChild(host);
        calls = [];
    });

    test('the option is offered only with the right and never read-only', async() => {
        await open(0);
        expect(box('replace')).not.toBeNull();
        expect(box('allgroups')).toBeNull();

        host = document.body.appendChild(document.createElement('div'));
        await open(3);
        expect(box('allgroups')).not.toBeNull();

        host = document.body.appendChild(document.createElement('div'));
        await open(3, true);
        expect(box('replace')).not.toBeNull();
        expect(box('allgroups')).toBeNull();
    });

    test('without the option the single import is unchanged', async() => {
        await open(3);
        await choose();
        expect(imports()).toEqual([
            {method: 'mod_vimipad_import_map', args: {cmid: 5, workspaceid: 9, json: DOC, mode: 'append'}},
        ]);
    });

    test('replacing in one group still needs no confirmation', async() => {
        await open(3);
        await tick('replace');
        await choose();
        expect(imports().map(c => [c.method, c.args.mode])).toEqual([['mod_vimipad_import_map', 'replace']]);
    });

    test('appending to all groups is sent at once and reports the groups', async() => {
        await open(3);
        await tick('allgroups');
        await choose();
        expect(imports()).toEqual([
            {method: 'mod_vimipad_import_map_all_groups', args: {cmid: 5, json: DOC, mode: 'append'}},
        ]);
        expect(host.querySelector('.vimipad-import-done')).not.toBeNull();
    });

    test('replacing in all groups asks first, and cancelling sends nothing', async() => {
        await open(3);
        await tick('allgroups');
        await tick('replace');
        await choose();
        expect(imports()).toEqual([]);
        const warning = host.querySelector('.vimipad-import-confirm') as HTMLElement;
        expect(warning.textContent).toContain('replace in 3 groups');

        await act(async() => (warning.querySelector('.btn-secondary') as HTMLButtonElement).click());
        await settle();
        expect(imports()).toEqual([]);
        expect(host.querySelector('.vimipad-import-confirm')).toBeNull();

        await choose();
        await act(async() => (host.querySelector('.vimipad-import-confirm .btn-danger') as HTMLButtonElement).click());
        await settle();
        expect(imports().map(c => [c.method, c.args.mode])).toEqual([['mod_vimipad_import_map_all_groups', 'replace']]);
    });

    test('changing the options withdraws a pending confirmation', async() => {
        await open(3);
        await tick('allgroups');
        await tick('replace');
        await choose();
        await tick('replace');
        expect(host.querySelector('.vimipad-import-confirm')).toBeNull();
        expect(imports()).toEqual([]);
    });
});
