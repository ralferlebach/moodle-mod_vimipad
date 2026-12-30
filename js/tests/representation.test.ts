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
 * Every reference map on every way it can reach the screen inside the bundle.
 *
 * The maps and what has to be seen of them are written down in tests/fixtures/representation,
 * without any help of the code under test. The reader looks at the drawn SVG only.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {act} from 'react';
import {mountPlayer, mountRevision, mountValue} from '../src/mount';
import {serializeCanvasSvg} from '../src/canvas/svg_export';
import {installBrowser} from './support/stage';
import {RecordedMap} from './support/history';
import {forms, maps, reader, record, ReferenceMap} from './support/reference';

type Service = (method: string, args: Record<string, unknown>) => Promise<unknown>;

const getString = (key: string): string => key;
let hosts: HTMLElement[] = [];

/** A place on the page. */
const host = (): HTMLElement => {
    const el = document.createElement('div');
    document.body.appendChild(el);
    hosts.push(el);
    return el;
};

/** Mount something and let every promise settle. */
const settle = async (mount: () => unknown): Promise<void> => {
    await act(async () => { mount(); });
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)); });
};

const drawn = (el: HTMLElement): SVGSVGElement => {
    const svg = el.querySelector<SVGSVGElement>('svg.vimipad-canvas');
    if (!svg) {
        throw new Error(`no map drawn: ${el.textContent}`);
    }
    return svg;
};

/** What the editor itself hands to a form field. */
const asValue = (map: ReferenceMap): string => {
    const {layout, ...rest} = map.stored;
    return JSON.stringify({...rest, layoutjson: JSON.stringify(layout)});
};

/** The answers of the server for a map at one revision. */
const server = (map: ReferenceMap): Service => async method => {
    const {layout, ...rest} = map.stored;
    const state = {
        ...rest, workspaceid: 3, locked: 1, formconfig: forms[map.profile], layoutjson: JSON.stringify(layout),
    };
    switch (method) {
        case 'mod_vimipad_get_workspace':
        case 'mod_vimipad_get_revision_state':
            return state;
        default:
            return {};
    }
};

/** The map as it came about: first everything there is, then its arrangement, and then something more. */
const recorded = (map: ReferenceMap): RecordedMap => {
    const {nodes, relations, containers, layout} = map.stored;
    const film = new RecordedMap();
    film.profile = map.profile;
    film.formconfig = forms[map.profile];
    film.add(
        ...nodes.map(data => ({type: 'node_create', data, batch: 1, origin: 'import'})),
        ...relations.map(data => ({type: 'relation_create', data, batch: 1, origin: 'import'})),
        ...containers.map(data => ({type: 'container_create', data, batch: 1, origin: 'import'})),
        {data: {...layout}, batch: 1, origin: 'import'},
    );
    return film.mark('k1');
};

/** A picture of the film. */
const played = async (film: RecordedMap, from: string, to: string, at?: number): Promise<SVGSVGElement> => {
    const el = host();
    await settle(() => mountPlayer(el, {cmid: 1, workspaceid: 3, from, to, callService: film.transport, getString}));
    if (at !== undefined) {
        const slider = el.querySelector<HTMLInputElement>('.vimipad-revision-scrubber') as HTMLInputElement;
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set?.call(slider, String(at));
            slider.dispatchEvent(new Event('input', {bubbles: true}));
        });
    }
    return drawn(el);
};

beforeEach(() => {
    installBrowser();
    document.body.innerHTML = '';
    hosts = [];
});

const value = (json: (map: ReferenceMap) => string, readonly: boolean) => async (map: ReferenceMap): Promise<SVGSVGElement> => {
    const el = host();
    await settle(() => mountValue(el, {
        value: json(map), onChange: () => undefined, readonly, profile: map.profile,
        formconfig: forms[map.profile] as unknown as Record<string, unknown>, getString,
    }));
    return drawn(el);
};

const paths: Record<string, (map: ReferenceMap) => Promise<SVGSVGElement>> = {
    'value, to be edited': value(asValue, false),
    'value, to be read': value(asValue, true),
    'snapshot, to be read': value(map => JSON.stringify(map.stored), true),
    'revision': async map => {
        const el = host();
        await settle(() => mountRevision(el, {
            cmid: 1, workspaceid: 3, revision: map.stored.revision, callService: server(map), getString,
        }));
        return drawn(el);
    },
    'player, a state on its own': map => played(recorded(map), 'k1', 'k1'),
    'player, the first picture': map => played(recorded(map).add({type: 'node_create', data: {stableid: 'more', type: 'concept', label: 'More'}}), 'k1', 'now', 0),
    'player, a picture in between': map => played(recorded(map).add({type: 'node_create', data: {stableid: 'more', type: 'concept', label: 'More'}}), 'start', 'now', 1),
    'player, the last picture': map => played(recorded(map), 'start', 'now', 1),
    'exported file': async map => {
        const svg = await value(asValue, false)(map);
        const xml = serializeCanvasSvg(svg, {x: 0, y: 0, w: 10, h: 10});
        const holder = host();
        document.body.innerHTML = '';
        document.body.appendChild(holder);
        holder.innerHTML = xml.replace(/^<\?xml[^>]*>/, '');
        return drawn(holder);
    },
    'beside another map': async map => {
        // An earlier map on the page, of another form and folded away.
        const first = host();
        const other = maps.find(entry => entry.id === 'all-flow') as ReferenceMap;
        await settle(() => mountValue(first, {
            value: asValue(other), onChange: () => undefined, readonly: true, profile: other.profile,
            formconfig: forms[other.profile] as unknown as Record<string, unknown>, getString,
        }));
        first.style.display = 'none';
        return value(asValue, true)(map);
    },
};

describe.each(Object.keys(paths))('%s', path => {
    test.each(maps.map(map => [map.id, map] as const))('%s', async (_id, map) => {
        const svg = await paths[path](map);
        const deviations = reader.compare(map.expect, reader.read(svg, reader.idsOf(map.stored)));
        record(path, map, deviations);
        expect(deviations).toEqual([]);
    });
});

describe('a map of another profile than the host has expected', () => {
    const map = maps.find(entry => entry.id === 'all-flow') as ReferenceMap;
    const show = async (config: Record<string, unknown>): Promise<HTMLElement> => {
        const el = host();
        await settle(() => mountValue(el, {
            value: asValue(map), onChange: () => undefined, readonly: true, profile: 'conceptmap', getString, ...config,
        }));
        return el;
    };

    test('is drawn by the rules of its own form', async () => {
        const el = await show({formconfigs: forms});
        expect(reader.compare(map.expect, reader.read(drawn(el), reader.idsOf(map.stored)))).toEqual([]);
        expect(el.querySelector('.vimipad-form-unknown')).toBeNull();
    });

    test('says so when these rules are not there', async () => {
        const el = await show({formconfig: forms.conceptmap});
        expect(el.querySelector('.vimipad-form-unknown')?.textContent).toBe('editor:formunknown');
    });
});
