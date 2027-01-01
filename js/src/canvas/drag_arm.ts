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
 * What happens to a thing between taking hold of it and letting go.
 *
 * Movements, the release and the answer to the lease come one by one, but not in step with the drawing:
 * several can arrive before React has rendered the first. So nothing here depends on what has been
 * rendered. The place of the release counts, it is stored once, and only by whoever holds the lease.
 *
 * @module     mod_vimipad/canvas/drag_arm
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {Point} from '../types';

/** What a pointer event tells. */
export interface PointerAt {
    pointerId: number;
    clientX: number;
    clientY: number;
}

/** What is done with the thing that is dragged. */
export interface DragSteps {
    /** Take it to where the pointer is. */
    follow: (client: Point) => void;
    /** It has been moved and let go of: store it. */
    drop: () => void;
    /** It has been let go of without a movement. */
    click?: () => void;
    /** It is not dragged any more: show what is stored. */
    clear: () => void;
    /** Others may not change it meanwhile. */
    lease?: {acquire: () => Promise<boolean>; release: () => void};
}

/** How the picture goes along with a drag. */
export interface Picture {
    dragTo: (client: Point, tick: (client: Point) => void) => void;
    dragEnd: () => void;
}

/** A drag that is under way. */
interface Held {
    pointer: number;
    target: Element | null;
    start: Point;
    threshold: number;
    moved: boolean;
    steps: DragSteps;
    /** End it, with or without storing it. With a lease this waits for the answer. */
    end: (keep: boolean) => void;
}

/**
 * The one drag that can be under way on a canvas.
 */
export class DragArm {
    private held: Held | null = null;

    /**
     * @param picture How the picture goes along.
     */
    constructor(private readonly picture: Picture) {}

    /**
     * Take hold of something. It is held at once, before any answer to the lease: otherwise a release in
     * the meantime would find nothing to end, and the thing would follow the bare pointer.
     *
     * @param at The pointer.
     * @param target What captures the pointer.
     * @param steps What is to be done.
     * @param threshold The fewest pixels that make it a movement.
     * @returns False if another pointer is dragging something.
     */
    public begin(at: PointerAt, target: Element | null, steps: DragSteps, threshold = 0): boolean {
        if (this.held && this.held.pointer !== at.pointerId && this.isAlive(this.held)) {
            return false;
        }
        this.cancel();
        target?.setPointerCapture?.(at.pointerId);
        const held: Held = {
            pointer: at.pointerId, target, start: {x: at.clientX, y: at.clientY}, threshold, moved: false, steps,
            end: keep => {
                if (keep) {
                    steps.drop();
                }
                steps.clear();
            },
        };
        this.held = held;
        if (steps.lease) {
            this.ask(held, steps, steps.lease);
        }
        return true;
    }

    /**
     * Ask for the lease. What has been let go of before the answer is stored after it, or not at all.
     *
     * @param held The drag.
     * @param steps What is to be done.
     * @param lease The lease.
     */
    private ask(held: Held, steps: DragSteps, lease: NonNullable<DragSteps['lease']>): void {
        const finish = (keep: boolean): void => {
            if (keep) {
                steps.drop();
            }
            lease.release();
            steps.clear();
        };
        let waiting: boolean | null = null;
        held.end = keep => {
            waiting = keep;
            if (!keep) {
                steps.clear();
            }
        };
        void lease.acquire().then(granted => {
            if (!granted) {
                // Somebody else has it: back to where it was.
                held.end = () => steps.clear();
                if (this.held === held) {
                    this.cancel();
                } else {
                    steps.clear();
                }
            } else if (waiting !== null) {
                finish(waiting);
            } else {
                held.end = finish;
            }
        });
    }

    /**
     * The pointer moves.
     *
     * @param at The pointer.
     */
    public move(at: PointerAt): void {
        const {held} = this;
        if (held && this.follows(held, at)) {
            this.picture.dragTo({x: at.clientX, y: at.clientY}, held.steps.follow);
        }
    }

    /**
     * The pointer lets go. This is the last movement as well: the browser may not have told of it before,
     * and the view can have changed since.
     *
     * @param at The pointer.
     */
    public release(at: PointerAt): void {
        const {held} = this;
        if (!held || held.pointer !== at.pointerId) {
            return;
        }
        const moved = this.follows(held, at);
        this.picture.dragEnd();
        this.held = null;
        if (moved) {
            held.steps.follow({x: at.clientX, y: at.clientY});
        } else {
            held.steps.click?.();
        }
        held.end(moved);
    }

    /**
     * Take the drag back, without a word to the server.
     *
     * @param pointer Only if this pointer drags. Without it, whichever does.
     */
    public cancel(pointer?: number): void {
        const {held} = this;
        if (!held || (pointer !== undefined && pointer !== held.pointer)) {
            return;
        }
        this.picture.dragEnd();
        this.held = null;
        held.end(false);
    }

    /**
     * Whether the thing goes along with the pointer: it is the one that holds it, and it has moved.
     *
     * @param held The drag.
     * @param at The pointer.
     * @returns True if so.
     */
    private follows(held: Held, at: PointerAt): boolean {
        if (held.pointer !== at.pointerId) {
            return false;
        }
        const way = Math.hypot(at.clientX - held.start.x, at.clientY - held.start.y);
        held.moved = held.moved || (way > 0 && way >= held.threshold);
        return held.moved;
    }

    /**
     * Whether the pointer can still let go. If what it holds has been removed, nobody hears of the release.
     *
     * @param held The drag.
     * @returns False if not.
     */
    private isAlive(held: Held): boolean {
        const {target} = held;
        return !target || (target.isConnected && target.hasPointerCapture?.(held.pointer) !== false);
    }
}
