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
 * Plays how a map came about, from one of its states to another.
 *
 * The end is fixed when the film is loaded: what is done to the map afterwards comes in only when
 * somebody loads it again. Nothing is written, and every portion is asked for with the rights the
 * person has at that moment.
 *
 * @module     mod_vimipad/components/RevisionPlayer
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import React, {useEffect, useMemo, useState} from 'react';
import {ApiClient, History} from '../api/service';
import {Attribution, colorOf} from '../canvas/attribution';
import {boxesOf, Film} from '../graph/film';
import {Pause, PAUSES, PlaybackClock, Speed, SPEEDS} from '../graph/playback_clock';
import {EditorState} from '../store/reducer';
import {CanvasView} from './CanvasView';

interface Props {
    api: ApiClient;
    workspaceid: number;
    /** The first and the last state, see ApiClient.getHistory. */
    from: string;
    to: string;
    t: (key: string) => string;
}

const noop = (): void => {
    // Nothing can be changed in a film.
};

/** A film that has been loaded, with its clock. */
interface Loaded {
    history: History;
    film: Film;
    clock: PlaybackClock;
}

/** Whether somebody has asked for less movement. */
const wantsStill = (): boolean =>
    typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const timeOf = (seconds: number): string =>
    new Date(seconds * 1000).toLocaleString(document.documentElement.lang || undefined, {dateStyle: 'short', timeStyle: 'medium'});

/**
 * Render the player.
 *
 * @param props Component props.
 * @returns The player.
 */
export function RevisionPlayer(props: Props): React.ReactElement {
    const {api, workspaceid, t} = props;
    const [range, setRange] = useState({from: props.from, to: props.to, load: 0});
    const [loaded, setLoaded] = useState<Loaded | null>(null);
    const [states, setStates] = useState<History['states']>([]);
    const [error, setError] = useState<string | null>(null);
    const [shown, setShown] = useState({at: 0, playing: false});
    const [speed, setSpeed] = useState<Speed>(1);
    const [pause, setPause] = useState<Pause>('flexible');

    useEffect(() => {
        let given = false;
        let clock: PlaybackClock | null = null;
        setLoaded(null);
        setError(null);
        setShown({at: 0, playing: false});
        api.getHistory(workspaceid, range.from, range.to, () => !given).then(history => {
            if (given || history === null) {
                return;
            }
            const film = new Film(history, history.steps);
            clock = new PlaybackClock(film.times, (at, playing) => setShown({at, playing}));
            setStates(history.states);
            setLoaded({history, film, clock});
            if (!wantsStill()) {
                clock.play();
            }
        }).catch((e: Error) => {
            if (!given) {
                setError(e.message);
            }
        });
        return () => {
            given = true;
            clock?.dispose();
        };
    }, [api, workspaceid, range]);

    const clock = loaded?.clock;
    useEffect(() => clock?.setSpeed(speed), [clock, speed]);
    useEffect(() => clock?.setPause(pause), [clock, pause]);

    const {at, playing} = shown;
    const film = loaded?.film ?? null;
    const last = (film?.length ?? 1) - 1;
    const step = film && at > 0 ? film.steps[at - 1] : null;

    const picture = useMemo(() => film?.at(at) ?? null, [film, at]);
    const state = useMemo(() => picture && ({
        workspaceid, revision: at, locked: 1, layoutjson: '', profile: film?.form.profile ?? '',
        nodes: picture.nodes, relations: picture.relations, containers: picture.containers,
    } as EditorState), [picture, workspaceid, film, at]);

    const who = useMemo(() => {
        if (!film || !step || !loaded || !picture) {
            return null;
        }
        const {places, label} = film.touched(at);
        const name = loaded.history.actors[step.actor] || t('revision:person').replace('{$a}', String(step.actor + 1));
        const attribution: Attribution = {
            text: `${name} · ${timeOf(step.time)}`, color: colorOf(step.actor), places,
            obstacles: [...boxesOf(film.place(picture))].filter(([id]) => !picture.containers.some(box => box.stableid === id))
                .map(([, box]) => box.bounds),
        };
        const about = label !== '' ? ` “${label}”` : places.length > 1
            ? ` (${t('revision:elements').replace('{$a}', String(places.length))})` : '';
        return {name, time: timeOf(step.time), what: t(`revision:act_${step.act}`) + about, attribution};
    }, [film, step, loaded, picture, at, t]);

    const nameOf = (key: string): string => {
        if (key === 'start' || key === 'now') {
            return t(`revision:${key}`);
        }
        const known = states.find(entry => entry.key === key);
        return known
            ? `${t(known.submission ? 'states:submission' : 'states:kept').replace('{$a}', String(known.number))} · ${timeOf(known.time)}`
            : `${t('journal:revisiontitle')} ${key.slice(1)}`;
    };
    const choice = (end: 'from' | 'to'): React.ReactElement => {
        const keys = [end === 'from' ? 'start' : null, ...states.map(entry => entry.key), end === 'to' ? 'now' : null];
        return (
            <label className="vimipad-revision-choice">
                {t(`revision:${end}`)}{' '}
                <select
                    className="form-select form-select-sm custom-select custom-select-sm"
                    data-vimipad-range={end}
                    value={range[end]}
                    onChange={event => setRange({...range, [end]: event.target.value})}
                >
                    {[...new Set([...keys.filter(key => key !== null), range[end]])].map(key =>
                        <option key={key} value={key}>{nameOf(key)}</option>)}
                </select>
            </label>
        );
    };
    const button = (key: string, icon: string, disabled: boolean, onClick: () => void): React.ReactElement => (
        <button
            type="button"
            className="btn btn-sm btn-outline-secondary"
            data-vimipad-player={key}
            title={t(`revision:${key}`)}
            aria-label={t(`revision:${key}`)}
            disabled={disabled}
            onClick={onClick}
        >
            <i className={`fa-solid ${icon}`} aria-hidden="true" />
        </button>
    );
    // Whoever takes a single step wants to look at it.
    const stepTo = (target: number) => (): void => {
        clock?.stop();
        clock?.goTo(target);
    };
    const now = film ? timeOf(film.times[at]) : '';

    return (
        <div className="vimipad-revision-player">
            <div className="vimipad-revision-player-controls">
                {choice('from')}
                {choice('to')}
                {button('refresh', 'fa-rotate', false, () => setRange({...range, load: range.load + 1}))}
            </div>
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {!film && !error && <div className="vimipad-editor-loading" role="status">{t('editor:loading')}</div>}
            {loaded?.history.contentgap && (
                <div className="alert alert-info vimipad-revision-incomplete" role="status">{t('revision:contentgap')}</div>
            )}
            {loaded?.history.layoutgap && (
                <div className="alert alert-info vimipad-revision-layoutgap" role="status">{t('revision:layoutgap')}</div>
            )}
            {film && last === 0 && (
                <div className="alert alert-info vimipad-revision-still" role="status">{t('revision:still')}</div>
            )}
            {film && last > 0 && <>
                <div className="vimipad-revision-player-controls">
                    <button
                        type="button"
                        className="btn btn-primary btn-sm"
                        data-vimipad-player="play"
                        onClick={() => playing ? clock?.stop() : clock?.play()}
                    >
                        <i className={`fa-solid ${playing ? 'fa-pause' : 'fa-play'}`} aria-hidden="true" />{' '}
                        {t(playing ? 'revision:pause' : 'revision:play')}
                    </button>
                    <div className="btn-group btn-group-sm">
                        {button('first', 'fa-backward-fast', at === 0, stepTo(0))}
                        {button('back', 'fa-backward-step', at === 0, stepTo(at - 1))}
                        {button('forward', 'fa-forward-step', at === last, stepTo(at + 1))}
                        {button('last', 'fa-forward-fast', at === last, stepTo(last))}
                        {button('restart', 'fa-arrow-rotate-left', false, () => {
                            clock?.goTo(0);
                            clock?.play();
                        })}
                    </div>
                    <input
                        type="range"
                        className="vimipad-revision-scrubber form-range"
                        min={0}
                        max={last}
                        value={at}
                        aria-label={t('revision:scrubber')}
                        aria-valuetext={`${t('revision:step')} ${at} / ${last}, ${now}`}
                        onChange={event => clock?.goTo(Number(event.target.value))}
                    />
                    <span className="vimipad-revision-counter text-muted small">
                        {t('revision:step')} {at} / {last}
                    </span>
                </div>
                <div className="vimipad-revision-player-controls">
                    <div className="vimipad-revision-speed btn-group btn-group-sm" role="group" aria-label={t('revision:speed')}>
                        {SPEEDS.map(s => (
                            <button
                                key={s}
                                type="button"
                                className={`btn btn-sm ${s === speed ? 'btn-secondary' : 'btn-outline-secondary'}`}
                                aria-pressed={s === speed}
                                onClick={() => setSpeed(s)}
                            >
                                {s}×
                            </button>
                        ))}
                    </div>
                    <div
                        className="vimipad-revision-pauses btn-group btn-group-sm"
                        role="group"
                        aria-label={t('revision:pauses')}
                        title={t('revision:pauseshint')}
                    >
                        <span className="vimipad-revision-pauses-label small" aria-hidden="true">{t('revision:pauses')}</span>
                        {PAUSES.map(p => (
                            <button
                                key={p}
                                type="button"
                                className={`btn btn-sm ${p === pause ? 'btn-secondary' : 'btn-outline-secondary'}`}
                                aria-pressed={p === pause}
                                onClick={() => setPause(p)}
                            >
                                {p === 'flexible' ? t('revision:pauseflexible') : `${p} s`}
                            </button>
                        ))}
                    </div>
                </div>
                <p className="text-muted small mb-1">{t('revision:pauseshint')}</p>
            </>}
            {film && (
                // While the film runs, a screen reader could never keep up with it.
                <p className="vimipad-revision-who" aria-live={playing ? 'off' : 'polite'}>
                    {who && <>
                        <span className="vimipad-revision-dot" style={{background: who.attribution.color}} aria-hidden="true" />
                        <strong>{who.name}</strong> · <time>{who.time}</time> · {who.what}
                    </>}
                    {!who && <>{nameOf(last === 0 ? range.to : range.from)}</>}
                </p>
            )}
            {film && state && picture && (
                <div className="vimipad-revision-player-stage">
                    <CanvasView
                        state={state}
                        layout={picture.positions}
                        profile={film.form.profile}
                        formconfig={film.form.formconfig}
                        sizes={picture.layout.sizes}
                        routes={picture.layout.routes}
                        scene={film.scene}
                        attribution={who?.attribution}
                        disabled={true}
                        onNodeMoved={noop}
                        t={t}
                    />
                </div>
            )}
        </div>
    );
}
