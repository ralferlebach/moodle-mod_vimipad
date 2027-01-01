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
 * What the component tests share: a stage that renders into jsdom and speaks
 * canvas coordinates.
 *
 * jsdom has neither a layout nor PointerEvent nor pointer capture. The stage
 * supplies the three, with a screen matrix that maps a client pixel to the
 * canvas unit of the same number, so a test reads "press at 600, 400".
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {act} from 'react';
import {createRoot, Root} from 'react-dom/client';

(globalThis as unknown as {IS_REACT_ACT_ENVIRONMENT: boolean}).IS_REACT_ACT_ENVIRONMENT = true;

/** Extra fields of a synthetic event. */
type Init = Record<string, unknown>;

/** Give the browser parts jsdom lacks a working stand-in. */
export function installBrowser(matrix = true): void {
    const element = Element.prototype as unknown as Record<string, unknown>;
    element.setPointerCapture = jest.fn();
    element.getBoundingClientRect = () => ({
        left: 0, top: 0, right: 1200, bottom: 800, width: 1200, height: 800, x: 0, y: 0,
    });
    const svg = SVGSVGElement.prototype as unknown as Record<string, unknown>;
    svg.getScreenCTM = matrix ? () => ({inverse: () => ({})}) : undefined;
    svg.createSVGPoint = () => {
        const point = {x: 0, y: 0, matrixTransform: () => ({x: point.x, y: point.y})};
        return point;
    };
}

/** A mounted component and the gestures a test makes on it. */
export class Stage {
    public readonly host = document.createElement('div');

    private readonly root: Root;

    constructor() {
        document.body.appendChild(this.host);
        this.root = createRoot(this.host);
    }

    /** Render an element and let every pending promise settle. */
    public async render(element: React.ReactElement): Promise<void> {
        await act(async () => { this.root.render(element); });
    }

    /** Take everything down again. */
    public async close(): Promise<void> {
        await act(async () => { this.root.unmount(); });
        this.host.remove();
    }

    /** Let real time pass, with every update it brings. */
    public async wait(ms: number): Promise<void> {
        await act(async () => { await new Promise(resolve => setTimeout(resolve, ms)); });
    }

    /** The one element for a selector; a missing one fails the test by name. */
    public one<T extends Element = HTMLElement>(selector: string): T {
        const found = this.host.querySelector<T>(selector);
        if (!found) {
            throw new Error(`nothing matches ${selector}`);
        }
        return found;
    }

    /** All elements for a selector. */
    public all<T extends Element = HTMLElement>(selector: string): T[] {
        return [...this.host.querySelectorAll<T>(selector)];
    }

    /** The control with an accessible name (language strings are echoed as keys). */
    public named<T extends Element = HTMLElement>(name: string, within = ''): T {
        return this.one<T>(`${within} [aria-label="${name}"]`);
    }

    /** Click a control. */
    public async click(target: Element | string): Promise<void> {
        const el = typeof target === 'string' ? this.one(target) : target;
        await act(async () => { el.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true})); });
    }

    /** Dispatch any event, with extra fields. */
    public async fire(target: EventTarget | string, event: Event, extra: Init = {}): Promise<Event> {
        const el = typeof target === 'string' ? this.one(target) : target;
        Object.entries(extra).forEach(([key, value]) => Object.defineProperty(event, key, {value}));
        await act(async () => { el.dispatchEvent(event); });
        return event;
    }

    /** One pointer event at a canvas position. */
    public async pointer(
        target: EventTarget | string, type: string, x = 0, y = 0, pointerId = 1, extra: Init = {},
    ): Promise<Event> {
        return this.fire(target, new MouseEvent(type, {
            bubbles: true, cancelable: true, clientX: x, clientY: y,
            relatedTarget: (extra.relatedTarget as EventTarget) ?? null,
        }), {...(extra.pointerType !== undefined && {pointerType: extra.pointerType}), pointerId});
    }

    /** Several pointer events at once, before React draws again. */
    public async burst(
        target: Element | string, steps: [type: string, x: number, y: number, pointerId?: number][], extra: Init = {},
    ): Promise<void> {
        const el = typeof target === 'string' ? this.one(target) : target;
        await act(async () => {
            steps.forEach(([type, x, y, pointerId = 1]) => {
                const event = new MouseEvent(type, {bubbles: true, cancelable: true, clientX: x, clientY: y});
                Object.entries({pointerId, ...extra}).forEach(([key, value]) => Object.defineProperty(event, key, {value}));
                el.dispatchEvent(event);
            });
        });
    }

    /** A drag from one point to another, step by step. */
    public async drag(
        target: Element | string, from: [number, number], to: [number, number], end = 'pointerup',
    ): Promise<void> {
        const el = typeof target === 'string' ? this.one(target) : target;
        await this.pointer(el, 'pointerdown', ...from);
        await this.pointer(el.isConnected ? el : this.host, 'pointermove', ...to);
        await this.pointer(el.isConnected ? el : this.host, end, ...to);
    }

    /** One key on an element. */
    public async key(target: EventTarget | string, key: string, extra: KeyboardEventInit = {}): Promise<Event> {
        return this.fire(target, new KeyboardEvent('keydown', {key, bubbles: true, cancelable: true, ...extra}));
    }

    /** Type into a controlled field, or choose an option. */
    public async type(target: Element | string, value: string): Promise<void> {
        const el = (typeof target === 'string' ? this.one(target) : target) as HTMLInputElement;
        const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value')?.set;
        await act(async () => {
            setter?.call(el, value);
            el.dispatchEvent(new Event(el.tagName === 'SELECT' ? 'change' : 'input', {bubbles: true}));
        });
    }
}
